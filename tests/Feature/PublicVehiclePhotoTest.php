<?php

namespace Tests\Feature;

use App\Domain\Rentals\PublicVehiclePhoto;
use App\Domain\Rentals\PublicVehicleSearch;
use App\Models\Vehicle;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Support\PublicCarsTestCase;

class PublicVehiclePhotoTest extends PublicCarsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('car_models');
    }

    private function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jN5kAAAAASUVORK5CYII=');
    }

    public function test_admin_uploads_one_reference_photo_for_all_cars_of_a_segment(): void
    {
        config(['filesystems.default' => 'public']);
        $first = $this->offer();
        $segment = $first->vehicle->product;
        $second = $this->offer(2, vehicle: ['vehicle_product_id' => $segment->id]);
        $url = route('fleet-products.photo', $segment);
        $preview = route('fleet-products.photo.show', $segment);
        $this->get($preview)->assertRedirect(route('login'));
        $this->actingAs($this->publisher())->postJson($url, ['segment_photo' => UploadedFile::fake()->createWithContent('note.txt', 'test')])
            ->assertUnprocessable()->assertJsonValidationErrors('segment_photo');
        $this->post($url, ['segment_photo' => UploadedFile::fake()->createWithContent('segmento.png', $this->png())])
            ->assertSessionHasNoErrors()->assertRedirect(route('fleet-products.edit', $segment));
        $this->assertCount(1, $segment->fresh()->getMedia('segment_photo'));
        $this->get(route('fleet-products.edit', $segment))->assertOk()->assertSee('src="'.$preview, false);
        $response = $this->get($preview)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame($this->png(), $response->streamedContent());
        foreach ([$first, $second] as $offer) {
            $response = $this->get(route('public-cars.photo', $offer->pricelist_id))->assertOk()->assertHeader('Content-Type', 'image/png');
            $this->assertSame($this->png(), $response->streamedContent());
            $this->get(route('public-cars.show', ['pricelist' => $offer->pricelist_id] + $this->period()))
                ->assertOk()->assertSee('o similari');
        }
    }

    public function test_admin_is_told_when_the_registered_segment_photo_cannot_be_read(): void
    {
        config(['filesystems.default' => 'public']);
        $segment = $this->offer()->vehicle->product;
        $edit = route('fleet-products.edit', $segment);
        $preview = route('fleet-products.photo.show', $segment);
        $this->actingAs($this->publisher())
            ->post(route('fleet-products.photo', $segment), ['segment_photo' => UploadedFile::fake()->createWithContent('segmento.png', $this->png())])
            ->assertSessionHasNoErrors()->assertRedirect($edit);
        $photo = $segment->fresh()->getFirstMedia('segment_photo');
        Storage::disk($photo->disk)->delete($photo->getPathRelativeToRoot());

        $this->get($edit)->assertOk()
            ->assertSee('La foto è registrata, ma ERA non riesce a leggere il file.')
            ->assertDontSee('src="'.$preview, false);
        $this->get($preview)->assertNotFound();
    }

    public function test_failed_photo_upload_is_shown_on_the_form_and_keeps_the_previous_photo(): void
    {
        config(['filesystems.default' => 'public']);
        $segment = $this->offer()->vehicle->product;
        $edit = route('fleet-products.edit', $segment);
        $upload = route('fleet-products.photo', $segment);
        $this->actingAs($this->publisher())
            ->post($upload, ['segment_photo' => UploadedFile::fake()->createWithContent('segmento.png', $this->png())])
            ->assertSessionHasNoErrors()->assertRedirect($edit);
        $previousPhoto = $segment->fresh()->getFirstMedia('segment_photo');

        config(['filesystems.default' => 'inexistent_disk']);
        $this->from($edit)->post($upload, ['segment_photo' => UploadedFile::fake()->createWithContent('nuovo.png', $this->png())])
            ->assertRedirect($edit)->assertSessionHasErrorsIn('segmentPhoto', ['segment_photo'])->assertSessionMissing('status');
        $this->assertSame($previousPhoto->id, $segment->fresh()->getFirstMedia('segment_photo')->id);
        Storage::disk($previousPhoto->disk)->assertExists($previousPhoto->getPathRelativeToRoot());
    }

    public function test_unreadable_replacement_leaves_the_previous_segment_photo_visible(): void
    {
        config(['filesystems.default' => 'public']);
        $offer = $this->offer();
        $segment = $offer->vehicle->product;
        $upload = route('fleet-products.photo', $segment);
        $this->actingAs($this->publisher())
            ->post($upload, ['segment_photo' => UploadedFile::fake()->createWithContent('prima.png', $this->png())])
            ->assertSessionHasNoErrors();
        $original = $segment->fresh()->currentSegmentPhoto();

        $disk = Storage::disk('public');
        $unreadableDisk = Mockery::mock($disk);
        $unreadableDisk->shouldReceive('readStream')->once()->andReturn(false);
        Storage::set('public', $unreadableDisk);
        $this->post($upload, ['segment_photo' => UploadedFile::fake()->image('nuova.png', 2, 2)])
            ->assertRedirect(route('fleet-products.edit', $segment))
            ->assertSessionHasErrorsIn('segmentPhoto', ['segment_photo' => 'ERA non riesce a leggere la foto appena caricata. Prova a caricarla di nuovo.'])
            ->assertSessionMissing('status');
        Storage::set('public', $disk);

        $this->assertSame([$original->id], $segment->fresh()->getMedia('segment_photo')->modelKeys());
        $this->assertSame($this->png(), $this->get(route('public-cars.photo', $offer->pricelist_id))->assertOk()->streamedContent());
    }

    public function test_public_site_uses_the_current_segment_photo_even_when_era_has_separate_storage(): void
    {
        $managementOrigin = 'https://era.example.test';
        $publicOrigin = 'https://rent.example.test';
        config([
            'filesystems.default' => 'public',
            'public_cars.domain' => 'rent.example.test',
            'public_cars.management_url' => $managementOrigin,
        ]);
        $offer = $this->offer(vehicle: ['make' => 'Toyota', 'model' => 'Yaris']);
        $segment = $offer->vehicle->product;
        $pricelist = $offer->pricelist_id;
        $upload = $managementOrigin.route('fleet-products.photo', $segment, false);
        $publicPhoto = $publicOrigin.route('public-cars.photo', $pricelist, false);
        $eraDisk = Storage::disk('public');
        $publicDisk = Storage::fake('amd-rent-segment-photo-test');
        $bytes = $this->png();
        Http::preventStrayRequests();

        $this->actingAs($this->publisher())->post($upload, ['segment_photo' => UploadedFile::fake()->createWithContent('prima.png', $bytes)])
            ->assertRedirect()->assertSessionHasNoErrors();
        $firstPhoto = $segment->fresh()->getFirstMedia('segment_photo');
        $firstUrl = $managementOrigin.route('amd-rent.segment-photo', ['pricelist' => $pricelist, 'media' => $firstPhoto->id], false);
        $this->get($publicPhoto)->assertOk()->assertHeader('Content-Type', 'image/png');
        Http::assertNothingSent();

        /** The public request shares the media row, while its local disk has no copy of that file. */
        Storage::set('public', $publicDisk);
        Http::fake([$firstUrl => Http::response($bytes, 200, ['Content-Type' => 'image/png'])]);
        $searchUrl = $publicOrigin.route('public-cars.index', $this->period(), false);
        $firstPhotoPath = route('public-cars.photo', ['pricelist' => $pricelist, 'v' => $firstPhoto->id], false);
        $this->get($searchUrl)->assertOk()
            ->assertViewHas('results', fn ($results) => $results->first()['has_photo'] && $results->first()['photo_is_reference'])
            ->assertSee($firstPhotoPath, false);
        $image = $this->get($publicPhoto)->assertOk()->assertHeader('Content-Type', 'image/png')->assertContent($bytes);
        $this->assertTrue($image->baseResponse->headers->hasCacheControlDirective('no-store'));
        Http::assertSent(fn ($request) => $request->url() === $firstUrl);

        Storage::set('public', $eraDisk);
        $newFile = UploadedFile::fake()->image('nuova.png', 2, 2);
        $newBytes = $newFile->getContent();
        $this->post($upload, ['segment_photo' => $newFile])
            ->assertRedirect()->assertSessionHasNoErrors();
        $replacement = $segment->fresh()->getFirstMedia('segment_photo');
        $newUrl = $managementOrigin.route('amd-rent.segment-photo', ['pricelist' => $pricelist, 'media' => $replacement->id], false);
        $this->assertNotSame($firstPhoto->id, $replacement->id);
        $this->assertCount(1, $segment->fresh()->getMedia('segment_photo'));
        $eraDisk->assertMissing($firstPhoto->getPathRelativeToRoot());
        $this->get($firstUrl)->assertNotFound();

        Storage::set('public', $publicDisk);
        Storage::disk('car_models')->put('toyota-yaris.png', $bytes);
        Http::fake([$newUrl => Http::sequence()
            ->push($newBytes, 200, ['Content-Type' => 'image/png'])->push('', 404)]);
        $newPhotoPath = route('public-cars.photo', ['pricelist' => $pricelist, 'v' => $replacement->id], false);
        $this->get($searchUrl)->assertOk()->assertSee($newPhotoPath, false)->assertDontSee($firstPhotoPath, false);
        $this->get($publicPhoto)->assertOk()->assertContent($newBytes);
        Http::assertSent(fn ($request) => $request->url() === $newUrl);
        $fallback = $this->get($publicPhoto)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame($bytes, $fallback->streamedContent());
    }

    public function test_management_serves_only_current_segment_media_for_public_pricelists(): void
    {
        $managementOrigin = 'https://era.example.test';
        config(['public_cars.management_url' => $managementOrigin]);
        $offer = $this->offer();
        $vehicle = $offer->vehicle;
        $pricelist = $offer->pricelist_id;
        $bytes = $this->png();
        $photo = $vehicle->product->addMedia(UploadedFile::fake()->createWithContent('segmento.png', $bytes))
            ->toMediaCollection('segment_photo', 'public');
        $vehiclePhoto = $vehicle->addMedia(UploadedFile::fake()->image('auto.png', 2, 2))
            ->toMediaCollection('vehicle_photos', 'public');
        $sourceUrl = $managementOrigin.route('amd-rent.segment-photo', ['pricelist' => $pricelist, 'media' => $photo->id], false);
        $otherUrl = $managementOrigin.route('amd-rent.segment-photo', ['pricelist' => $pricelist, 'media' => $vehiclePhoto->id], false);

        $source = $this->get($sourceUrl)->assertOk()
            ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertTrue($source->baseResponse->headers->hasCacheControlDirective('no-store'));
        $this->assertSame($bytes, $source->streamedContent());
        $this->get($otherUrl)->assertNotFound();

        DB::table('public_delivery_locations')->update(['is_active' => false]);
        $this->get($sourceUrl)->assertNotFound();
        DB::table('public_delivery_locations')->update(['is_active' => true]);
        $offer->pricelist->update(['status' => 'archived', 'active_flag' => null]);
        $this->get($sourceUrl)->assertNotFound();
    }

    public function test_model_image_is_served_and_clearly_labelled_in_results_and_detail(): void
    {
        $offer = $this->offer(vehicle: ['make' => 'Toyota', 'model' => 'Yaris']);
        Storage::disk('car_models')->put('toyota-yaris.png', $this->png());

        $this->get(route('public-cars.index', $this->period()))->assertOk()
            ->assertSee('Immagine indicativa del modello')
            ->assertViewHas('results', fn ($results) => $results->first()['has_photo'] && $results->first()['photo_is_reference']);
        $this->get(route('public-cars.show', ['pricelist' => $offer->id] + $this->period()))->assertOk()
            ->assertSee('Colore e allestimento possono variare.');
        $response = $this->get(route('public-cars.photo', $offer))->assertOk()
            ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($this->png(), $response->streamedContent());
    }

    public function test_photos_use_active_pricelists_without_legacy_publication(): void
    {
        $offer = $this->offer(vehicle: ['make' => 'Toyota', 'model' => 'Yaris'], offer: ['is_published' => false]);
        Storage::disk('car_models')->put('toyota-yaris.png', $this->png());

        $this->get(route('public-cars.photo', $offer))->assertOk();
        $this->get(route('public-cars.preview.photo', $offer))->assertRedirect(route('login'));
        $this->actingAs($this->publisher())->get(route('public-cars.preview.photo', $offer))->assertOk();
        $this->get(route('public-cars.preview.index', $this->period()))->assertOk()
            ->assertSee('Immagine indicativa del modello')->assertDontSee('Anteprima riservata');
        $this->assertFalse($offer->fresh()->is_published);
        $offer->pricelist->update(['status' => 'archived', 'active_flag' => null]);
        $this->get(route('public-cars.photo', $offer))->assertNotFound();
    }

    public function test_real_photo_wins_even_when_an_earlier_attachment_is_missing(): void
    {
        $offer = $this->offer(vehicle: ['make' => 'Toyota', 'model' => 'Yaris']);
        Storage::disk('car_models')->put('toyota-yaris.png', $this->png());
        foreach ([100, 101] as $id) {
            DB::table('media')->insert([
                'id' => $id, 'model_type' => Vehicle::class, 'model_id' => 1,
                'collection_name' => 'vehicle_photos', 'name' => 'Foto di prova', 'file_name' => 'photo.png',
                'mime_type' => 'image/png', 'disk' => 'public', 'order_column' => $id,
            ]);
        }
        $photo = $offer->vehicle->getMedia('vehicle_photos')->last();
        Storage::disk('public')->put($photo->getPathRelativeToRoot(), $this->png());

        $resolved = app(PublicVehiclePhoto::class)->forVehicle($offer->vehicle);
        $this->assertSame('public', $resolved['disk']);
        $this->assertSame($photo->getPathRelativeToRoot(), $resolved['path']);
        $this->assertFalse($resolved['is_reference']);
        $this->get(route('public-cars.index', $this->period()))->assertOk()
            ->assertDontSee('Immagine indicativa')->assertDontSee('Foto non disponibile');
        $this->get(route('public-cars.photo', $offer))->assertOk();
    }

    public function test_only_exact_make_and_model_aliases_are_matched(): void
    {
        Storage::disk('car_models')->put('toyota-yaris.png', $this->png());
        $this->offer(vehicle: ['make' => '  TOYOTA ', 'model' => ' yARIs ']);
        $this->offer(2, vehicle: ['make' => 'Toyota', 'model' => 'Yaris Cross']);
        $this->offer(3, vehicle: ['make' => 'Altra marca', 'model' => 'Yaris']);

        $results = app(PublicVehicleSearch::class)->search(\App\Models\VehiclePricelist::forPublicRental(), $this->period())->keyBy('id');
        $this->assertTrue($results[1]['photo_is_reference']);
        $this->assertFalse($results[2]['has_photo']);
        $this->assertFalse($results[3]['has_photo']);
        $this->assertSame(' yARIs ', DB::table('vehicles')->where('id', 1)->value('model'));
    }

    public function test_missing_reference_file_keeps_a_working_placeholder(): void
    {
        $offer = $this->offer(vehicle: ['make' => 'Toyota', 'model' => 'Yaris']);
        $this->get(route('public-cars.index', $this->period()))->assertOk()
            ->assertSee('Foto non disponibile')->assertDontSee('Immagine indicativa');
        $this->get(route('public-cars.photo', $offer))->assertNotFound();
    }

    public function test_other_media_collections_and_unsupported_types_are_never_car_photos(): void
    {
        $offer = $this->offer(vehicle: ['make' => 'Toyota', 'model' => 'Yaris']);
        Storage::disk('car_models')->put('toyota-yaris.png', $this->png());
        DB::table('media')->insert([
            ['id' => 100, 'model_type' => Vehicle::class, 'model_id' => 1, 'collection_name' => 'vehicle_damages', 'name' => 'Danno di prova', 'file_name' => 'photo.png', 'mime_type' => 'image/png', 'disk' => 'public'],
            ['id' => 101, 'model_type' => Vehicle::class, 'model_id' => 1, 'collection_name' => 'vehicle_photos', 'name' => 'Formato non supportato', 'file_name' => 'photo.svg', 'mime_type' => 'image/svg+xml', 'disk' => 'public'],
        ]);
        foreach ($offer->vehicle->media as $media) Storage::disk('public')->put($media->getPathRelativeToRoot(), $this->png());

        $resolved = app(PublicVehiclePhoto::class)->forVehicle($offer->vehicle);
        $this->assertSame('car_models', $resolved['disk']);
        $this->assertTrue($resolved['is_reference']);
    }
}
