<?php

namespace Tests\Feature\Ops;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use ZipArchive;

/**
 * bin/make-release.sh builds dist/pathlab-<version>.zip from an allow-list. These tests build one into a scratch folder and look inside it:
 * no .env, no tests, no competitor research or price data, no storage data, but the application, the built assets and the client guides.
 */
class ReleasePackagingTest extends TestCase
{
    private string $out;

    protected function setUp(): void
    {
        parent::setUp();
        if (! is_file(base_path('public/build/manifest.json'))) {
            $this->markTestSkipped('public/build is missing (run npm run build first); the release script refuses to package without it.');
        }
        if ((new Process(['sh', '-c', 'command -v zip']))->run() !== 0) {
            $this->markTestSkipped('the zip command is not installed.');
        }
        $this->out = sys_get_temp_dir().'/pathlab-release-test-'.Str::random(8);
    }

    protected function tearDown(): void
    {
        if (isset($this->out)) {
            File::deleteDirectory($this->out);
        }
        parent::tearDown();
    }

    /** @return list<string> */
    private function build(): array
    {
        $p = new Process(['bash', base_path('bin/make-release.sh'), '--no-baseline', '--out', $this->out], base_path(), null, null, 600);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput().$p->getOutput());

        $version = trim((string) file_get_contents(base_path('VERSION')));
        $zipFile = $this->out."/pathlab-{$version}.zip";
        $this->assertFileExists($zipFile);
        $this->assertFileExists($zipFile.'.sha256');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipFile) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();

        return array_map(fn (string $n) => Str::after($n, "pathlab-{$version}/"), $names);
    }

    public function test_release_has_what_a_client_needs_and_nothing_private(): void
    {
        $names = $this->build();
        $has = fn (string $path) => in_array($path, $names, true);

        foreach (['artisan', 'VERSION', 'CHANGELOG.md', 'LICENSE', 'composer.json', '.env.example', 'bin/install.sh', 'bin/make-release.sh', 'public/index.php', 'public/build/manifest.json',
            'docs/README.md', 'docs/deploy.md', 'docs/upgrade.md', 'docs/guides/backup-restore.md', 'docs/guides/data-migration.md', 'config/lab.php', 'routes/web.php', 'app/Services/Ops/BackupService.php'] as $must) {
            $this->assertTrue($has($must), "release is missing {$must}");
        }
        $this->assertNotEmpty(array_filter($names, fn ($n) => str_starts_with($n, 'database/migrations/')));
        $this->assertNotEmpty(array_filter($names, fn ($n) => str_starts_with($n, 'resources/')));

        foreach ($names as $n) {
            $this->assertNotSame('.env', $n);
            $this->assertDoesNotMatchRegularExpression('#(^|/)(\.git|node_modules|tests|\.claude)(/|$)#', $n, "forbidden path in release: {$n}");
            $this->assertDoesNotMatchRegularExpression('#^docs/(research|pricing|_private|screenshots|security|clinical|superpowers|api|ui)(/|$)#', $n, "internal docs in release: {$n}");
            $this->assertDoesNotMatchRegularExpression('#competitor|price-mapping|test-directory-names#i', $n, "competitor data in release: {$n}");
            $this->assertDoesNotMatchRegularExpression('#^docs/[^/]+\.md$#', $n === 'docs/README.md' || $n === 'docs/deploy.md' || $n === 'docs/upgrade.md' ? 'ok' : $n, "unexpected top-level doc: {$n}");
            $this->assertDoesNotMatchRegularExpression('#(^|/)(install-key\.txt|installed\.json)$#', $n);
            if (str_starts_with($n, 'storage/')) {
                $this->assertTrue(str_ends_with($n, '/') || basename($n) === '.gitignore', "storage data in release: {$n}");
            }
        }
    }

    public function test_release_contains_no_license_keys_or_local_secrets(): void
    {
        $this->build();
        $version = trim((string) file_get_contents(base_path('VERSION')));
        $zip = new ZipArchive;
        $zip->open($this->out."/pathlab-{$version}.zip");
        $env = $zip->getFromName("pathlab-{$version}/.env.example");
        $zip->close();
        $this->assertIsString($env);
        $this->assertMatchesRegularExpression('/^APP_KEY=\s*$/m', $env, '.env.example must not carry a real APP_KEY');
        if (is_file(base_path('.env'))) {
            preg_match('/^APP_KEY=(base64:\S+)/m', (string) file_get_contents(base_path('.env')), $m);
            if (isset($m[1])) {
                $this->assertStringNotContainsString($m[1], $env);
            }
        }
    }

    public function test_git_archive_attributes_agree_with_the_release_script(): void
    {
        if ((new Process(['git', 'rev-parse', '--is-inside-work-tree'], base_path()))->run() !== 0) {
            $this->markTestSkipped('not a git checkout.');
        }
        $attr = new Process(['git', 'check-attr', 'export-ignore', '--', 'tests', 'docs/research', 'docs/pricing', 'docs/_private', 'docs/screenshots', 'node_modules', '.github', 'docs/deploy.md', 'docs/README.md', 'docs/upgrade.md', 'docs/database.md'], base_path());
        $attr->run();
        $set = [];
        foreach (explode("\n", trim($attr->getOutput())) as $line) {
            if (preg_match('/^(.+): export-ignore: (\w+)$/', $line, $m)) {
                $set[$m[1]] = $m[2];
            }
        }
        foreach (['tests', 'docs/research', 'docs/pricing', 'docs/_private', 'docs/screenshots', 'node_modules', '.github', 'docs/database.md'] as $ignored) {
            $this->assertSame('set', $set[$ignored] ?? null, "{$ignored} must be export-ignore in .gitattributes");
        }
        foreach (['docs/deploy.md', 'docs/README.md', 'docs/upgrade.md'] as $kept) {
            $this->assertSame('unset', $set[$kept] ?? null, "{$kept} must be shipped by git archive");
        }
    }
}
