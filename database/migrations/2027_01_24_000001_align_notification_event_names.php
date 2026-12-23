<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Three notifications were stored as result_ready_verify / result_ready_approve / approval_request while preferences, labels and permissions knew them as
 * result_ready_to_verify / result_ready_to_approve / approval_requested, so switching them off had no effect. The stored rows get the known names.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->rename('result_ready_verify', 'result_ready_to_verify');
        $this->rename('result_ready_approve', 'result_ready_to_approve');
        $this->rename('approval_request', 'approval_requested');
    }

    public function down(): void
    {
        $this->rename('result_ready_to_verify', 'result_ready_verify');
        $this->rename('result_ready_to_approve', 'result_ready_approve');
        $this->rename('approval_requested', 'approval_request');
    }

    private function rename(string $from, string $to): void
    {
        DB::update("UPDATE notifications SET data = jsonb_set(data, '{event}', to_jsonb(?::text)) WHERE data ->> 'event' = ?", [$to, $from]);
    }
};
