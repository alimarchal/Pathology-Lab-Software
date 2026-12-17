<?php

/*
| QR scan-test generator. Renders N synthetic reports (varying URL/token length, letterhead mode, header/footer style, accent colour,
| report kind, watermark) into the output directory and writes manifest.json (file => expected URL).
| Run:   php tests/Scan/generate.php <outDir> [count=120]      then:   python3 tests/Scan/decode.py <outDir>
| Needs no database. Synthetic data only.
*/

use App\Services\Reports\ReportRenderer;
use App\Services\Reports\SampleReports;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$out = $argv[1] ?? sys_get_temp_dir().'/qr-scan';
$count = (int) ($argv[2] ?? 120);
@mkdir($out, 0775, true);

$renderer = app(ReportRenderer::class);
$kinds = SampleReports::kinds();
$presets = ['classic', 'modern', 'compact'];
$modes = ['full', 'compact', 'blank_preprinted'];
$headers = ['classic', 'centered', 'band', 'plain'];
$accents = ['#0B5FA5', '#117A65', '#6C3483', '#B03A2E', '#1B2631', '#D4AC0D', '#E67E22', '#0E6655'];
$hosts = ['l.pk', 'lab.example.test', 'reports.sample-diagnostics.example.com', 'reports.very-long-laboratory-name.example.com.pk'];

mt_srand(42);
$rnd = function (int $n): string {
    $c = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
    $s = '';
    for ($i = 0; $i < $n; $i++) {
        $s .= $c[mt_rand(0, 63)];
    }

    return $s;
};

$manifest = [];

for ($i = 0; $i < $count; $i++) {
    $host = $hosts[$i % 4];
    $url = match ($i % 6) {
        5 => "https://{$host}/verify/".strtolower(sprintf('%08x-%04x-7%03x-8%03x-%012x', mt_rand(), mt_rand(0, 65535), mt_rand(0, 4095), mt_rand(0, 4095), mt_rand())).'.'.$rnd(40),
        default => "https://{$host}/v/".$rnd(22).'.'.$rnd(24),
    };
    $kind = $kinds[intdiv($i, 3) % count($kinds)]; // every kind meets every preset (i % 3 picks the preset)
    $style = [
        'letterhead_mode' => $modes[intdiv($i, 3) % 3], 'header_style' => $headers[$i % 4], 'footer_style' => $i % 3 === 0 ? 'band' : 'classic',
        'accent' => $accents[$i % count($accents)], 'show_qr' => true, 'preset' => $presets[$i % 3],
    ];
    $overrides = ['verify_url' => $url];

    if ($i % 7 === 0) {
        $overrides['watermark'] = 'PRELIMINARY';
    }

    $r = $renderer->render(SampleReports::make($kind, $overrides), SampleReports::style($style));
    $name = sprintf('r%03d-%s-%s-%s-%s.pdf', $i, $style['preset'], $kind, $style['letterhead_mode'], $style['header_style']);
    file_put_contents("{$out}/{$name}", $r['pdf']);
    $manifest[$name] = ['url' => $url, 'pages' => $r['pages']];
}

file_put_contents("{$out}/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "Rendered {$count} reports into {$out}\n";
