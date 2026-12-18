<?php

namespace App\Events;

use App\Models\Result\Report;
use Illuminate\Foundation\Events\Dispatchable;

/** Fired when a held report is released afterwards (payment posted, or released with a reason). A report that is released the moment it is finalised fires ReportFinalized with released = true instead. */
class ReportReleased
{
    use Dispatchable;

    public function __construct(public readonly Report $report) {}
}
