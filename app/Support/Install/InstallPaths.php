<?php

namespace App\Support\Install;

/** Where the installer keeps its files. Defaults live under storage/ and the project root; tests override them through config('install.paths.*'). */
final class InstallPaths
{
    public static function lock(): string
    {
        return config('install.paths.lock') ?: storage_path('app/installed.json');
    }

    public static function key(): string
    {
        return config('install.paths.key') ?: storage_path('app/install-key.txt');
    }

    public static function state(): string
    {
        return config('install.paths.state') ?: storage_path('app/installer-state.json');
    }

    public static function env(): string
    {
        return config('install.paths.env') ?: base_path('.env');
    }

    public static function envExample(): string
    {
        return config('install.paths.env_example') ?: base_path('.env.example');
    }

    /** public/storage: the link the web server follows to storage/app/public */
    public static function publicLink(): string
    {
        return config('install.paths.public_link') ?: public_path('storage');
    }

    public static function storagePublic(): string
    {
        return config('install.paths.storage_public') ?: storage_path('app/public');
    }
}
