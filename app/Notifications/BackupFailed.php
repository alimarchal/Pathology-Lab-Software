<?php

namespace App\Notifications;

/** Stored notification `backup_failed`: tells the Owner a scheduled or manual backup did not complete. No patient data, no error detail beyond a short reason. */
class BackupFailed extends LabNotification
{
    public function __construct(public string $backupId, public string $reason, public string $source = 'schedule') {}

    public static function event(): string
    {
        return 'backup_failed';
    }

    public static function defaultChannels(): array
    {
        return ['in_app', 'email'];
    }

    public function payload(): array
    {
        return ['title' => 'Backup failed', 'backup_id' => $this->backupId, 'reason' => mb_substr($this->reason, 0, 200), 'source' => $this->source, 'url' => '/settings/backups'];
    }
}
