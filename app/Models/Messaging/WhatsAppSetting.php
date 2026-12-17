<?php

namespace App\Models\Messaging;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Per-company WhatsApp options: on/off, language, daily cap, template mapping. Holds NO secret (keys live in .env only). */
class WhatsAppSetting extends Model
{
    use Auditable, BelongsToCompany, HasUuids;

    protected $table = 'whatsapp_settings';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'daily_cap' => 'integer',
            'templates' => 'array',
            'last_check' => 'array',
            'last_check_at' => 'datetime',
        ];
    }

    /** The company's row; created with defaults on first use (inside the current tenant). */
    public static function current(): self
    {
        return static::query()->first() ?? static::query()->create(['templates' => []])->refresh(); // refresh: pick up the column defaults
    }
}
