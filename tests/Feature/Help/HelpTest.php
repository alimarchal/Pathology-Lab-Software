<?php

namespace Tests\Feature\Help;

use App\Models\User;
use App\Services\Access\EffectivePermissions;
use App\Services\Insurance\InsuranceSettings;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Admin\AdminTestCase;

/** The Help dialog: files in resources/help (built by scripts/guide/build.mjs), and who gets which topic. */
class HelpTest extends AdminTestCase
{
    /** Screens without the staff top bar, and the developers' page. */
    private const WITHOUT_HELP = ['Auth/', 'Doctor/', 'Platform/', 'Portal/', 'Public/', 'UiKit'];

    /** @return array<string, mixed> */
    private function built(string $lang): array
    {
        return json_decode(File::get(resource_path("help/{$lang}.json")), true, flags: JSON_THROW_ON_ERROR);
    }

    private function topics(User $user, string $lang = 'en'): TestResponse
    {
        return $this->as($user)->getJson("/help/topics?lang={$lang}")->assertOk();
    }

    /** @return list<string> */
    private function ids(User $user): array
    {
        return array_column($this->topics($user)->json('topics'), 'id');
    }

    public function test_both_languages_have_the_same_topics(): void
    {
        $en = $this->topics($this->owner());
        $ur = $this->topics($this->owner(), 'ur');

        $this->assertSame(array_column($en->json('topics'), 'id'), array_column($ur->json('topics'), 'id'));
        $this->assertContains('ai', array_column($en->json('topics'), 'id'));
        $this->assertStringContainsString('Dues', collect($en->json('topics'))->firstWhere('id', 'dues')['html']);
        $this->assertStringContainsString('بقایا', collect($ur->json('topics'))->firstWhere('id', 'dues')['title']);
    }

    public function test_a_person_sees_only_topics_about_screens_they_may_open(): void
    {
        $reception = $this->ids($this->lab['reception']);
        $this->assertSame([], array_values(array_diff(['new-order', 'dues', 'discounts', 'shifts', 'help-counter'], $reception)));
        $this->assertSame([], array_values(array_intersect(['ai', 'backups', 'roles', 'results', 'approve', 'settings', 'help-lab'], $reception)));

        $tech = $this->ids($this->lab['tech']);
        $this->assertSame([], array_values(array_diff(['results', 'samples', 'qc', 'help-lab'], $tech)));
        $this->assertSame([], array_values(array_intersect(['ai', 'dues', 'payment', 'new-order', 'users'], $tech)));
    }

    public function test_the_ai_topic_is_only_for_people_with_an_ai_permission(): void
    {
        $manager = $this->staff($this->lab, 'Branch Manager');
        $this->assertNotContains('ai', $this->ids($manager));
        $this->assertContains('ai', $this->ids($this->lab['path']));

        foreach (['en', 'ur'] as $lang) {
            foreach ($this->built($lang)['topics'] as $topic) {
                if ($topic['id'] !== 'ai') {
                    $this->assertDoesNotMatchRegularExpression('/\bAI\b/', strip_tags($topic['html']), "{$lang} {$topic['id']} mentions AI, so everybody would read about it");
                }
            }
        }
    }

    public function test_nothing_points_to_a_topic_the_person_does_not_have(): void
    {
        $help = $this->topics($this->lab['reception'])->json();
        $ids = array_column($help['topics'], 'id');

        foreach ($help['topics'] as $topic) {
            preg_match_all('/href="#([\w-]+)"/', $topic['html'], $links);
            $this->assertSame([], array_diff($links[1], $ids), $topic['id']);
            $this->assertArrayNotHasKey('can', $topic);
        }
        $this->assertSame([], array_diff($help['pages'], $ids));
        $this->assertSame([], array_diff(array_column($help['chapters'], 'id'), array_column($help['topics'], 'chapter')));
        // the printing topic is for everybody who prints, its settings page is not
        $this->assertArrayNotHasKey('href', collect($help['topics'])->firstWhere('id', 'printing'));
    }

    public function test_pictures_and_the_manual_follow_the_same_rule(): void
    {
        $this->as($this->lab['reception'])->get('/help/picture?id=en-dues')->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->as($this->lab['reception'])->get('/help/picture?id=en-backups')->assertNotFound();
        $this->as($this->lab['reception'])->getJson('/help/picture?id=../../.env')->assertUnprocessable();

        // every part switched on: the file itself; else the cover and the person's own pages, numbered anew
        app(CurrentTenant::class)->runAs($this->lab['company']->id, null, fn () => app(InsuranceSettings::class)->update(['enabled' => true], $this->owner()));
        app(EffectivePermissions::class)->flush();
        $this->assertCount(count($this->built('ur')['topics']), $this->ids($this->owner()));
        $full = $this->as($this->owner())->get('/help/manual?lang=ur')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(File::size(base_path('docs/guides/client/Lab-User-Manual-Urdu.pdf')), $full->baseResponse->getFile()->getSize());

        $mine = $this->as($this->lab['reception'])->get('/help/manual?lang=en')->assertOk();
        $this->assertStringStartsWith('%PDF', (string) $mine->getContent());
        $built = collect($this->built('en')['topics'])->whereIn('id', $this->ids($this->lab['reception']));
        $this->assertSame(1 + $built->sum('pages'), preg_match_all('~/Type\s*/Page\b(?!s)~', (string) $mine->getContent()));
        $last = $this->topics($this->lab['reception'])->json('topics.'.($built->count() - 1));
        $this->assertSame(2 + $built->sum('pages') - $built->last()['pages'], $last['page']);
    }

    public function test_every_screen_has_a_topic_and_every_address_exists(): void
    {
        $help = $this->built('en');
        $root = resource_path('js/pages/');
        $screens = collect(File::allFiles($root))->filter(fn ($f) => $f->getExtension() === 'tsx')->map(fn ($f) => str_replace([$root, '.tsx'], '', $f->getPathname()))
            ->reject(fn (string $s) => str($s)->startsWith(self::WITHOUT_HELP))->sort()->values()->all();
        $this->assertSame([], array_values(array_diff($screens, array_keys($help['pages']))), 'Add the screen to resources/help/map.json and run node scripts/guide/build.mjs');
        $this->assertSame([], array_values(array_diff(array_keys($help['pages']), $screens)));

        foreach ($help['topics'] as $topic) {
            if (isset($topic['href'])) {
                // some parts can be switched off, so the address is looked up instead of opened
                $this->assertNotNull(app('router')->getRoutes()->match(Request::create((string) strtok($topic['href'], '#')))->getName(), $topic['href']);
            }
        }
    }

    public function test_guests_and_patients_do_not_get_it(): void
    {
        $this->getJson('/help/topics')->assertUnauthorized();
        $this->get('/help/manual')->assertRedirect('/login');
    }
}
