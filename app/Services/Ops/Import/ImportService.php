<?php

namespace App\Services\Ops\Import;

use App\Models\Branch;
use App\Models\Company;
use App\Services\Lab\LabAudit;
use App\Services\Ops\Import\Kinds\LegacyReportsKind;
use App\Services\Ops\Import\Kinds\OpeningBalancesKind;
use App\Services\Ops\Import\Kinds\PatientsKind;
use App\Services\Ops\Import\Kinds\ReferrersKind;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The import engine shared by `lab:import` and Settings > Import. Two phases: (1) validate every row without writing (dry run = this and
 * stop); (2) commit all new rows in ONE transaction, together with their idempotency keys. Any failure rolls the whole file back.
 * Rows that were imported before (same external id) are skipped, so running the same file twice creates nothing.
 */
class ImportService
{
    /** @var array<string, class-string<ImportKind>> */
    public const KINDS = [
        'patients' => PatientsKind::class,
        'referrers' => ReferrersKind::class,
        'opening_balances' => OpeningBalancesKind::class,
        'legacy_reports' => LegacyReportsKind::class,
    ];

    public function __construct(private readonly CurrentTenant $tenant, private readonly LabAudit $audit) {}

    public function kind(string $key): ImportKind
    {
        $key = str_replace('-', '_', $key);
        $class = self::KINDS[$key] ?? throw new InvalidArgumentException('Unknown import kind "'.$key.'". Use: '.implode(', ', array_keys(self::KINDS)));

        return new $class;
    }

