<?php

namespace Tests\Unit\Lab;

use App\Support\Lab\FormulaEngine;
use App\Support\Lab\FormulaException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FormulaEngineTest extends TestCase
{
    private FormulaEngine $f;

    protected function setUp(): void
    {
        $this->f = new FormulaEngine;
    }

    public function test_arithmetic_precedence_parentheses_and_unary(): void
    {
        $this->assertSame(14.0, $this->f->evaluate('2 + 3 * 4', []));
        $this->assertSame(20.0, $this->f->evaluate('(2 + 3) * 4', []));
        $this->assertSame(-5.0, $this->f->evaluate('-(2 + 3)', []));
        $this->assertSame(2.5, $this->f->evaluate('10 / 4', []));
        $this->assertSame(7.0, $this->f->evaluate('1 - -6', []));
    }

    public function test_placeholders_use_the_catalog_syntax_and_are_case_insensitive(): void
    {
        $this->assertSame(['tc', 'hdl', 'tg'], $this->f->placeholders('[TC] - [HDL] - [TG]/5 + [HDL]'));
        $this->assertSame(100.0, $this->f->evaluate('[tc] - [HDL] - [TG]/5', ['TC' => 200, 'HDL' => 50, 'TG' => 250]));
    }

    public function test_functions_round_min_max(): void
    {
        $this->assertSame(3.14, $this->f->evaluate('round(3.14159, 2)', []));
        $this->assertSame(3.0, $this->f->evaluate('round(2.5)', []));
        $this->assertSame(1.0, $this->f->evaluate('min(3, 1, 2)', []));
        $this->assertSame(9.0, $this->f->evaluate('max([A], 9)', ['A' => 4]));
    }

    public function test_blank_or_non_numeric_input_gives_no_result_not_zero(): void
    {
        $this->assertNull($this->f->evaluate('[A] + [B]', ['A' => 1]));
        $this->assertNull($this->f->evaluate('[A] + [B]', ['A' => 1, 'B' => '']));
        $this->assertNull($this->f->evaluate('[A] + [B]', ['A' => 1, 'B' => 'abc']));
        $this->assertNull($this->f->evaluate('[A] + [B]', ['A' => 1, 'B' => null]));
    }

    public function test_sqrt_is_supported_safe_and_gives_no_result_for_negative_or_blank_input(): void
    {
        $this->assertEqualsWithDelta(5.0, $this->f->evaluate('sqrt([A])', ['A' => 25]), 1e-9);
        $this->assertEqualsWithDelta(0.0, $this->f->evaluate('sqrt(0)', []), 1e-9);
        $this->assertNull($this->f->evaluate('sqrt(-4)', []));
        $this->assertNull($this->f->evaluate('sqrt([A])', ['A' => -1]));
        $this->assertNull($this->f->evaluate('sqrt([A])', ['A' => '']));
        // FIB-4 shaped formula, ALT 40 U/L, AST 30, platelets 200, age 50: 50*30/(200*sqrt(40)) = 1.186
        $this->assertEqualsWithDelta(1.186, $this->f->evaluate('round([AGE]*[AST]/([PLT]*sqrt([ALT])), 3)', ['AGE' => 50, 'AST' => 30, 'PLT' => 200, 'ALT' => 40]), 1e-3);
        $this->assertSame(['alt'], $this->f->placeholders('sqrt([ALT])'));
    }

    public function test_division_by_zero_and_overflow_give_no_result(): void
    {
        $this->assertNull($this->f->evaluate('1 / 0', []));
        $this->assertNull($this->f->evaluate('[A] / ([B] - [B])', ['A' => 5, 'B' => 2]));
        $this->assertNull($this->f->evaluate('999999999999999999999 * 999999999999999999999 * 999999999999999999999 * 999999999999999999999 * 999999999999999999999 * 999999999999999999999 * 999999999999999999999 * 999999999999999999999 * 999999999999999999999 * 999999999999999999999 * 999999999999999999999 * 999999999999999999999 * 999999999999999999999 * 999999999999999999999 * 999999999999999999999 * 999999999999999999999 * 999999999999999999999', []));
    }

    /** @return array<string, array{string}> */
    public static function hostile(): array
    {
        return [
            'php eval' => ['system("id")'], 'backticks' => ['`id`'], 'function call unknown' => ['cbrt(4)'], 'sqrt no args' => ['sqrt()'], 'sqrt two args' => ['sqrt(4, 2)'], 'phpinfo' => ['phpinfo()'],
            'variable' => ['$a + 1'], 'static call' => ['Foo::bar()'], 'string' => ['"abc"'], 'semicolon' => ['1; system(1)'],
            'assignment' => ['[A] = 1'], 'power' => ['2 ** 8'], 'modulo' => ['5 % 2'], 'bitwise' => ['1 | 2'], 'comment' => ['1 /* x */ + 2'],
            'file read' => ['file_get_contents("/etc/passwd")'], 'empty' => [''], 'unbalanced' => ['(1 + 2'], 'dangling operator' => ['1 +'],
            'placeholder injection' => ['[A]) + system(1'], 'empty placeholder' => ['[]'], 'bad placeholder chars' => ['[A B]'], 'unclosed placeholder' => ['[A'],
            'too many args' => ['round(1,2,3)'], 'no args' => ['min()'], 'hex' => ['0x10 + 1'], 'exponent literal' => ['1e400'], 'newline injection' => ["1 +\n system(1)"],
        ];
    }

    #[DataProvider('hostile')]
    public function test_malicious_or_malformed_formulas_are_rejected_and_never_executed(string $formula): void
    {
        $this->expectException(FormulaException::class);
        $this->f->evaluate($formula, ['A' => 1]);
    }

    public function test_deep_nesting_and_huge_formulas_are_bounded(): void
    {
        $this->expectException(FormulaException::class);
        $this->f->evaluate(str_repeat('(', 400).'1'.str_repeat(')', 400), []);
    }

    public function test_oversized_formula_is_rejected(): void
    {
        $this->expectException(FormulaException::class);
        $this->f->evaluate(str_repeat('1+', 400).'1', []);
    }

    public function test_validate_accepts_a_valid_formula(): void
    {
        $this->f->validate('round(([A]+[B])/2, 1)');
        $this->assertTrue(true);
    }
}
