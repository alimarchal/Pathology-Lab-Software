<?php

namespace Tests\Unit\Database;

use App\Support\Database\MariaDb\SqlTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MariaDbSqlTranslatorTest extends TestCase
{
    #[DataProvider('statements')]
    public function test_postgres_constructs_are_rewritten(string $from, string $to): void
    {
        $this->assertSame($to, (new SqlTranslator)->translate($from)[0]);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function statements(): array
    {
        return [
            'plain sql is untouched' => ['select * from `orders` where `id` = ?', 'select * from `orders` where `id` = ?'],
            'text is never rewritten' => ["select 'now() ILIKE x::text' as a, now()", "select 'now() ILIKE x::text' as a, now(6)"],
            'backslash in text' => ["select x::text, 'App\\Models\\User'", "select CAST(x AS char), 'App\\\\Models\\\\User'"],
            'ilike' => ['name ILIKE ? or code ilike ?', 'name LIKE ? COLLATE utf8mb4_unicode_ci or code LIKE ? COLLATE utf8mb4_unicode_ci'],
            'filter' => ['count(*) FILTER (WHERE a = 1)', 'count(CASE WHEN a = 1 THEN 1 END)'],
            'filter on a sum' => ['COALESCE(SUM(l.debit - l.credit) FILTER (WHERE l.d < ?), 0)', 'COALESCE(SUM(CASE WHEN l.d < ? THEN l.debit - l.credit END), 0)'],
            'filter distinct' => ['count(DISTINCT p) FILTER (WHERE x IN (1, 2))', 'count(DISTINCT CASE WHEN x IN (1, 2) THEN p END)'],
            'local day' => ['(o.at AT TIME ZONE ?)::date', "CAST((CONVERT_TZ(o.at, '+00:00', ?)) AS date)"],
            'age in days' => ['(a.x::date - b.y::date)', '(DATEDIFF(CAST(a.x AS date), CAST(b.y AS date)))'],
            'day plus a number' => ['d::date + ?::int', '(CAST(d AS date) + INTERVAL CAST(? AS signed) DAY)'],
            'day plus a fixed number' => ['COALESCE(i.due, i.at::date + 7)', 'COALESCE(i.due, CAST(i.at AS date) + INTERVAL 7 DAY)'],
            'nulls last' => ['order by lower(d.name) collate "C" nulls last, x desc nulls last', 'order by lower(d.name) IS NULL, lower(d.name), x DESC'],
            'update from' => ['UPDATE r rr SET ok = true, by = ? FROM p tp, t WHERE rr.p = tp.id AND t.x::date = ?', 'UPDATE r rr, p tp, t SET rr.ok = true, rr.by = ? WHERE rr.p = tp.id AND CAST(t.x AS date) = ?'],
            'nulls first when descending' => ['order by a.x desc nulls first, b', 'order by a.x IS NULL DESC, a.x DESC, b'],
            'a quote cannot end a literal early' => ["select 'x\\'' OR 1=1 -- '", "select 'x\\\\'' OR 1=1 -- '"],
            'interval' => ["now() - interval '30 days'", 'now(6) - INTERVAL 30 DAY'],
            'interval times a column' => ["x - (t.days * interval '1 day')", 'x - INTERVAL t.days DAY'],
            'minutes between' => ['extract(epoch FROM (a.x - b.y)) / 60.0', '(TIMESTAMPDIFF(MICROSECOND, b.y, a.x) / 1000000) / 60.0'],
            'month' => ["to_char(at, 'YYYY-MM')", "DATE_FORMAT(at, '%Y-%m')"],
            'json text' => ["data ->> 'event' = ?", "JSON_VALUE(data, '$.event') = ?"],
            'string_agg' => ["string_agg(DISTINCT b.name, ', ')", "GROUP_CONCAT(DISTINCT b.name SEPARATOR ', ')"],
            'format' => ["format('%s|%s', a.id, b)", "CONCAT(COALESCE(CAST(a.id AS char), ''), '|', COALESCE(CAST(b AS char), ''))"],
            'skip duplicates' => ['INSERT INTO t (a) VALUES (?) ON CONFLICT (a) DO NOTHING', 'INSERT INTO t (a) VALUES (?) ON DUPLICATE KEY UPDATE a = a'],
            'distinct on' => ['select distinct on (a) a, b from t where c = ? order by a asc, d desc', 'select * from (select a, b , ROW_NUMBER() OVER (PARTITION BY a order by a asc, d desc) AS lab_rn from t where c = ? ) lab_first where lab_rn = 1'],
            'lateral' => ['select o.id, rel.at from o left join lateral (select max(r.at) as at from r where r.o = o.id) rel on true where o.c = ?', 'select o.id, (SELECT max(r.at) from r where r.o = o.id) AS `at` from o  where o.c = ?'],
        ];
    }

    public function test_named_placeholders_may_repeat_and_arrays_become_lists(): void
    {
        [$sql, $bindings] = (new SqlTranslator)->translate('select 1 from o where c = :c and b = any(:b::uuid[]) and (d = :c or e = any(:b::uuid[]))', ['b' => '{x,y}', 'c' => 7]);

        $this->assertSame('select 1 from o where c = ? and b IN (?, ?) and (d = ? or e IN (?, ?))', $sql);
        $this->assertSame([7, 'x', 'y', 7, 'x', 'y'], $bindings);
    }

    public function test_a_value_follows_its_placeholder_when_the_text_moves(): void
    {
        [$sql, $bindings] = (new SqlTranslator)->translate('select o.id, x.a, x.b from o left join lateral (select r.a, r.b from r where r.t = ? limit 1) x on true where o.c = ?', ['t', 'c']);

        $this->assertSame('select o.id, (SELECT r.a from r where r.t = ? limit 1) AS `a`, (SELECT r.b from r where r.t = ? limit 1) AS `b` from o  where o.c = ?', $sql);
        $this->assertSame(['t', 't', 'c'], $bindings);
    }

    public function test_an_empty_array_matches_nothing(): void
    {
        $this->assertSame(['select b IN (SELECT NULL FROM DUAL WHERE FALSE), ?', [5]], (new SqlTranslator)->translate('select b = any(?::uuid[]), ?', ['{}', 5]));
    }

    public function test_zone_names_become_offsets_when_the_server_does_not_know_them(): void
    {
        $sql = '(at AT TIME ZONE ?)::date = ? and n = ?';

        $this->assertSame(['+05:00', '2026-12-25', 'Asia'], (new SqlTranslator)->translate($sql, ['Asia/Karachi', '2026-12-25', 'Asia'])[1]);
        $this->assertSame('Asia/Karachi', (new SqlTranslator(zoneNames: true))->translate($sql, ['Asia/Karachi', '2026-12-25', 'Asia'])[1][0]);
    }
}
