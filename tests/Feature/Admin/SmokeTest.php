<?php

namespace Tests\Feature\Admin;

use App\Support\Admin\Masters;

class SmokeTest extends AdminTestCase
{
    public function test_every_list_endpoint_answers_for_the_owner(): void
    {
        $o = $this->owner();
        foreach (['catalog/tests', 'catalog/review-queue', 'catalog/packages', 'catalog/narrative-templates', 'catalog/workflow', 'instruments', 'instruments/messages', 'inventory/stock', 'inventory/alerts',
            'inventory/batches', 'inventory/movements', 'inventory/purchase-orders', 'qc/summary', 'qc/runs', 'dashboard', 'lookups/departments', 'lookups/tests', 'lookups/branches'] as $p) {
            $r = $this->as($o)->getJson($this->api($p));
            $this->assertSame(200, $r->status(), "$p => ".substr($r->getContent(), 0, 300));
        }
        foreach (Masters::all() as $slug => $def) {
            $r = $this->as($o)->getJson($this->api("masters/{$slug}"));
            $this->assertSame(200, $r->status(), "masters/$slug => ".substr($r->getContent(), 0, 300));
        }
    }
}
