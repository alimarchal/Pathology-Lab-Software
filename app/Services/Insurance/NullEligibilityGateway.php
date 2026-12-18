<?php

namespace App\Services\Insurance;

use App\Models\Insurance\PatientCoverage;

/** The stock gateway: no online check is available, staff verify by phone or on the insurer's portal and record the result. */
class NullEligibilityGateway implements EligibilityGateway
{
    public function check(PatientCoverage $coverage): array
    {
        return ['supported' => false, 'message' => 'Online eligibility check is not set up. Verify by phone or on the insurer portal, then record the result.'];
    }
}
