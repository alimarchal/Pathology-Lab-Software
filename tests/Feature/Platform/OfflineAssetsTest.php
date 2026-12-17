<?php

namespace Tests\Feature\Platform;

use App\Support\Offline\ExternalReferenceScanner;
use Tests\TestCase;

class OfflineAssetsTest extends TestCase
{
    public function test_views_front_end_sources_and_public_assets_reference_no_external_host(): void
    {
        $hits = (new ExternalReferenceScanner)->scan([resource_path('views'), resource_path('js'), resource_path('css'), public_path()]);
        $this->assertSame([], $hits, "External references break offline operation:\n".collect($hits)->map(fn ($h) => "{$h['file']}:{$h['line']} [{$h['rule']}] {$h['snippet']}")->implode("\n"));
        $this->artisan('lab:check-offline')->assertSuccessful();
    }

    public function test_scanner_catches_cdn_fonts_scripts_icons_and_remote_loads_but_not_local_or_namespaces(): void
    {
        $dir = sys_get_temp_dir().'/offline_scan_'.uniqid();
        mkdir($dir);
        $bad = [
            'a.blade.php' => '<link href="https://fonts.bunny.net/css?family=x" rel="stylesheet">',
            'b.blade.php' => '<script src="https://cdn.example.com/x.js"></script>',
            'c.css' => "@import url('https://example.org/f.css');",
            'd.css' => 'body{background:url(//img.example.org/a.png)}',
            'e.tsx' => 'fetch("https://api.example.org/x")',
            'f.html' => '<img src="http://example.org/logo.png">',
            'g.blade.php' => '<link rel="icon" href="//example.org/favicon.ico">',
        ];
        $ok = [
            'ok1.blade.php' => '<svg xmlns="http://www.w3.org/2000/svg"></svg><a href="https://laravel.com/docs">docs</a>',
            'ok2.tsx' => 'fetch("http://localhost:8000/api"); const u = "/local"; // https://example.org',
            'ok3.css' => "@font-face{src:url('/fonts/a.woff2')}",
        ];
        foreach ($bad + $ok as $f => $c) {
            file_put_contents("$dir/$f", $c);
        }

        $files = array_map(fn ($h) => basename($h['file']), (new ExternalReferenceScanner)->scan([$dir]));
        foreach (array_keys($bad) as $f) {
            $this->assertContains($f, $files, "$f should be flagged");
        }
        foreach (array_keys($ok) as $f) {
            $this->assertNotContains($f, $files, "$f should pass");
        }

        $this->artisan('lab:check-offline', ['--path' => [$dir]])->assertFailed();
        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
    }
}
