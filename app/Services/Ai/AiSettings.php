<?php

namespace App\Services\Ai;

use App\Exceptions\LabRuleViolation;
use App\Models\Platform\Setting;
use App\Models\User;
use App\Services\Lab\LabAudit;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;

/**
 * Company AI settings (one `settings` row, key ai.settings). Deliberately minimal (addendum 17b): on/off, consent, "use recommended models",
 * language, optional budget. Everything else sits under `advanced` (providers/models, ensemble size, rate limit, departments, own keys).
 * Company-supplied API keys are stored encrypted (Crypt) and are never returned by any endpoint.
 */
class AiSettings
{
    public const KEY = 'ai.settings';

    public function __construct(private LabAudit $audit) {}

    /** @return array<string, mixed> stored settings merged over the defaults (keys still encrypted) */
    public function raw(): array
    {
        $stored = Setting::lookup(self::KEY, []);
        $stored = is_array($stored) ? $stored : [];

        return array_replace_recursive($this->defaults(), $stored);
    }

    /** @return array<string, mixed> */
    private function defaults(): array
    {
        return [
            'enabled' => false,
            'consent' => ['accepted_by' => null, 'accepted_at' => null, 'terms_version' => null],
            'use_recommended_models' => true,
            'language' => 'both',
            'monthly_budget_usd' => null,
            'advanced' => [
                'providers' => [], 'ensemble_size' => null, 'rate_per_hour' => null, 'allowed_departments' => null,
                'auto_on_entered' => false, 'keys' => [], 'custom' => ['base_url' => null, 'model' => null],
            ],
        ];
    }

    /** True when the platform switch is on AND this company enabled it AND accepted the current terms. */
    public function isActive(): bool
    {
        $s = $this->raw();

        return (bool) config('ai.enabled') && $s['enabled'] === true && $this->consentIsCurrent($s);
    }

    /** @param  array<string, mixed>|null  $s */
    public function consentIsCurrent(?array $s = null): bool
    {
        $c = ($s ?? $this->raw())['consent'];

        return ! empty($c['accepted_at']) && ! empty($c['accepted_by']) && $c['terms_version'] === config('ai.terms_version');
    }

    /** @return array<string, mixed> consent_snapshot stored on every analysis */
    public function consentSnapshot(): array
    {
        $c = $this->raw()['consent'];

        return ['accepted_by' => $c['accepted_by'], 'accepted_at' => $c['accepted_at'], 'terms_version' => $c['terms_version']];
    }

    /** @return list<string> languages shown/printed: en, ur */
    public function languages(): array
    {
        return match ($this->raw()['language']) {
            'en' => ['en'], 'ur' => ['ur'], default => ['en', 'ur'],
        };
    }

    public function monthlyBudget(): float
    {
        $v = $this->raw()['monthly_budget_usd'];

        return $v === null ? (float) config('ai.default_monthly_budget_usd') : (float) $v;
    }

    public function ratePerHour(): int
    {
        return (int) ($this->raw()['advanced']['rate_per_hour'] ?? config('ai.default_rate_per_hour'));
    }

    public function autoOnEntered(): bool
    {
        return (bool) config('ai.enabled') && $this->raw()['advanced']['auto_on_entered'] === true && $this->isActive();
    }

    /** @return list<string>|null null = every department */
    public function allowedDepartments(): ?array
    {
        $d = $this->raw()['advanced']['allowed_departments'];

        return is_array($d) ? array_values($d) : null;
    }

    public function ensembleSize(): int
    {
        $n = (int) ($this->raw()['advanced']['ensemble_size'] ?? config('ai.default_ensemble_size'));

        return max(1, min($n, (int) config('ai.max_ensemble_size', 3)));
    }

