<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Access\EffectivePermissions;
use App\Support\Access\NavBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What the signed-in token holder may do: effective permissions, menu and landing (for the mobile app). */
class AccessController extends Controller
{
    public function __invoke(Request $request, EffectivePermissions $effective, NavBuilder $nav): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => ['permissions' => $effective->names($user), 'nav' => $nav->forUser($user)]]);
    }
}
