<?php

namespace App\Http\Controllers\Insurance;

use App\Http\Controllers\Lab\LabController;
use App\Services\Insurance\InsuranceReports;
use App\Services\Insurance\PreauthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Response;

class InsuranceDashboardController extends LabController
{
    public function __construct(private readonly InsuranceReports $reports, private readonly PreauthService $preauths) {}

    public function index(Request $request): Response|JsonResponse
    {
        $this->preauths->expireDue();

        return $this->page($request, 'Insurance/Dashboard', ['dashboard' => $this->reports->dashboard()]);
    }
}
