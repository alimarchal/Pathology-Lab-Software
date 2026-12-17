<?php

namespace App\Models\Result;

use App\Models\Catalog\ReportTemplate;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasAttachments;
use App\Models\Order\Order;
use App\Models\Scopes\PortalPatientScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

class Report extends Model
{
    use Auditable, BelongsToCompany, HasAttachments, HasFactory, HasUuids;

    protected $table = 'reports';

    /** Workflow/approval columns are written only by the transition methods below, never by mass assignment. */
    protected $guarded = ['id', 'company_id', 'status', 'signed_by', 'signed_at', 'generated_by', 'generated_at', 'pdf_disk', 'pdf_path', 'pdf_sha256', 'report_no', 'amendment_reason', 'page_count', 'verify_token_id', 'released_at', 'released_by', 'released_unpaid', 'release_note', 'group_key', 'group_label', 'department_id', 'ai_print'];

    /** Patient-portal users see only their own patient's rows (defence in depth, see PortalPatientScope). */
    protected static function booted(): void
    {
        static::addGlobalScope(new PortalPatientScope('order_id'));
    }

    protected function casts(): array
    {
        return [
            'is_partial' => 'boolean',
            'ai_print' => 'array',
            'pdf_encrypted' => 'boolean',
            'released_at' => 'datetime',
            'released_unpaid' => 'boolean',
            'page_count' => 'integer',
            'version' => 'integer',
            'signed_at' => 'datetime',
            'generated_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function reportTemplate(): BelongsTo
    {
        return $this->belongsTo(ReportTemplate::class, 'report_template_id');
    }

    public function generatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function signedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }

    public function signers(): HasMany
    {
        return $this->hasMany(ReportSigner::class, 'report_id')->orderBy('sort_order');
    }

    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    public function accessTokens(): HasMany
    {
        return $this->hasMany(ReportAccessToken::class, 'report_id');
    }

    public function reportDeliveries(): HasMany
    {
        return $this->hasMany(ReportDelivery::class, 'report_id');
    }

    /** draft -> final: needs the rendered PDF and the signing pathologist (DB CHECK repeats this). */
    public function finalize(User $signer, string $pdfDisk, string $pdfPath, string $pdfSha256): static
    {
        $this->assertStatus(['draft'], 'finalize');
        $this->forceFill([
            'status' => 'final', 'signed_by' => $signer->getKey(), 'signed_at' => now(),
            'pdf_disk' => $pdfDisk, 'pdf_path' => $pdfPath, 'pdf_sha256' => $pdfSha256,
        ])->save();

        return $this;
    }

    public function supersede(): static
    {
        $this->assertStatus(['final'], 'supersede');
        $this->forceFill(['status' => 'superseded'])->save();

        return $this;
    }

    public function cancel(): static
    {
        $this->assertStatus(['draft', 'final'], 'cancel');
        $this->forceFill(['status' => 'cancelled'])->save();

        return $this;
    }

    /** @param  list<string>  $allowed */
    private function assertStatus(array $allowed, string $action): void
    {
        if (! in_array($this->status, $allowed, true)) {
            throw new InvalidArgumentException("Cannot {$action} a report that is {$this->status}.");
        }
    }
}
