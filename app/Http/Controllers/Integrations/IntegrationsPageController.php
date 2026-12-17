<?php

namespace App\Http\Controllers\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Messaging\WhatsAppSetting;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Settings > Integrations page. The props carry only permission flags; data comes from the JSON API. */
class IntegrationsPageController extends Controller
{
    public function index(Request $request): Response
    {
        $u = $request->user();

        return Inertia::render('Integrations/Index', ['can' => [
            'settings.update' => $u->can('update', WhatsAppSetting::class),
            'reports.deliver' => $u->can('reports.deliver'),
        ]]);
    }
}
