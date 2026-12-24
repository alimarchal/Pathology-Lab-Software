<?php

namespace Tests\Feature\Access;

use App\Http\Middleware\HandleInertiaRequests;
use Inertia\Testing\AssertableInertia as Assert;

/** A page opened directly that is missing or closed shows the app's own error page, with the right status; JSON and Inertia visits are untouched. */
class ErrorPageTest extends AccessTestCase
{
    public function test_direct_visits_get_the_app_error_page(): void
    {
        $this->get('/no-such-page')->assertNotFound()->assertInertia(fn (Assert $p) => $p->component('Errors/Error', true)->where('status', 404)->where('bare', true));

        $lab = $this->createLab('Error Lab');
        $this->signIn($this->staff($lab, 'Receptionist'))->get('/settings/general')->assertForbidden()->assertInertia(fn (Assert $p) => $p->component('Errors/Error', true)->where('status', 403)->where('bare', false)->has('nav'));
    }

    public function test_json_and_inertia_visits_keep_their_own_answer(): void
    {
        $lab = $this->createLab('Error Lab');
        $user = $this->signIn($this->staff($lab, 'Receptionist'));
        $user->getJson('/settings/general')->assertForbidden()->assertJsonMissingPath('component');
        $user->getJson('/no-such-page')->assertNotFound()->assertJsonMissingPath('component');
        $this->assertNull($user->get('/settings/general', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])->assertForbidden()->headers->get('X-Inertia'));
    }
}
