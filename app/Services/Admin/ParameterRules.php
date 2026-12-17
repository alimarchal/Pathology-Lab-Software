<?php

namespace App\Services\Admin;

use App\Models\Catalog\TestParameter;
use App\Support\Lab\FormulaEngine;
use App\Support\Lab\FormulaException;
use Illuminate\Validation\ValidationException;

/** Formula validation for calculated parameters: grammar (FormulaEngine), referenced sibling codes must exist, no self reference, no cycles. */
class ParameterRules
{
    public function __construct(private readonly FormulaEngine $engine) {}

    /**
     * @return list<string> placeholder codes used (throws ValidationException on `formula` for any problem)
     */
    public function checkFormula(string $testId, string $formula, ?string $selfCode, ?string $selfId = null): array
    {
        try {
            $codes = $this->engine->placeholders($formula);
        } catch (FormulaException $e) {
            throw ValidationException::withMessages(['formula' => [$e->getMessage()]]);
        }

        if ($codes === []) {
            throw ValidationException::withMessages(['formula' => ['A formula needs at least one parameter such as [HB].']]);
        }

        $siblings = TestParameter::query()->where('test_id', $testId)->where('kind', 'parameter')->when($selfId, fn ($q) => $q->whereKeyNot($selfId))->get(['id', 'code', 'result_type', 'formula']);
        $byCode = $siblings->keyBy(fn ($p) => strtolower($p->code));

        foreach ($codes as $code) {
            if ($selfCode !== null && strcasecmp($code, $selfCode) === 0) {
                throw ValidationException::withMessages(['formula' => ["[{$code}] refers to itself."]]);
            }
            if (! $byCode->has(strtolower($code))) {
                throw ValidationException::withMessages(['formula' => ["[{$code}] is not a parameter of this test."]]);
            }
        }

        // cycle check over the test's formula graph including this one
        $graph = [];
        foreach ($siblings as $p) {
            if ($p->result_type === 'formula' && $p->formula) {
                try {
                    $graph[strtolower($p->code)] = array_map('strtolower', $this->engine->placeholders($p->formula));
                } catch (FormulaException) {
                    $graph[strtolower($p->code)] = [];
                }
            }
        }
        if ($selfCode !== null) {
            $graph[strtolower($selfCode)] = array_map('strtolower', $codes);

            if ($this->reaches($graph, strtolower($selfCode), strtolower($selfCode), [])) {
                throw ValidationException::withMessages(['formula' => ['This formula creates a circular reference.']]);
            }
        }

        return $codes;
    }

    /** @param  array<string, list<string>>  $graph */
    private function reaches(array $graph, string $from, string $target, array $seen): bool
    {
        foreach ($graph[$from] ?? [] as $next) {
            if ($next === $target) {
                return true;
            }
            if (! isset($seen[$next]) && $this->reaches($graph, $next, $target, $seen + [$next => true])) {
                return true;
            }
        }

        return false;
    }
}
