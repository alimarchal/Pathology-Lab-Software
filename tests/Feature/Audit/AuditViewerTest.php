<?php

namespace Tests\Feature\Audit;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The audit-log viewer: permission, strict company scope, branch restriction, filters, keyset paging, masking, export. */
class AuditViewerTest extends TestCase
{
    use RefreshDatabase;

    private function as(User $user): static
    {
        $this->flushSession();

        return $this->actingAs($user);
    }

    /** @return string id of the new row */
    private function log(array $lab, array $o = []): string
    {
        $id = (string) Str::uuid7();
        DB::table('audit_logs')->insert($o + [
            'id' => $id, 'created_at' => now()->subMinutes(5), 'company_id' => $lab['company']->id, 'branch_id' => $lab['branch']->id,
            'user_id' => $lab['owner']->id, 'event' => 'updated', 'auditable_type' => 'App\\Models\\Party\\Patient', 'auditable_id' => (string) Str::uuid7(),
            'old_values' => json_encode(['name' => 'Old']), 'new_values' => json_encode(['name' => 'New']),
        ]);

        return $o['id'] ?? $id;
    }

    private function ids(TestResponse $r): array
    {
        return array_column($r->json('data'), 'id');
    }

    public function test_only_users_with_audit_view_get_in_and_nothing_else_leaks(): void
    {
        $lab = $this->createLab();
        $recep = $this->staff($lab, 'Receptionist');
        $this->as($recep)->get('/audit')->assertForbidden();
        $this->getJson('/audit/data')->assertForbidden();
        $this->get('/audit/export')->assertForbidden();

        $this->as($lab['owner'])->get('/audit')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Audit/Index'));
        $this->get('/audit/data')->assertOk();
        auth()->logout();
        $this->flushSession();
        $this->getJson('/audit/data')->assertUnauthorized();
    }

    public function test_company_scope_is_strict_even_with_a_guessed_id(): void
    {
        $a = $this->createLab('Alpha');
        $b = $this->createLab('Beta');
        $mine = $this->log($a);
        $theirs = $this->log($b, ['user_id' => $b['owner']->id]);

        $r = $this->as($a['owner'])->getJson('/audit/data')->assertOk();
        $this->assertSame([$mine], array_values(array_filter($this->ids($r), fn ($id) => in_array($id, [$mine, $theirs], true))));
        $this->getJson("/audit/entries/{$theirs}")->assertNotFound();
        $this->getJson("/audit/entries/{$mine}")->assertOk();

        // an entity-id search for the other company's record finds nothing, and the export does not contain it
        $theirEntity = DB::table('audit_logs')->where('id', $theirs)->value('auditable_id');
        $this->assertSame([], $this->ids($this->getJson('/audit/data?q='.$theirEntity)));
        $this->assertStringNotContainsString($theirEntity, $this->get('/audit/export')->streamedContent());
    }

    public function test_a_branch_user_only_sees_rows_of_their_branches(): void
    {
        $lab = $this->createLab();
        $other = $this->asSystem(fn () => Branch::factory()->create(['company_id' => $lab['company']->id, 'code' => 'B2', 'name' => 'Second']));
        $mgr = $this->staff($lab, 'Branch Manager');
        $mine = $this->log($lab);
        $elsewhere = $this->log($lab, ['branch_id' => $other->id]);
        $companyLevel = $this->log($lab, ['branch_id' => null]);

        $mgrIds = $this->ids($this->as($mgr)->getJson('/audit/data')->assertOk());
        $this->assertContains($mine, $mgrIds);
        $this->assertNotContains($elsewhere, $mgrIds);
        $this->assertNotContains($companyLevel, $mgrIds);
        $this->getJson("/audit/entries/{$elsewhere}")->assertNotFound();
        $this->assertSame([], $this->ids($this->getJson('/audit/data?branch_id='.$other->id)));

        $ownerIds = $this->ids($this->as($lab['owner'])->getJson('/audit/data'));
        $this->assertEqualsCanonicalizing([$mine, $elsewhere, $companyLevel], array_values(array_intersect($ownerIds, [$mine, $elsewhere, $companyLevel])));
    }

