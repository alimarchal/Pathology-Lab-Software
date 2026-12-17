<?php

namespace App\Policies;

class AiAnalysisPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'ai.view', 'view' => 'ai.view', 'request' => 'ai.request', 'review' => 'ai.review', 'configure' => 'ai.configure'];
}
