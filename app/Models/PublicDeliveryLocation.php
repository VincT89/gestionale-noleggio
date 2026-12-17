<?php

namespace App\Models;

use Illuminate\Database\Eloquent\{Builder, Model};
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PublicDeliveryLocation extends Model
{
    public const PRICING_FIXED = 'fixed';

    public const PRICING_PER_KM = 'per_km';

    protected $fillable = ['organization_id', 'public_pickup_place_id', 'location_id', 'is_active', 'fixed_pickup_enabled', 'custom_delivery_enabled', 'delivery_area', 'delivery_origin_location_id', 'delivery_radius_km', 'custom_delivery_fee_cents', 'custom_delivery_rate_per_km_cents'];
    protected $casts = ['is_active' => 'boolean', 'fixed_pickup_enabled' => 'boolean', 'custom_delivery_enabled' => 'boolean', 'delivery_radius_km' => 'decimal:2', 'custom_delivery_fee_cents' => 'integer', 'custom_delivery_rate_per_km_cents' => 'integer'];

    public function deliveryPricingMode(): string
    {
        return $this->custom_delivery_rate_per_km_cents === null ? self::PRICING_FIXED : self::PRICING_PER_KM;
    }

    public function deliveryPriceAttributes(string $mode, ?float $price): array
    {
        $cents = $price === null ? null : (int) round($price * 100);
        if ($mode === self::PRICING_PER_KM) {
            return ['custom_delivery_rate_per_km_cents' => $cents, 'custom_delivery_fee_cents' => null];
        }

        return ['custom_delivery_fee_cents' => $cents]
            + ($this->custom_delivery_rate_per_km_cents === null ? [] : ['custom_delivery_rate_per_km_cents' => null]);
    }

    public function place(): BelongsTo { return $this->belongsTo(PublicPickupPlace::class, 'public_pickup_place_id'); }
    public function location(): BelongsTo { return $this->belongsTo(Location::class); }
    public function origin(): BelongsTo { return $this->belongsTo(Location::class, 'delivery_origin_location_id'); }
    public function organization(): BelongsTo { return $this->belongsTo(Organization::class); }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where(fn ($service) => $service->where('fixed_pickup_enabled', true)->orWhere('custom_delivery_enabled', true))
            ->whereHas('organization', fn ($q) => $q->where('is_active', true))
            ->whereHas('location', fn ($q) => $q->whereColumn('locations.organization_id', 'public_delivery_locations.organization_id'));
    }

    /** The caller holds the organization lock shared with reservations. Existing hotel coverage and bookings keep their location. */
    public static function activateAt(Organization $organization, PublicPickupPlace $place): self
    {
        $delivery = static::whereBelongsTo($organization)->where('public_pickup_place_id', $place->id)->first();
        if ($delivery) {
            $delivery->update(['is_active' => true, 'fixed_pickup_enabled' => true]);
            return $delivery;
        }

        $location = Location::create(['organization_id' => $organization->id] + $place->only(['name', 'city', 'address_line', 'country_code']));
        return static::create(['organization_id' => $organization->id, 'public_pickup_place_id' => $place->id,
            'location_id' => $location->id, 'is_active' => true, 'fixed_pickup_enabled' => true]);
    }

    /** An address delivery can have a separately selected standard return point of the same renter. */
    public function meetingPoint(): self
    {
        return $this->relationLoaded('standardReturn') ? $this->getRelation('standardReturn') : $this;
    }

    /** Existing offer locations remain explicit pickup points; no surrounding area is inferred. */
    public static function forLocation(Location $location): self
    {
        $data = $location->only(['name', 'city', 'address_line', 'country_code']);
        $place = PublicPickupPlace::firstOrCreate(['identity_key' => PublicPickupPlace::identity($data)], $data + ['kind' => 'location']);
        return static::firstOrCreate(['organization_id' => $location->organization_id, 'public_pickup_place_id' => $place->id],
            ['location_id' => $location->id, 'is_active' => true]);
    }
}
