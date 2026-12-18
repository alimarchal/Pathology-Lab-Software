<?php

namespace App\Support\Install;

use App\Actions\CreateCompanyWithDefaults;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Platform\Setting;
use App\Models\User;
use App\Services\Catalog\ClinicalSignoffService;
use App\Support\Tenancy\CurrentTenant;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/** Step "Company & owner": validation shared by web and CLI, and creation through the existing onboarding action. */
final class CompanyStep
{
    /** @return array<string, array<int, mixed>> */
    public static function rules(bool $passwordRequired = true): array
    {
        $pw = Password::min((int) config('access.password.min_length', 10))->mixedCase()->numbers();

        return [
            'name' => ['required', 'string', 'max:150'],
            'legal_name' => ['nullable', 'string', 'max:200'],
            'short_code' => ['nullable', 'string', 'max:40', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'],
            'phone' => ['required', 'string', 'max:30'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'address' => ['required', 'string', 'max:500'],
            'city' => ['required', 'string', 'max:100'],
            'country' => ['required', 'string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
            'timezone' => ['required', 'string', 'in:'.implode(',', DateTimeZone::listIdentifiers())],
            'currency' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'ntn' => ['nullable', 'string', 'max:30'],
            'branch_name' => ['nullable', 'string', 'max:150'],
            'branch_code' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'owner_name' => ['required', 'string', 'max:150'],
            'owner_email' => ['required', 'email:rfc', 'max:190'],
            'owner_phone' => ['required', 'string', 'max:30'],
            'block_unreviewed_ranges' => ['sometimes', 'boolean'],
            'owner_password' => [$passwordRequired ? 'required' : 'nullable', 'string', 'max:200', 'confirmed', $pw],
        ];
    }

    /**
     * Creates the company, main branch, owner (Owner role), default roles, branding defaults and the chart of accounts in ONE transaction.
     * Called again with the same company id (a resume) it updates the details instead of creating a second company.
     *
     * @param  array<string, mixed>  $d  validated
     * @return array{company_id: string, branch_id: string, owner_id: string, created: bool}
     */
    public function apply(array $d, ?string $existingCompanyId = null): array
    {
        $tenant = app(CurrentTenant::class);
        $company = $existingCompanyId ? $tenant->withoutTenancy(fn () => Company::query()->find($existingCompanyId)) : null;

        $fields = [
            'name' => $d['name'], 'legal_name' => ($d['legal_name'] ?? null) ?: $d['name'], 'phone' => $d['phone'], 'email' => $d['email'], 'address' => $d['address'], 'city' => $d['city'],
            'country' => strtoupper($d['country']), 'currency' => strtoupper($d['currency']), 'timezone' => $d['timezone'], 'ntn' => ($d['ntn'] ?? null) ?: null, 'locale' => $d['locale'] ?? 'en',
        ];
        $slug = ($d['short_code'] ?? '') !== '' ? $d['short_code'] : Str::slug($d['name']);

        if ($company === null) {
            $slug = $this->uniqueSlug($slug === '' ? 'lab' : $slug);
            $made = app(CreateCompanyWithDefaults::class)->handle(
                $fields + ['slug' => $slug],
                ['owner_name' => $d['owner_name'], 'owner_email' => $d['owner_email'], 'owner_password' => $d['owner_password'], 'owner_phone' => $d['owner_phone']],
                ['code' => strtoupper(($d['branch_code'] ?? null) ?: 'MAIN'), 'name' => ($d['branch_name'] ?? null) ?: 'Main Branch', 'phone' => $d['phone'], 'email' => $d['email'], 'address' => $d['address'], 'city' => $d['city']],
            );

            $this->storeClinicalDefault($made['company']->id, $d, fresh: true);

            return ['company_id' => $made['company']->id, 'branch_id' => $made['branch']->id, 'owner_id' => $made['owner']->id, 'created' => true];
        }

        $this->storeClinicalDefault($company->id, $d, fresh: false);

        return DB::transaction(function () use ($tenant, $company, $fields, $slug, $d) {
            return $tenant->withoutTenancy(function () use ($company, $fields, $slug, $d) {
                $company->forceFill($fields + ['slug' => $this->uniqueSlug($slug, $company->id)])->save();
                $branch = Branch::query()->where('company_id', $company->id)->where('is_main', true)->firstOrFail();
                $branch->forceFill(['name' => ($d['branch_name'] ?? null) ?: 'Main Branch', 'code' => strtoupper(($d['branch_code'] ?? null) ?: 'MAIN'), 'phone' => $d['phone'], 'email' => $d['email'], 'address' => $d['address'], 'city' => $d['city']])->save();
                $owner = User::query()->where('company_id', $company->id)->orderBy('created_at')->firstOrFail();
                $owner->forceFill(['name' => $d['owner_name'], 'email' => $d['owner_email'], 'phone' => $d['owner_phone']]);
                if (! empty($d['owner_password'])) {
                    $owner->password = $d['owner_password'];
                }
                $owner->save();

                return ['company_id' => $company->id, 'branch_id' => $branch->id, 'owner_id' => $owner->id, 'created' => false];
            });
        });
    }

    /**
     * "Block approval while reference ranges are unreviewed" (results.block_unreviewed_ranges). The installer asks for it with a checked box; when nobody
     * answered (CLI, scripted installs) a PRODUCTION install turns it on and local / testing installs leave it off. A resume only rewrites an explicit answer.
     *
     * @param  array<string, mixed>  $d
     */
    private function storeClinicalDefault(string $companyId, array $d, bool $fresh): void
    {
        if (! $fresh && ! array_key_exists('block_unreviewed_ranges', $d)) {
            return;
        }
        $on = array_key_exists('block_unreviewed_ranges', $d) ? filter_var($d['block_unreviewed_ranges'], FILTER_VALIDATE_BOOLEAN) : app()->isProduction();

        app(CurrentTenant::class)->runAs($companyId, null, fn () => Setting::put('results', ClinicalSignoffService::BLOCK_SETTING, $on));
    }

    private function uniqueSlug(string $base, ?string $ignoreId = null): string
    {
        $slug = $base;
        $i = 2;
        while (app(CurrentTenant::class)->withoutTenancy(fn () => Company::query()->whereRaw('lower(slug) = ?', [strtolower($slug)])->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists())) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }
}
