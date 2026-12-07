<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class VehicleProduct extends Model
{
    public const PUBLIC_RENTAL_CATEGORIES = [
        'standard' => 'Standard — età minima 21 anni',
        'suv' => 'SUV — età minima 21 anni',
        'luxury' => 'Luxury / speciali — età minima 24 anni',
    ];

    protected $fillable = ['name', 'description', 'public_rental_category'];

    public function minimumPublicDriverAge(): ?int
    {
        return match ($this->public_rental_category) {
            'standard', 'suv' => 21,
            'luxury' => 24,
            default => null,
        };
    }

    public function setNameAttribute(string $value): void
    {
        $this->attributes['name'] = Str::squish($value);
        $this->attributes['name_key'] = mb_strtolower($this->attributes['name']);
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }
}
