<?php

namespace App\Support\Lab;

use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Days as the lab lives them: a list filtered from "25 Dec" starts at midnight in the lab's own time zone, not at midnight UTC. */
final class LabDay
{
    /** @var array<string, string> */
    private static array $zones = [];

    public static function zone(): string
    {
        $company = app(CurrentTenant::class)->companyId();

        return $company === null ? (string) config('app.timezone') : self::$zones[$company] ??= (string) (DB::table('companies')->where('id', $company)->value('timezone') ?: config('app.timezone'));
    }

    public static function today(): string
    {
        return CarbonImmutable::now(self::zone())->toDateString();
    }

    /** First moment of the day; a value that already carries a time is taken as it is. */
    public static function start(string $value): CarbonImmutable
    {
        return self::parse($value);
    }

    /** First moment AFTER the day, for "until and including" filters: use with `<`. */
    public static function after(string $value): CarbonImmutable
    {
        return self::parse($value, true);
    }

    /** Forget the zones (a company changed its own, or a test made a new one). */
    public static function flush(): void
    {
        self::$zones = [];
    }

    private static function parse(string $value, bool $next = false): CarbonImmutable
    {
        $day = CarbonImmutable::parse($value, self::zone());

        return ($next ? $day->addDay()->startOfDay() : (strlen($value) <= 10 ? $day->startOfDay() : $day))->utc();
    }
}
