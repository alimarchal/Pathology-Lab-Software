<?php

namespace Tests\Feature\Lab;

use App\Models\Branch;
use App\Services\Lab\SampleNumberer;
use App\Support\Lab\SampleNumbering;
use App\Support\Rbac\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Tube numbering: format rendering, reset periods in the lab time zone, per-branch uniqueness, modes, permissions, audit and labels. */
class SampleNumberingTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab();
        $this->lab['phleb'] = $this->staff($this->lab, 'Phlebotomist');
        $this->openShift($this->lab);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function save(array $over = [], ?string $branch = null): void
    {
        $this->as($this->lab['manager'])->putJson('/settings/sample-numbering', $over + ['branch_id' => $branch, 'mode' => 'auto', 'format' => 'S{BRANCH}{YY}{SEQ:7}', 'reset' => 'yearly', 'start' => 1])->assertOk();
    }

    private function order(?array $tests = null): string
    {
        return $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $this->patient($this->lab)->id, 'items' => array_map(fn ($t) => ['type' => 'test', 'id' => $t->id], $tests ?? [$this->lab['hb'], $this->lab['glu']])])->assertCreated()->json('data.order.id');
    }

    private function tubes(string $order): array
    {
        return $this->asSystem(fn () => DB::table('samples')->where('order_id', $order)->orderBy('created_at')->orderBy('barcode')->get()->all());
    }

    private function inTx(callable $f): mixed
    {
        return $this->inLab($this->lab, fn () => DB::transaction($f));
    }

    public function test_formats_render_every_token_and_the_stock_format_is_unchanged(): void
    {
        $at = Carbon::parse('2026-03-07 10:00:00', 'Asia/Karachi');
        $this->assertSame('SMAIN260000012', SampleNumbering::render('S{BRANCH}{YY}{SEQ:7}', 'MAIN', $at, 12));
        $this->assertSame('HMAIN-20260307-0012', SampleNumbering::render('{BRANCH}-{YYYY}{MM}{DD}-{SEQ:4}', 'main', $at, 12, 'H'));
        $this->assertSame('LAB/26/03/00012', SampleNumbering::render('LAB/{YY}/{MM}/{SEQ:5}', 'MAIN', $at, 12));

        $order = $this->order();
        $this->assertMatchesRegularExpression('/^SMAIN\d{2}0000001$/', $this->tubes($order)[0]->barcode);
    }

    public function test_validation_rejects_unsafe_formats_and_warns_about_analyzer_length(): void
    {
        $bad = fn (array $o) => $this->as($this->lab['manager'])->putJson('/settings/sample-numbering', $o + ['mode' => 'auto', 'format' => 'S{SEQ:5}', 'reset' => 'never', 'start' => 1]);
        $bad(['format' => 'S{SEQ:5}{SEQ:3}'])->assertStatus(422);
        $bad(['format' => 'LAB_{SEQ:5}'])->assertStatus(422);
        $bad(['format' => 'S{BRANCH}', 'reset' => 'never'])->assertStatus(422);
        $bad(['format' => 'S{SEQ:4}', 'reset' => 'daily'])->assertStatus(422); // would repeat every day
        $bad(['format' => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ{YY}{SEQ:9}', 'reset' => 'yearly'])->assertStatus(422); // longer than the hard limit

        $r = $this->as($this->lab['manager'])->postJson('/settings/sample-numbering/preview', ['mode' => 'auto', 'format' => 'LABORATORY-{YYYY}{MM}{DD}-{SEQ:6}', 'reset' => 'daily', 'start' => 1])->assertOk();
        $this->assertNotEmpty($r->json('data.check.warnings'), 'longer than 20 characters');
        $this->assertCount(3, $r->json('data.next'));
    }

    public function test_daily_reset_follows_midnight_in_the_lab_time_zone(): void
    {
        $this->asSystem(fn () => DB::table('companies')->where('id', $this->lab['company']->id)->update(['timezone' => 'Asia/Karachi']));
        $this->save(['format' => '{YY}{MM}{DD}-{SEQ:4}', 'reset' => 'daily']);
        $n = app(SampleNumberer::class);

        Carbon::setTestNow(Carbon::parse('2026-12-19 18:58:00', 'UTC')); // 23:58 in Karachi
        $first = $this->inTx(fn () => [$n->generate($this->lab['branch']->id), $n->generate($this->lab['branch']->id)]);
        $this->assertSame(['261219-0001', '261219-0002'], $first);

        Carbon::setTestNow(Carbon::parse('2026-12-19 19:02:00', 'UTC')); // 00:02 on the 20th in Karachi, still the 19th in UTC
        $this->assertSame(['261220-0001', '261220-0002'], $this->inTx(fn () => [$n->generate($this->lab['branch']->id), $n->generate($this->lab['branch']->id)]));

        Carbon::setTestNow(Carbon::parse('2026-12-19 19:30:00', 'UTC'));
        $this->assertSame('261220-0003', $this->inTx(fn () => $n->generate($this->lab['branch']->id)));
    }

    public function test_monthly_and_never_resets_and_the_starting_number(): void
    {
        $n = app(SampleNumberer::class);
        $b = $this->lab['branch']->id;

        $this->save(['format' => 'M{YY}{MM}-{SEQ:3}', 'reset' => 'monthly', 'start' => 500]);
        Carbon::setTestNow(Carbon::parse('2026-01-31 10:00:00', 'UTC'));
        $this->assertSame('M2601-500', $this->inTx(fn () => $n->generate($b)));
        Carbon::setTestNow(Carbon::parse('2026-02-01 10:00:00', 'UTC'));
        $this->assertSame('M2602-500', $this->inTx(fn () => $n->generate($b)));

        $this->save(['format' => 'N{SEQ:6}', 'reset' => 'never', 'start' => 1]);
        Carbon::setTestNow(Carbon::parse('2026-02-01 10:00:00', 'UTC'));
        $this->assertSame('N000001', $this->inTx(fn () => $n->generate($b)));
        Carbon::setTestNow(Carbon::parse('2030-07-01 10:00:00', 'UTC'));
        $this->assertSame('N000002', $this->inTx(fn () => $n->generate($b)));
    }

    public function test_numbers_are_unique_across_branches_with_and_without_the_branch_token(): void
    {
        $north = $this->asSystem(fn () => Branch::factory()->create(['company_id' => $this->lab['company']->id, 'code' => 'NORTH']));
        $n = app(SampleNumberer::class);
        $main = $this->lab['branch']->id;

        $this->save(['format' => 'S{BRANCH}{SEQ:3}', 'reset' => 'never']);
        $this->assertSame(['SMAIN001', 'SNORTH001', 'SMAIN002'], $this->inTx(fn () => [$n->generate($main), $n->generate($north->id), $n->generate($main)]));

        // no {BRANCH}: one counter for the whole company, so two branches can never collide
        $this->save(['format' => 'C{SEQ:3}', 'reset' => 'never']);
        $got = $this->inTx(fn () => [$n->generate($main), $n->generate($north->id), $n->generate($main), $n->generate($north->id)]);
        $this->assertSame(['C001', 'C002', 'C003', 'C004'], $got);
    }

    public function test_a_branch_override_wins_and_can_be_removed(): void
    {
        $this->save(['format' => 'G{SEQ:4}', 'reset' => 'never']);
        $this->save(['format' => 'B{SEQ:4}', 'reset' => 'never'], $this->lab['branch']->id);
        $n = app(SampleNumberer::class);
        $this->assertSame('B0001', $this->inTx(fn () => $n->generate($this->lab['branch']->id)));

        $this->as($this->lab['manager'])->deleteJson('/settings/sample-numbering', ['branch_id' => $this->lab['branch']->id])->assertOk();
        $this->assertSame('G0002', $this->inTx(fn () => $n->generate($this->lab['branch']->id)));
    }

    public function test_tube_type_prefix_is_off_by_default_and_applies_when_switched_on(): void
    {
        $this->save(['format' => '{YY}-{SEQ:4}', 'reset' => 'yearly']);
        $o1 = $this->order();
        $this->assertStringNotContainsString('H', $this->tubes($o1)[0]->barcode);

        $this->save(['format' => '{YY}-{SEQ:4}', 'reset' => 'yearly', 'use_type_prefix' => true, 'type_prefixes' => [$this->lab['edta']->id => 'H', $this->lab['serum']->id => 'B']]);
        $codes = collect($this->tubes($this->order()))->mapWithKeys(fn ($t) => [$t->sample_type_id => $t->barcode]);
        $this->assertMatchesRegularExpression('/^H\d{2}-\d{4}$/', $codes[$this->lab['edta']->id]);
        $this->assertMatchesRegularExpression('/^B\d{2}-\d{4}$/', $codes[$this->lab['serum']->id]);
    }

    public function test_manual_mode_requires_a_scan_and_rejects_duplicates_and_bad_characters(): void
    {
        $this->save(['mode' => 'manual']);
        $order = $this->order([$this->lab['hb'], $this->lab['glu']]);
        $tubes = $this->tubes($order);
        $this->assertCount(2, $tubes);
        $this->assertStringStartsWith('TMP-', $tubes[0]->barcode);

        $phleb = fn () => $this->as($this->lab['phleb']);
        $phleb()->postJson("/lab/samples/{$tubes[0]->id}/collect")->assertStatus(422)->assertJsonPath('reason', 'barcode_required');
        $phleb()->postJson("/lab/samples/{$tubes[0]->id}/collect", ['barcode' => 'AB_12'])->assertStatus(422)->assertJsonPath('reason', 'barcode_invalid');
        $phleb()->postJson("/lab/samples/{$tubes[0]->id}/collect", ['barcode' => 'a'])->assertStatus(422)->assertJsonPath('reason', 'barcode_invalid');
        $phleb()->getJson('/print/labels?sample_ids[]='.$tubes[0]->id)->assertStatus(422); // nothing to print before the scan

        $phleb()->postJson("/lab/samples/{$tubes[0]->id}/collect", ['barcode' => ' lab/26-001 '])->assertOk()->assertJsonPath('data.barcode', 'LAB/26-001')->assertJsonPath('data.status', 'collected');

        $r = $phleb()->postJson("/lab/samples/{$tubes[1]->id}/collect", ['barcode' => 'lab/26-001'])->assertStatus(422)->assertJsonPath('reason', 'barcode_duplicate');
        $this->assertStringContainsString('already used by order', $r->json('message'));
        $this->assertSame('pending', $this->asSystem(fn () => DB::table('samples')->where('id', $tubes[1]->id)->value('status')));

        // the scan lookup finds the number that contains "/"
        $phleb()->getJson('/lab/samples/scan?barcode=lab%2F26-001')->assertOk()->assertJsonPath('data.sample.barcode', 'LAB/26-001');
    }

    public function test_the_order_screen_does_not_collect_in_one_step_in_manual_mode(): void
    {
        $this->save(['mode' => 'manual']);
        $o = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $this->patient($this->lab)->id, 'collect_now' => true, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id]]])->assertCreated()->json('data.order.id');
        $this->assertSame('pending', $this->tubes($o)[0]->status);
    }

    public function test_auto_mode_refuses_a_scanned_number_but_auto_or_scan_accepts_it(): void
    {
        $o = $this->order([$this->lab['hb']]);
        $t = $this->tubes($o)[0];
        $this->as($this->lab['phleb'])->postJson("/lab/samples/{$t->id}/collect", ['barcode' => 'PRE12345'])->assertStatus(422)->assertJsonPath('reason', 'barcode_not_allowed');

        $this->save(['mode' => 'auto_or_scan']);
        $auto = $this->as($this->lab['phleb'])->postJson("/lab/samples/{$t->id}/collect")->assertOk()->json('data.barcode');
        $this->assertSame($t->barcode, $auto, 'no scan keeps the automatic number');

        $o2 = $this->order([$this->lab['hb']]);
        $t2 = $this->tubes($o2)[0];
        $this->as($this->lab['phleb'])->postJson("/lab/samples/{$t2->id}/collect", ['barcode' => 'PRE12345'])->assertOk()->assertJsonPath('data.barcode', 'PRE12345');
        $this->assertSame(1, $this->asSystem(fn () => DB::table('audit_logs')->whereRaw("new_values->>'action' = 'sample_barcode_changed'")->where('auditable_id', $t2->id)->count()));
    }

    public function test_an_auto_number_skips_a_value_already_taken_by_a_typed_barcode(): void
    {
        $this->save(['format' => 'T{SEQ:3}', 'reset' => 'never']);
        $this->save(['mode' => 'auto_or_scan', 'format' => 'T{SEQ:3}', 'reset' => 'never']);
        $o = $this->order([$this->lab['hb']]);
        $t = $this->tubes($o)[0];
        $this->assertSame('T001', $t->barcode);
        $this->as($this->lab['phleb'])->postJson("/lab/samples/{$t->id}/collect", ['barcode' => 'T002'])->assertOk(); // typed number equals the next automatic one
        $this->assertSame('T003', $this->tubes($this->order([$this->lab['hb']]))[0]->barcode);
    }

    public function test_changing_an_existing_number_needs_the_permission_is_audited_and_returns_the_label(): void
    {
        $this->assertContains('samples.edit_barcode', PermissionCatalog::all());
        $this->assertContains('samples.edit_barcode', PermissionCatalog::defaultRoles()['Owner']);
        $this->assertContains('samples.edit_barcode', PermissionCatalog::defaultRoles()['Branch Manager']);
        $this->assertNotContains('samples.edit_barcode', PermissionCatalog::defaultRoles()['Phlebotomist']);

        $t = $this->tubes($this->order([$this->lab['hb']]))[0];
        $this->as($this->lab['phleb'])->postJson("/lab/samples/{$t->id}/barcode", ['barcode' => 'NEW-1'])->assertForbidden();

        $r = $this->as($this->lab['manager'])->postJson("/lab/samples/{$t->id}/barcode", ['barcode' => 'new-1'])->assertOk()->assertJsonPath('data.barcode', 'NEW-1');
        $this->assertStringContainsString('/print/labels', $r->json('data.label_url'));
        $this->as($this->lab['manager'])->getJson($r->json('data.label_url'))->assertOk(); // the label prints with the new number

        $log = $this->asSystem(fn () => DB::table('audit_logs')->whereRaw("new_values->>'action' = 'sample_barcode_changed'")->where('auditable_id', $t->id)->first());
        $this->assertNotNull($log);
        $this->assertSame($t->barcode, json_decode($log->old_values, true)['barcode']);
        $this->assertSame('NEW-1', json_decode($log->new_values, true)['barcode']);

        $other = $this->tubes($this->order([$this->lab['hb']]))[0];
        $this->as($this->lab['manager'])->postJson("/lab/samples/{$other->id}/barcode", ['barcode' => 'NEW-1'])->assertStatus(422)->assertJsonPath('reason', 'barcode_duplicate');
    }

    public function test_the_settings_page_needs_settings_update_and_every_change_is_audited(): void
    {
        $body = ['mode' => 'auto', 'format' => 'X{YY}{SEQ:4}', 'reset' => 'yearly', 'start' => 1];
        $this->as($this->lab['reception'])->getJson('/settings/sample-numbering')->assertForbidden();
        $this->as($this->lab['reception'])->putJson('/settings/sample-numbering', $body)->assertForbidden();

        $this->as($this->lab['manager'])->getJson('/settings/sample-numbering')->assertOk()->assertJsonPath('settings.mode', 'auto');
        $this->as($this->lab['manager'])->putJson('/settings/sample-numbering', $body + ['next_number' => 250])->assertOk();
        $this->assertSame(1, $this->asSystem(fn () => DB::table('audit_logs')->whereRaw("new_values->>'action' = 'sample_numbering_changed'")->count()));
        $this->assertMatchesRegularExpression('/^X\d{2}0250$/', $this->tubes($this->order([$this->lab['hb']]))[0]->barcode);
    }

    public function test_changing_the_format_leaves_existing_tubes_alone(): void
    {
        $t = $this->tubes($this->order([$this->lab['hb']]))[0];
        $this->save(['format' => 'Z{YY}{SEQ:4}']);
        $this->assertSame($t->barcode, $this->asSystem(fn () => DB::table('samples')->where('id', $t->id)->value('barcode')));
        $this->assertStringStartsWith('Z', $this->tubes($this->order([$this->lab['hb']]))[0]->barcode);
    }

    public function test_a_rolled_back_number_is_given_back(): void
    {
        $this->save(['format' => 'R{SEQ:3}', 'reset' => 'never']);
        $n = app(SampleNumberer::class);
        try {
            $this->inTx(function () use ($n) {
                $n->generate($this->lab['branch']->id);
                throw new \RuntimeException('rolled back');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame('R001', $this->inTx(fn () => $n->generate($this->lab['branch']->id)));
    }
}
