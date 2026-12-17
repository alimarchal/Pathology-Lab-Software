<?php

namespace App\Notifications;

/** Stored notification `stock_alert`: ids and short labels only, never patient data. */
class StockAlert extends LabNotification
{
    public function __construct(public string $itemId, public string $itemName, public string $kind) {}

    public static function event(): string
    {
        return 'stock_alert';
    }

    public static function defaultChannels(): array
    {
        return ['in_app', 'email'];
    }

    public function payload(): array
    {
        return ['title' => 'Stock needs attention'] + ['item_id' => $this->itemId, 'item' => $this->itemName, 'kind' => $this->kind];
    }
}
