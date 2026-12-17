<?php

namespace App\Support\Offline;

use Symfony\Component\Finder\Finder;

/**
 * Offline guarantee (addendum 18): finds anything in views, front-end sources and public assets that would make a browser or the server
 * reach the internet at render time (CDN fonts, scripts, icons, remote images, url()/@import, fetch/WebSocket to an absolute URL).
 * Plain navigation links (<a href="https://...">), XML/SVG namespace URIs and localhost are not asset loads and are ignored.
 */
final class ExternalReferenceScanner
{
    private const EXTENSIONS = ['php', 'html', 'htm', 'css', 'scss', 'js', 'jsx', 'ts', 'tsx', 'mjs', 'svg', 'json', 'vue'];

    private const LOCAL = '(?!(?:localhost|127\.0\.0\.1|\[::1\]|0\.0\.0\.0)(?:[:/\'"\s)]|$))';

    /** @return array<string, string> rule name => regex */
    private static function rules(): array
    {
        $url = '(?:https?:|wss?:)?//'.self::LOCAL;

        return [
            'cdn/font host' => '~(fonts\.googleapis\.com|fonts\.gstatic\.com|fonts\.bunny\.net|fonts\.cdnfonts\.com|use\.typekit\.net|cdnjs\.cloudflare\.com|cdn\.jsdelivr\.net|unpkg\.com|ajax\.googleapis\.com|code\.jquery\.com|stackpath\.bootstrapcdn\.com|maxcdn\.bootstrapcdn\.com|(?:use|kit)\.fontawesome\.com|cdn\.tailwindcss\.com|cdn\.[a-z0-9-]+\.[a-z]{2,})~i',
            'external src/srcset/poster' => '~\b(?:src|srcset|data-src|poster)\s*=\s*["\']?'.$url.'~i',
            'external <link href>' => '~<link\b[^>]*\bhref\s*=\s*["\']?'.$url.'~i',
            'external css url()/@import' => '~(?:url\(\s*["\']?|@import\s+(?:url\(\s*)?["\']?)'.$url.'~i',
            'external fetch/xhr/websocket/import' => '~(?:\bfetch|\baxios(?:\.\w+)?|\bimport|new\s+WebSocket|new\s+EventSource|\.open)\s*\(\s*(?:[^,)]*,\s*)?[`"\']'.$url.'~i',
        ];
    }

    /**
     * @param  list<string>  $paths  files or directories (missing ones are skipped)
     * @return list<array{file: string, line: int, rule: string, snippet: string}>
     */
    public function scan(array $paths): array
    {
        $out = [];
        foreach ($paths as $path) {
            if (is_file($path)) {
                $files = [new \SplFileInfo($path)];
            } elseif (is_dir($path)) {
                $files = (new Finder)->files()->in($path)->ignoreDotFiles(false)->name('/\.('.implode('|', self::EXTENSIONS).')$/')->sortByName();
            } else {
                continue;
            }
            foreach ($files as $file) {
                $this->scanFile($file->getPathname(), $out);
            }
        }

        return $out;
    }

    private function scanFile(string $file, array &$out): void
    {
        $content = (string) file_get_contents($file);
        foreach (self::rules() as $rule => $regex) {
            if (! preg_match_all($regex, $content, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($m[0] as [$hit, $offset]) {
                $out[] = [
                    'file' => $file,
                    'line' => substr_count($content, "\n", 0, $offset) + 1,
                    'rule' => $rule,
                    'snippet' => mb_substr(trim($hit), 0, 120),
                ];
            }
        }
    }
}
