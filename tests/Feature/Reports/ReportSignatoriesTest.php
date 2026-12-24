<?php

namespace Tests\Feature\Reports;

use App\Services\Reports\ReportLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** Settings > Approval & signatures > Signatures on the report: up to three chosen people, only the active ones print, nobody's signature is borrowed. */
class ReportSignatoriesTest extends TestCase
{
    use BuildsReportFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        Storage::fake('local');
        Cache::flush();
        $this->lab = $this->createLab('Signature Lab');
    }

    private function profile($user, string $name): string
    {
        $id = $this->signatureProfile($this->lab, $user);
        $this->asSystem(fn () => DB::table('user_signatures')->where('id', $id)->update(['display_name' => $name]));

        return $id;
    }

    private function choose(array $slots)
    {
        return $this->actingAs($this->lab['owner'])->putJson(route('branding.signatures.places.update'), ['slots' => array_map(fn ($s) => ['signature_id' => $s[0], 'active' => $s[1]], $slots)]);
    }

    /** @return array{0: object, 1: string} report and its PDF text */
    private function issue($approver): array
    {
        $x = $this->orderWithApprovedCbc($this->lab, $approver);
        $report = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalize($x['order'], $approver));

        return [$report, $this->pdfText($this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($report)))];
    }

    public function test_only_the_active_places_print_in_the_chosen_order_and_only_the_approver_is_stamped(): void
    {
        [$a, $b, $c] = [$this->staff($this->lab, 'Pathologist'), $this->staff($this->lab, 'Pathologist'), $this->staff($this->lab, 'Pathologist')];
        $first = $this->profile($a, 'Dr. Alpha');
        $this->enableDigitalSignature($this->lab, $b);
        $second = (string) DB::table('user_signatures')->where('user_id', $b->id)->value('id');
        $this->asSystem(fn () => DB::table('user_signatures')->where('id', $second)->update(['display_name' => 'Dr. Beta']));
        $third = $this->profile($c, 'Dr. Gamma');

        $this->choose([[$first, true], [$second, true], [$third, false]])->assertOk()->assertJsonPath('data.slots.2.active', false);
        [$report, $text] = $this->issue($b);

        $this->assertStringContainsString('Dr. Alpha', $text);
        $this->assertStringContainsString('Dr. Beta', $text);
        $this->assertStringNotContainsString('Dr. Gamma', $text);
        $this->assertStringNotContainsString('Results approved by', $text);
        $rows = DB::table('report_signers')->where('report_id', $report->id)->orderBy('sort_order')->get();
        $this->assertSame(['Dr. Alpha', 'Dr. Beta'], $rows->pluck('signer_name')->all());
        $this->assertSame(['signatory', 'approver'], $rows->pluck('role')->all());
        $this->assertFalse((bool) $rows[0]->stamped);
        $this->assertTrue((bool) $rows[1]->stamped);
    }

    public function test_a_chosen_person_with_auto_sign_is_not_stamped_on_a_report_somebody_else_approved_and_the_approver_is_named(): void
    {
        [$chosen, $approver] = [$this->staff($this->lab, 'Pathologist'), $this->staff($this->lab, 'Pathologist')];
        $this->enableDigitalSignature($this->lab, $chosen);
        $this->profile($approver, 'Dr. Approver');
        $this->choose([[(string) DB::table('user_signatures')->where('user_id', $chosen->id)->value('id'), true]])->assertOk();

        [$report, $text] = $this->issue($approver);

        $this->assertStringContainsString('Results approved by Dr. Approver.', $text);
        $this->assertStringNotContainsString('Digitally signed', $text);
        $this->assertDatabaseHas('report_signers', ['report_id' => $report->id, 'user_id' => $chosen->id, 'role' => 'signatory', 'printed' => true, 'stamped' => false, 'signature_path' => null]);
        $this->assertDatabaseHas('report_signers', ['report_id' => $report->id, 'user_id' => $approver->id, 'role' => 'approver', 'printed' => false]);
    }

    public function test_with_no_active_place_the_approver_prints_and_an_issued_report_does_not_change_later(): void
    {
        [$a, $b] = [$this->staff($this->lab, 'Pathologist'), $this->staff($this->lab, 'Pathologist')];
        $first = $this->profile($a, 'Dr. Alpha');
        $this->profile($b, 'Dr. Beta');
        $this->choose([[$first, false]])->assertOk();
        [$report, $text] = $this->issue($b);
        $this->assertStringContainsString('Dr. Beta', $text);
        $this->assertStringNotContainsString('Dr. Alpha', $text);

        $this->choose([[$first, true]])->assertOk();
        $again = $this->pdfText($this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->regenerate($report->refresh(), false)));
        $this->assertStringNotContainsString('Dr. Alpha', $again);
    }

    public function test_who_may_choose_and_what_is_refused(): void
    {
        $path = $this->staff($this->lab, 'Pathologist');
        $id = $this->profile($path, 'Dr. Alpha');
        $other = $this->createLab('Other Lab');
        $foreign = $this->signatureProfile($other, $other['owner']);

        $this->choose([[$foreign, true]])->assertStatus(422);
        $this->choose([[$id, true], [$id, true]])->assertStatus(422);
        $this->choose([[$id, true], ['x', true], ['y', true], ['z', true]])->assertStatus(422);
        $this->choose([[$id, true]])->assertOk();
        $this->actingAs($this->lab['owner'])->getJson('/settings/approval')->assertOk()->assertJsonPath('slots.0.signature_id', $id);
        $this->assertSame(1, DB::table('audit_logs')->where('company_id', $this->lab['company']->id)->whereRaw("new_values->>'action' = ?", ['report_signatories_changed'])->count());

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($path)->putJson(route('branding.signatures.places.update'), ['slots' => []])->assertForbidden();
    }
}
