<?php

namespace App\Services\Reports\Split;

/** One printed report of an order: which order lines it carries and how it is identified. */
final class ReportGroup
{
    /**
     * @param  list<string>  $itemIds  order_items.id
     * @param  list<string>  $departmentIds
     */
    public function __construct(
        public readonly string $key,
        public readonly string $mode,
        public readonly ?string $label,
        public readonly ?string $departmentId,
        public readonly string $suffix,
        public array $itemIds = [],
        public array $departmentIds = [],
        public int $sort = 0,
    ) {}

    public function isCombined(): bool
    {
        return $this->key === 'all';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['key' => $this->key, 'mode' => $this->mode, 'label' => $this->label, 'department_id' => $this->departmentId, 'suffix' => $this->suffix, 'item_ids' => $this->itemIds];
    }
}
