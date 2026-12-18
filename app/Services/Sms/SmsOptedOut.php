<?php

namespace App\Services\Sms;

/** The recipient asked not to receive SMS from this laboratory. */
class SmsOptedOut extends SmsRejected
{
    public function __construct()
    {
        parent::__construct('This number has opted out of SMS from this laboratory.');
    }
}
