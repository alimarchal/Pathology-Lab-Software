<?php

namespace App\Services\Account;

use App\Models\Platform\UserPreference;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Personal settings stored on the server so they follow a person from device to device (the browser keeps a localStorage copy as the fast,
 * offline-first cache). Only whitelisted keys are accepted and every value is validated; anything else is dropped, never stored.
 */
class UserPreferences
{
    public const THEMES = ['light', 'dark'];

    public const LOCALES = ['en', 'ur'];

    public const PRINT_FORMATS = ['thermal', 'a5', 'a4'];

    public const MAX_VIEWS = 30;

    /** @return array{locale: ?string, theme: ?string, print_format: ?string, sidebar: array<string, bool>, saved_views: list<array<string, string>>} */
    public function get(User $user): array
    {
        $data = (array) (UserPreference::query()->where('user_id', $user->getKey())->value('data') ?? []);

        return $this->normalise($data);
    }

    /**
     * Merge the given keys into the stored row (keys not sent stay as they are).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(User $user, array $input): array
    {
        $clean = $this->validated($input);
        $row = UserPreference::query()->firstOrNew(['user_id' => $user->getKey()]);
        $row->data = array_merge($this->normalise((array) ($row->data ?? [])), $clean);
        $row->save();

        return $this->normalise($row->data);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function validated(array $input): array
    {
        $out = [];

        if (array_key_exists('locale', $input)) {
            $out['locale'] = in_array($input['locale'], self::LOCALES, true) ? $input['locale'] : $this->fail('locale');
        }

        if (array_key_exists('theme', $input)) {
            $out['theme'] = in_array($input['theme'], self::THEMES, true) ? $input['theme'] : $this->fail('theme');
        }

        if (array_key_exists('print_format', $input)) {
            $out['print_format'] = in_array($input['print_format'], self::PRINT_FORMATS, true) ? $input['print_format'] : $this->fail('print_format');
        }

        if (array_key_exists('sidebar', $input)) {
            $map = is_array($input['sidebar']) ? $input['sidebar'] : $this->fail('sidebar');
            $out['sidebar'] = [];

            foreach (array_slice($map, 0, 20, true) as $group => $open) {
                if (is_string($group) && preg_match('/^[a-z_.]{1,30}$/', $group) === 1 && is_bool($open)) {
                    $out['sidebar'][$group] = $open;
                }
            }
        }

        if (array_key_exists('saved_views', $input)) {
            $views = is_array($input['saved_views']) && count($input['saved_views']) <= self::MAX_VIEWS ? $input['saved_views'] : $this->fail('saved_views');
            $out['saved_views'] = array_values(array_map(fn ($v) => $this->view($v), $views));
        }

        return $out;
    }

    /** @return array<string, string> */
    private function view(mixed $v): array
    {
        $ok = is_array($v) && is_string($v['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{6,40}$/', $v['id']) === 1
            && is_string($v['name'] ?? null) && trim($v['name']) !== '' && mb_strlen($v['name']) <= 60
            && is_string($v['path'] ?? null) && preg_match('#^/[A-Za-z0-9/_-]{0,100}$#', $v['path']) === 1
            && (! isset($v['query']) || (is_string($v['query']) && strlen($v['query']) <= 500 && ! str_contains($v['query'], '://') && ! str_starts_with($v['query'], '//')));

        return $ok ? ['id' => $v['id'], 'name' => trim($v['name']), 'path' => $v['path'], 'query' => ltrim((string) ($v['query'] ?? ''), '?')] : $this->fail('saved_views');
    }

    /** @param array<string, mixed> $data @return array{locale: ?string, theme: ?string, print_format: ?string, sidebar: array<string, bool>, saved_views: list<array<string, string>>} */
    private function normalise(array $data): array
    {
        return [
            'locale' => in_array($data['locale'] ?? null, self::LOCALES, true) ? $data['locale'] : null,
            'theme' => in_array($data['theme'] ?? null, self::THEMES, true) ? $data['theme'] : null,
            'print_format' => in_array($data['print_format'] ?? null, self::PRINT_FORMATS, true) ? $data['print_format'] : null,
            'sidebar' => array_filter((array) ($data['sidebar'] ?? []), 'is_bool'),
            'saved_views' => array_values((array) ($data['saved_views'] ?? [])),
        ];
    }

    private function fail(string $key): never
    {
        throw ValidationException::withMessages([$key => 'This value is not allowed.']);
    }
}
