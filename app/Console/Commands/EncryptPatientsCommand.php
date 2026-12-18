<?php

namespace App\Console\Commands;

use App\Support\Security\BlindIndex;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * One-off / repair tool for the patient PII columns: encrypts any plaintext left from before encryption was switched on and (re)builds
 * the blind-index hashes. Idempotent: values that already decrypt are left alone. --reindex recomputes hashes only (after a key change).
 */
class EncryptPatientsCommand extends Command
{
    protected $signature = 'lab:encrypt-patients {--reindex : Only rebuild the blind-index hashes of already encrypted rows}';

    protected $description = 'Encrypt plaintext patient PII (cnic, phone, email, address, guardian) and rebuild the blind indexes';

    private const ENCRYPTED = ['cnic', 'phone', 'email', 'address', 'guardian_name'];

    private const INDEXED = ['cnic', 'phone', 'email'];

    public function handle(): int
    {
        $encrypted = 0;
        $total = 0;

        DB::table('patients')->orderBy('id')->chunkById(200, function ($rows) use (&$encrypted, &$total): void {
            foreach ($rows as $row) {
                $total++;
                $update = [];
                $plain = [];

                foreach (self::ENCRYPTED as $column) {
                    $value = $row->{$column};

                    if ($value === null || $value === '') {
                        $plain[$column] = null;

                        continue;
                    }

                    try {
                        $plain[$column] = Crypt::decryptString($value);
                    } catch (DecryptException) {
                        $plain[$column] = $value;

                        if (! $this->option('reindex')) {
                            $update[$column] = Crypt::encryptString($value);
                        }
                    }
                }

                foreach (self::INDEXED as $column) {
                    $update[$column.'_bidx'] = BlindIndex::hash($row->company_id, $column, $plain[$column]);
                }

                DB::table('patients')->forCompany($row->company_id)->where('id', $row->id)->update($update);
                $encrypted += count(array_intersect_key($update, array_flip(self::ENCRYPTED))) > 0 ? 1 : 0;
            }
        });

        $this->info("{$total} patients checked, {$encrypted} rows newly encrypted, blind indexes rebuilt.");

        return self::SUCCESS;
    }
}
