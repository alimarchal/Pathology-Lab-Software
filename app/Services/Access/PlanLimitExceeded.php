<?php

namespace App\Services\Access;

use DomainException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PlanLimitExceeded extends DomainException
{
    public function __construct(public readonly string $limit, public readonly int $max)
    {
        parent::__construct("Your plan allows at most {$max} {$limit}. Deactivate one first or ask to upgrade the plan.");
    }

    /** Behaves like a validation error: 422 + errors.plan for JSON, a flash error for browser pages. */
    public function render(Request $request): ?Response
    {
        if ($request->is('api/*')) {
            return null; // the API error formatter renders it
        }

        return $request->expectsJson()
            ? response()->json(['message' => $this->getMessage(), 'errors' => ['plan' => [$this->getMessage()]]], 422)
            : back()->withErrors(['plan' => $this->getMessage()]);
    }
}
