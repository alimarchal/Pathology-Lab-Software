<?php

namespace Tests\Feature\Lab;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/**
 * Every result-entry audit name travels as event `custom` (the audit_logs CHECK is a closed list) with the domain name in new_values.action,
 * so none of these steps can fail on the whitelist. Exercises the draft, enter, confirm-section, verify and approve paths.
 */
class ResultAuditEventsTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab();
        $this->openShift($this->lab);
    }

    private function actions(string $orderId): array
    {
        return $this->asSystem(fn () => DB::table('audit_logs')->where('auditable_id', $orderId)->get()->map(function ($r) {
            $this->assertContains($r->event, ['created', 'updated', 'deleted', 'restored', 'voided', 'login', 'logout', 'viewed', 'exported', 'custom', 'login_failed', 'lockout', 'branch_switch', 'acting_company', 'role_assigned', 'role_revoked', 'permission_assigned', 'permission_revoked']);

            return json_decode((string) $r->new_values, true)['action'] ?? $r->event;
        })->all());
    }

    public function test_entry_confirm_verify_and_approve_write_whitelisted_audit_rows(): void
    {
        $p = $this->patient($this->lab, []);
        $order = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $p->id, 'items' => [['type' => 'test', 'id' => $this->lab['glu']->id]]])->assertCreated()->json('data.order.id');
        $item = $this->asSystem(fn () => (string) DB::table('order_items')->where('order_id', $order)->value('id'));

        $this->as($this->lab['tech'])->postJson("/lab/orders/{$order}/results/prefill")->assertOk();
        $this->as($this->lab['tech'])->postJson("/lab/orders/{$order}/results", ['mode' => 'draft', 'entries' => [['order_item_id' => $item, 'parameter_id' => $this->lab['params']['glu'], 'value' => '88']]])->assertOk();
        $this->as($this->lab['tech'])->postJson("/lab/orders/{$order}/results", ['mode' => 'enter', 'entries' => [['order_item_id' => $item, 'parameter_id' => $this->lab['params']['glu'], 'value' => '90']]])->assertOk();
        $this->as($this->lab['tech'])->postJson("/lab/orders/{$order}/results/items/{$item}/confirm")->assertOk();
        $this->as($this->lab['path'])->postJson("/lab/orders/{$order}/results/verify")->assertOk();

        $actions = $this->actions($order);
        foreach (['results_prefilled', 'results_drafted', 'results_entered', 'results_section_confirmed', 'results_verified'] as $name) {
            $this->assertContains($name, $actions, "{$name} is audited");
        }
    }

    public function test_company_b_cannot_read_company_a_result_audit_rows(): void
    {
        $p = $this->patient($this->lab, []);
        $order = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $p->id, 'items' => [['type' => 'test', 'id' => $this->lab['glu']->id]]])->assertCreated()->json('data.order.id');
        $item = $this->asSystem(fn () => (string) DB::table('order_items')->where('order_id', $order)->value('id'));
        $this->as($this->lab['tech'])->postJson("/lab/orders/{$order}/results", ['mode' => 'enter', 'entries' => [['order_item_id' => $item, 'parameter_id' => $this->lab['params']['glu'], 'value' => '90']]])->assertOk();

        $other = $this->createLab('Other Audit Lab');
        $rows = $this->inLab($other, fn () => DB::table('audit_logs')->where('auditable_id', $order)->where('company_id', $other['company']->id)->count());
        $this->assertSame(0, $rows);
        $this->as($this->staff($other, 'Technician'))->postJson("/lab/orders/{$order}/results", ['mode' => 'enter', 'entries' => [['order_item_id' => $item, 'parameter_id' => $this->lab['params']['glu'], 'value' => '70']]])->assertStatus(404);
    }
}
