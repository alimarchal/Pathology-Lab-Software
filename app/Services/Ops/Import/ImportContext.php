<?php

namespace App\Services\Ops\Import;

use App\Models\User;

final class ImportContext
{
    /** @param  array<string, mixed>  $options  go_live_date (opening balances), files_dir / zip (legacy reports), on_duplicate */
    public function __construct(
        public readonly string $companyId,
        public readonly string $branchId,
        public readonly ?User $user = null,
        public readonly bool $dryRun = true,
        public readonly array $options = [],
        public ?string $runId = null,
    ) {}
}
