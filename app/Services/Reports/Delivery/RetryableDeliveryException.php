<?php

namespace App\Services\Reports\Delivery;

use RuntimeException;

/** Transient provider problem: the job releases itself with back-off. */
class RetryableDeliveryException extends RuntimeException {}
