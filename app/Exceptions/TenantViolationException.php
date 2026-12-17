<?php

namespace App\Exceptions;

use RuntimeException;

/** Raised when code tries to write a row that belongs to another company or branch. */
class TenantViolationException extends RuntimeException {}
