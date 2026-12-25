<?php

namespace App\Support\Database\MariaDb;

/** Turns an expression as PostgreSQL's catalog prints it (checks, defaults, generated columns, index predicates) into MariaDB. */
final class Expression
{
    public static function translate(string $sql): string
    {
        // literals first, so nothing below can touch their content
        $literals = [];
        $sql = preg_replace_callback("/'((?:[^']|'')*)'/", function ($m) use (&$literals) {
            $literals[] = "'".str_replace('\\', '\\\\', $m[1])."'";

            return '§'.(count($literals) - 1).'§';
        }, $sql);

        $sql = preg_replace('/::(character varying|text|bpchar|numeric|uuid|jsonb|json|integer|smallint|bigint|date|boolean)(\(\d+(,\d+)?\))?(\[\])?/', '', $sql);
        $list = '\(*ARRAY\[([^\]]*)\]\)*';
        $sql = preg_replace_callback("/(=|<>) (ANY|ALL) \({$list}/", function ($m) {
            // keep the closing brackets that belong to the surrounding expression
            $open = substr_count($m[0], '(') - 0;
            $close = substr_count($m[0], ')') - substr_count($m[3], ')') + substr_count($m[3], '(');
            $items = preg_replace('/\((§\d+§)\)/', '$1', $m[3]);

            return ($m[1] === '=' ? 'IN' : 'NOT IN')." ({$items})".str_repeat(')', max(0, $close - $open));
        }, $sql);
        $sql = preg_replace_callback('/num_nonnulls\(([^)]*)\)/', fn ($m) => '('.implode(' + ', array_map(fn ($c) => '('.trim($c).' IS NOT NULL)', explode(',', $m[1]))).')', $sql);
        $sql = preg_replace(
            ['/\bbtrim\(/', '/\blength\(/', '/jsonb_typeof\(([a-z_]+)\)/', '/\bjsonb_array_length\(/', '/ ~ /', '/ !~ /', '/"([a-z_]+)"/', '/\(CURRENT_DATE \+ 1\)/', '/\(\((\(?[a-z_]+\)?)\) IS DISTINCT FROM (§\d+§)\)/', '/\(\(?([a-z_]+)\)? IS DISTINCT FROM (§\d+§)\)/'],
            ['trim(', 'char_length(', 'lower(json_type($1))', 'json_length(', ' REGEXP ', ' NOT REGEXP ', '`$1`', '(current_date + INTERVAL 1 DAY)', '(NOT ($1 <=> $2))', '(NOT ($1 <=> $2))'],
            $sql,
        );
        // `$` also matches before a final line break in MariaDB
        $sql = preg_replace_callback('/REGEXP §(\d+)§/', function ($m) use (&$literals) {
            $literals[(int) $m[1]] = preg_replace("/\\$'$/", '\\\\\\\\z\'', $literals[(int) $m[1]]);

            return $m[0];
        }, $sql);
        $sql = preg_replace_callback('/([a-z_]+) <> §(\d+)§/', fn ($m) => $literals[(int) $m[2]] === "'{}'" ? "json_length({$m[1]}) > 0" : $m[0], $sql);
        foreach (['key', 'condition', 'method', 'read', 'range', 'lines', 'position', 'rank'] as $reserved) {
            $sql = preg_replace("/(?<![`a-z_]){$reserved}(?![`a-z_(])/", "`{$reserved}`", $sql);
        }

        return preg_replace_callback('/§(\d+)§/', fn ($m) => $literals[(int) $m[1]], $sql);
    }
}