    public function test_filters_by_date_user_branch_type_event_and_entity_id(): void
    {
        $lab = $this->createLab();
        $nurse = $this->staff($lab, 'Receptionist');
        $entity = (string) Str::uuid(); // random: the first characters of a uuid7 are a clock and match other rows of the same moment
        $old = $this->log($lab, ['created_at' => now()->subDays(40)]);
        $byOwner = $this->log($lab, ['auditable_id' => $entity]);
        $byNurse = $this->log($lab, ['user_id' => $nurse->id, 'event' => 'created', 'auditable_type' => 'App\\Models\\Order\\Order']);
        $this->as($lab['owner']);

        // default window = last 7 days
        $this->assertNotContains($old, $this->ids($this->getJson('/audit/data')));
        $from = now()->subDays(45)->toDateString();
        $this->assertContains($old, $this->ids($this->getJson("/audit/data?from={$from}&to=".now()->toDateString())));
        $this->assertSame([$old], $this->ids($this->getJson('/audit/data?from='.$from.'&to='.now()->subDays(30)->toDateString())));

        $mine = fn (string $url) => array_values(array_intersect($this->ids($this->getJson($url)), [$old, $byOwner, $byNurse])); // setup itself writes audit rows
        $this->assertSame([$byNurse], $mine('/audit/data?user_id='.$nurse->id));
        $this->assertSame([$byNurse], $mine('/audit/data?event=created'));
        $this->assertSame([$byNurse], $mine('/audit/data?type='.urlencode('App\\Models\\Order\\Order')));
        $this->assertSame([$byOwner], $this->ids($this->getJson('/audit/data?q='.$entity)));
        $this->assertSame([$byOwner], $this->ids($this->getJson('/audit/data?q='.substr($entity, 0, 13))));
        $this->getJson('/audit/data?q=drop+table')->assertStatus(422);
        $this->getJson('/audit/data?event=nonsense')->assertStatus(422);
        $this->getJson('/audit/data?from=2020-01-01&to=2026-12-31')->assertStatus(422); // longer than a year
        $this->getJson('/audit/data?cursor=garbage')->assertStatus(422);
        $this->getJson('/audit/lookups')->assertOk()->assertJsonFragment(['value' => 'App\\Models\\Order\\Order']);
    }

    public function test_keyset_paging_walks_every_row_once_in_newest_first_order_even_with_equal_timestamps(): void
    {
        $lab = $this->createLab();
        $t = now()->subMinutes(10)->startOfSecond();
        $expected = [];
        for ($i = 0; $i < 130; $i++) {
            // 10 rows share one timestamp to prove the (created_at, id) tie-break
            $expected[] = $this->log($lab, ['created_at' => $t->copy()->subSeconds(intdiv($i, 10))]);
        }
        $this->as($lab['owner']);

        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $r = $this->getJson('/audit/data'.($cursor ? '?cursor='.$cursor : ''))->assertOk();
            $seen = array_merge($seen, $this->ids($r));
            $cursor = $r->json('next_cursor');
            $pages++;
        } while ($cursor !== null && $pages < 10);