    /** @param  list<string>  $headers @return array<string, string> field => header (only the fields that were recognised) */
    public function autoMap(ImportKind $kind, array $headers): array
    {
        $norm = fn (string $h) => trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower($h)), '_');
        $byNorm = [];
        foreach ($headers as $h) {
            $byNorm[$norm($h)] ??= $h;
        }

        $map = [];
        foreach ($kind->fields() as $field => $def) {
            foreach ([$field, ...$def['aliases']] as $candidate) {
                if (isset($byNorm[$norm($candidate)]) && ! in_array($byNorm[$norm($candidate)], $map, true)) {
                    $map[$field] = $byNorm[$norm($candidate)];

                    break;
                }
            }
        }

        return $map;
    }

    /** A manual mapping "header=field,header=field" (CLI --map) on top of the auto-detected one. @return array<string, string> */
    public function parseMapOption(string $spec): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $spec))) as $pair) {
            [$header, $field] = array_pad(explode('=', $pair, 2), 2, '');
            if ($header !== '' && $field !== '') {
                $out[trim($field)] = trim($header);
            }
        }

        return $out;
    }

    public function companyBranchId(string $companyId, ?string $branchId = null): string
    {
        $q = Branch::withoutGlobalScopes()->where('company_id', $companyId);
        $branch = $branchId !== null
            ? (clone $q)->where(fn ($w) => $w->where('id', $branchId)->orWhere('code', $branchId))->first()
            : (clone $q)->orderByDesc('is_main')->orderBy('created_at')->first();

        return $branch?->id ?? throw new InvalidArgumentException($branchId !== null ? "Branch [{$branchId}] does not exist in this company." : 'This company has no branch.');
    }

    public function resolveCompany(string $idOrSlug): Company
    {
        return $this->tenant->withoutTenancy(fn () => Company::query()->when(Str::isUuid($idOrSlug), fn ($q) => $q->where('id', $idOrSlug), fn ($q) => $q->where('slug', $idOrSlug))->first())
            ?? throw new InvalidArgumentException("No company matches [{$idOrSlug}].");
    }

    /**
     * @param  array<string, string>  $mapping  field => header
     * @return array<string, mixed> the report
     */
    public function run(ImportKind $kind, CsvTable $table, array $mapping, ImportContext $ctx, bool $skipInvalid = false, string $fileName = 'upload.csv'): array
    {
        $report = ['kind' => $kind->key(), 'file' => $fileName, 'dry_run' => $ctx->dryRun, 'committed' => false, 'total' => count($table->rows), 'new' => 0, 'duplicates' => 0, 'already_imported' => 0, 'invalid' => 0,
            'warnings' => 0, 'mapping' => $mapping, 'rows' => [], 'errors' => [], 'blocking' => [], 'created' => 0, 'extra' => [], 'run_id' => null];

        foreach ($kind->fields() as $field => $def) {
            if ($def['required'] && ! isset($mapping[$field])) {
                $report['blocking'][] = "The required column \"{$def['label']}\" is not mapped to a column of your file.";
            }
        }
        foreach ($mapping as $field => $header) {
            if (! in_array($header, $table->headers, true)) {
                $report['blocking'][] = "Column \"{$header}\" (mapped to {$field}) is not in the file.";
            }
        }
        if ($report['blocking'] !== []) {
            return $report;
        }

        return $this->tenant->runAs($ctx->companyId, $ctx->branchId, function () use ($kind, $table, $mapping, $ctx, $skipInvalid, $fileName, $report) {
            $kind->prepare($ctx);
            $results = [];
            $previewRows = (int) config('import.preview_rows', 20);
            $errLimit = (int) config('import.report_error_limit', 200);

            foreach ($table->rows as $row) {
                $res = $kind->validate($table->mapRow($row, $mapping), $row['line'], $ctx);
                $results[] = $res;
                $report['warnings'] += count($res->warnings);
                match ($res->status) {
                    'new' => $report['new']++, 'duplicate' => $report['duplicates']++, 'already_imported' => $report['already_imported']++, default => $report['invalid']++,
                };
                if ($res->status === 'error' && count($report['errors']) < $errLimit) {
                    $report['errors'][] = ['line' => $res->line, 'messages' => $res->errors];
                }
                if (count($report['rows']) < $previewRows) {
                    $report['rows'][] = ['line' => $res->line, 'status' => $res->status, 'summary' => $res->summary, 'errors' => $res->errors, 'warnings' => $res->warnings];
                }
            }

            // checks that span the whole file (opening balances must balance) run in both modes, before anything is written
            $check = $kind->finish($results, new ImportContext($ctx->companyId, $ctx->branchId, $ctx->user, true, $ctx->options));
            $report['extra'] = $check;
            $report['blocking'] = array_merge($report['blocking'], $check['blocking_errors'] ?? []);
            unset($report['extra']['blocking_errors']);

            if ($ctx->dryRun) {
                return $report;
            }
            if ($report['blocking'] !== []) {
                return $report;
            }
            if ($report['invalid'] > 0 && ! $skipInvalid) {
                $report['blocking'][] = $report['invalid'].' row(s) have errors, so nothing was imported. Fix them, or import only the valid rows.';

                return $report;
            }

            return $this->commit($kind, $results, $ctx, $report, $table->sha256, $fileName);
        });
    }

    /** @param  list<RowResult>  $results @param  array<string, mixed>  $report @return array<string, mixed> */
    private function commit(ImportKind $kind, array $results, ImportContext $ctx, array $report, string $sha, string $fileName): array
    {
        $runId = Str::uuid7()->toString();
        $entity = $kind->entity();

        try {
            DB::transaction(function () use ($kind, $results, $ctx, &$report, $runId, $sha, $fileName, $entity): void {
                DB::table('import_runs')->insert(['id' => $runId, 'company_id' => $ctx->companyId, 'kind' => $kind->key(), 'file_name' => mb_substr($fileName, 0, 255), 'file_sha256' => $sha,
                    'status' => 'committed', 'totals' => '{}', 'errors' => '[]', 'created_by' => $ctx->user?->company_id === $ctx->companyId ? $ctx->user?->getKey() : null, 'created_at' => now()]);

                $live = new ImportContext($ctx->companyId, $ctx->branchId, $ctx->user, false, $ctx->options, $runId);
                $links = [];
                foreach ($results as $res) {
                    if ($res->isNew()) {
                        $id = $kind->commit($res, $live);
                        $report['created']++;
                        $res->existingId = $id;
                    }
                    // new rows AND duplicates keep their old id, so later files (legacy reports, opening balances) can refer to it
                    if (in_array($res->status, ['new', 'duplicate'], true) && $res->externalId !== null && $res->existingId !== null && Str::isUuid($res->existingId)) {
                        $links[] = ['id' => Str::uuid7()->toString(), 'company_id' => $ctx->companyId, 'entity' => $entity, 'external_id' => $res->externalId, 'entity_id' => $res->existingId, 'import_run_id' => $runId, 'created_at' => now()];
                    }
                }
                foreach (array_chunk($links, 500) as $chunk) {
                    DB::table('import_external_ids')->insertOrIgnore($chunk);
                }

                $report['extra'] = $kind->finish($results, $live);
                if (isset($report['extra']['blocking_errors'])) {
                    throw new \RuntimeException(implode(' ', $report['extra']['blocking_errors']));
                }

                $totals = ['total' => $report['total'], 'created' => $report['created'], 'duplicates' => $report['duplicates'], 'already_imported' => $report['already_imported'], 'invalid_skipped' => $report['invalid']] + $report['extra'];
                DB::table('import_runs')->forCompany($ctx->companyId)->where('id', $runId)->update(['totals' => json_encode($totals), 'errors' => json_encode($report['errors'])]);
                $this->audit->custom($ctx->companyId, $ctx->branchId, 'import.committed', 'import_run', $runId, null, ['kind' => $kind->key(), 'file' => $fileName, 'created' => $report['created'], 'skipped_duplicates' => $report['duplicates'], 'invalid_skipped' => $report['invalid']]);
            });
        } catch (\Throwable $e) {
            // everything above was rolled back; keep a record of the attempt (outside the failed transaction)
            $report['created'] = 0;
            $report['committed'] = false;
            $report['blocking'][] = 'The import failed and was rolled back completely: '.mb_substr($e->getMessage(), 0, 300);
            try {
                DB::table('import_runs')->insert(['id' => Str::uuid7()->toString(), 'company_id' => $ctx->companyId, 'kind' => $kind->key(), 'file_name' => mb_substr($fileName, 0, 255), 'file_sha256' => $sha,
                    'status' => 'failed', 'totals' => '{}', 'errors' => json_encode([['line' => 0, 'messages' => [mb_substr($e->getMessage(), 0, 300)]]]), 'created_by' => $ctx->user?->company_id === $ctx->companyId ? $ctx->user?->getKey() : null, 'created_at' => now()]);
            } catch (\Throwable) {
                // the audit of a failure must never hide the failure itself
            }

            return $report;
        }

        $report['committed'] = true;
        $report['run_id'] = $runId;

        return $report;
    }
}
