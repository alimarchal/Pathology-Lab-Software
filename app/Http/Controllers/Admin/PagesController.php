<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Catalog\Test;
use App\Models\Inventory\Instrument;
use App\Services\Access\EffectivePermissions;
use App\Support\Access\SettingsHub;
use App\Support\Admin\Masters;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Back-office Inertia pages. Props stay tiny (ids, slugs, permission flags); lists and editors fetch /admin/api/* themselves. */
class PagesController extends Controller
{
    /** @param list<string> $perms */
    private function flags(Request $request, array $perms): array
    {
        $u = $request->user();

        // the catalog pages ask for results.approve to show "sign off this range": a clinical decision, so the lab's "whoever verifies may approve" does not count
        return collect($perms)->mapWithKeys(fn (string $p) => [$p => $p === 'results.approve' ? $u->isPathologistApprover() : $u->can($p)])->all();
    }

    private function page(Request $request, string $component, array $props = [], array $perms = []): Response
    {
        return Inertia::render($component, $props + ['can' => $this->flags($request, $perms)]);
    }

    /** The Settings hub: cards grouped by purpose, built from the same list as the sidebar entry (App\Support\Access\SettingsHub). */
    public function settings(Request $request): Response
    {
        $groups = SettingsHub::for(app(EffectivePermissions::class)->names($request->user()));
        abort_if($groups === [], 403);

        return $this->page($request, 'Admin/Settings', ['groups' => array_map(fn (array $g) => ['key' => $g['key'], 'items' => array_map(fn (array $i) => ['key' => $i['key'], 'href' => $i['href']], $g['items'])], $groups)]);
    }

    public function tests(Request $request): Response
    {
        return $this->page($request, 'Admin/Catalog/Tests', [], ['tests.create', 'tests.update', 'tests.delete', 'results.approve']);
    }

    public function test(Request $request, string $test): Response
    {
        Test::query()->findOrFail($test);   // tenant scope: another company's test is a 404, not an empty shell

        return $this->page($request, 'Admin/Catalog/TestEditor', ['testId' => $test], ['tests.update', 'tests.delete', 'price_lists.manage', 'results.approve']);
    }

    public function review(Request $request): Response
    {
        return $this->page($request, 'Admin/Catalog/ReviewQueue', [], ['tests.update', 'results.approve']);
    }

    public function packages(Request $request): Response
    {
        return $this->page($request, 'Admin/Catalog/Packages', [], ['packages.create', 'packages.update', 'packages.delete']);
    }

    public function narrative(Request $request): Response
    {
        return $this->page($request, 'Admin/Catalog/Narrative', [], ['narrative_templates.manage']);
    }

    public function workflow(Request $request): Response
    {
        return $this->page($request, 'Admin/Catalog/Workflow');
    }

    public function priceLists(Request $request): Response
    {
        return $this->page($request, 'Admin/Catalog/PriceLists', [], ['price_lists.manage']);
    }

    public function masters(Request $request): Response
    {
        $u = $request->user();
        $list = collect(Masters::all())->filter(fn ($d, $slug) => ! in_array($slug, ['suppliers', 'items', 'qc-materials', 'price-lists'], true) && $u->can($d->perms['view']))->keys()->values()->all();

        return $this->page($request, 'Admin/Masters/Index', ['masters' => $list, 'initial' => $list[0] ?? null]);
    }

    public function master(Request $request, string $master): Response
    {
        $def = Masters::get($master);
        abort_unless($request->user()->can($def->perms['view']), 403);
        $u = $request->user();
        $list = collect(Masters::all())->filter(fn ($d, $slug) => ! in_array($slug, ['suppliers', 'items', 'qc-materials', 'price-lists'], true) && $u->can($d->perms['view']))->keys()->values()->all();

        return $this->page($request, 'Admin/Masters/Index', ['masters' => $list, 'initial' => $master], [$def->perms['create'], $def->perms['update'], $def->perms['delete']]);
    }

    public function instruments(Request $request): Response
    {
        return $this->page($request, 'Admin/Instruments/Index', [], ['instruments.manage', 'analyzer.view']);
    }

    public function instrument(Request $request, string $instrument): Response
    {
        Instrument::allBranches()->whereIn('branch_id', app(CurrentTenant::class)->accessibleBranchIds())->findOrFail($instrument);

        return $this->page($request, 'Admin/Instruments/Show', ['instrumentId' => $instrument], ['instruments.manage', 'instruments.maintain']);
    }

    public function inventory(Request $request): Response
    {
        return $this->page($request, 'Admin/Inventory/Stock', [], ['items.create', 'items.update', 'suppliers.view', 'suppliers.create', 'suppliers.update', 'stock.adjust', 'stock.issue', 'purchase_orders.view']);
    }

    /** Suppliers: the third tab of the inventory screen, with its own address so the sidebar can point straight at it. */
    public function suppliers(Request $request): Response
    {
        return $this->page($request, 'Admin/Inventory/Stock', ['tab' => 'suppliers'], ['items.create', 'items.update', 'suppliers.view', 'suppliers.create', 'suppliers.update', 'stock.adjust', 'stock.issue', 'purchase_orders.view']);
    }

    public function purchaseOrders(Request $request): Response
    {
        return $this->page($request, 'Admin/Inventory/PurchaseOrders', [], ['purchase_orders.create', 'purchase_orders.approve', 'purchase_orders.receive']);
    }

    public function batches(Request $request): Response
    {
        return $this->page($request, 'Admin/Inventory/Batches', [], ['stock.adjust', 'stock.issue']);
    }

    public function movements(Request $request): Response
    {
        return $this->page($request, 'Admin/Inventory/Movements');
    }

    public function qc(Request $request): Response
    {
        return $this->page($request, 'Admin/Qc/Index', [], ['qc.run', 'qc.approve']);
    }

    public function branding(Request $request): Response
    {
        return $this->page($request, 'Admin/Branding/Designer', [], ['branding.manage', 'signatures.manage', 'reports.print']);
    }
}
