<?php

namespace App\Http\Controllers\Platform;

use App\Actions\ActAsCompany;
use App\Http\Controllers\Controller;
use App\Models\Company;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ActingCompanyController extends Controller
{
    public function store(Request $request, ActAsCompany $action): RedirectResponse
    {
        $data = $request->validate(['company_id' => ['required', 'uuid', 'exists:companies,id']]);

        $action->enter($request->user(), Company::query()->findOrFail($data['company_id']), $request->session());

        return redirect()->route('dashboard');
    }

    public function destroy(Request $request, ActAsCompany $action): RedirectResponse
    {
        $action->leave($request->user(), $request->session());

        return redirect()->route('platform.console');
    }
}
