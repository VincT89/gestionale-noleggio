<?php

namespace App\Http\Controllers;

use App\Domain\Rentals\PublicVehiclePhoto;
use App\Models\{PublicDeliveryLocation, VehiclePricelist};
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PublicSegmentPhotoController extends Controller
{
    public function __invoke(PublicVehiclePhoto $photos, string $pricelist, string $media): StreamedResponse
    {
        $offer = VehiclePricelist::forPublicRental()->with('vehicle.product.media')->findOrFail($pricelist);
        abort_unless(PublicDeliveryLocation::available()->where('organization_id', $offer->renter_org_id)->exists(), 404);

        $segment = $offer->vehicle->product;
        abort_unless($segment, 404);

        try {
            /** A requested file must be the current representative photo of the vehicle’s segment. */
            $photo = $photos->localSegmentPhoto($segment);
            abort_unless($photo && (string) $photo['media_id'] === $media, 404);
            $disk = Storage::disk($photo['disk']);
            $size = $disk->size($photo['path']);
            abort_unless($size > 0 && $size <= PublicVehiclePhoto::MAX_SEGMENT_PHOTO_BYTES, 404);
            $stream = $disk->readStream($photo['path']);
        } catch (FilesystemException | InvalidArgumentException $exception) {
            report($exception);
            abort(404);
        }

        abort_unless(is_resource($stream), 404);

        return response()->stream(static function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $photo['mime_type'],
            'Content-Length' => (string) $size,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
