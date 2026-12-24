<?php

/*
| Help inside the app: topics (JSON per language), their pictures and the printable manual. Included once from routes/web.php.
| For every signed-in member of staff; HelpController leaves out the topics about screens the person may not open.
*/

use App\Http\Controllers\HelpController;
use App\Http\Middleware\Reports\StaffOnly;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', StaffOnly::class])->prefix('help')->name('help.')->controller(HelpController::class)->group(function () {
    Route::get('/topics', 'topics')->name('topics');
    Route::get('/picture', 'picture')->name('picture');
    Route::get('/manual', 'manual')->middleware('throttle:30,1,help.manual')->name('manual');
});
