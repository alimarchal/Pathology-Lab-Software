<?php

namespace Tests\Feature\Admin;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/** The short dashboard: tiles by permission, money only for whoever may see it, own company and chosen branch only, links to the lists it counts. */
class DashboardPageTest extends AdminTestCase
{
    /** @return array<string, mixed> the `stats` prop of the page as this user gets it */
    private function stats(User $user, string $query = ''): array
    {
        return $this->as($user)->withHeaders(['Accept' => 'text/html'])->get('/dashboard'.$query)->assertOk()->viewData('page')['props']['stats'];
    }

    /** @return list<string> */
    private function tileKeys(User $user): array
    {
        return array_column($this->stats($user)['tiles'], 'key');
    }

    private function tile(array $stats, string $key): ?array
    {
        return collect($stats['tiles'])->firstWhere('key', $key);
    }

    /** One order today billed at 1,000 with a payment of 400, and a summary row of the same day with its own amounts (7,000 billed, 5,000 collected). */
    private function business(array $lab, ?Branch $branch = null): void
    {
        $branch ??= $lab['branch'];
        $at = now()->toIso8601String();   // with the offset: raw inserts would otherwise be read in the database session's timezone
        $patient = $this->patient($lab);
        $item = $this->makeOrderItem($lab, $patient, $lab['hb']);
        DB::table('orders')->where('id', $item->order_id)->update(['branch_id' => $branch->id, 'ordered_at' => $at]);
        $co = $lab['company']->id;
        static $n = 0;
        $n++;
        $inv = $this->ins('invoices', ['company_id' => $co, 'branch_id' => $branch->id, 'invoice_no' => "D-INV-{$n}", 'order_id' => $item->order_id, 'patient_id' => $patient->id, 'status' => 'issued', 'issued_at' => $at, 'subtotal' => 1000, 'discount_total' => 0]);
        $this->ins('payments', ['company_id' => $co, 'branch_id' => $branch->id, 'receipt_no' => "D-R-{$n}", 'invoice_id' => $inv, 'patient_id' => $patient->id, 'method' => 'card', 'amount' => 400, 'received_at' => $at, 'received_by' => $lab['owner']->id]);
        $day = now((string) DB::table('companies')->where('id', $co)->value('timezone'))->toDateString();
        $this->ins('daily_branch_stats', ['company_id' => $co, 'branch_id' => $branch->id, 'stat_date' => $day, 'orders_count' => 1, 'net_amount' => 7000, 'collected_amount' => 5000]);
    }

    public function test_each_job_gets_its_own_few_tiles(): void
    {
        $this->assertSame(['orders_today', 'collected_today', 'reports_pending', 'dues_total', 'to_approve', 'critical_calls', 'overdue', 'appointments_today'], $this->tileKeys($this->owner()));
        $this->assertSame(['orders_today', 'to_collect', 'appointments_today', 'dues_total'], $this->tileKeys($this->lab['reception']));
        $this->assertSame(['to_receive', 'to_enter', 'critical_calls', 'overdue'], $this->tileKeys($this->lab['tech']));
        $this->assertSame(['to_verify', 'to_approve', 'critical_calls', 'issued_today'], $this->tileKeys($this->lab['path']));
        $this->assertSame(['collected_today', 'expenses_month', 'dues_total', 'open_shifts'], $this->tileKeys($this->staff($this->lab, 'Accountant')));
        $this->assertSame(['low_stock', 'expiring', 'open_pos'], $this->tileKeys($this->staff($this->lab, 'Store Keeper')));
    }

    public function test_every_tile_opens_a_screen_its_user_may_open(): void
    {
        foreach ([$this->owner(), $this->lab['reception'], $this->lab['tech'], $this->lab['path'], $this->staff($this->lab, 'Accountant'), $this->staff($this->lab, 'Phlebotomist'), $this->staff($this->lab, 'Radiologist'), $this->staff($this->lab, 'Store Keeper')] as $user) {
            foreach ($this->stats($user)['tiles'] as $tile) {
                $this->assertNotNull($tile['href'], $tile['key']);
                $status = $this->as($user)->withHeaders(['Accept' => 'text/html'])->get($tile['href'])->status();
                $this->assertSame(200, $status, "{$tile['key']} -> {$tile['href']}");
            }
        }
    }

