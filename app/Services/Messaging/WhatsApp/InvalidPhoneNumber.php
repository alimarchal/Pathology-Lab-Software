<?php

namespace App\Services\Messaging\WhatsApp;

use InvalidArgumentException;

/** The number cannot be turned into an E.164 number. */
class InvalidPhoneNumber extends InvalidArgumentException {}
