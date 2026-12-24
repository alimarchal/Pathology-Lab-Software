<?php

namespace Tests\Feature\Admin;

use App\Models\Branch;
use App\Models\Platform\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/** The short dashboard: tiles and work by permission, money only for whoever may see it, own company and chosen branch only, links to the lists it counts. */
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
        $this->assertSame(['orders_today', 'collected_today', 'dues_total', 'appointments_today'], $this->tileKeys($this->owner()));
        $this->assertSame(['orders_today', 'to_collect', 'appointments_today', 'dues_total'], $this->tileKeys($this->lab['reception']));
        $this->assertSame(['to_receive', 'to_enter', 'critical_calls', 'overdue'], $this->tileKeys($this->lab['tech']));
        $this->assertSame(['to_verify', 'to_approve', 'critical_calls', 'issued_today'], $this->tileKeys($this->lab['path']));
        $this->assertSame(['collected_today', 'expenses_month', 'dues_total', 'open_shifts'], $this->tileKeys($this->staff($this->lab, 'Accountant')));
        $this->assertSame(['low_stock', 'expiring', 'open_pos'], $this->tileKeys($this->staff($this->lab, 'Store Keeper')));
    }

    public function test_the_work_list_holds_the_permitted_stages_that_are_not_a_tile(): void
    {
        $work = fn (User $u) => array_column($this->stats($u)['work'], 'key');

        $this->assertSame(['critical_calls', 'overdue', 'to_collect', 'to_receive', 'to_enter', 'to_verify', 'to_approve'], $work($this->owner()));
        $this->assertSame(['to_receive'], $work($this->lab['reception']));
        $this->assertSame(['to_collect'], $work($this->lab['tech']));
        $this->assertSame(['overdue', 'to_collect', 'to_receive', 'to_enter'], $work($this->lab['path']));
        $this->assertSame([], $work($this->staff($this->lab, 'Store Keeper')));

        foreach ([$this->owner(), $this->lab['reception'], $this->lab['tech'], $this->lab['path'], $this->staff($this->lab, 'Accountant'), $this->staff($this->lab, 'Store Keeper')] as $user) {
            $s = $this->stats($user);
            $keys = array_column([...$s['tiles'], ...$s['work'], ...$s['attention']], 'key');
            $this->assertSame(array_unique($keys), $keys, 'no number is sent twice');
            $this->assertLessThanOrEqual(4, count($s['tiles']));
        }
    }

    public function test_the_number_equals_the_length_of_the_list_it_opens(): void
    {
        $co = $this->lab['company']->id;
        $type = DB::table('sample_types')->where('company_id', $co)->value('id');
        $n = 0;
        // 1 pending, 1 collected, 2 resulted, 3 verified, 1 approved line
        foreach (['pending', 'sample_collected', 'resulted', 'resulted', 'verified', 'verified', 'verified', 'approved'] as $status) {
            $item = $this->makeOrderItem($this->lab, $this->patient($this->lab), $this->lab['hb']);
            DB::table('order_items')->where('id', $item->id)->update(['status' => $status, 'tat_due_at' => $n % 2 === 0 ? now()->subHour() : now()->addHour()]);
            if ($n < 5 && $type !== null) {
                $this->ins('samples', ['company_id' => $co, 'branch_id' => $this->lab['branch']->id, 'order_id' => $item->order_id, 'sample_type_id' => $type, 'barcode' => 'DASH-'.$n, 'status' => $n < 2 ? 'pending' : 'collected', 'collected_at' => $n < 2 ? null : now()]);
            }
            $n++;
        }

        $s = $this->stats($this->owner());
        $rows = collect([...$s['tiles'], ...$s['work']])->keyBy('key');
        $this->assertSame([2, 2, 3], [$rows['to_enter']['value'], $rows['to_verify']['value'], $rows['to_approve']['value']]);
        $this->assertSame(4, $rows['overdue']['value']);
        $this->assertSame(8, $rows['orders_today']['hint'], 'patients today');

        $this->assertNumbersMatchLists($this->owner(), $s);

        // with "sample must be collected first" an uncollected test is not waiting for a result
        $this->inLab($this->lab, fn () => Setting::put('results', 'results.require_sample_collected', true));
        $s = $this->stats($this->owner());
        $this->assertSame(1, collect($s['work'])->firstWhere('key', 'to_enter')['value']);
        $this->assertNumbersMatchLists($this->owner(), $s);
        $this->assertCount(1, $this->stats($this->lab['tech'])['lists']['queue']['rows']);
    }

    public function test_a_tube_sent_here_from_another_branch_counts_in_the_work_of_this_branch(): void
    {
        $co = $this->lab['company']->id;
        $second = $this->asSystem(fn () => Branch::factory()->create(['company_id' => $co]));
        $item = $this->makeOrderItem($this->lab, $this->patient($this->lab), $this->lab['hb']);
        DB::table('orders')->where('id', $item->order_id)->update(['branch_id' => $second->id]);
        DB::table('order_items')->where('id', $item->id)->update(['status' => 'sample_collected', 'tat_due_at' => now()->subHour()]);
        $type = DB::table('sample_types')->where('company_id', $co)->value('id');
        $sample = $this->ins('samples', ['company_id' => $co, 'branch_id' => $second->id, 'order_id' => $item->order_id, 'sample_type_id' => $type, 'barcode' => 'DASH-T', 'status' => 'collected', 'collected_at' => now()]);
        $this->ins('sample_order_items', ['company_id' => $co, 'sample_id' => $sample, 'order_item_id' => $item->id]);

        $tech = $this->lab['tech'];
        $this->assertSame([0, 0, 0], array_map(fn ($k) => $this->tile($this->stats($tech), $k)['value'], ['to_receive', 'to_enter', 'overdue']), 'not ours before it is sent');

        $this->ins('sample_transfers', ['company_id' => $co, 'sample_id' => $sample, 'from_branch_id' => $second->id, 'to_branch_id' => $this->lab['branch']->id, 'status' => 'in_transit', 'manifest_no' => 'DASH-M',
            'requested_by' => $tech->id, 'requested_at' => now(), 'dispatched_by' => $tech->id, 'dispatched_at' => now()]);
        $s = $this->stats($tech);
        $this->assertSame([1, 1, 1], array_map(fn ($k) => $this->tile($s, $k)['value'], ['to_receive', 'to_enter', 'overdue']));
        $this->assertSame($item->id, $s['lists']['queue']['rows'][0]['id']);
        $this->assertNumbersMatchLists($tech, $s);
    }

    /** Asks each work list with the filter of its link (some screens load their rows afterwards, from the address on the right). */
    private function assertNumbersMatchLists(User $user, array $stats): void
    {
        $data = ['/worklist' => ['/lab/worklist', 'items'], '/approvals/queue' => ['/lab/worklist', 'items'], '/samples' => ['/lab/samples', 'samples'], '/lab/results' => ['/lab/results', 'results']];
        $checked = 0;
        foreach ([...$stats['tiles'], ...$stats['work']] as $row) {
            [$path, $query] = explode('?', $row['href']);
            if (! isset($data[$path])) {
                continue;
            }
            [$url, $prop] = $data[$path];
            $list = $this->as($user)->getJson("{$url}?{$query}")->assertOk()->json($prop);
            $this->assertSame($row['value'], $list['total'] ?? $list['meta']['total'], $row['key']);
            $checked++;
        }
        $this->assertGreaterThanOrEqual(5, $checked);
    }

    public function test_a_technician_gets_the_results_to_enter_most_urgent_first(): void
    {
        foreach ([5, 1, 3] as $hours) {
            $item = $this->makeOrderItem($this->lab, $this->patient($this->lab), $this->lab['hb']);
            DB::table('order_items')->where('id', $item->id)->update(['status' => 'sample_collected', 'tat_due_at' => now()->addHours($hours)]);
        }

        $s = $this->stats($this->lab['tech']);
        $this->assertSame('to_enter', $s['lists']['queue']['stage']);
        $this->assertSame($this->tile($s, 'to_enter')['value'], count($s['lists']['queue']['rows']));
        $due = array_column($s['lists']['queue']['rows'], 'due_at');
        $this->assertSame(collect($due)->sort()->values()->all(), $due);
    }

    public function test_every_number_opens_a_screen_its_user_may_open(): void
    {
        foreach ([$this->owner(), $this->lab['reception'], $this->lab['tech'], $this->lab['path'], $this->staff($this->lab, 'Accountant'), $this->staff($this->lab, 'Phlebotomist'), $this->staff($this->lab, 'Radiologist'), $this->staff($this->lab, 'Store Keeper')] as $user) {
            $s = $this->stats($user);
            foreach ([...$s['tiles'], ...$s['work']] as $tile) {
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
        foreach ([...$s['tiles'], ...$s['work']] as $tile) {
            $this->assertSame(0.0, (float) $tile['value'], $tile['key']);
        }
        $this->assertSame([], $s['lists']['orders']);
        $this->assertSame([], $s['lists']['queue']['rows']);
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
        $this->assertCount(5, $path['orders']);
        $this->assertSame('to_approve', $path['queue']['stage']);
        $this->assertCount(5, $path['queue']['rows']);
        $this->assertSame(8, $this->tile($this->stats($this->lab['path']), 'to_approve')['value']);

        $this->assertArrayNotHasKey('queue', $this->stats($this->lab['reception'])['lists']);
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
