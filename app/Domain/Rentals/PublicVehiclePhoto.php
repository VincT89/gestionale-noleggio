<?php

namespace App\Domain\Rentals;

use App\Models\{Vehicle, VehicleProduct};
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class PublicVehiclePhoto
{
    public const MAX_SEGMENT_PHOTO_BYTES = 5 * 1024 * 1024;

    /** @return array{mime_type: string, is_reference: bool, disk?: string, path?: string, media_id?: int, management_origin?: string}|null */
    public function forVehicle(Vehicle $vehicle, bool $allowRemote = true): ?array
    {
        $segment = $vehicle->product;
        $media = $segment ? $this->segmentMedia($segment) : null;
        if ($media) {
            if ($photo = $this->localSegmentMedia($media)) return $photo;
            if ($allowRemote && ($origin = $this->managementOrigin()) !== null) {
                return ['management_origin' => $origin, 'media_id' => (int) $media->getKey(),
                    'mime_type' => $media->mime_type, 'is_reference' => true];
            }
        }

        return $this->fallbackPhoto($vehicle);
    }

    /** @return array{disk: string, path: string, mime_type: string, is_reference: bool, media_id: int}|null */
    public function localSegmentPhoto(VehicleProduct $segment): ?array
    {
        $media = $this->segmentMedia($segment);

        return $media ? $this->localSegmentMedia($media) : null;
    }

    /** @return array{disk: string, path: string, mime_type: string, is_reference: bool}|null */
    public function fallbackPhoto(Vehicle $vehicle): ?array
    {
        if ($photo = $this->availablePhoto($vehicle->getMedia('vehicle_photos'), false)) return $photo;

        $make = $this->normalize($vehicle->make);
        $model = $this->normalize($vehicle->model);
        foreach (config('public_car_images', []) as $reference) {
            $makes = array_map($this->normalize(...), $reference['makes']);
            $models = array_map($this->normalize(...), $reference['models']);
            if (!in_array($make, $makes, true) || !in_array($model, $models, true)) {
                continue;
            }

            if (in_array($reference['mime_type'], VehicleProduct::PHOTO_MIME_TYPES, true)
                && Storage::disk('car_models')->exists($reference['file'])) {
                return ['disk' => 'car_models', 'path' => $reference['file'], 'mime_type' => $reference['mime_type'], 'is_reference' => true];
            }
        }

        return null;
    }

    private function segmentMedia(VehicleProduct $segment): ?Media
    {
        return $segment->getMedia('segment_photo')
            ->sortByDesc('id')
            ->first(fn (Media $media) => in_array($media->mime_type, VehicleProduct::PHOTO_MIME_TYPES, true));
    }

    private function localSegmentMedia(Media $media): ?array
    {
        try {
            $photo = $this->availablePhoto([$media], true);
        } catch (FilesystemException | InvalidArgumentException $exception) {
            report($exception);
            return null;
        }

        return $photo ? $photo + ['media_id' => (int) $media->getKey()] : null;
    }

    /** Il sito pubblico può leggere il file da ERA quando condivide il database ma ha uno storage distinto. */
    private function managementOrigin(): ?string
    {
        $publicHost = config('public_cars.domain');
        $origin = rtrim((string) config('public_cars.management_url'), '/');
        $parts = parse_url($origin);
        if (!$publicHost || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
            || strcasecmp($parts['host'], $publicHost) === 0 || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        return $origin;
    }

    private function availablePhoto(iterable $images, bool $isReference): ?array
    {
        foreach ($images as $media) {
            if (!in_array($media->mime_type, VehicleProduct::PHOTO_MIME_TYPES, true)) continue;
            $path = $media->getPathRelativeToRoot();
            if (Storage::disk($media->disk)->exists($path)) {
                return ['disk' => $media->disk, 'path' => $path, 'mime_type' => $media->mime_type, 'is_reference' => $isReference];
            }
        }
        return null;
    }

    private function normalize(?string $value): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($value ?? '')));
    }
}
