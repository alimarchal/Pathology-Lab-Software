<?php

namespace App\Support\Install;

use App\Models\Platform\BrandingProfile;
use App\Services\Reports\ImageTools;
use App\Services\Reports\ReportStorage;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Step "Branding": logo, header/footer text, accent colour and layout preset, saved into the company's default branding profile. */
final class BrandingStep
{
    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'header_title' => ['nullable', 'string', 'max:120'],
            'header_details' => ['nullable', 'string', 'max:400'],
            'footer_text' => ['nullable', 'string', 'max:300'],
            'accent_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'layout_preset' => ['required', 'in:'.implode(',', BrandingProfile::PRESETS)],
            'logo' => ['nullable', 'file', 'max:'.(int) config('install.logo_max_kb', 4096), 'mimes:png,jpg,jpeg,webp'],
        ];
    }

    /**
     * @param  array<string, mixed>  $d  validated
     * @return array{logo: bool, preset: string, accent: string}
     */
    public function apply(string $companyId, array $d, ?UploadedFile $logo): array
    {
        $tenant = app(CurrentTenant::class);
        $branchId = (string) DB::table('branches')->where('company_id', $companyId)->where('is_main', true)->value('id');
        $logoStored = null;

        if ($logo !== null) {
            $bytes = (string) @file_get_contents($logo->getRealPath());
            if (str_contains(strtolower(substr($bytes, 0, 512)), '<svg')) {
                throw new InvalidArgumentException('SVG logos are not accepted because they can carry scripts. Please upload a PNG or JPG.');
            }
            $img = ImageTools::normalise($bytes, 800, 300);
            if ($img === null) {
                throw new InvalidArgumentException('That file is not a usable PNG, JPG or WebP image.');
            }
            $storage = app(ReportStorage::class);
            $logoStored = $storage->putAsset($storage->assetPath($companyId, null, 'branding', $img[1] === 'image/jpeg' ? 'jpg' : 'png'), $img[0]);
        }

        return $tenant->runAs($companyId, $branchId, function () use ($companyId, $d, $logoStored) {
            $p = BrandingProfile::allBranches()->where('company_id', $companyId)->whereNull('branch_id')->first() ?? new BrandingProfile(['name' => 'Default']);
            $company = DB::table('companies')->where('id', $companyId)->first();
            $title = trim((string) ($d['header_title'] ?? '')) ?: $company->name;
            $details = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($d['header_details'] ?? '')) ?: [])));

            $p->forceFill([
                'company_id' => $companyId,
                'header_blocks' => ['left' => [$title], 'right' => $details],
                'footer_blocks' => ['center' => array_values(array_filter([trim((string) ($d['footer_text'] ?? '')) ?: 'This report is electronically generated and valid without a signature unless stated otherwise.']))],
                'accent_color' => strtoupper($d['accent_color']),
                'layout_preset' => $d['layout_preset'],
            ]);
            if ($logoStored !== null) {
                (new ReportStorageCleaner)->forget($p->logo_disk, $p->logo_path);
                $p->forceFill(['logo_disk' => $logoStored['disk'], 'logo_path' => $logoStored['path']]);
                DB::table('companies')->where('id', $companyId)->update(['logo_path' => $logoStored['path'], 'updated_at' => now()]);
            }
            $p->save();

            return ['logo' => $p->logo_path !== null, 'preset' => $p->layout_preset, 'accent' => $p->accent_color];
        });
    }
}
