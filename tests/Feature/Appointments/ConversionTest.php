<?php

namespace Tests\Feature\Appointments;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAppointments;
use Tests\TestCase;

class ConversionTest extends TestCase
{
    use BuildsAppointments, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootApt();
        $this->openShift($this->lab);
    }

    public function test_one_click_creates_the_order_with_tests_prefilled_and_links_back(): void
    {
        $id = $this->book($this->lab, $this->lab['reception'], ['items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['glu']->id]], 'referrer_id' => null])->assertCreated()->json('data.id');

        $r = $this->as($this->lab['reception'])->postJson("/appointments/{$id}/convert", [])->assertCreated();
        $orderId = $r->json('data.order.id');

        $this->assertTrue($r->json('data.created'));
        $this->assertSame(2, DB::table('order_items')->where('order_id', $orderId)->whereNotNull('test_id')->count());
        $this->assertSame($id, DB::table('orders')->where('id', $orderId)->value('appointment_id'));
        $row = DB::table('appointments')->where('id', $id)->first();
        $this->assertSame($orderId, $row->order_id);
        $this->assertSame('arrived', $row->status);
        $this->assertNotNull($row->converted_at);
        $this->assertSame(1, DB::table('appointment_status_history')->where('appointment_id', $id)->where('event', 'converted')->count());
        $this->assertSame('500.00', (string) DB::table('invoices')->where('order_id', $orderId)->value('total'));
    }

    public function test_second_click_returns_the_same_order_and_never_a_second_one(): void
    {
        $id = $this->book($this->lab, $this->lab['reception'])->assertCreated()->json('data.id');
        $first = $this->as($this->lab['reception'])->postJson("/appointments/{$id}/convert", [])->assertCreated()->json('data.order.id');
        $again = $this->as($this->lab['reception'])->postJson("/appointments/{$id}/convert", [])->assertOk();

        $this->assertFalse($again->json('data.created'));
        $this->assertSame($first, $again->json('data.order.id'));
        $this->assertSame(1, DB::table('orders')->where('appointment_id', $id)->count());
        $this->assertSame(1, DB::table('invoices')->count());
    }

    public function test_home_collection_details_and_the_advance_are_carried_into_the_order(): void
    {
        $route = $this->resource($this->lab, ['kind' => 'route', 'modality' => null, 'name' => 'East route', 'zone_charge' => 100, 'user_id' => $this->lab['phleb']->id, 'capacity_per_slot' => 5]);
        $id = $this->book($this->lab, $this->lab['reception'], [
            'type' => 'home_collection', 'resource_id' => $route->id, 'slot_start' => '08:00', 'address' => '12 Garden Road', 'city' => 'Lahore', 'contact_phone' => '0300-1112223', 'notes' => 'Gate code 42',
            'advance_amount' => 200, 'advance_method' => 'cash', 'advance_reference' => 'phone advance',
        ])->assertCreated()->json('data.id');

        $r = $this->as($this->lab['reception'])->postJson("/appointments/{$id}/convert", [])->assertCreated();
        $orderId = $r->json('data.order.id');

        $visit = DB::table('home_collection_visits')->where('order_id', $orderId)->first();
        $this->assertSame('12 Garden Road', $visit->address);
        $this->assertSame($this->lab['phleb']->id, $visit->phlebotomist_id);
        $this->assertSame('100.00', (string) $visit->visit_charge);
        $this->assertSame('scheduled', $visit->status);
        $this->assertSame('home_collection', DB::table('orders')->where('id', $orderId)->value('source'));
        // the advance became the first payment of the invoice
        $this->assertSame('200.00', (string) DB::table('payments')->where('invoice_id', $r->json('data.invoice.id'))->sum('amount'));
        $this->assertSame('200.00', (string) $r->json('data.invoice.balance')); // 300 + 100 charge - 200 advance
        $this->assertSame('scheduled', $visit->status);
        // a home booking stays "open" until the phlebotomist is on the road
        $this->assertSame('requested', DB::table('appointments')->where('id', $id)->value('status'));
    }

    public function test_conversion_needs_tests_orders_permission_and_the_right_branch(): void
    {
        $id = $this->book($this->lab, $this->lab['reception'], ['items' => []])->assertCreated()->json('data.id');
        $this->as($this->lab['reception'])->postJson("/appointments/{$id}/convert", [])->assertStatus(422)->assertJsonPath('reason', 'no_tests');
        $this->as($this->lab['phleb'])->postJson("/appointments/{$id}/convert", [])->assertForbidden();
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_cancelled_order_releases_the_appointment_for_a_new_order_without_repeating_the_advance(): void
    {
        $id = $this->book($this->lab, $this->lab['reception'], ['advance_amount' => 100, 'advance_method' => 'cash'])->assertCreated()->json('data.id');
        $o1 = $this->as($this->lab['reception'])->postJson("/appointments/{$id}/convert", [])->assertCreated()->json('data.order.id');
        // the counter would refund first; here the order is voided directly to test the appointment side
        DB::table('orders')->where('id', $o1)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => 'Entered wrongly']);

        $o2 = $this->as($this->lab['reception'])->postJson("/appointments/{$id}/convert", [])->assertCreated()->json('data.order.id');
        $this->assertNotSame($o1, $o2);
        $this->assertSame(2, DB::table('orders')->where('appointment_id', $id)->count());
        $this->assertSame(1, DB::table('orders')->where('appointment_id', $id)->where('status', '<>', 'cancelled')->count());
        $this->assertSame(0, (int) DB::table('payments')->join('invoices', 'invoices.id', '=', 'payments.invoice_id')->where('invoices.order_id', $o2)->count());
    }

    public function test_database_refuses_two_live_orders_for_one_appointment(): void
    {
        $id = $this->book($this->lab, $this->lab['reception'])->assertCreated()->json('data.id');
        $o1 = $this->as($this->lab['reception'])->postJson("/appointments/{$id}/convert", [])->assertCreated()->json('data.order.id');
        $other = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $this->patient($this->lab)->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id]]])->assertCreated()->json('data.order.id');

        $this->assertNotSame($o1, $other);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('orders')->where('id', $other)->update(['appointment_id' => $id]);
    }
}
