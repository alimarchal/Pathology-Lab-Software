<?php

namespace App\Services\Catalog;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "code,price" tariff import shared by the `lab:import-prices` command and the price-list screen. parse() validates the file,
 * apply() writes one price list inside a transaction (dry-run = roll back) and reports what changed.
 */
class PriceImporter
{
    /** @return array{0: ?array<string, string>, 1: list<string>} code => price (last duplicate wins); null rows = unusable file */
    public function parse(string $path): array
    {
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            return [null, ['Cannot read the file.']];
        }

        $header = fgetcsv($handle);
        if ($header === false || $header === [null]) {
            fclose($handle);

            return [null, ['The file is empty.']];
        }

        $header = array_map(fn ($h) => mb_strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header);
        $codeCol = array_search('code', $header, true);
        $priceCol = array_search('price', $header, true);
        if ($codeCol === false || $priceCol === false) {
            fclose($handle);

            return [null, ['The first row must be a header containing "code" and "price".']];
        }

        $rows = [];
        $warnings = [];
        $line = 1;
        while (($cols = fgetcsv($handle)) !== false && $line < 20001) {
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

    /**
     * @param  array<string, string>  $rows
     * @return array{inserted: int, updated: int, unchanged: int, base_prices_set: int, unknown: list<string>}
     */
    public function apply(string $companyId, string $priceListId, array $rows, bool $setBase = false, bool $dryRun = false): array
    {
        return DB::transaction(function () use ($companyId, $priceListId, $rows, $setBase, $dryRun) {
            $tests = DB::table('tests')->where('company_id', $companyId)->whereNull('deleted_at')->selectRaw('id, lower(code) as lcode')->pluck('id', 'lcode')->all();
            $packages = DB::table('packages')->where('company_id', $companyId)->whereNull('deleted_at')->selectRaw('id, lower(code) as lcode')->pluck('id', 'lcode')->all();
            $existing = DB::table('price_list_items')->forCompany($companyId)->where('price_list_id', $priceListId)->get(['id', 'test_id', 'package_id', 'price']);
            $byTest = $existing->whereNotNull('test_id')->keyBy('test_id');
            $byPackage = $existing->whereNotNull('package_id')->keyBy('package_id');

            $stats = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'base_prices_set' => 0, 'unknown' => []];

            foreach ($rows as $code => $price) {
                $key = mb_strtolower((string) $code);
                $column = isset($tests[$key]) ? 'test_id' : (isset($packages[$key]) ? 'package_id' : null);

                if ($column === null) {
                    $stats['unknown'][] = (string) $code;

                    continue;
                }

                $targetId = $tests[$key] ?? $packages[$key];
                $row = $column === 'test_id' ? $byTest->get($targetId) : $byPackage->get($targetId);

                if ($row === null) {
                    DB::table('price_list_items')->insert(['id' => Str::uuid7()->toString(), 'company_id' => $companyId, 'price_list_id' => $priceListId, $column => $targetId, 'price' => $price]);
                    $stats['inserted']++;
                } elseif ((float) $row->price !== (float) $price) {
                    DB::table('price_list_items')->forCompany($companyId)->where('id', $row->id)->update(['price' => $price, 'updated_at' => now()]);
                    $stats['updated']++;
                } else {
                    $stats['unchanged']++;
                }

                if ($column === 'test_id' && $setBase) {
                    $stats['base_prices_set'] += DB::table('tests')->forCompany($companyId)->where('id', $targetId)->where('base_price', '<>', $price)->update(['base_price' => $price, 'updated_at' => now()]);
                }
            }

            if ($dryRun) {
                DB::rollBack();
                DB::beginTransaction(); // keep the closure's transaction balanced for the wrapper
            }

            return $stats;
        });
    }
}
