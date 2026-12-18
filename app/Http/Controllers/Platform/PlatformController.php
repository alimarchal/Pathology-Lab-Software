<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\Platform\CompanyLifecycle;
use App\Services\Platform\CompanyProvisioner;
use App\Services\Platform\PlatformUsage;
use App\Support\Access\ModuleCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** Minimal platform console: the companies on this installation. Entering one goes through the audited ActAsCompany action. */
class PlatformController extends Controller
{
    public function console(Request $request): Response
    {
        // a company created a moment ago: its owner login is shown ONCE (the password is not stored anywhere readable)
        return Inertia::render('Platform/Console', ['modules' => ModuleCatalog::keys(), 'created' => $request->session()->pull('platform.created')]);
    }

    public function create(): Response
    {
        return Inertia::render('Platform/CreateCompany', ['modules' => ModuleCatalog::keys(), 'timezones' => ['Asia/Karachi', 'Asia/Dubai', 'Asia/Riyadh', 'Asia/Kolkata', 'Asia/Dhaka', 'UTC'], 'catalog_default' => true]);
    }

    public function store(Request $request, CompanyProvisioner $provisioner): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'slug' => ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'owner_name' => ['required', 'string', 'min:2', 'max:150'],
            'owner_email' => ['required', 'email:rfc', 'max:190'],
            'owner_phone' => ['nullable', 'string', 'max:30'],
            'branch_name' => ['nullable', 'string', 'max:120'],
            'branch_code' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/'],
            'city' => ['nullable', 'string', 'max:100'],
            'timezone' => ['nullable', 'timezone:all'],
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
            'max_users' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_branches' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'enabled_modules' => ['nullable', 'array'], 'enabled_modules.*' => ['string', Rule::in(ModuleCatalog::keys()), 'distinct'],
            'seed_catalog' => ['nullable', 'boolean'],
        ]);

        $slug = ($data['slug'] ?? null) ?: Str::slug($data['name']);
        $errors = [];

        if (DB::table('companies')->whereRaw('lower(slug) = ?', [mb_strtolower($slug)])->whereNull('deleted_at')->exists()) {
            $errors['slug'] = 'That web name (slug) is already used by another company.';
        }

        if (DB::table('users')->whereRaw('lower(email) = ?', [mb_strtolower(trim($data['owner_email']))])->exists()) {
            $errors['owner_email'] = 'That e-mail address already has a login.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $made = $provisioner->create($data + ['slug' => $slug, 'enabled_modules' => $data['enabled_modules'] ?? null, 'seed_catalog' => $request->boolean('seed_catalog', true)]);
        $summary = ['id' => $made['company']->id, 'name' => $made['company']->name, 'owner_email' => $made['owner']->email, 'temp_password' => $made['temp_password'], 'branch' => $made['branch']->name];

        if ($request->expectsJson()) {
            return response()->json(['data' => $summary], 201);
        }

        $request->session()->flash('platform.created', $summary);

        return redirect()->route('platform.console')->with('success', 'Company created.');
    }

    public function suspend(Request $request, string $company, CompanyLifecycle $lifecycle): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $model = Company::query()->whereKey($company)->firstOrFail();
        $lifecycle->suspend($model, $data['reason']);

        return $request->expectsJson() ? response()->json(['data' => ['id' => $model->id, 'is_active' => false]]) : back()->with('success', 'Company suspended. Its data is untouched.');
    }

    public function reactivate(Request $request, string $company, CompanyLifecycle $lifecycle): RedirectResponse|JsonResponse
    {
        $model = Company::query()->whereKey($company)->firstOrFail();
        $lifecycle->reactivate($model);

        return $request->expectsJson() ? response()->json(['data' => ['id' => $model->id, 'is_active' => true]]) : back()->with('success', 'Company reactivated.');
    }

    public function usagePage(): Response
    {
        return Inertia::render('Platform/Usage');
    }

    public function usage(PlatformUsage $usage): JsonResponse
    {
        return response()->json(['data' => $usage->overview()]);
    }

    public function companies(Request $request): JsonResponse
    {
        $users = DB::table('users')->selectRaw('count(*)')->whereColumn('users.company_id', 'companies.id')->where('users.account_type', 'staff')->whereNull('users.deleted_at');
        $branches = DB::table('branches')->selectRaw('count(*)')->whereColumn('branches.company_id', 'companies.id')->whereNull('branches.deleted_at');

        $page = QueryBuilder::for(Company::query()->select(['companies.id', 'companies.name', 'companies.slug', 'companies.is_active', 'companies.max_users', 'companies.max_branches', 'companies.enabled_modules', 'companies.created_at', 'companies.suspended_at', 'companies.suspension_reason'])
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
