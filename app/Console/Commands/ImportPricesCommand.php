<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Loads a client's own tariff from a two-column CSV (code,price) into a price list. Codes may be test codes or package codes.
 * Unlike the catalog seeder this is an explicit instruction, so existing price-list rows of that list ARE overwritten.
 */
class ImportPricesCommand extends Command
{
    protected $signature = 'lab:import-prices
        {company : Company id or slug}
        {file : CSV with a header row "code,price" (one test or package code per row, PKR)}
        {--list= : Price list name (created if missing). Default: the company\'s default price list}
        {--set-base : Also set tests.base_price (the walk-in fallback) to the imported price}
        {--dry-run : Validate and report, change nothing}';

    protected $description = 'Import a price list from a CSV (code,price) for a company';

    public function handle(): int
    {
        $company = DB::table('companies')->whereNull('deleted_at')->where(fn ($q) => $q->where('id', $this->isUuid($this->argument('company')) ? $this->argument('company') : '00000000-0000-0000-0000-000000000000')->orWhere('slug', $this->argument('company')))->first();
        if ($company === null) {
            $this->error('Company not found.');

            return self::FAILURE;
        }

        $path = (string) $this->argument('file');
        if (! is_file($path) || ! is_readable($path)) {
            $this->error("Cannot read {$path}.");

            return self::FAILURE;
        }

        [$rows, $errors] = $this->readCsv($path);
        if ($rows === null) {
            foreach ($errors as $e) {
                $this->error($e);
            }

            return self::FAILURE;
        }

        DB::beginTransaction();
        try {
            $result = (function () use ($company, $rows) {
                $tests = DB::table('tests')->where('company_id', $company->id)->whereNull('deleted_at')->selectRaw('id, lower(code) as lcode')->pluck('id', 'lcode')->all();
                $packages = DB::table('packages')->where('company_id', $company->id)->whereNull('deleted_at')->selectRaw('id, lower(code) as lcode')->pluck('id', 'lcode')->all();
                $listId = $this->priceList($company->id);

                $stats = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'base_prices_set' => 0];
                $unknown = [];

                foreach ($rows as $code => $price) {
                    $key = mb_strtolower($code);
                    $column = isset($tests[$key]) ? 'test_id' : (isset($packages[$key]) ? 'package_id' : null);
                    if ($column === null) {
                        $unknown[] = $code;

                        continue;
                    }
                    $targetId = $tests[$key] ?? $packages[$key];

                    $existing = DB::table('price_list_items')->where('price_list_id', $listId)->where($column, $targetId)->first();
                    if ($existing === null) {
                        DB::table('price_list_items')->insert(['id' => Str::uuid7()->toString(), 'company_id' => $company->id, 'price_list_id' => $listId, $column => $targetId, 'price' => $price]);
                        $stats['inserted']++;
                    } elseif ((float) $existing->price !== (float) $price) {
                        DB::table('price_list_items')->where('id', $existing->id)->update(['price' => $price, 'updated_at' => now()]);
                        $stats['updated']++;
                    } else {
                        $stats['unchanged']++;
                    }

                    if ($column === 'test_id' && $this->option('set-base')) {
                        $stats['base_prices_set'] += DB::table('tests')->where('id', $targetId)->where('base_price', '<>', $price)->update(['base_price' => $price, 'updated_at' => now()]);
                    }
                }

                return [$stats, $unknown];
            })();
            $this->option('dry-run') ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        [$stats, $unknown] = $result;

        $this->info(($this->option('dry-run') ? '[dry run, nothing saved] ' : '').count($rows).' rows read: '.collect($stats)->map(fn ($v, $k) => "{$k}={$v}")->implode(', '));
        if ($unknown !== []) {
            $this->warn(count($unknown).' unknown code(s) skipped: '.implode(', ', array_slice($unknown, 0, 30)).(count($unknown) > 30 ? ' ...' : ''));
        }
        foreach ($errors as $e) {
            $this->warn($e);
        }

        return self::SUCCESS;
    }

    private function isUuid(string $v): bool
    {
        return Str::isUuid($v);
    }

    private function priceList(string $companyId): string
    {
        $name = $this->option('list');

        $query = DB::table('price_lists')->where('company_id', $companyId)->whereNull('deleted_at');
        $id = $name ? (clone $query)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->value('id') : (clone $query)->where('is_default', true)->value('id');

        if ($id) {
            return $id;
        }

        $name ??= 'Default tariff';
        $hasDefault = (clone $query)->where('is_default', true)->exists();
        $id = Str::uuid7()->toString();
        DB::table('price_lists')->insert(['id' => $id, 'company_id' => $companyId, 'name' => $name, 'kind' => 'walk_in', 'is_default' => ! $hasDefault, 'is_active' => true]);

        return $id;
    }

    /** @return array{0: ?array<string,string>, 1: list<string>} code => price (last duplicate wins); rows null when the file is unusable */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'r');
        $header = fgetcsv($handle);
        if ($header === false || $header === [null]) {
            return [null, ['The file is empty.']];
        }

        $header = array_map(fn ($h) => mb_strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header);
        $codeCol = array_search('code', $header, true);
        $priceCol = array_search('price', $header, true);
        if ($codeCol === false || $priceCol === false) {
            return [null, ['The first row must be a header containing "code" and "price".']];
        }

        $rows = [];
        $warnings = [];
        $line = 1;
        while (($cols = fgetcsv($handle)) !== false) {
            $line++;
            if ($cols === [null]) {
                continue;
            }

            $code = trim((string) ($cols[$codeCol] ?? ''));
            $raw = str_replace([',', ' '], '', trim((string) ($cols[$priceCol] ?? '')));

            if ($code === '' || ! preg_match('/^\d{1,12}(\.\d{1,2})?$/', $raw)) {
                $warnings[] = "Line {$line}: skipped (code or price missing/invalid: \"".mb_substr($code, 0, 30).'", "'.mb_substr($raw, 0, 20).'").';

                continue;
            }

            if (isset($rows[$code])) {
                $warnings[] = "Line {$line}: duplicate code {$code}, the last price wins.";
            }
            $rows[$code] = $raw;
        }
        fclose($handle);

        return [$rows, $warnings];
    }
}
