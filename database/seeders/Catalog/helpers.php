<?php

// Tiny DSL used by the department data files. No DB access here; TestCatalogSeeder consumes the arrays.
//
// Range string:  "SEX AGE LOW HIGH CRIT_LOW CRIT_HIGH"  e.g. "M 18y- 13.0 17.0 7 20"   ("-" = null)
//   SEX = A (any) | M | F      AGE = "<min>-<max>" with d/m/y suffix (m=30d, y=365d); empty max = no upper bound
//   Text range: append "|text", e.g. "A 0d- - - - -|Non-reactive"
// Every range is stored with condition = 'needs_review' (schema has no review flag) - pathologist must sign off.

if (! function_exists('N')) {
    /** numeric parameter */
    function N(string $code, string $name, ?string $unit, int $dec, array $ranges = [], array $o = []): array
    {
        return ['kind' => 'parameter', 'code' => $code, 'name' => $name, 'unit' => $unit, 'type' => 'numeric', 'dec' => $dec, 'ranges' => $ranges] + $o;
    }

    /** free-text parameter */
    function X(string $code, string $name, array $ranges = [], array $o = []): array
    {
        return ['kind' => 'parameter', 'code' => $code, 'name' => $name, 'unit' => null, 'type' => 'text', 'dec' => null, 'ranges' => $ranges] + $o;
    }

    /** option (pick-list) parameter; "!" prefix on an option marks it abnormal; $normal = printed reference text */
    function O(string $code, string $name, array $options, ?string $normal = null, array $o = []): array
    {
        return ['kind' => 'parameter', 'code' => $code, 'name' => $name, 'unit' => null, 'type' => 'option', 'dec' => null,
            'options' => $options, 'ranges' => $normal === null ? [] : ["A 0d- - - - -|$normal"]] + $o;
    }

    /** calculated parameter; formula uses [CODE] placeholders of sibling parameters */
    function F(string $code, string $name, ?string $unit, int $dec, string $formula, array $ranges = [], array $o = []): array
    {
        return ['kind' => 'parameter', 'code' => $code, 'name' => $name, 'unit' => $unit, 'type' => 'formula', 'dec' => $dec, 'formula' => $formula, 'ranges' => $ranges] + $o;
    }

    /** printable heading with children */
    function H(string $code, string $name, array $children): array
    {
        return ['kind' => 'heading', 'code' => $code, 'name' => $name, 'children' => $children];
    }

    /**
     * test definition. $o keys: alias[], method, fast(bool), prep, sex(any|male|female), out(bool), vol(ml), short
     */
    function T(string $code, string $name, string $cat, ?string $sample, ?string $cont, int $tat, array $params, array $o = []): array
    {
        return ['code' => $code, 'name' => $name, 'cat' => $cat, 'sample' => $sample, 'cont' => $cont, 'tat' => $tat, 'params' => $params] + $o;
    }

    /** single-parameter test whose parameter shares the test code/name */
    function S(string $code, string $name, string $cat, ?string $sample, ?string $cont, int $tat, ?string $unit, int $dec, array $ranges = [], array $o = []): array
    {
        return T($code, $name, $cat, $sample, $cont, $tat, [N($code, $name, $unit, $dec, $ranges)], $o);
    }

    /** single option-result test (Reactive/Non-reactive, Positive/Negative ...) */
    function Q(string $code, string $name, string $cat, ?string $sample, ?string $cont, int $tat, array $options, string $normal, array $o = []): array
    {
        return T($code, $name, $cat, $sample, $cont, $tat, [O($code, $name, $options, $normal)], $o);
    }
}
