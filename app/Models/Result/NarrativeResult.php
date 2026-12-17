<?php

namespace App\Models\Result;

use App\Models\Catalog\NarrativeTemplate;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasAttachments;
use App\Models\Order\OrderItem;
use App\Models\Scopes\PortalPatientScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class NarrativeResult extends Model
{
    use Auditable, BelongsToCompany, HasAttachments, HasFactory, HasUuids;

    protected $table = 'narrative_results';

    protected $guarded = ['id', 'company_id', 'status', 'entered_by', 'entered_at', 'verified_by', 'verified_at', 'approved_by', 'approved_at', 'critical_notified_at', 'impression_source', 'impression_inserted_by', 'impression_inserted_at', 'confirm_all_by', 'confirm_all_at'];

    /** Patient-portal users see only their own patient's rows (defence in depth, see PortalPatientScope). */
    protected static function booted(): void
    {
        static::addGlobalScope(new PortalPatientScope('order_item_id'));
    }

    protected function casts(): array
    {
        return [
            'sections' => 'array',
            'is_critical' => 'boolean',
            'critical_notified_at' => 'datetime',
            'impression_inserted_at' => 'datetime',
            'confirm_all_at' => 'datetime',
            'entered_at' => 'datetime',
            'verified_at' => 'datetime',
            'approved_at' => 'datetime',
            'template_version' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(NarrativeTemplate::class, 'narrative_template_id');
    }

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function amendments(): HasMany
    {
        return $this->hasMany(NarrativeResultAmendment::class, 'narrative_result_id');
    }

    public function criticalNotifications(): HasMany
    {
        return $this->hasMany(CriticalNotification::class, 'narrative_result_id');
    }

    /**
     * Start a report from a template: sections are copied (snapshot). A section's default ("normal") text is only a PROPOSAL: it is flagged
     * `is_default` and is not a result until the reporter confirms it. The impression is never prefilled (impression_default on the template is
     * only offered through the logged "insert normal impression" action).
     */
    public static function startFromTemplate(string $orderItemId, NarrativeTemplate $template): static
    {
        return static::create([
            'order_item_id' => $orderItemId, 'narrative_template_id' => $template->getKey(), 'template_version' => $template->version,
            'sections' => static::snapshot($template), 'impression' => null, 'recommendation' => $template->recommendation_default,
        ])->refresh();
    }

    /** @return list<array<string, mixed>> */
    public static function snapshot(NarrativeTemplate $template): array
    {
        return $template->loadMissing('sections')->sections->map(fn ($s) => [
            'key' => $s->key, 'title' => $s->title, 'field_type' => $s->field_type, 'unit' => $s->unit, 'options' => $s->options, 'required' => (bool) $s->required,
            'value' => $s->default_text, 'is_default' => trim((string) $s->default_text) !== '', 'confirmed_by' => null, 'confirmed_at' => null, 'confirm_method' => null,
        ])->values()->all();
    }

    public function markEntered(User $by): static
    {
        return $this->advance('draft', 'entered', 'entered', $by);
    }

    public function markVerified(User $by): static
    {
        return $this->advance('entered', 'verified', 'verified', $by);
    }

    /** A critical finding needs a documented call before release (DB CHECK enforces it as well). */
    public function markApproved(User $by): static
    {
        if ($this->is_critical && $this->critical_notified_at === null) {
            throw new InvalidArgumentException('A critical report needs a documented notification call before approval.');
        }

        return $this->advance('verified', 'approved', 'approved', $by);
    }

    /** Correct a released report: the previous text is kept in narrative_result_amendments, the report moves to `amended`. */
    public function amend(array $sections, ?string $impression, string $reason, User $by, ?string $recommendation = null): static
    {
        if (! in_array($this->status, ['approved', 'amended'], true)) {
            throw new InvalidArgumentException("Only a released report can be amended, this one is {$this->status}.");
        }

        DB::transaction(function () use ($sections, $impression, $recommendation, $reason, $by): void {
            NarrativeResultAmendment::create([
                'narrative_result_id' => $this->getKey(),
                'old_sections' => $this->sections, 'old_impression' => $this->impression, 'old_recommendation' => $this->recommendation,
                'new_sections' => $sections, 'new_impression' => $impression, 'new_recommendation' => $recommendation,
                'reason' => $reason, 'amended_by' => $by->getKey(), 'amended_at' => now(),
            ]);

            $this->forceFill(['sections' => $sections, 'impression' => $impression, 'recommendation' => $recommendation, 'status' => 'amended'])->save();
        });

        return $this;
    }

    private function advance(string $from, string $to, string $prefix, User $by): static
    {
        if ($this->status !== $from) {
            throw new InvalidArgumentException("Report is {$this->status}, expected {$from} before {$to}.");
        }

        $this->forceFill(['status' => $to, "{$prefix}_by" => $by->getKey(), "{$prefix}_at" => now()])->save();

        return $this;
    }
}
