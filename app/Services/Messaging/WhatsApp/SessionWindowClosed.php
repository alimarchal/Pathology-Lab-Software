<?php

namespace App\Services\Messaging\WhatsApp;

use RuntimeException;

/** A free-form message was requested but the patient has not written in the last 24 hours (Meta only allows templates then). */
class SessionWindowClosed extends RuntimeException {}
