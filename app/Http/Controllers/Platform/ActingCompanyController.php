<?php

namespace App\Http\Controllers\Platform;

use App\Actions\ActAsCompany;
use App\Http\Controllers\Controller;
use App\Models\Company;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

class ActingCompanyController extends Controller
{
    public function store(Request $request, ActAsCompany $action): RedirectResponse
    {
        $data = $request->validate(['company_id' => ['required', 'uuid', 'exists:companies,id'], 'then' => ['nullable', 'in:audit']]);

        $action->enter($request->user(), Company::query()->findOrFail($data['company_id']), $request->session());

        // "Audit log" in the platform console enters the company (audited) and opens its audit viewer
        return redirect()->route(($data['then'] ?? null) === 'audit' && Route::has('audit.index') ? 'audit.index' : 'dashboard');
    }

    public function destroy(Request $request, ActAsCompany $action): RedirectResponse
    {
        $action->leave($request->user(), $request->session());

        return redirect()->route('platform.console');
    }
}
