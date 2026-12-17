<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Party\Patient;
use App\Services\Reports\ReportAudit;
use App\Services\Results\ResultHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Patient page: the history drawer of one parameter (last 5 approved values across the company's branches, oldest first, ready to chart). */
class ResultHistoryController extends Controller
{
    public function parameters(string $patient, ResultHistoryService $history): JsonResponse
    {
        $p = Patient::query()->findOrFail($patient);

        return response()->json(['data' => $history->trendable((string) $p->company_id, (string) $p->getKey())]);
    }

    public function show(Request $request, string $patient, string $parameter, ResultHistoryService $history, ReportAudit $audit): JsonResponse
    {
        $p = Patient::query()->findOrFail($patient);
        $limit = min(20, max(1, (int) $request->integer('limit', 5)));
        $series = $history->series((string) $p->company_id, (string) $p->getKey(), $parameter, $limit);
        abort_if($series === null, 404);

        $audit->custom((string) $p->company_id, null, 'result_history_viewed', $p->getMorphClass(), (string) $p->getKey(), null, ['parameter_id' => $parameter]);

        return response()->json(['data' => $series]);
    }
}