        $mine = array_values(array_filter($seen, fn ($id) => in_array($id, $expected, true)));
        $this->assertCount(130, $mine);
        $this->assertSame($mine, array_values(array_unique($mine)), 'no row twice');
        $this->assertGreaterThanOrEqual(3, $pages);
        $times = array_map(fn ($id) => DB::table('audit_logs')->where('id', $id)->value('created_at'), $mine);
        $sorted = $times;
        rsort($sorted);
        $this->assertSame($sorted, $times, 'newest first');
    }

    public function test_the_diff_masks_passwords_tokens_encrypted_and_personal_blobs(): void
    {
        $lab = $this->createLab();
        $blob = 'eyJpdiI6IlpYTjBhVzVuSUdsMiIsInZhbHVlIjoiYzJWamNtVjBJR1JoZEdFZ01USXpORFUyTnpnNU1BPT0iLCJtYWMiOiJhYmMifQ==';
        $id = $this->log($lab, [
            'old_values' => json_encode(['name' => 'Aisha', 'password' => 'old-secret-hash', 'api_token' => 'tok_live_abc', 'cnic' => $blob, 'city' => 'Lahore']),
            'new_values' => json_encode(['name' => 'Aisha K', 'password' => 'new-secret-hash', 'api_token' => 'tok_live_xyz', 'cnic' => $blob.'x', 'city' => 'Lahore', 'remember_token' => 'abcdef']),
        ]);

        $res = $this->as($lab['owner'])->getJson("/audit/entries/{$id}")->assertOk();
        $raw = $res->getContent();
        foreach (['old-secret-hash', 'new-secret-hash', 'tok_live_abc', 'tok_live_xyz', $blob, 'abcdef'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw, "{$secret} must never reach the browser");
        }
        $diff = collect($res->json('data.diff'))->keyBy('field');
        $this->assertSame('Aisha', $diff['name']['old']);
        $this->assertSame('Aisha K', $diff['name']['new']);
        $this->assertTrue($diff['password']['masked']);
        $this->assertArrayNotHasKey('city', $diff->all(), 'unchanged fields are not listed');

        // the list view and the CSV are masked the same way
        $this->assertStringNotContainsString('new-secret-hash', $this->getJson('/audit/data')->getContent());
        $csv = $this->get('/audit/export')->streamedContent();
        $this->assertStringNotContainsString('secret-hash', $csv);
        $this->assertStringNotContainsString($blob, $csv);
    }

    public function test_csv_export_streams_rows_neutralises_formulas_and_leaves_an_audit_trail(): void
    {
        $lab = $this->createLab();
        $this->asSystem(fn () => DB::table('users')->where('id', $lab['owner']->id)->update(['name' => '=HYPERLINK("http://evil","x")']));
        $this->log($lab, ['event' => 'created']);

        $res = $this->as($lab['owner'])->get('/audit/export?from='.now()->subDay()->toDateString())->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', $res->headers->get('Content-Disposition'));
        $csv = $res->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('Time (UTC)', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);

        $this->assertTrue(DB::table('audit_logs')->where('company_id', $lab['company']->id)->where('event', 'exported')->where('user_id', $lab['owner']->id)->exists());
    }

    public function test_platform_admin_sees_only_the_company_they_entered(): void
    {
        $a = $this->createLab('Alpha');
        $b = $this->createLab('Beta');
        $mine = $this->log($a);
        $theirs = $this->log($b, ['user_id' => $b['owner']->id]);
        $admin = $this->asSystem(fn () => User::factory()->create(['email' => 'platform@example.test']));

        $this->as($admin)->get('/audit')->assertForbidden(); // not inside any company yet
        $this->post('/platform/acting-company', ['company_id' => $a['company']->id, 'then' => 'audit'])->assertRedirect('/audit');
        $ids = $this->ids($this->getJson('/audit/data')->assertOk());
        $this->assertContains($mine, $ids);
        $this->assertNotContains($theirs, $ids);
        $this->getJson("/audit/entries/{$theirs}")->assertNotFound();
        $this->assertTrue(DB::table('audit_logs')->where('company_id', $a['company']->id)->where('event', 'acting_company')->exists(), 'entering is itself audited');
    }

    public function test_company_types_are_cached_and_listed(): void
    {
        $lab = $this->createLab();
        Cache::flush();
        $this->log($lab, ['auditable_type' => 'App\\Models\\Billing\\Invoice']);
        $this->log($lab, ['auditable_type' => 'App\\Models\\Party\\Patient']);
        $types = collect($this->as($lab['owner'])->getJson('/audit/lookups')->json('data.types'))->pluck('label')->all();
        $this->assertContains('Invoice', $types);
        $this->assertContains('Patient', $types);
    }
}
