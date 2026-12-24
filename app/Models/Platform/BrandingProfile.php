<?php

namespace App\Models\Platform;

use App\Models\Catalog\ReportTemplate;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Scopes\BranchScope;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class BrandingProfile extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'branding_profiles';

    protected $guarded = ['id', 'company_id'];

    public bool $branchOptional = true;

    protected function casts(): array
    {
        return [
            'header_blocks' => 'array',
            'footer_blocks' => 'array',
            'watermark_opacity' => 'decimal:2',
            'show_qr' => 'boolean',
            'show_barcode' => 'boolean',
            'show_page_numbers' => 'boolean',
            'is_active' => 'boolean',
            'margin_top_mm' => 'integer',
            'margin_bottom_mm' => 'integer',
            'base_font_size' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function reportTemplates(): HasMany
    {
        return $this->hasMany(ReportTemplate::class, 'branding_profile_id');
    }

    /** Built-in look used when a company has not set anything up yet. */
    public const PRESETS = ['classic', 'modern', 'compact'];

    public const DEFAULTS = [
        'header_mode' => 'text', 'footer_mode' => 'text', 'letterhead_mode' => 'full', 'margin_top_mm' => 35, 'margin_bottom_mm' => 25,
        'accent_color' => '#0B5FA5', 'font_family' => 'sans', 'base_font_size' => 10, 'signature_layout' => 'right',
        'show_qr' => true, 'show_barcode' => true, 'show_page_numbers' => true, 'layout_preset' => 'classic', 'design' => 'standard',
    ];

    /**
     * The profile to print with: the branch's own override if it has one, else the company default, else null (caller uses DEFAULTS).
     * One indexed query (branding_profiles_scope_uq).
     */
    public static function effective(?string $branchId = null): ?static
    {
        $branchId ??= app(CurrentTenant::class)->branchId();

        // the branch scope would hide other branches' overrides; the explicit $branchId filter below replaces it
        return static::query()->withoutGlobalScope(BranchScope::class)->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('branch_id')->when($branchId, fn ($q) => $q->orWhere('branch_id', $branchId)))
            ->orderByRaw('branch_id IS NULL') // branch row first
            ->first();
    }
}
