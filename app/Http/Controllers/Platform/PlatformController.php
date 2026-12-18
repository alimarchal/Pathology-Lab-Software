<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** Minimal platform console: the companies on this installation. Entering one goes through the audited ActAsCompany action. */
class PlatformController extends Controller
{
    public function console(): Response
    {
        return Inertia::render('Platform/Console');
    }

    public function companies(Request $request): JsonResponse
    {
        $users = DB::table('users')->selectRaw('count(*)')->whereColumn('users.company_id', 'companies.id')->where('users.account_type', 'staff')->whereNull('users.deleted_at');
        $branches = DB::table('branches')->selectRaw('count(*)')->whereColumn('branches.company_id', 'companies.id')->whereNull('branches.deleted_at');

        $page = QueryBuilder::for(Company::query()->select(['companies.id', 'companies.name', 'companies.slug', 'companies.is_active', 'companies.max_users', 'companies.max_branches', 'companies.enabled_modules', 'companies.created_at'])
            ->selectSub($users, 'users_count')->selectSub($branches, 'branches_count'))
            ->allowedFilters(
                AllowedFilter::exact('is_active'),
                AllowedFilter::callback('search', fn ($q, $v) => $q->where(fn ($w) => $w->where('companies.name', 'ilike', '%'.addcslashes((string) $v, '\\%_').'%')->orWhere('companies.slug', 'ilike', '%'.addcslashes((string) $v, '\\%_').'%'))),
            )
            ->allowedSorts('name', 'created_at', 'users_count', 'branches_count')
            ->allowedIncludes()
            ->defaultSort('name')
            ->paginate(max(1, min((int) $request->integer('per_page', 25), 100)))->withQueryString();

        return response()->json($page);
    }
}
