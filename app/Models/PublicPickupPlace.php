<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PublicPickupPlace extends Model
{
    public const RADIUS_ORIGIN = 'delivery_origin';
    public const KINDS = ['airport' => 'Aeroporto', 'port' => 'Porto', 'station' => 'Stazione', 'city' => 'Città', 'area' => 'Zona', 'location' => 'Punto di ritiro'];

    protected $fillable = ['name', 'city', 'kind', 'address_line', 'country_code', 'identity_key'];

    public function deliveries(): HasMany { return $this->hasMany(PublicDeliveryLocation::class); }

    public static function identity(array $data): string
    {
        $parts = array_map(fn ($field) => mb_strtolower(preg_replace('/\s+/u', ' ', trim($data[$field] ?? ''))),
            ['name', 'city', 'address_line', 'country_code']);
        return hash('sha256', json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function getLabelAttribute(): string
    {
        $type = $this->kind === self::RADIUS_ORIGIN ? 'Partenza per consegne' : self::KINDS[$this->kind];
        return $this->name.($this->city ? ' — '.$this->city : '').' ('.$type.')';
    }

    public function getPublicLabelAttribute(): string
    {
        /** Public transport locations remain recognizable; private rental offices reveal no supplier name. */
        if (\App\Domain\Rentals\PublicPickupDirectory::standardGroup($this)) return $this->name;
        return in_array($this->kind, ['location', self::RADIUS_ORIGIN], true) ? 'Punto di ritiro'.($this->city ? ' — '.$this->city : '') : $this->label;
    }
}
