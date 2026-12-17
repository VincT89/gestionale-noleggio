<?php

namespace App\Domain\Rentals;

use App\Models\{Location, Organization, PublicDeliveryLocation, PublicPickupPlace};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeliveryRadiusSettings
{
    /** A standard area is selectable as a centre only while the renter serves it. Offices remain independent. */
    public function bases(Organization $organization, Collection $locations, Collection $deliveries): Collection
    {
        $byLocation = $deliveries->groupBy('location_id');
        $office = $deliveries->first(fn ($delivery) => $delivery->place->identity_key === $this->identity($organization, 'office'));
        $headquarters = $office ? $locations->find($office->location_id) : null;
        if (!$headquarters && $organization->address_line && $organization->city) {
            $headquarters = $locations->first(fn ($location) => strcasecmp(trim((string) $location->address_line), trim($organization->address_line)) === 0
                && strcasecmp(trim((string) $location->city), trim($organization->city)) === 0);
        }
        $headquarters ??= new Location(['organization_id' => $organization->id, 'name' => $organization->name,
            'address_line' => $organization->address_line, 'city' => $organization->city, 'country_code' => $organization->country_code]);
        $bases = collect();
        $office ??= $this->serviceAt($byLocation->get($headquarters->id, collect()), $headquarters);
        $bases->put('office', ['label' => 'Sede del noleggiatore', 'origin' => $headquarters, 'service' => $office, 'standard' => false]);
        foreach ($locations as $location) {
            if ($headquarters->is($location)) continue;
            $links = $byLocation->get($location->id, collect());
            $standard = $links->first(fn ($delivery) => PublicPickupDirectory::standardGroup($delivery->place) !== null);
            if ($standard && (!$standard->is_active || !$standard->fixed_pickup_enabled)) continue;
            $bases->put('location-'.$location->id, [
                'label' => $standard ? $standard->place->name : $location->name,
                'origin' => $location, 'service' => $standard ?? $this->serviceAt($links, $location), 'standard' => (bool) $standard,
            ]);
        }
        return $bases;
    }

    private function serviceAt(Collection $links, Location $origin): ?PublicDeliveryLocation
    {
        return $links->first(fn ($delivery) => (int) $delivery->delivery_origin_location_id === (int) $origin->id)
            ?? $links->first(fn ($delivery) => $delivery->delivery_origin_location_id === null && !$delivery->custom_delivery_enabled);
    }

    private function identity(Organization $organization, string $key): string
    {
        return hash('sha256', 'amd-rent:radius:'.$organization->id.':'.$key);
    }

    public function resolve(Organization $organization, string $key): array
    {
        $bases = $this->bases($organization, $organization->locations()->orderBy('name')->get(),
            PublicDeliveryLocation::whereBelongsTo($organization)->with('place')->orderBy('id')->get());
        return $bases->get($key) ?? throw ValidationException::withMessages(['base' => 'Questa partenza non è disponibile per il noleggiatore selezionato.']);
    }

    public function positionIsValid(Location $origin): bool
    {
        return is_numeric($origin->lat) && is_numeric($origin->lng)
            && abs((float) $origin->lat) <= 90 && abs((float) $origin->lng) <= 180;
    }

    public function positionContext(Organization $organization, string $key, Location $origin): string
    {
        return 'radius:'.$organization->id.':'.$key.':'.hash('sha256', json_encode(
            [$origin->name, $origin->address_line, $origin->city, $origin->country_code], JSON_THROW_ON_ERROR));
    }

    public function save(Organization $organization, string $key, array $data, ?array $point, string $context): void
    {
        DB::transaction(function () use ($organization, $key, $data, $point, $context) {
            $organization = Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $base = $this->resolve($organization, $key);
            $origin = $base['origin'];
            $service = $base['service'];
            if (!empty($data['disable'])) {
                $service?->update(['custom_delivery_enabled' => false]);
                return;
            }
            if (!$base['standard']) $this->fillMissingOfficeAddress($origin, $data);
            if ($this->positionContext($organization, $key, $origin) !== $context || (!$point && !$this->positionIsValid($origin))) {
                throw ValidationException::withMessages(['origin_choice' => 'Verifica nuovamente la posizione di partenza.']);
            }
            if ($point) $origin->fill(['lat' => $point['lat'], 'lng' => $point['lng']]);
            $origin->save();
            if (!$service) {
                /** A radius on its own must not publish the office as a fixed pickup point or change an older service. */
                $place = PublicPickupPlace::firstOrCreate(['identity_key' => $this->identity($organization, $key)],
                    $origin->only(['name', 'address_line', 'city', 'country_code']) + ['kind' => PublicPickupPlace::RADIUS_ORIGIN]);
                $service = PublicDeliveryLocation::firstOrNew(['organization_id' => $organization->id, 'public_pickup_place_id' => $place->id],
                    ['location_id' => $origin->id, 'fixed_pickup_enabled' => false]);
            }
            if ($service->exists && !$service->is_active) $service->fixed_pickup_enabled = false;
            $mode = $data['delivery_pricing_mode'] ?? PublicDeliveryLocation::PRICING_FIXED;
            $price = $mode === PublicDeliveryLocation::PRICING_PER_KM ? $data['custom_delivery_rate_per_km'] : $data['custom_delivery_fee'];
            $service->fill(['is_active' => true, 'custom_delivery_enabled' => true,
                'delivery_origin_location_id' => $origin->id, 'delivery_radius_km' => $data['delivery_radius_km'],
                'delivery_area' => $data['delivery_area'] ?? 'Entro '.$data['delivery_radius_km'].' km da '.$origin->name,
            ] + $service->deliveryPriceAttributes($mode, (float) $price))->save();
        }, 3);
    }

    public function fillMissingOfficeAddress(Location $origin, array $data): void
    {
        foreach (['address_line', 'city'] as $field) {
            if (blank($origin->$field)) $origin->$field = $data[$field] ?? null;
            if (blank($origin->$field)) throw ValidationException::withMessages([$field => 'Completa indirizzo e città della sede di partenza.']);
        }
    }
}
