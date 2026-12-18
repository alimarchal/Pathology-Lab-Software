<?php

namespace App\Support\Install;

/**
 * The wizard's server-side progress (storage/app/installer-state.json, mode 0600): which step is open, which are done, the terms
 * acceptance, the non-secret parts of what was entered and the status of every install task. A refresh, a crash or a second browser
 * resumes from it. It NEVER holds a password, key or token: database credentials live in .env, owner passwords are used once and dropped.
 */
final class InstallerState
{
    public const STEPS = ['welcome', 'terms', 'requirements', 'database', 'install', 'company', 'branding', 'integrations', 'finish'];

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'locale' => 'en',
            'current' => 'welcome',
            'done' => [],
            'terms' => null,
            'database' => null,
            'options' => ['demo' => false, 'optimize' => null],
            'tasks' => ['infra' => [], 'provision' => [], 'finish' => []],
            'company' => null,
            'branding' => null,
            'integrations' => ['storage' => 'local', 'mail' => 'log', 'whatsapp' => 'off', 'ai' => 'off'],
            'verification' => null,
            'started_at' => now()->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function load(): array
    {
        $file = InstallPaths::state();
        $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

        return is_array($data) ? array_replace_recursive(self::defaults(), $data) : self::defaults();
    }

    /** @param array<string, mixed> $state */
    public static function save(array $state): void
    {
        $file = InstallPaths::state();
        @mkdir(dirname($file), 0775, true);
        $tmp = $file.'.'.bin2hex(random_bytes(3)).'.tmp';
        file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
        @chmod($tmp, 0600);
        rename($tmp, $file);
    }

    /**
     * Read-modify-write under an exclusive lock, so two browser tabs cannot overwrite each other.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
     * @return array<string, mixed>
     */
    public static function update(callable $mutate): array
    {
        @mkdir(dirname(InstallPaths::state()), 0775, true);
        $lock = fopen(InstallPaths::state().'.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            $state = $mutate(self::load());
            self::save($state);

            return $state;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function exists(): bool
    {
        return is_file(InstallPaths::state());
    }

    public static function isDone(string $step): bool
    {
        return in_array($step, self::load()['done'], true);
    }

    /** Marks a step done and moves "current" to the next one (never backwards past a step that is not done). */
    public static function complete(string $step): array
    {
        return self::update(function (array $s) use ($step) {
            $s['done'] = array_values(array_unique([...$s['done'], $step]));
            $i = array_search($step, self::STEPS, true);
            $next = self::STEPS[min(count(self::STEPS) - 1, (int) $i + 1)];
            if (array_search($s['current'], self::STEPS, true) <= $i) {
                $s['current'] = $next;
            }

            return $s;
        });
    }

    public static function clear(): void
    {
        @unlink(InstallPaths::state());
        @unlink(InstallPaths::state().'.lock');
    }

    /** First step that is not done: where a resume lands. */
    public static function firstOpen(array $state): string
    {
        foreach (self::STEPS as $step) {
            if ($step !== 'finish' && ! in_array($step, $state['done'], true)) {
                return $step;
            }
        }

        return 'finish';
    }

    /** True when every step before $step is done (a request for a later step is refused). */
    public static function unlocked(array $state, string $step): bool
    {
        foreach (self::STEPS as $s) {
            if ($s === $step) {
                return true;
            }
            if (! in_array($s, $state['done'], true)) {
                return false;
            }
        }

        return false;
    }
}
