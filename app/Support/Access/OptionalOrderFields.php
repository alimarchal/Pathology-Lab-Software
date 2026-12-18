<?php

namespace App\Support\Access;

use App\Models\User;

/**
 * The order screen's optional fields and the permission each one needs. A field the user may not use is hidden in the UI AND refused here
 * (the module switch and per-user denies are already folded into $user->can() by EffectivePermissions).
 */
final class OptionalOrderFields
{
    /** @var array<string, string> input key => permission */
    public const FIELDS = [
        'referrer_id' => 'referrers.view',
        'collection_centre_id' => 'collection_centres.view',
        'corporate_client_id' => 'corporate_clients.view',
        'home_collection' => 'home_collections.create',
        'coupon_code' => 'coupons.redeem',
    ];

    /** @param array<string, mixed> $data @return list<string> the keys that are filled in but not allowed for this user */
    public static function denied(User $user, array $data): array
    {
        $out = [];

        foreach (self::FIELDS as $key => $permission) {
            if (! empty($data[$key]) && ! $user->can($permission)) {
                $out[] = $key;
            }
        }

        return $out;
    }
}
