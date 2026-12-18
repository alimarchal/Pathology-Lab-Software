<?php

namespace Tests\Feature\MultiBranch;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsMultiBranchWorld;
use Tests\TestCase;

/** The sidebar badge on Transfers (addendum 23): tubes on the road TO my branch, and tubes I still have to hand over; zero once everything is received. */
class TransferBadgeTest extends TestCase
{
    use BuildsMultiBranchWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
        config(['inertia.testing.ensure_pages_exist' => false]);
    }

    private function badge($user): ?int
    {
        $items = collect($this->as($user)->withHeaders(['Accept' => 'text/html'])->get('/dashboard')->viewData('page')['props']['nav']['items']);

        return $items->firstWhere('key', 'samples')['badge'] ?? null;
    }

    public function test_badge_counts_what_waits_for_this_branch_and_clears_after_receiving(): void
    {
        $d = $this->w['A']['d'][1];
        $n = count($d['barcodes']);
        $this->assertGreaterThan(0, $n);
        $send = $this->w['A']['tech'][1];
        $recv = $this->w['A']['tech'][2];

        $this->assertSame(0, $this->badge($recv));

        $this->as($send)->postJson('/lab/transfers', ['barcodes' => $d['barcodes'], 'to_branch_id' => $this->w['A']['br'][2]->id, 'courier' => 'Rider 7', 'temperature_note' => '2-8 C', 'reason' => 'Special test'])->assertCreated();

        $this->assertSame($n, $this->badge($recv), 'the processing branch sees every tube on the road to it');
        $this->assertSame(0, $this->badge($send), 'the sender has nothing left to hand over (the manifest is already dispatched)');

        $this->as($recv)->postJson('/lab/transfers/receive', ['barcodes' => $d['barcodes']])->assertOk();
        $this->assertSame(0, $this->badge($recv), 'received tubes no longer wait');
        $this->assertNull($this->badge($this->w['A']['rec'][2]), 'a receptionist has no transfer badge on Samples');
    }

    public function test_another_company_never_counts(): void
    {
        $d = $this->w['A']['d'][1];
        $this->as($this->w['A']['tech'][1])->postJson('/lab/transfers', ['barcodes' => $d['barcodes'], 'to_branch_id' => $this->w['A']['br'][2]->id, 'reason' => 'x'])->assertCreated();

        $this->assertSame(0, $this->badge($this->w['B']['tech'][2]));
    }
}