    public function test_a_receptionist_gets_no_finance_numbers_anywhere_in_the_payload(): void
    {
        $this->business($this->lab);
        $page = $this->stats($this->lab['reception']);
        $json = $this->as($this->lab['reception'])->getJson('/admin/api/dashboard')->assertOk()->json();

        foreach ([$page, $json] as $payload) {
            $this->assertFalse($payload['can']['money']);
            $this->assertArrayNotHasKey('revenue', $payload['sections']);
            $this->assertSame(1, $payload['sections']['activity']['orders']['value'], 'orders are theirs to see');
            $text = json_encode($payload);
            foreach (['"net"', '"collected"', 'collected_today', 'billed_today', 'expenses_month', '7000.00', '5000.00', '400.00'] as $needle) {
                $this->assertStringNotContainsString($needle, $text);
            }
        }
        // what patients still owe is the front desk's own work (invoices.view)
        $this->assertSame('1000.00', $this->tile($page, 'dues_total')['value']);
    }

    public function test_money_is_sent_as_numeric_strings_to_the_owner(): void
    {
        $this->business($this->lab);
        $s = $this->stats($this->owner());

        $this->assertSame('400.00', $this->tile($s, 'collected_today')['value']);
        $this->assertSame('1000.00', $this->tile($s, 'collected_today')['hint'], 'billed today');
        $this->assertSame('7000.00', $s['sections']['revenue']['net']['value']);
        $this->assertSame('5000.00', collect($s['sections']['activity']['days'])->last()['collected']);
        $this->assertCount(30, $s['sections']['activity']['days']);
        $this->assertCount(12, $s['sections']['activity']['months']);
        $this->assertSame('7000.00', collect($s['sections']['activity']['months'])->last()['net']);
    }

    public function test_another_companys_data_never_counts(): void
    {
        $other = $this->bootLab('Other Lab');
        $this->business($other);
        $this->makeOrderItem($other, $this->patient($other), $other['hb']);

        $s = $this->stats($this->owner());
        foreach ($s['tiles'] as $tile) {
            $this->assertSame(0.0, (float) $tile['value'], $tile['key']);
        }
        $this->assertSame([], $s['lists']['orders']);
        $this->assertSame([], $s['lists']['approvals']['rows']);
        $this->assertSame(0, $s['sections']['activity']['orders']['value']);

        // asking for the other company's branch by id changes nothing
        $asked = $this->stats($this->owner(), '?branch_id='.$other['branch']->id);
        $this->assertSame(0, $this->tile($asked, 'orders_today')['value']);
        $this->assertSame([], $asked['lists']['orders']);
    }

    public function test_the_page_follows_the_chosen_branch_and_all_adds_them_up(): void
    {
        $second = $this->asSystem(fn () => Branch::factory()->create(['company_id' => $this->lab['company']->id]));
        $this->business($this->lab);
        $this->business($this->lab, $second);

        $one = $this->stats($this->owner(), '?branch_id='.$second->id);
        $this->assertSame($second->id, $one['branch_id']);
        $this->assertSame(1, $this->tile($one, 'orders_today')['value']);
        $this->assertCount(1, $one['lists']['orders']);

        $all = $this->stats($this->owner(), '?branch_id=all');
        $this->assertNull($all['branch_id']);
        $this->assertSame(2, $this->tile($all, 'orders_today')['value']);
        $this->assertCount(2, $all['lists']['orders']);

        // a user of one branch cannot widen the view
        $this->assertSame(1, $this->tile($this->stats($this->lab['reception'], '?branch_id=all'), 'orders_today')['value']);
        $this->assertSame(1, $this->tile($this->stats($this->lab['reception'], '?branch_id='.$second->id), 'orders_today')['value']);
    }

    public function test_lists_are_short_and_follow_the_permission(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $item = $this->makeOrderItem($this->lab, $this->patient($this->lab), $this->lab['hb']);
            DB::table('order_items')->where('id', $item->id)->update(['status' => 'verified']);
        }

        $path = $this->stats($this->lab['path'])['lists'];
        $this->assertCount(6, $path['orders']);
        $this->assertSame('to_approve', $path['approvals']['stage']);
        $this->assertCount(6, $path['approvals']['rows']);
        $this->assertSame(8, $this->tile($this->stats($this->lab['path']), 'to_approve')['value']);

        $this->assertArrayNotHasKey('approvals', $this->stats($this->lab['reception'])['lists']);
        $this->assertSame([], $this->stats($this->staff($this->lab, 'Store Keeper'))['lists']);
    }

    public function test_setup_warnings_reach_only_people_who_can_act_on_them(): void
    {
        $page = fn (User $u) => $this->as($u)->withHeaders(['Accept' => 'text/html'])->get('/dashboard')->assertOk();
        $page($this->lab['reception'])->assertInertia(fn (Assert $p) => $p->where('missing_prices', null)->where('clinical_signoff', null)->where('range_coverage', null));
        $page($this->lab['path'])->assertInertia(fn (Assert $p) => $p->where('missing_prices', null)->has('clinical_signoff.unreviewed_ranges'));
        $page($this->owner())->assertInertia(fn (Assert $p) => $p->whereNot('missing_prices', null)->has('range_coverage.needed'));
    }
}
