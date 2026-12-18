<?php

namespace Tests\Feature\Install;

use App\Support\Install\StorageLinker;

class StorageLinkerTest extends InstallTestCase
{
    private function linker(): StorageLinker
    {
        return new StorageLinker($this->dir.'/public-storage', $this->dir.'/storage/app/public');
    }

    public function test_creates_the_link_when_missing(): void
    {
        $r = $this->linker()->ensure();
        $this->assertSame('created', $r['status']);
        $this->assertTrue(is_link($this->dir.'/public-storage'));
        $this->assertTrue($this->linker()->isHealthy());
        file_put_contents($this->dir.'/storage/app/public/x.txt', 'hello');
        $this->assertSame('hello', file_get_contents($this->dir.'/public-storage/x.txt'));
    }

    public function test_is_idempotent(): void
    {
        $this->linker()->ensure();
        $this->assertSame('ok', $this->linker()->ensure()['status']);
    }

    public function test_repairs_a_broken_link(): void
    {
        symlink($this->dir.'/does-not-exist', $this->dir.'/public-storage');
        $this->assertFalse($this->linker()->isHealthy());
        $this->assertSame('repaired', $this->linker()->ensure()['status']);
        $this->assertTrue($this->linker()->isHealthy());
    }

    public function test_repairs_a_link_that_points_somewhere_else(): void
    {
        mkdir($this->dir.'/elsewhere');
        symlink($this->dir.'/elsewhere', $this->dir.'/public-storage');
        $this->assertSame('repaired', $this->linker()->ensure()['status']);
        $this->assertSame(realpath($this->dir.'/storage/app/public'), realpath($this->dir.'/public-storage'));
        $this->assertDirectoryExists($this->dir.'/elsewhere', 'only the link is replaced, never the folder it pointed to');
    }

    public function test_replaces_an_empty_real_folder_but_never_deletes_real_content(): void
    {
        mkdir($this->dir.'/public-storage');
        $this->assertSame('repaired', $this->linker()->ensure()['status']);
        $this->assertTrue(is_link($this->dir.'/public-storage'));

        @unlink($this->dir.'/public-storage');
        mkdir($this->dir.'/public-storage');
        file_put_contents($this->dir.'/public-storage/keep.txt', 'patient logo');
        $r = $this->linker()->ensure();
        $this->assertSame('failed', $r['status']);
        $this->assertFileExists($this->dir.'/public-storage/keep.txt');
        $this->assertFalse(is_link($this->dir.'/public-storage'));
    }

    public function test_creates_the_target_folder_when_it_is_missing(): void
    {
        rmdir($this->dir.'/storage/app/public');
        $this->assertSame('created', $this->linker()->ensure()['status']);
        $this->assertDirectoryExists($this->dir.'/storage/app/public');
    }
}