    /**
     * The models that will be asked, in priority order, only those that have a key (company key wins over .env).
     *
     * @return list<array<string, mixed>>
     */
    public function resolveProviders(): array
    {
        $s = $this->raw();
        $wanted = [];

        if ($s['use_recommended_models'] === true || $s['advanced']['providers'] === []) {
            foreach ((array) config('ai.default_providers') as $name) {
                $wanted[] = ['provider' => $name, 'model' => null];
            }
        } else {
            $wanted = array_map(fn ($p) => ['provider' => $p['provider'] ?? null, 'model' => $p['model'] ?? null], $s['advanced']['providers']);
        }

        $out = [];

        foreach ($wanted as $w) {
            $cfg = $this->providerConfig((string) $w['provider'], $w['model'], $s);

            if ($cfg !== null && $cfg['key'] !== '' && $cfg['model'] !== '' && ($cfg['driver'] !== 'openai_compatible' || ! empty($cfg['base_url']))) {
                $out[$cfg['name'].'|'.$cfg['model']] = $cfg;
            }
        }

        return array_slice(array_values($out), 0, $this->ensembleSize());
    }

    /** @return array<string, mixed>|null */
    public function providerConfig(string $name, ?string $model = null, ?array $s = null): ?array
    {
        $base = config("ai.providers.{$name}");

        if (! is_array($base)) {
            return null;
        }

        $s ??= $this->raw();
        $company = $s['advanced']['keys'][$name] ?? null;
        $key = $this->decrypt($company) ?? (string) ($base['key'] ?? '');
        $cfg = $base + ['name' => $name];
        $cfg['key'] = $key;
        $cfg['key_source'] = $company !== null && $this->decrypt($company) !== null ? 'company' : ($key !== '' ? 'env' : 'none');
        $cfg['model'] = (string) ($model ?: ($name === 'custom' ? ($s['advanced']['custom']['model'] ?: $base['model']) : $base['model']));

        if ($name === 'custom' && ! empty($s['advanced']['custom']['base_url'])) {
            $cfg['base_url'] = $s['advanced']['custom']['base_url'];
            UrlGuard::assertAllowed((string) $cfg['base_url']);
            $cfg['curl_options'] = UrlGuard::pinOptions((string) $cfg['base_url']);

            // the platform's .env key belongs to the platform's endpoint: never send it to a company-chosen URL
            if ($cfg['key_source'] === 'env') {
                $cfg['key'] = '';
                $cfg['key_source'] = 'none';
            }
        }

        return $cfg;
    }

    private function decrypt(?string $encrypted): ?string
    {
        if ($encrypted === null || $encrypted === '') {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            return null;
        }
    }

    /** What the settings screen needs. Never contains a key. @return array<string, mixed> */
    public function publicView(): array
    {
        $s = $this->raw();
        $providers = [];

        foreach ((array) config('ai.providers') as $name => $base) {
            $cfg = $this->providerConfig((string) $name, null, $s);
            $providers[] = ['name' => $name, 'label' => $base['label'], 'default_model' => $base['model'], 'configured' => $cfg !== null && $cfg['key'] !== '', 'key_source' => $cfg['key_source'] ?? 'none'];
        }

        return [
            'platform_enabled' => (bool) config('ai.enabled'),
            'enabled' => $s['enabled'],
            'active' => $this->isActive(),
            'consent' => $s['consent'] + ['current' => $this->consentIsCurrent($s), 'required_terms_version' => config('ai.terms_version')],
            'use_recommended_models' => $s['use_recommended_models'],
            'language' => $s['language'],
            'monthly_budget_usd' => $this->monthlyBudget(),
            'advanced' => [
                'providers' => $s['advanced']['providers'],
                'ensemble_size' => $this->ensembleSize(),
                'rate_per_hour' => $this->ratePerHour(),
                'allowed_departments' => $s['advanced']['allowed_departments'],
                'auto_on_entered' => $s['advanced']['auto_on_entered'],
                'custom' => $s['advanced']['custom'],
                'available_providers' => $providers,
            ],
            'effective_models' => array_map(fn ($p) => ['provider' => $p['name'], 'model' => $p['model'], 'key_source' => $p['key_source']], $this->resolveProviders()),
        ];
    }

