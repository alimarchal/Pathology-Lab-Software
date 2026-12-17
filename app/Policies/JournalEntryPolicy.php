<?php

namespace App\Policies;

class JournalEntryPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'accounting.view', 'view' => 'accounting.view', 'create' => 'accounting.journal_create', 'update' => 'accounting.journal_create', 'delete' => 'accounting.journal_create', 'post' => 'accounting.journal_post', 'reverse' => 'accounting.journal_reverse'];
}
