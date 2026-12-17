<?php

namespace App\Support\Admin;

use Closure;

/**
 * Declarative description of one simple master-data resource (referrers, units, suppliers ...). One generic controller serves them all,
 * so every master gets the same tenant scoping, permission gate, Spatie allow-list, audit trail and "in use" protection.
 */
final class MasterDefinition
{
    /**
     * @param  class-string  $model
     * @param  array{view: string, create: string, update: string, delete: string}  $perms
     * @param  list<string>  $columns  columns sent to the UI
     * @param  Closure(): list<mixed>  $filters  Spatie AllowedFilter list
     * @param  list<string>  $sorts
     * @param  Closure(?object, string): array<string, mixed>  $rules  (existing model|null, company id) => validation rules
     * @param  list<string>  $with  eager loads
     * @param  list<array{0: string, 1: string, 2?: bool}>  $usage  [table, column, hasSoftDeletes] rows that reference this master
     * @param  list<string>  $upper  columns stored upper-case (codes)
     */
    public function __construct(
        public string $slug,
        public string $label,
        public string $model,
        public array $perms,
        public array $columns,
        public Closure $filters,
        public array $sorts,
        public string $defaultSort,
        public Closure $rules,
        public array $with = [],
        public array $usage = [],
        public array $upper = [],
        public bool $branchScoped = false,
        public ?Closure $present = null,
        public ?Closure $saving = null,
    ) {}
}
