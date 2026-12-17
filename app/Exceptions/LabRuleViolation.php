<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A business rule said no (closed shift, discount above authority, self-approval, critical call missing ...).
 * Carries a stable machine `reason` code for the UI plus optional structured context (e.g. duplicate candidates).
 */
class LabRuleViolation extends RuntimeException
{
    /** @param  array<string, mixed>  $context */
    public function __construct(string $message, public readonly string $reason = 'rule_violation', public readonly int $status = 422, public readonly array $context = [])
    {
        parent::__construct($message);
    }

    public function render(Request $request): Response
    {
        $body = ['message' => $this->getMessage(), 'reason' => $this->reason] + ($this->context === [] ? [] : ['context' => $this->context]);

        if ($request->expectsJson() || $request->is('api/*')) {
            return new JsonResponse($body, $this->status);
        }

        return back()->withErrors(['lab' => $this->getMessage()])->with('lab_reason', $this->reason);
    }
}
