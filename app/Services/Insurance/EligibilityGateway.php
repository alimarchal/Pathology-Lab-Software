<?php

namespace App\Services\Insurance;

use App\Models\Insurance\PatientCoverage;

/**
 * Hook for an insurer / TPA eligibility web service. Nothing in this code base calls a real payer: bind your own implementation in a service
 * provider when a payer offers an API. The answer is shown to staff, who still record the result with CoverageService::verify().
 */
interface EligibilityGateway
{
    /** @return array{supported: bool, result?: string, reference?: ?string, message?: string} */
    public function check(PatientCoverage $coverage): array;
}
