<?php

namespace App\Services\Ops;

use RuntimeException;

/**
 * Streaming file encryption for backup archives: AES-256-GCM in 1 MiB chunks (openssl), key = PBKDF2-HMAC-SHA256(passphrase, random salt).
 *
 * File layout:  "PLB1" | iterations u32 | salt 16 | nonce prefix 4 | { length u32 | ciphertext | tag 16 }...
 * Each chunk has its own nonce (prefix + 64-bit counter) and its AAD binds the header, the chunk number and a "last chunk" flag, so chunks
 * cannot be reordered, dropped, truncated off the end or spliced in from another archive. A wrong passphrase and a damaged file both
 * surface as the same error (the first tag check fails); there is no way to tell them apart, by design.
 */
class BackupCrypto
{
    public const MAGIC = 'PLB1';

    public const CHUNK = 1048576;

    private const HEADER = 28;

    public static function isEncrypted(string $path): bool
    {
        $h = @fopen($path, 'rb');
        if ($h === false) {
            return false;
        }
        $magic = fread($h, 4);
        fclose($h);

        return $magic === self::MAGIC;
    }

    public function encryptFile(string $source, string $target, string $passphrase, ?int $iterations = null): void
    {
        if ($passphrase === '') {
            throw new RuntimeException('An empty passphrase cannot encrypt a backup.');
        }
        $iterations ??= (int) config('backup.pbkdf2_iterations', 600000);
        $salt = random_bytes(16);
        $prefix = random_bytes(4);
        $header = self::MAGIC.pack('N', $iterations).$salt.$prefix;
        $key = hash_pbkdf2('sha256', $passphrase, $salt, $iterations, 32, true);

        $in = fopen($source, 'rb') ?: throw new RuntimeException("Cannot read {$source}.");
        $out = fopen($target, 'wb') ?: throw new RuntimeException("Cannot write {$target}.");
        try {
            fwrite($out, $header);
            $i = 0;
            $chunk = $this->readFull($in, self::CHUNK);
            do {
                $next = $this->readFull($in, self::CHUNK);
                $final = $next === '';
                $tag = '';
                $cipher = openssl_encrypt($chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $prefix.pack('J', $i), $tag, $header.pack('J', $i).($final ? "\1" : "\0"), 16);
                if ($cipher === false) {
                    throw new RuntimeException('openssl could not encrypt a chunk.');
                }
                fwrite($out, pack('N', strlen($cipher)).$cipher.$tag);
                $chunk = $next;
                $i++;
            } while (! $final);
        } finally {
            fclose($in);
            fclose($out);
            sodium_memzero($key);
        }
    }

    public function decryptFile(string $source, string $target, string $passphrase): void
    {
        $in = fopen($source, 'rb') ?: throw new RuntimeException("Cannot read {$source}.");
        $out = fopen($target, 'wb') ?: throw new RuntimeException("Cannot write {$target}.");
        $key = '';
        try {
            $header = fread($in, self::HEADER);
            if (strlen($header) !== self::HEADER || ! str_starts_with($header, self::MAGIC)) {
                throw new RuntimeException('This file is not an encrypted PathLab backup (bad header).');
            }
            $iterations = unpack('N', substr($header, 4, 4))[1];
            if ($iterations < 1000 || $iterations > 50000000) {
                throw new RuntimeException('The backup header is damaged (iteration count).');
            }
            $salt = substr($header, 8, 16);
            $prefix = substr($header, 24, 4);
            $key = hash_pbkdf2('sha256', $passphrase, $salt, $iterations, 32, true);

            $i = 0;
            $sawFinal = false;
            while (! feof($in)) {
                $lenRaw = $this->readFull($in, 4);
                if ($lenRaw === '') {
                    break;
                }
                if (strlen($lenRaw) !== 4 || $sawFinal) {
                    throw new RuntimeException('The backup is damaged or has data after its end.');
                }
                $len = unpack('N', $lenRaw)[1];
                if ($len > self::CHUNK) {
                    throw new RuntimeException('The backup is damaged (chunk size).');
                }
                $cipher = $this->readFull($in, $len);
                $tag = $this->readFull($in, 16);
                if (strlen($cipher) !== $len || strlen($tag) !== 16) {
                    throw new RuntimeException('The backup is truncated.');
                }
                // is this the last chunk? yes when nothing follows it
                $peek = fread($in, 1);
                $final = $peek === '' || $peek === false;
                if (! $final) {
                    fseek($in, -1, SEEK_CUR);
                }
                $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $prefix.pack('J', $i), $tag, $header.pack('J', $i).($final ? "\1" : "\0"));
                if ($plain === false) {
                    throw new RuntimeException('Cannot decrypt: wrong passphrase, or the archive is damaged or was cut short.');
                }
                fwrite($out, $plain);
                $sawFinal = $final;
                $i++;
            }
            if (! $sawFinal) {
                throw new RuntimeException('The backup is truncated (no final chunk).');
            }
        } finally {
            fclose($in);
            fclose($out);
            if ($key !== '') {
                sodium_memzero($key);
            }
        }
    }

    /** @param resource $h */
    private function readFull($h, int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n && ! feof($h)) {
            $part = fread($h, $n - strlen($buf));
            if ($part === false || $part === '') {
                break;
            }
            $buf .= $part;
        }

        return $buf;
    }
}
