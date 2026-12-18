<?php

namespace App\Http\Controllers;

use App\Models\{Vehicle, VehicleProduct};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileCannotBeAdded;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class VehicleProductController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:120']]);
        $query = VehicleProduct::query()->withCount('vehicles');
        if (!empty($filters['q'])) {
            $query->where('name', 'like', '%'.$filters['q'].'%');
        }

        return view('fleet-products.index', [
            'products' => $query->orderBy('name')->orderBy('id')->paginate(20)->withQueryString(),
            'query' => $filters['q'] ?? '',
        ]);
    }

    public function store(Request $request)
    {
        $product = new VehicleProduct($this->validatedProduct($request));
        $product->created_by = $request->user()->id;
        $this->saveProduct($product);

        return redirect()->route('fleet-products.edit', $product)->with('status', 'Segmento creato. Ora puoi associare le auto della flotta.');
    }

    public function edit(Request $request, VehicleProduct $product)
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'members_q' => ['nullable', 'string', 'max:120'],
        ]);

        $photo = $product->currentSegmentPhoto();
        $stream = $photo ? $this->openPhoto($photo) : null;
        $photoAvailable = is_resource($stream);
        if ($photoAvailable) fclose($stream);

        return view('fleet-products.edit', [
            'product' => $product,
            'photoAvailable' => $photoAvailable,
            'photoId' => $photo?->id,
            'photoMissing' => $photo !== null && !$photoAvailable,
            'members' => $this->filterVehicles($product->vehicles()->withTrashed()->getQuery(), $filters['members_q'] ?? '')
                ->orderBy('plate')->orderBy('id')->paginate(25, ['*'], 'members_page')->withQueryString(),
            'candidates' => $this->filterVehicles(Vehicle::whereNull('vehicle_product_id'), $filters['q'] ?? '')
                ->orderBy('make')->orderBy('model')->orderBy('plate')->orderBy('id')->paginate(25, ['*'], 'candidates_page')->withQueryString(),
            'query' => $filters['q'] ?? '', 'membersQuery' => $filters['members_q'] ?? '',
        ]);
    }

    public function update(Request $request, VehicleProduct $product)
    {
        $product->fill($this->validatedProduct($request, $product));
        $this->saveProduct($product);

        return redirect()->route('fleet-products.edit', $product)->with('status', 'Segmento aggiornato.');
    }

    public function photo(Request $request, VehicleProduct $product)
    {
        $data = $request->validateWithBag('segmentPhoto', [
            'segment_photo' => ['bail', 'required', 'file', 'image', 'mimes:jpeg,png,webp', 'max:5120'],
        ], [
            'segment_photo.required' => 'Scegli una foto da caricare.',
            'segment_photo.uploaded' => 'Il caricamento è stato interrotto. Verifica che la foto pesi al massimo 5 MB e riprova.',
            'segment_photo.image' => 'Scegli una foto in formato JPG, PNG o WebP.',
            'segment_photo.mimes' => 'Scegli una foto in formato JPG, PNG o WebP.',
            'segment_photo.max' => 'La foto supera il limite di 5 MB. Scegli un file più piccolo.',
        ]);
        $file = $data['segment_photo'];
        $redirect = redirect()->route('fleet-products.edit', $product);

        try {
            $photo = DB::transaction(function () use ($product, $file) {
                $locked = VehicleProduct::whereKey($product->id)->lockForUpdate()->firstOrFail();
                $candidate = $locked->addMedia($file)->usingFileName(Str::uuid().'.'.$file->extension())->toMediaCollection('segment_photo');
                $stream = $this->openPhoto($candidate);
                $readable = is_resource($stream) && fgetc($stream) !== false;
                if (is_resource($stream)) fclose($stream);

                if (!$readable) {
                    $candidate->delete();
                    return null;
                }

                return $candidate;
            });
        } catch (FileCannotBeAdded | FilesystemException | InvalidArgumentException $exception) {
            report($exception);
            return $redirect->withErrors(['segment_photo' => 'ERA non è riuscita a salvare la foto del segmento. Riprova.'], 'segmentPhoto');
        }

        if ($photo === null) {
            return $redirect->withErrors(['segment_photo' => 'ERA non riesce a leggere la foto appena caricata. Prova a caricarla di nuovo.'], 'segmentPhoto');
        }

        /** Dopo il commit rimuove solo le foto precedenti, anche con due caricamenti ravvicinati. */
        try {
            $product->media()->where('collection_name', 'segment_photo')->where('id', '<', $photo->id)
                ->get()->each(fn (Media $previous) => $previous->delete());
        } catch (FilesystemException | InvalidArgumentException $exception) {
            report($exception);
        }

        return $redirect->with('status', 'Foto del segmento aggiornata.');
    }

    public function showPhoto(VehicleProduct $product)
    {
        $photo = $product->currentSegmentPhoto();
        $stream = $photo ? $this->openPhoto($photo) : null;
        abort_unless(is_resource($stream), 404);

        return response()->stream(static function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $photo->mime_type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return resource|null */
    private function openPhoto(Media $photo)
    {
        if (!in_array($photo->mime_type, VehicleProduct::PHOTO_MIME_TYPES, true)) return null;

        try {
            return Storage::disk($photo->disk)->readStream($photo->getPathRelativeToRoot());
        } catch (FilesystemException | InvalidArgumentException $exception) {
            report($exception);
            return null;
        }
    }

    public function attach(Request $request, VehicleProduct $product)
    {
        $data = $request->validate([
            'vehicle_ids' => ['required', 'array', 'min:1', 'max:200'],
            'vehicle_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ], ['vehicle_ids.required' => 'Seleziona almeno un’auto da associare.']);
        $ids = collect($data['vehicle_ids'])->map(fn ($id) => (int) $id)->sort()->values();

        $added = DB::transaction(function () use ($product, $ids) {
            VehicleProduct::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $vehicles = Vehicle::whereKey($ids->all())->orderBy('id')->lockForUpdate()->get();
            if ($vehicles->count() !== $ids->count()) {
                throw ValidationException::withMessages(['vehicle_ids' => 'Una delle auto selezionate non è più disponibile nella flotta. Aggiorna l’elenco.']);
            }
            if ($vehicles->contains(fn (Vehicle $vehicle) => $vehicle->vehicle_product_id !== null
                && (int) $vehicle->vehicle_product_id !== (int) $product->id)) {
                throw ValidationException::withMessages(['vehicle_ids' => 'Una delle auto appartiene già a un altro segmento. Rimuovila da quel segmento prima di associarla qui.']);
            }

            $added = 0;
            foreach ($vehicles as $vehicle) {
                if ($vehicle->vehicle_product_id === null) {
                    $vehicle->vehicle_product_id = $product->id;
                    $vehicle->save();
                    $added++;
                }
            }
            return $added;
        }, 3);

        return redirect()->route('fleet-products.edit', $product)
            ->with('status', $added ? 'Auto associate al segmento: '.$added.'.' : 'Le auto selezionate erano già associate a questo segmento.');
    }

    public function detach(VehicleProduct $product, int $vehicle)
    {
        DB::transaction(function () use ($product, $vehicle) {
            VehicleProduct::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $member = Vehicle::withTrashed()->whereKey($vehicle)->lockForUpdate()->firstOrFail();
            abort_unless((int) $member->vehicle_product_id === (int) $product->id, 404);
            $member->vehicle_product_id = null;
            $member->save();
        }, 3);

        return redirect()->route('fleet-products.edit', $product)->with('status', 'Associazione rimossa. L’auto resta nella flotta.');
    }

    private function filterVehicles(Builder $query, string $search): Builder
    {
        foreach (preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $query->where(fn (Builder $part) => $part->where('plate', 'like', '%'.$word.'%')
                ->orWhere('make', 'like', '%'.$word.'%')->orWhere('model', 'like', '%'.$word.'%'));
        }
        return $query;
    }

    private function validatedProduct(Request $request, ?VehicleProduct $product = null): array
    {
        $name = $request->input('name');
        if (is_string($name)) $request->merge(['name' => Str::squish($name)]);
        $displayName = $request->input('public_display_name');
        if (is_string($displayName)) {
            $displayName = Str::trim($displayName);
            $request->merge(['public_display_name' => $displayName === '' ? null : $displayName]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'public_display_name' => ['nullable', 'string', 'max:120'],
            'public_rental_category' => ['nullable', Rule::in(array_keys(VehicleProduct::PUBLIC_RENTAL_CATEGORIES))],
        ], [
            'public_display_name.string' => 'Inserisci un nome da mostrare su AMD Rent.',
            'public_display_name.max' => 'Il nome visualizzato su AMD Rent può contenere fino a 120 caratteri.',
        ]);
        validator(['name' => mb_strtolower($data['name'])], [
            'name' => [Rule::unique('vehicle_products', 'name_key')->ignore($product?->id)],
        ], ['name.unique' => 'Esiste già un segmento con questo nome.'])->validate();

        return $data;
    }

    private function saveProduct(VehicleProduct $product): void
    {
        try {
            $product->save();
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages(['name' => 'Esiste già un segmento con questo nome.']);
        }
    }
}
