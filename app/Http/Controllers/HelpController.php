<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Access\EffectivePermissions;
use App\Services\Reports\Pdf\PdfFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The help inside the app: files built from docs/guides/client by scripts/guide/build.mjs. A person gets only the topics (and the pictures and
 * manual pages) about screens their permissions allow; resources/help/map.json says which permission belongs to a topic.
 */
class HelpController extends Controller
{
    private const MANUALS = ['en' => 'Lab-User-Manual-English.pdf', 'ur' => 'Lab-User-Manual-Urdu.pdf'];

    public function __construct(private readonly EffectivePermissions $effective) {}

    public function topics(Request $request): JsonResponse
    {
        $help = $this->read($this->lang($request));
        $allowed = $this->allowed($request);
        $all = count($help['topics']);
        $topics = $this->visible($help['topics'], $allowed);
        $ids = array_flip(array_column($topics, 'id'));
        $page = 2;   // in a shortened manual the first topic follows the cover

        foreach ($topics as &$topic) {
            if (count($ids) < $all) {
                $topic['page'] = $page;
                $page += $topic['pages'];
                // a link to a topic this person does not have stays plain text
                $topic['html'] = preg_replace_callback('~<a href="#([\w-]+)">(.*?)</a>~s', fn (array $m) => isset($ids[$m[1]]) ? $m[0] : $m[2], $topic['html']);
            }
            if (isset($topic['open']) && ! $this->holds($allowed, $topic['open'])) {
                unset($topic['href']);
            }
            unset($topic['can'], $topic['open'], $topic['pages']);
        }
        unset($topic);

        $chapters = array_flip(array_column($topics, 'chapter'));

        return response()->json([
            'pages' => array_filter($help['pages'], fn (string $id) => isset($ids[$id])),
            'chapters' => array_values(array_filter($help['chapters'], fn (array $c) => isset($chapters[$c['id']]))),
            'topics' => $topics,
        ])->header('Cache-Control', 'private, no-cache');
    }

    public function picture(Request $request): BinaryFileResponse
    {
        $id = $request->validate(['id' => ['required', 'string', 'regex:/^(en|ur)-[a-z0-9-]+\z/']])['id'];
        $shown = implode('', array_column($this->visible($this->read(substr($id, 0, 2))['topics'], $this->allowed($request)), 'html'));
        $path = resource_path("help/pictures/{$id}.webp");
        abort_unless(str_contains($shown, "/help/picture?id={$id}&") && is_file($path), 404);

        // the address carries a hash of the picture (v=...), so the browser may keep it
        return response()->file($path, ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, max-age=31536000, immutable']);
    }

    /** The printable manual: the whole file for whoever may see every topic, else the cover and the pages of their own topics, numbered anew. */
    public function manual(Request $request, PdfFactory $pdf): Response|BinaryFileResponse
    {
        $lang = $this->lang($request);
        $name = self::MANUALS[$lang];
        $path = base_path("docs/guides/client/{$name}");
        abort_unless(is_file($path), 404);

        $topics = $this->read($lang)['topics'];
        $mine = $this->visible($topics, $this->allowed($request));
        $headers = ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-cache', 'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline')."; filename=\"{$name}\""];

        if (count($mine) === count($topics)) {
            return response()->file($path, $headers);
        }

        $out = $pdf->make(['margin_left' => 0, 'margin_right' => 0, 'margin_top' => 0, 'margin_bottom' => 0]);
        $out->SetAutoPageBreak(false);
        $out->setSourceFile($path);

        foreach (array_merge([1], ...array_map(fn (array $t) => range($t['page'], $t['page'] + $t['pages'] - 1), $mine)) as $i => $page) {
            $out->AddPage();
            $out->useTemplate($out->importPage($page), 0, 0, 210);
            if ($i > 0) {
                $out->SetFillColor(255, 255, 255);
                $out->Rect(90, 286, 30, 8, 'F');   // the number of the full manual
                $out->SetFont('', '', 8);
                $out->SetTextColor(100, 116, 139);
                $out->SetXY(90, 287);
                $out->Cell(30, 5, (string) ($i + 1), 0, 0, 'C');
            }
        }

        return response($out->Output('', 'S'), 200, $headers);
    }

    private function lang(Request $request): string
    {
        return $request->query('lang') === 'ur' ? 'ur' : 'en';
    }

    /** @return array{pages: array<string, string>, chapters: list<array{id: string, title: string}>, topics: list<array<string, mixed>>} */
    private function read(string $lang): array
    {
        $path = resource_path("help/{$lang}.json");
        abort_unless(is_file($path), 404);

        return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, int> permission => index */
    private function allowed(Request $request): array
    {
        /** @var User $user */
        $user = $request->user();

        return array_flip($this->effective->names($user));
    }

    /**
     * @param  list<array<string, mixed>>  $topics
     * @param  array<string, int>  $allowed
     * @return list<array<string, mixed>>
     */
    private function visible(array $topics, array $allowed): array
    {
        return array_values(array_filter($topics, fn (array $t) => ! isset($t['can']) || $this->holds($allowed, $t['can'])));
    }

    /** @param  array<string, int>  $allowed  "a|b" = one of them */
    private function holds(array $allowed, string $permission): bool
    {
        return array_intersect_key($allowed, array_flip(explode('|', $permission))) !== [];
    }
}
