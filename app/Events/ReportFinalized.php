<?php

namespace App\Events;

use App\Models\Result\Report;
use Illuminate\Foundation\Events\Dispatchable;

/** Fired after a report PDF has been rendered, stored and the version committed. Listeners: notifications, auto-delivery rules. */
class ReportFinalized
{
    use Dispatchable;

    public function __construct(public readonly Report $report, public readonly bool $released) {}
}
