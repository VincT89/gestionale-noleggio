<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class VehicleProduct extends Model implements HasMedia
{
    use InteractsWithMedia;

    public const PHOTO_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('segment_photo')->useDisk(config('filesystems.default', 'public'))
            ->acceptsMimeTypes(self::PHOTO_MIME_TYPES);
    }

    public function currentSegmentPhoto(): ?Media
    {
        return $this->getMedia('segment_photo')
            ->sortByDesc('id')
            ->first(fn (Media $media) => in_array($media->mime_type, self::PHOTO_MIME_TYPES, true));
    }

    public const PUBLIC_RENTAL_CATEGORIES = [
        'standard' => 'Standard',
        'suv' => 'SUV',
        'luxury' => 'Luxury / speciali — esclusi per i neopatentati',
    ];

    protected $fillable = ['name', 'description', 'public_display_name', 'public_rental_category'];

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
