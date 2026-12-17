<?php

namespace App\Policies;

class AnalyzerMessagePolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'analyzer.view', 'view' => 'analyzer.view', 'review' => 'analyzer.review'];
}
