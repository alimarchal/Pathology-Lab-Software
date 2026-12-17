<?php

use App\Providers\AccountingServiceProvider;
use App\Providers\AiServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\WhatsAppServiceProvider;

return [
    AppServiceProvider::class,
    AiServiceProvider::class,
    AccountingServiceProvider::class,
    WhatsAppServiceProvider::class,
];
