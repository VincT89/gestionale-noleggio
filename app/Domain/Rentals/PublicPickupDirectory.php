<?php

namespace App\Domain\Rentals;

use App\Models\{Organization, PublicDeliveryLocation, PublicPickupPlace};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PublicPickupDirectory
{
    public const BARI_GROUPS = [
        'bari-airport' => ['name' => 'Bari Aeroporto', 'kind' => 'airport'],
        'bari-port' => ['name' => 'Bari Porto', 'kind' => 'port'],
        'bari-station' => ['name' => 'Bari Stazione', 'kind' => 'station'],
    ];

    public static function groupLabel(?string $group): ?string
    {
        return self::BARI_GROUPS[$group]['name'] ?? null;
    }

    /** The reserved identity distinguishes an area from a company's precise meeting point even if their names coincide. */
    private static function standardIdentity(string $group): string
    {
        return hash('sha256', 'amd-rent:standard-pickup:'.$group);
    }

    public static function standardGroup(PublicPickupPlace $place): ?string
    {
        $group = self::groupForPlace($place);
        return $group && $place->identity_key === self::standardIdentity($group) ? $group : null;
    }

    public function saveStandardAreas(Organization $organization, array $selected): void
    {
        DB::transaction(function () use ($organization, $selected) {
            Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $deliveries = PublicDeliveryLocation::whereBelongsTo($organization)->with('place')->lockForUpdate()->get();
            foreach ($deliveries as $delivery) {
                $group = self::groupForPlace($delivery->place);
                if (!$group) continue;

                if (self::standardGroup($delivery->place)) {
                    if (!in_array($group, $selected, true)) $delivery->update(['is_active' => false, 'fixed_pickup_enabled' => false]);
                } elseif ($delivery->fixed_pickup_enabled) {
                    /** The new selection replaces fixed-area publication only. The old service still handles hotel requests and its bookings. */
                    $delivery->update(['fixed_pickup_enabled' => false]);
                }
            }

            foreach (self::BARI_GROUPS as $key => $group) {
                if (!in_array($key, $selected, true)) continue;
                $identity = self::standardIdentity($key);
                /** Two different renters may enable the same shared area for the first time in concurrent transactions. */
                DB::table('public_pickup_places')->insertOrIgnore(['identity_key' => $identity,
                    'name' => $group['name'], 'city' => 'Bari', 'country_code' => 'IT', 'kind' => $group['kind'],
                    'created_at' => now(), 'updated_at' => now()]);
                $place = PublicPickupPlace::where('identity_key', $identity)->lockForUpdate()->firstOrFail();
                PublicDeliveryLocation::activateAt($organization, $place);
            }
        }, 3);
    }

    public static function groupForPlace(PublicPickupPlace $place): ?string
    {
        if (mb_strtolower(trim($place->city ?? '')) !== 'bari' || $place->country_code !== 'IT') return null;
        foreach (self::BARI_GROUPS as $key => $group) {
            if ($place->kind === $group['kind']) return $key;
        }
        return null;
    }

    public static function constrainGroup(\Illuminate\Database\Eloquent\Builder $query, string $group): void
    {
        $kind = self::BARI_GROUPS[$group]['kind'] ?? null;
        /** Membership follows the configured city and type, never a guessed business name or geographic radius. */
        $query->whereRaw('LOWER(TRIM(city)) = ?', ['bari'])->where('country_code', 'IT')->where('kind', $kind ?? '__invalid__');
    }

    /** The public selector offers only the three Bari groups; other places use the address search. */
    public function destinations(): Collection
    {
        return collect(self::BARI_GROUPS)->map(fn ($group, $key) => [
            'value' => 'group:'.$key, 'name' => $group['name'], 'city' => 'Bari', 'kind' => $group['kind'],
            'label' => $group['name'], 'filters' => ['pickup_group' => $key],
        ])->values();
    }
}
