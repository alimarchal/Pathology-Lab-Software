<?php

namespace Tests\Feature\Ops;

use App\Services\Ops\BackupCrypto;
use RuntimeException;
use Tests\TestCase;

class BackupCryptoTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/crypto-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function plain(int $bytes): string
    {
        file_put_contents($this->dir.'/p', $bytes === 0 ? '' : random_bytes($bytes));

        return $this->dir.'/p';
    }

    public function test_it_round_trips_across_several_chunks_and_never_stores_plaintext(): void
    {
        $p = $this->plain(BackupCrypto::CHUNK * 2 + 777);
        $c = new BackupCrypto;
        $c->encryptFile($p, $this->dir.'/e', 'correct horse', 1000);
        $c->decryptFile($this->dir.'/e', $this->dir.'/d', 'correct horse');

        $this->assertSame(hash_file('sha256', $p), hash_file('sha256', $this->dir.'/d'));
        $this->assertTrue(BackupCrypto::isEncrypted($this->dir.'/e'));
        $this->assertFalse(BackupCrypto::isEncrypted($p));
        $this->assertStringNotContainsString(substr((string) file_get_contents($p), 100, 64), (string) file_get_contents($this->dir.'/e'));
    }

    public function test_empty_and_exact_chunk_multiple_files_round_trip(): void
    {
        $c = new BackupCrypto;
        foreach ([0, BackupCrypto::CHUNK, BackupCrypto::CHUNK * 2] as $n) {
            $p = $this->plain($n);
            $c->encryptFile($p, $this->dir.'/e', 'pw', 1000);
            $c->decryptFile($this->dir.'/e', $this->dir.'/d', 'pw');
            $this->assertSame(hash_file('sha256', $p), hash_file('sha256', $this->dir.'/d'), "size {$n}");
        }
    }

    public function test_a_wrong_passphrase_fails_and_leaves_no_usable_output(): void
    {
        $c = new BackupCrypto;
        $c->encryptFile($this->plain(5000), $this->dir.'/e', 'right', 1000);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('wrong passphrase');
        $c->decryptFile($this->dir.'/e', $this->dir.'/d', 'wrong');
    }

    public function test_a_flipped_byte_is_detected(): void
    {
        $c = new BackupCrypto;
        $c->encryptFile($this->plain(5000), $this->dir.'/e', 'pw', 1000);
        $raw = (string) file_get_contents($this->dir.'/e');
        $raw[100] = $raw[100] ^ "\x01";
        file_put_contents($this->dir.'/e', $raw);

        $this->expectException(RuntimeException::class);
        $c->decryptFile($this->dir.'/e', $this->dir.'/d', 'pw');
    }

    public function test_dropping_the_last_chunk_or_reordering_chunks_is_detected(): void
    {
        $c = new BackupCrypto;
        $c->encryptFile($this->plain(BackupCrypto::CHUNK * 2 + 10), $this->dir.'/e', 'pw', 1000);
        $raw = (string) file_get_contents($this->dir.'/e');
        $first = 28 + 4 + BackupCrypto::CHUNK + 16;

        // cut after chunk 1: the surviving "last" chunk was not sealed as final
        file_put_contents($this->dir.'/cut', substr($raw, 0, $first));
        try {
            $c->decryptFile($this->dir.'/cut', $this->dir.'/d', 'pw');
            $this->fail('A truncated archive must not decrypt.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        // swap chunk 1 and chunk 2 (same size)
        $c1 = substr($raw, 28, 4 + BackupCrypto::CHUNK + 16);
        $c2 = substr($raw, 28 + strlen($c1), 4 + BackupCrypto::CHUNK + 16);
        file_put_contents($this->dir.'/swap', substr($raw, 0, 28).$c2.$c1.substr($raw, 28 + strlen($c1) * 2));
        $this->expectException(RuntimeException::class);
        $c->decryptFile($this->dir.'/swap', $this->dir.'/d', 'pw');
    }

    public function test_an_empty_passphrase_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        (new BackupCrypto)->encryptFile($this->plain(10), $this->dir.'/e', '', 1000);
    }
}
