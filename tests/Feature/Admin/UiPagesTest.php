<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/** The Inertia page shells of the back-office area: right component, permission gates, tenant isolation, role-aware dashboard, 2FA setup payload. */
class UiPagesTest extends AdminTestCase
{
    /** Browser-style request (Inertia full page) as the given user. */
    private function html(User $u): static
    {
        return $this->as($u)->withHeaders(['Accept' => 'text/html']);
    }

    public function test_owner_opens_every_back_office_page_with_the_expected_component(): void
    {
        $o = $this->owner();
        $test = $this->lab['hb'];
        $expected = [
            '/dashboard' => 'Dashboard', '/settings' => 'Admin/Settings', '/catalog' => 'Admin/Catalog/Tests', "/catalog/tests/{$test->id}" => 'Admin/Catalog/TestEditor',
            '/catalog/review' => 'Admin/Catalog/ReviewQueue', '/catalog/packages' => 'Admin/Catalog/Packages', '/catalog/narrative-templates' => 'Admin/Catalog/Narrative',
            '/catalog/workflow' => 'Admin/Catalog/Workflow', '/catalog/price-lists' => 'Admin/Catalog/PriceLists', '/masters/referrers' => 'Admin/Masters/Index',
            '/instruments' => 'Admin/Instruments/Index', '/inventory' => 'Admin/Inventory/Stock', '/inventory/purchase-orders' => 'Admin/Inventory/PurchaseOrders',
            '/inventory/batches' => 'Admin/Inventory/Batches', '/inventory/movements' => 'Admin/Inventory/Movements', '/qc' => 'Admin/Qc/Index', '/branding' => 'Admin/Branding/Designer',
            '/access/users' => 'Access/Users/Index', '/access/roles' => 'Access/Roles/Index', '/access/branches' => 'Access/Branches/Index',
            '/account/password' => 'Account/ChangePassword', '/account/two-factor' => 'Account/TwoFactor',
        ];
        foreach ($expected as $url => $component) {
            $this->html($o)->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p->component($component));
        }
    }

    public function test_pages_are_permission_gated(): void
    {
        $tech = $this->lab['tech'];
        foreach (['/catalog/workflow', '/access/users', '/access/roles', '/branding', '/inventory/purchase-orders'] as $url) {
            $this->as($tech)->get($url)->assertForbidden();
        }
        // a receptionist has no back-office JSON either
        $this->as($this->lab['reception'])->getJson($this->api('qc/summary'))->assertForbidden();
        $this->as($this->lab['reception'])->getJson($this->api('inventory/stock'))->assertForbidden();
    }

    public function test_another_companys_instrument_and_test_pages_are_not_found(): void
    {
        $other = $this->createLab('Other Lab');
        $foreign = $this->catalog($other);
        $this->as($this->owner())->get("/catalog/tests/{$foreign['hb']->id}")->assertNotFound();
        $this->as($this->owner())->get('/instruments/'.$this->uuid())->assertNotFound();
    }

    public function test_dashboard_page_carries_role_aware_stats_and_branches(): void
    {
        $this->html($this->owner())->get('/dashboard')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Dashboard')
            ->has('stats.range')->has('stats.sections')->where('stats.can.operations', true)->where('stats.can.money', true)->has('branches'));

        // a technician sees operations figures but never money
        $this->html($this->lab['tech'])->get('/dashboard')->assertOk()->assertInertia(fn (Assert $p) => $p->where('stats.can.money', false)->missing('stats.sections.revenue')->missing('stats.sections.referrers'));
    }

    public function test_two_factor_setup_flashes_secret_uri_and_qr_image(): void
    {
        $r = $this->as($this->owner())->post('/account/two-factor');
        $r->assertRedirect();
        $flash = session('two_factor');
        $this->assertNotEmpty($flash['secret']);
        $this->assertStringStartsWith('otpauth://totp/', $flash['uri']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $flash['qr']);
    }
}
