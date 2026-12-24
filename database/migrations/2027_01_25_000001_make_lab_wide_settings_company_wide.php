<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two lab-wide settings were saved on the branch the user was in, so they applied to that branch only and hid the company value.
 * Move them to the company row: the sign-off block stays ON if any row had it on (the safe side); the paper format keeps the latest choice.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['results.block_unreviewed_ranges', 'print.default_format'] as $key) {
            $companies = DB::table('settings')->where('key', $key)->whereNotNull('branch_id')->distinct()->pluck('company_id');

            foreach ($companies as $company) {
                $rows = DB::table('settings')->where('key', $key)->where('company_id', $company)->orderByDesc('updated_at')->orderByDesc('id')->get();
                $value = $key === 'results.block_unreviewed_ranges'
                    ? json_encode($rows->contains(fn ($r) => json_decode((string) $r->value) === true))
                    : $rows->first()->value;
                $keep = $rows->firstWhere('branch_id', null) ?? $rows->first();

                DB::table('settings')->whereIn('id', $rows->pluck('id')->reject(fn ($id) => $id === $keep->id)->all())->delete();
                DB::table('settings')->where('id', $keep->id)->update(['branch_id' => null, 'value' => $value, 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        // Which branch a value came from is not kept.
    }
};
