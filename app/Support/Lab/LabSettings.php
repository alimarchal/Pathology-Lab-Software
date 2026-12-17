<?php

namespace App\Support\Lab;

use App\Models\Platform\Setting;

/** Company/branch setting with the stock default from config('lab.defaults') (keys there are flat, dotted names). */
final class LabSettings
{
    public static function get(string $key, mixed $fallback = null): mixed
    {
        return Setting::lookup($key, (config('lab.defaults') ?? [])[$key] ?? $fallback);
    }
}
