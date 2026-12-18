<?php

namespace Tests\Unit\Install;

use App\Support\Install\EnvWriter;
use Dotenv\Dotenv;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class EnvWriterTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'envw');
        file_put_contents($this->file, "# comment kept\nAPP_NAME=Old\nDB_PASSWORD=x\nAPP_NAME=Dup\n\nKEEP=1\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    public function test_awkward_values_round_trip_through_the_dotenv_parser(): void
    {
        $values = ['plain' => 'abc123', 'space' => 'two words', 'hash' => 'pa#ss', 'quote' => 'say "hi"', 'single' => "it's", 'dollar' => 'cost$HOME${X}', 'backslash' => 'C:\\path\\n', 'equals' => 'a=b=c', 'unicode' => 'لیب ✓', 'empty' => '', 'spaces_edge' => '  padded  ', 'percent' => '100%'];
        $pairs = [];
        foreach ($values as $k => $v) {
            $pairs['T_'.strtoupper($k)] = $v;
        }
        (new EnvWriter($this->file))->set($pairs);

        $parsed = Dotenv::parse((string) file_get_contents($this->file));
        foreach ($values as $k => $v) {
            $this->assertSame($v, $parsed['T_'.strtoupper($k)], "value for {$k} must survive the round trip");
        }
    }

    public function test_replaces_existing_keys_removes_duplicates_and_keeps_comments_and_others(): void
    {
        (new EnvWriter($this->file))->set(['APP_NAME' => 'My Lab', 'NEW_KEY' => 'v']);
        $text = (string) file_get_contents($this->file);

        $this->assertSame(1, substr_count($text, 'APP_NAME='));
        $this->assertStringContainsString('# comment kept', $text);
        $this->assertStringContainsString('KEEP=1', $text);
        $parsed = Dotenv::parse($text);
        $this->assertSame('My Lab', $parsed['APP_NAME']);
        $this->assertSame('v', $parsed['NEW_KEY']);
        $this->assertSame('x', $parsed['DB_PASSWORD']);
    }

    public function test_file_mode_is_0640_and_booleans_and_numbers_are_written_plainly(): void
    {
        (new EnvWriter($this->file))->set(['A_BOOL' => true, 'B_BOOL' => false, 'A_INT' => 5433]);
        $this->assertSame('0640', substr(sprintf('%o', fileperms($this->file)), -4));
        $parsed = Dotenv::parse((string) file_get_contents($this->file));
        $this->assertSame('true', $parsed['A_BOOL']);
        $this->assertSame('false', $parsed['B_BOOL']);
        $this->assertSame('5433', $parsed['A_INT']);
    }

    public function test_a_value_cannot_inject_a_second_line(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new EnvWriter($this->file))->set(['X' => "ok\nAPP_ENV=local"]);
    }

    public function test_a_nul_byte_and_a_bad_key_are_rejected(): void
    {
        foreach ([['X' => "a\0b"], ['bad key' => 'v'], ['1ABC' => 'v'], ['A=B' => 'v']] as $pairs) {
            try {
                (new EnvWriter($this->file))->set($pairs);
                $this->fail('should have been rejected: '.json_encode($pairs));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertStringNotContainsString('APP_ENV=local', (string) file_get_contents($this->file));
    }

    public function test_a_missing_file_is_created(): void
    {
        $new = $this->file.'.new';
        (new EnvWriter($new))->set(['A' => 'b']);
        $this->assertSame('b', (new EnvWriter($new))->get('A'));
        @unlink($new);
    }

    public function test_writing_the_same_values_does_not_touch_the_file(): void
    {
        $w = new EnvWriter($this->file);
        $w->set(['APP_NAME' => 'Same']);
        touch($this->file, time() - 1000);
        clearstatcache();
        $mtime = filemtime($this->file);
        $w->set(['APP_NAME' => 'Same']);
        clearstatcache();
        $this->assertSame($mtime, filemtime($this->file), 'an unchanged .env must keep its modification time (artisan serve restarts on change)');
    }
}
