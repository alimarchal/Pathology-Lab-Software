<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Security review 2: a WhatsApp sender (phone_number_id) routes inbound webhooks, so it may belong to one company only. Any duplicate that
// already exists keeps the oldest claim; the later ones fall back to the platform sender (NULL) and must be re-entered by their owner.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
UPDATE whatsapp_settings s SET phone_number_id = NULL
WHERE phone_number_id IS NOT NULL AND EXISTS (
    SELECT 1 FROM whatsapp_settings o WHERE o.phone_number_id = s.phone_number_id AND (o.created_at, o.id) < (s.created_at, s.id)
);
CREATE UNIQUE INDEX whatsapp_settings_phone_uniq ON whatsapp_settings (phone_number_id) WHERE phone_number_id IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP INDEX IF EXISTS whatsapp_settings_phone_uniq');
    }
};
