<?php

/*
| Integrations (addendum 25): WhatsApp Cloud API. Included once from routes/web.php.
|  - /webhooks/whatsapp: Meta -> us. Public, no session, no CSRF (it has no cookie): protected by the X-Hub-Signature-256 HMAC (POST) and the
|    verify token (GET). Throttled per IP.
|  - /settings/integrations*: staff, permission-gated (settings.view / settings.update / reports.deliver).
*/

use App\Http\Controllers\Integrations\IntegrationsPageController;
use App\Http\Controllers\Integrations\WhatsAppController;
use App\Http\Controllers\Integrations\WhatsAppWebhookController;
use App\Http\Middleware\EnsurePasswordIsCurrent;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\Reports\StaffOnly;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::middleware('throttle:'.config('whatsapp.webhook_per_minute', 600).',1,whatsapp-webhook')
    ->withoutMiddleware([PreventRequestForgery::class, StartSession::class, ShareErrorsFromSession::class, AuthenticateSession::class, ResolveTenant::class, EnsurePasswordIsCurrent::class, HandleInertiaRequests::class, EncryptCookies::class, AddQueuedCookiesToResponse::class])
    ->group(function () {
        Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])->name('webhooks.whatsapp');
        Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])->name('webhooks.whatsapp.receive');
    });

Route::middleware(['auth', StaffOnly::class])->prefix('settings/integrations')->name('integrations.')->group(function () {
    Route::get('/', [IntegrationsPageController::class, 'index'])->middleware('permission:settings.view')->name('index');

    Route::prefix('whatsapp')->name('whatsapp.')->group(function () {
        Route::get('/', [WhatsAppController::class, 'show'])->middleware('permission:settings.view')->name('show');
        Route::put('/', [WhatsAppController::class, 'update'])->middleware('permission:settings.update')->name('update');
        Route::put('/auto-send', [WhatsAppController::class, 'updateAutoSend'])->middleware('permission:settings.update')->name('auto-send');
        Route::post('/check', [WhatsAppController::class, 'check'])->middleware(['permission:settings.update', 'throttle:12,1,whatsapp-check'])->name('check');
        Route::post('/test', [WhatsAppController::class, 'test'])->middleware(['permission:settings.update', 'throttle:10,1,whatsapp-test'])->name('test');
        Route::get('/messages', [WhatsAppController::class, 'messages'])->middleware('permission:settings.view')->name('messages');
        Route::post('/messages', [WhatsAppController::class, 'send'])->middleware(['permission:reports.deliver', 'throttle:30,1,whatsapp-send'])->name('send');
        Route::post('/messages/{message}/retry', [WhatsAppController::class, 'retry'])->whereUuid('message')->middleware('permission:reports.deliver')->name('retry');
    });

    // reception: send one report's PDF / link now, and the per-patient switch
});

Route::middleware(['auth', StaffOnly::class])->group(function () {
    Route::post('/reports/{labReport}/whatsapp', [WhatsAppController::class, 'sendReport'])->whereUuid('labReport')->middleware(['permission:reports.deliver', 'throttle:30,1,whatsapp-report'])->name('reports.whatsapp.send');
    Route::put('/patients/{patient}/whatsapp-preference', [WhatsAppController::class, 'patientPreference'])->whereUuid('patient')->middleware('permission:patients.update')->name('patients.whatsapp-preference');
});
