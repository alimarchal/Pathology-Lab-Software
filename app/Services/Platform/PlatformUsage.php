<?php

namespace App\Services\Platform;

use Illuminate\Support\Facades\DB;

/**
 * Read-only usage overview for the platform console: per company users, branches, orders in the last 30 days and file storage.
 * Four grouped statements over the whole installation (each uses a company-leading index); no per-company loop.
 */
class PlatformUsage
{
    /** @return array{totals: array<string, int|float>, companies: list<array<string, mixed>>} */
    public function overview(): array
    {
        $users = DB::table('users')->where('account_type', 'staff')->whereNull('deleted_at')->whereNotNull('company_id')->groupBy('company_id')
            ->selectRaw('company_id, count(*) filter (where is_active) as active, count(*) as total, max(last_login_at) as last_login')->get()->keyBy('company_id');
        $branches = DB::table('branches')->whereNull('deleted_at')->groupBy('company_id')->selectRaw('company_id, count(*) filter (where is_active) as active')->get()->keyBy('company_id');
        $orders = DB::table('orders')->where('ordered_at', '>=', now()->subDays(30))->where('status', '<>', 'cancelled')->groupBy('company_id')->selectRaw('company_id, count(*) as n')->get()->keyBy('company_id');
        $storage = DB::table('attachments')->whereNull('deleted_at')->groupBy('company_id')->selectRaw('company_id, count(*) as files, coalesce(sum(size_bytes), 0) as bytes')->get()->keyBy('company_id');

        $rows = [];
        $tot = ['companies' => 0, 'active_companies' => 0, 'users' => 0, 'branches' => 0, 'orders_30d' => 0, 'storage_bytes' => 0];

        foreach (DB::table('companies')->whereNull('deleted_at')->orderBy('name')->get(['id', 'name', 'slug', 'is_active', 'suspended_at', 'max_users', 'max_branches', 'created_at']) as $c) {
            $row = [
                'id' => $c->id, 'name' => $c->name, 'slug' => $c->slug, 'is_active' => (bool) $c->is_active, 'suspended' => $c->suspended_at !== null,
                'users' => (int) ($users[$c->id]->active ?? 0), 'max_users' => $c->max_users === null ? null : (int) $c->max_users,
                'branches' => (int) ($branches[$c->id]->active ?? 0), 'max_branches' => $c->max_branches === null ? null : (int) $c->max_branches,
                'orders_30d' => (int) ($orders[$c->id]->n ?? 0), 'storage_bytes' => (int) ($storage[$c->id]->bytes ?? 0), 'files' => (int) ($storage[$c->id]->files ?? 0),
                'last_login_at' => $users[$c->id]->last_login ?? null, 'created_at' => $c->created_at,
            ];
            $rows[] = $row;
            $tot['companies']++;
            $tot['active_companies'] += $row['is_active'] ? 1 : 0;
            $tot['users'] += $row['users'];
            $tot['branches'] += $row['branches'];
            $tot['orders_30d'] += $row['orders_30d'];
            $tot['storage_bytes'] += $row['storage_bytes'];
        }

        return ['totals' => $tot, 'companies' => $rows];
    }
}
