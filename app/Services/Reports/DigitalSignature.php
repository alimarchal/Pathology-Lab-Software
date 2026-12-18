<?php

namespace App\Services\Reports;

use App\Models\Platform\Setting;
use App\Models\Result\UserSignature;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;

/**
 * Digital signature STAMP (the visible signature image + verification reference printed under a report).
 * It is not a cryptographic PDF signature: authenticity rests on the report verification hash / QR (see docs/guides/digital-signature.md).
 *
 * A stamp is applied only when ALL hold: the lab allows stamps, the profile is active and has an image, the signer switched auto-sign on
 * after ticking the consent (given by himself), and that same person approved lines of the report being issued.
 */
class DigitalSignature
{
    public const SETTING_KEY = 'reports.digital_signature';

    public const CONSENT_VERSION = 1;

    public function __construct(private readonly ReportAudit $audit, private readonly ReportStorage $storage) {}

    /** Lab-level switch (company-wide row), default ON. Reads by explicit company id so it also works in queued / system contexts. */
    public function labAllows(string $companyId): bool
    {
        $v = DB::table('settings')->where('company_id', $companyId)->where('key', self::SETTING_KEY)->whereNull('branch_id')->value('value');
        $v = is_string($v) ? json_decode($v, true) : $v;

        return ! is_array($v) || ($v['allowed'] ?? true) !== false;
    }

    public function setLabAllows(string $companyId, bool $allowed): void
    {
        // company-wide row (no branch), whichever branch the admin is working in
        $tenant = app(CurrentTenant::class);
        $tenant->runAs($companyId, null, fn () => Setting::put('reports', self::SETTING_KEY, ['allowed' => $allowed]));
        $this->audit->custom($companyId, null, 'digital_signature_lab_setting_changed', 'settings', $companyId, null, ['allowed' => $allowed]);
    }

    /** @param  object  $profile  a user_signatures row */
    public function canStamp(object $profile, bool $labAllows): bool
    {
        return $labAllows && (bool) $profile->is_active && (bool) $profile->auto_sign_enabled && $profile->signature_path !== null
            && $profile->consent_at !== null && $profile->consent_user_id === $profile->user_id;
    }

    /** Short reference printed beside the stamp: first 8 chars of an HMAC over the report, signer and version (keyed with the app key, so it cannot be guessed). */
    public function reference(string $reportId, string $userId, int $version): string
    {
        return strtoupper(substr(hash_hmac('sha256', $reportId.'|'.$userId.'|'.$version, (string) config('app.key')), 0, 8));
    }

    /** Store a validated, re-encoded (metadata stripped) signature image for $s. Switches auto-sign OFF unless the owner himself changes it. */
    public function replaceImage(UserSignature $s, User $actor, string $bytes, string $source): void
    {
        $img = ImageTools::normalise($bytes, 600, 250);
        abort_if($img === null, 422, 'That file is not a usable image.');

        $stored = $this->storage->putAsset($this->storage->assetPath((string) $s->company_id, null, 'signatures', 'bin'), $img[0], encrypt: true);
        $this->storage->deleteAsset($s->signature_disk, $s->signature_path);
        $s->forceFill(['signature_disk' => $stored['disk'], 'signature_path' => $stored['path'], 'signature_sha256' => $stored['sha256'], 'signature_source' => $source] + $this->resetUnlessOwner($s, $actor))->save();
        $this->audit->custom((string) $s->company_id, null, 'digital_signature_image_changed', 'user_signatures', (string) $s->getKey(), null, ['source' => $source, 'by_owner' => $actor->getKey() === $s->user_id]);
    }

    public function removeImage(UserSignature $s, User $actor): void
    {
        $this->storage->deleteAsset($s->signature_disk, $s->signature_path);
        $s->forceFill(['signature_disk' => null, 'signature_path' => null, 'signature_sha256' => null, 'signature_source' => null, 'auto_sign_enabled' => false])->save();
        $this->audit->custom((string) $s->company_id, null, 'digital_signature_image_removed', 'user_signatures', (string) $s->getKey(), null, ['by_owner' => $actor->getKey() === $s->user_id]);
    }

    /** Only the signer can switch ON (needs an image and the explicit consent tick); anybody who may manage profiles can switch OFF. */
    public function setAutoSign(UserSignature $s, User $actor, bool $enabled, bool $consent): void
    {
        if (! $enabled) {
            $s->forceFill(['auto_sign_enabled' => false])->save();
            $this->audit->custom((string) $s->company_id, null, 'digital_signature_disabled', 'user_signatures', (string) $s->getKey(), null, ['by_owner' => $actor->getKey() === $s->user_id]);

            return;
        }

        abort_unless($actor->getKey() === $s->user_id, 403, 'Only the signer can switch on his own digital signature.');
        abort_if($s->signature_path === null, 422, 'Add a signature image first.');
        abort_unless($consent, 422, 'You must tick the consent to switch on your digital signature.');

        $s->forceFill(['auto_sign_enabled' => true, 'consent_user_id' => $actor->getKey(), 'consent_at' => now(), 'consent_version' => self::CONSENT_VERSION])->save();
        $this->audit->custom((string) $s->company_id, null, 'digital_signature_consent_given', 'user_signatures', (string) $s->getKey(), null, ['user_id' => $actor->getKey(), 'consent_version' => self::CONSENT_VERSION]);
    }

    /** @return array<string, mixed> */
    private function resetUnlessOwner(UserSignature $s, User $actor): array
    {
        return $actor->getKey() === $s->user_id ? [] : ['auto_sign_enabled' => false, 'consent_user_id' => null, 'consent_at' => null, 'consent_version' => null];
    }
}
