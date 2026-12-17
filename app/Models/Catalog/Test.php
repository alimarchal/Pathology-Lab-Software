<?php

namespace App\Models\Catalog;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Lab\Container;
use App\Models\Lab\Department;
use App\Models\Lab\Method;
use App\Models\Lab\PriceListItem;
use App\Models\Lab\SampleType;
use App\Models\Order\OrderItem;
use App\Models\Party\ReferrerCommissionRule;
use Database\Factories\Catalog\TestFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Test extends Model
{
    /** @use HasFactory<TestFactory> */
    use Auditable, BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'tests';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'sample_volume_ml' => 'decimal:2',
            'fasting_required' => 'boolean',
            'base_price' => 'decimal:2',
            'is_outsourced' => 'boolean',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(TestCategory::class, 'category_id');
    }

    public function container(): BelongsTo
    {
        return $this->belongsTo(Container::class, 'container_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function method(): BelongsTo
    {
        return $this->belongsTo(Method::class, 'method_id');
    }

    public function reportTemplate(): BelongsTo
    {
        return $this->belongsTo(ReportTemplate::class, 'report_template_id');
    }

    public function sampleType(): BelongsTo
    {
        return $this->belongsTo(SampleType::class, 'sample_type_id');
    }

    public function priceListItems(): HasMany
    {
        return $this->hasMany(PriceListItem::class, 'test_id');
    }

    public function aliases(): HasMany
    {
        return $this->hasMany(TestAlias::class, 'test_id');
    }

    public function parameters(): HasMany
    {
        return $this->hasMany(TestParameter::class, 'test_id');
    }

    public function packageItems(): HasMany
    {
        return $this->hasMany(PackageItem::class, 'test_id');
    }

    public function interpretations(): HasMany
    {
        return $this->hasMany(Interpretation::class, 'test_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class, 'test_id');
    }

    public function printNotes(): HasMany
    {
        return $this->hasMany(PrintNote::class, 'test_id');
    }

    public function consumables(): HasMany
    {
        return $this->hasMany(TestConsumable::class, 'test_id');
    }

    public function referrerCommissionRules(): HasMany
    {
        return $this->hasMany(ReferrerCommissionRule::class, 'test_id');
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'test_id');
    }

    public function narrativeTemplate(): BelongsTo
    {
        return $this->belongsTo(NarrativeTemplate::class, 'narrative_template_id');
    }

    /** lab = analyte grid, imaging|narrative = structured narrative report (result sheet differs, billing does not). */
    public function usesNarrativeReport(): bool
    {
        return $this->kind !== 'lab';
    }
}