    /** @param  array<string, mixed>  $input  validated by UpdateAiSettingsRequest */
    public function update(array $input, User $by): void
    {
        $s = $this->raw();

        foreach (['enabled', 'use_recommended_models', 'language', 'monthly_budget_usd'] as $k) {
            array_key_exists($k, $input) && $s[$k] = $input[$k];
        }

        if ($s['enabled'] === true && ! $this->consentIsCurrent($s)) {
            throw new LabRuleViolation('Accept the AI terms before switching AI on.', 'consent_required', 422);
        }

        // whether results go to the AI without anybody pressing a button is the platform's decision, not the lab's
        if (array_key_exists('auto_on_entered', (array) ($input['advanced'] ?? [])) && ! $by->isPlatformAdmin()) {
            if ((bool) $input['advanced']['auto_on_entered'] !== $s['advanced']['auto_on_entered']) {
                throw new LabRuleViolation('Only the super admin can change the automatic analysis.', 'super_admin_only', 403);
            }
            unset($input['advanced']['auto_on_entered']);
        }

        foreach ((array) ($input['advanced'] ?? []) as $k => $v) {
            if (in_array($k, ['providers', 'ensemble_size', 'rate_per_hour', 'allowed_departments', 'auto_on_entered'], true)) {
                $s['advanced'][$k] = $v;
            } elseif ($k === 'custom') {
                $custom = array_merge($s['advanced']['custom'], array_intersect_key((array) $v, ['base_url' => 1, 'model' => 1]));

                if (! empty($custom['base_url'])) {
                    try {
                        UrlGuard::assertAllowed((string) $custom['base_url']);
                    } catch (InvalidArgumentException $e) {
                        throw new LabRuleViolation($e->getMessage(), 'invalid_ai_url', 422);
                    }
                }

                $s['advanced']['custom'] = $custom;
            } elseif ($k === 'keys') {
                foreach ((array) $v as $provider => $secret) {
                    $s['advanced']['keys'][$provider] = Crypt::encryptString((string) $secret);
                }
            } elseif ($k === 'clear_keys') {
                foreach ((array) $v as $provider) {
                    unset($s['advanced']['keys'][$provider]);
                }
            }
        }

        $this->store($s);
        $this->audit('ai_settings_updated', $by, [
            'enabled' => $s['enabled'], 'language' => $s['language'], 'use_recommended_models' => $s['use_recommended_models'],
            'monthly_budget_usd' => $s['monthly_budget_usd'], 'keys_changed' => array_keys((array) ($input['advanced']['keys'] ?? [])), 'keys_cleared' => (array) ($input['advanced']['clear_keys'] ?? []),
        ]);
    }

    public function acceptConsent(User $by): void
    {
        $s = $this->raw();
        $s['consent'] = ['accepted_by' => $by->getKey(), 'accepted_at' => now()->toIso8601String(), 'terms_version' => config('ai.terms_version')];
        $this->store($s);
        $this->audit('ai_consent_accepted', $by, ['terms_version' => config('ai.terms_version')]);
    }

    /** @param  array<string, mixed>  $s */
    private function store(array $s): void
    {
        // company-wide row: written with no current branch, otherwise BelongsToBranch would pin it to the branch the admin is looking at
        $tenant = app(CurrentTenant::class);
        $tenant->runAs((string) $tenant->companyId(), null, fn () => Setting::put('ai', self::KEY, $s));
    }

    /** @param  array<string, mixed>  $data */
    private function audit(string $action, User $by, array $data): void
    {
        $tenant = app(CurrentTenant::class);
        $company = (string) $tenant->companyId();
        $this->audit->custom($company, $tenant->branchId(), $action, 'ai_settings', $company, null, $data + ['by' => $by->getKey()]);
    }
}
