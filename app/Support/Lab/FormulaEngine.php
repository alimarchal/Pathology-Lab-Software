<?php

namespace App\Support\Lab;

/**
 * Safe arithmetic engine for calculated parameters. Grammar (nothing else is accepted, there is NO eval):
 *
 *   expr    := term (('+' | '-') term)*
 *   term    := unary (('*' | '/') unary)*
 *   unary   := ('-' | '+') unary | primary
 *   primary := NUMBER | '[' CODE ']' | FUNC '(' expr (',' expr)* ')' | '(' expr ')'
 *   FUNC    := round | min | max | sqrt   (sqrt of a negative number is "no result", never NAN)
 *
 * `[CODE]` placeholders name sibling parameters of the same test (letters, digits, `_`, `-`, `.`). Evaluation returns null (= "no result")
 * when any referenced input is blank / non-numeric, on division by zero, or when the result is not a finite number.
 * Parsing is bounded (length, tokens, nesting) so a hostile formula cannot exhaust CPU or stack.
 */
final class FormulaEngine
{
    private const MAX_LENGTH = 500;

    private const MAX_TOKENS = 200;

    private const MAX_DEPTH = 24;

    private const FUNCTIONS = ['round' => [1, 2], 'min' => [1, 8], 'max' => [1, 8], 'sqrt' => [1, 1]];

    /** @var array<string, array> */
    private array $cache = [];

    /** Placeholder codes used by a formula, in order of appearance (throws FormulaException when the formula is invalid). */
    public function placeholders(string $formula): array
    {
        $codes = [];
        $this->collect($this->ast($formula), $codes);

        return array_values(array_unique($codes));
    }

    public function validate(string $formula): void
    {
        $this->ast($formula);
    }

    /**
     * @param  array<string, float|int|string|null>  $values  code => value (case-insensitive code match)
     */
    public function evaluate(string $formula, array $values): ?float
    {
        $map = [];
        foreach ($values as $code => $value) {
            $map[mb_strtolower((string) $code)] = $value;
        }

        $result = $this->run($this->ast($formula), $map);

        return $result === null || ! is_finite($result) ? null : $result;
    }

    /** @return array{0: string, 1: mixed} */
    private function ast(string $formula): array
    {
        if (isset($this->cache[$formula])) {
            return $this->cache[$formula];
        }
        if ($formula === '' || strlen($formula) > self::MAX_LENGTH) {
            throw new FormulaException('Formula is empty or too long.');
        }

        $tokens = $this->tokenize($formula);
        $pos = 0;
        $ast = $this->parseExpr($tokens, $pos, 0);
        if ($pos !== count($tokens)) {
            throw new FormulaException('Unexpected token in formula.');
        }

        return $this->cache[$formula] = $ast;
    }

    /** @return list<array{0: string, 1: string}> */
    private function tokenize(string $s): array
    {
        $tokens = [];
        $i = 0;
        $n = strlen($s);

        while ($i < $n) {
            $c = $s[$i];
            if (ctype_space($c)) {
                $i++;

                continue;
            }
            if (count($tokens) >= self::MAX_TOKENS) {
                throw new FormulaException('Formula is too complex.');
            }
            if (ctype_digit($c) || ($c === '.' && $i + 1 < $n && ctype_digit($s[$i + 1]))) {
                if (! preg_match('/\G(?:\d+(?:\.\d+)?|\.\d+)/', $s, $m, 0, $i)) {
                    throw new FormulaException('Bad number.');
                }
                $tokens[] = ['num', $m[0]];
                $i += strlen($m[0]);
            } elseif ($c === '[') {
                if (! preg_match('/\G\[([A-Za-z0-9_.\-]{1,40})\]/', $s, $m, 0, $i)) {
                    throw new FormulaException('Bad parameter placeholder.');
                }
                $tokens[] = ['ref', $m[1]];
                $i += strlen($m[0]);
            } elseif (ctype_alpha($c)) {
                preg_match('/\G[A-Za-z]+/', $s, $m, 0, $i);
                $name = strtolower($m[0]);
                if (! isset(self::FUNCTIONS[$name])) {
                    throw new FormulaException("Unknown function [{$m[0]}].");
                }
                $tokens[] = ['fn', $name];
                $i += strlen($m[0]);
            } elseif (str_contains('+-*/(),', $c)) {
                $tokens[] = ['op', $c];
                $i++;
            } else {
                throw new FormulaException('Illegal character in formula.');
            }
        }

        return $tokens;
    }

