<?php

namespace App\Services\Ops\Import\Kinds;

use App\Models\Party\Patient;
use App\Services\Ops\Import\ImportContext;
use App\Services\Ops\Import\RowResult;
use App\Services\Storage\AttachmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Historical reports as READ-ONLY documents: one PDF (or scan) per row, attached to the patient with its date, title and the lab that issued it.
 * They are NOT structured results: nothing here feeds trends, delta checks or reference-range logic (structured migration is a separate project).
 * Files come from a folder (--files-dir) or a zip (web wizard); the CSV names each file.
 */
class LegacyReportsKind extends BaseKind
{
    private const MAX_BYTES = 10485760;

    private ?ZipArchive $zip = null;

    /** @var array<string, string> lowercase relative name => name inside the zip */
    private array $zipIndex = [];

    public function key(): string
    {
        return 'legacy_reports';
    }

    public function label(): string
    {
        return 'Legacy reports (PDF)';
    }

    public function permission(): string
    {
        return 'patients.import';
    }

    public function entity(): string
    {
        return 'legacy_report';
    }

    public function fields(): array
    {
        return [
            'patient' => ['label' => 'Patient (MRN)', 'required' => true, 'aliases' => ['mrn', 'old_mrn', 'patient_id', 'patient_mrn', 'reg_no'], 'hint' => 'The new MRN, or the old MRN you imported the patient with'],
            'title' => ['label' => 'Title', 'required' => true, 'aliases' => ['report_title', 'test', 'test_name', 'report', 'description'], 'hint' => 'e.g. CBC, Lipid profile'],
            'report_date' => ['label' => 'Report date', 'required' => true, 'aliases' => ['date', 'reported_on', 'report_dt', 'collection_date'], 'hint' => 'Day first: 31/12/2022'],
            'source_lab' => ['label' => 'Source lab', 'required' => false, 'aliases' => ['lab', 'lab_name', 'source', 'issued_by'], 'hint' => 'The lab that issued it (your old system or another lab)'],
            'file' => ['label' => 'File', 'required' => true, 'aliases' => ['filename', 'file_name', 'pdf', 'path', 'attachment'], 'hint' => 'File name inside the folder / zip (PDF, JPG or PNG, 10 MB at most)'],
        ];
    }

    public function template(): array
    {
        return [
            ['patient', 'title', 'report_date', 'source_lab', 'file'],
            ['OLD-1001', 'CBC', '12/05/2022', 'Old Lab System', 'cbc_old1001_20220512.pdf'],
            ['OLD-1002', 'Lipid profile', '03/11/2021', 'Partner Lab Lahore', 'lipid_old1002.pdf'],
        ];
    }

    public function prepare(ImportContext $ctx): void
    {
        $this->zip = null;
        $this->zipIndex = [];
        $zipPath = $ctx->options['zip'] ?? null;
        if (is_string($zipPath) && is_file($zipPath)) {
            $zip = new ZipArchive;
            if ($zip->open($zipPath) === true) {
                $this->zip = $zip;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $n = (string) $zip->getNameIndex($i);
                    if (! str_ends_with($n, '/') && ! str_contains($n, '..') && ! str_starts_with($n, '/') && ! str_contains($n, '__MACOSX')) {
                        $this->zipIndex[mb_strtolower($n)] = $n;
                        $this->zipIndex[mb_strtolower(basename($n))] ??= $n;
                    }
                }
            }
        }
    }

    private function bytes(string $file, ImportContext $ctx): ?string
    {
        $file = str_replace('\\', '/', trim($file));
        if ($file === '' || str_contains($file, '..') || str_starts_with($file, '/')) {
            return null;
        }
        if ($this->zip !== null) {
            $entry = $this->zipIndex[mb_strtolower($file)] ?? $this->zipIndex[mb_strtolower(basename($file))] ?? null;

            return $entry === null ? null : ($this->zip->getFromName($entry) ?: null);
        }
        $dir = $ctx->options['files_dir'] ?? null;
        if (! is_string($dir)) {
            return null;
        }
        $path = rtrim($dir, '/').'/'.$file;

        return is_file($path) && filesize($path) <= self::MAX_BYTES ? (string) file_get_contents($path) : null;
    }

    public function validate(array $row, int $line, ImportContext $ctx): RowResult
    {
        $r = new RowResult($line);
        $ref = (string) $row['patient'];
        $patientId = Patient::query()->where('company_id', $ctx->companyId)->where('mrn', $ref)->value('id')
            ?? DB::table('import_external_ids')->where('company_id', $ctx->companyId)->where('entity', 'patient')->where('external_id', $ref)->value('entity_id');
        if ($patientId === null) {
            $r->error("No patient with MRN or old MRN \"{$ref}\". Import the patients first.");
        }

        $title = trim((string) $row['title']);
        if ($title === '' || mb_strlen($title) > 200) {
            $r->error($title === '' ? 'Title is empty.' : 'Title is longer than 200 characters.');
        }
        $date = BaseKind::date($row['report_date'] ?? null);
        if ($date === null) {
            $r->error("Report date \"{$row['report_date']}\" is not a date (day first, e.g. 31/12/2022).");
        } elseif ($date > now()->toDateString()) {
            $r->error('Report date is in the future.');
        }

        $bytes = $this->bytes((string) $row['file'], $ctx);
        $mime = null;
        if ($bytes === null) {
            $r->error("File \"{$row['file']}\" was not found in the folder / zip (or is bigger than 10 MB).");
        } elseif (strlen($bytes) > self::MAX_BYTES) {
            $r->error('File is bigger than 10 MB.');
        } else {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            if (! in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
                $r->error("File \"{$row['file']}\" is {$mime}, not a PDF, JPEG or PNG.");
            }
        }

        $r->summary = ($row['patient'] ?? '?').' · '.$title.' · '.($date ?? '?');
        $r->data = ['patient_id' => $patientId, 'title' => $title, 'report_date' => $date, 'source_lab' => isset($row['source_lab']) ? mb_substr($row['source_lab'], 0, 200) : null, 'file' => (string) $row['file']];
        if ($r->errors !== []) {
            return $r;
        }

        $r->externalId = 'legacy:'.sha1($patientId.'|'.mb_strtolower($title).'|'.$date.'|'.hash('sha256', (string) $bytes));
        $prior = DB::table('import_external_ids')->where('company_id', $ctx->companyId)->where('entity', 'legacy_report')->where('external_id', $r->externalId)->value('entity_id');
        if ($prior !== null) {
            $r->status = 'already_imported';
            $r->existingId = (string) $prior;
        }

        return $r;
    }

    public function commit(RowResult $row, ImportContext $ctx): string
    {
        $d = $row->data;
        $patient = Patient::query()->findOrFail($d['patient_id']);
        $bytes = $this->bytes($d['file'], $ctx) ?? throw new \RuntimeException("File {$d['file']} disappeared during the import.");
        $attachment = app(AttachmentService::class)->store($patient, $bytes, 'legacy_report', $ctx->user, basename($d['file']), $d['title'], 'legacy_report');
        $id = Str::uuid7()->toString();
        DB::table('legacy_reports')->insert(['id' => $id, 'company_id' => $ctx->companyId, 'patient_id' => $patient->id, 'attachment_id' => $attachment->id, 'title' => $d['title'],
            'source_lab' => $d['source_lab'], 'report_date' => $d['report_date'], 'created_by' => $ctx->user?->company_id === $ctx->companyId ? $ctx->user?->getKey() : null, 'created_at' => now()]);

        return $id;
    }
}