    private function parseExpr(array $t, int &$p, int $depth): array
    {
        $this->guard($depth);
        $left = $this->parseTerm($t, $p, $depth);
        while (isset($t[$p]) && $t[$p][0] === 'op' && ($t[$p][1] === '+' || $t[$p][1] === '-')) {
            $op = $t[$p++][1];
            $left = ['bin', $op, $left, $this->parseTerm($t, $p, $depth)];
        }

        return $left;
    }

    private function parseTerm(array $t, int &$p, int $depth): array
    {
        $left = $this->parseUnary($t, $p, $depth);
        while (isset($t[$p]) && $t[$p][0] === 'op' && ($t[$p][1] === '*' || $t[$p][1] === '/')) {
            $op = $t[$p++][1];
            $left = ['bin', $op, $left, $this->parseUnary($t, $p, $depth)];
        }

        return $left;
    }

    private function parseUnary(array $t, int &$p, int $depth): array
    {
        $this->guard($depth);
        if (isset($t[$p]) && $t[$p][0] === 'op' && ($t[$p][1] === '-' || $t[$p][1] === '+')) {
            $op = $t[$p++][1];
            $inner = $this->parseUnary($t, $p, $depth + 1);

            return $op === '-' ? ['neg', $inner] : $inner;
        }

        return $this->parsePrimary($t, $p, $depth);
    }

    private function parsePrimary(array $t, int &$p, int $depth): array
    {
        if (! isset($t[$p])) {
            throw new FormulaException('Formula ended unexpectedly.');
        }
        [$type, $val] = $t[$p++];

        if ($type === 'num') {
            return ['num', (float) $val];
        }
        if ($type === 'ref') {
            return ['ref', mb_strtolower($val)];
        }
        if ($type === 'fn') {
            $this->expect($t, $p, '(');
            $args = [$this->parseExpr($t, $p, $depth + 1)];
            while (isset($t[$p]) && $t[$p] === ['op', ',']) {
                $p++;
                $args[] = $this->parseExpr($t, $p, $depth + 1);
            }
            $this->expect($t, $p, ')');
            [$min, $max] = self::FUNCTIONS[$val];
            if (count($args) < $min || count($args) > $max) {
                throw new FormulaException("Wrong number of arguments for {$val}().");
            }

            return ['fn', $val, $args];
        }
        if ($type === 'op' && $val === '(') {
            $inner = $this->parseExpr($t, $p, $depth + 1);
            $this->expect($t, $p, ')');

            return $inner;
        }

        throw new FormulaException('Unexpected token in formula.');
    }

    private function expect(array $t, int &$p, string $op): void
    {
        if (! isset($t[$p]) || $t[$p] !== ['op', $op]) {
            throw new FormulaException("Expected '{$op}'.");
        }
        $p++;
    }

    private function guard(int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new FormulaException('Formula is nested too deeply.');
        }
    }

    private function collect(array $node, array &$codes): void
    {
        match ($node[0]) {
            'ref' => $codes[] = $node[1],
            'neg' => $this->collect($node[1], $codes),
            'bin' => [$this->collect($node[2], $codes), $this->collect($node[3], $codes)],
            'fn' => (function () use ($node, &$codes): void {
                foreach ($node[2] as $arg) {
                    $this->collect($arg, $codes);
                }
            })(),
            default => null,
        };
    }

    private function run(array $node, array $values): ?float
    {
        switch ($node[0]) {
            case 'num':
                return $node[1];
            case 'ref':
                $v = $values[$node[1]] ?? null;
                if ($v === null || $v === '' || ! is_numeric($v)) {
                    return null;
                }

                return (float) $v;
            case 'neg':
                $v = $this->run($node[1], $values);

                return $v === null ? null : -$v;
            case 'bin':
                $a = $this->run($node[2], $values);
                $b = $this->run($node[3], $values);
                if ($a === null || $b === null) {
                    return null;
                }

                return match ($node[1]) {
                    '+' => $a + $b,
                    '-' => $a - $b,
                    '*' => $a * $b,
                    '/' => $b == 0.0 ? null : $a / $b,
                };
            case 'fn':
                $args = [];
                foreach ($node[2] as $arg) {
                    $v = $this->run($arg, $values);
                    if ($v === null) {
                        return null;
                    }
                    $args[] = $v;
                }

                return match ($node[1]) {
                    'min' => min($args),
                    'max' => max($args),
                    'round' => round($args[0], (int) max(0, min(6, $args[1] ?? 0))),
                    'sqrt' => $args[0] < 0.0 ? null : sqrt($args[0]),
                };
        }

        return null;
    }
}
