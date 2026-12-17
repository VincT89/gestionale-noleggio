<?php

namespace App\Http\Controllers;

use App\Domain\Rentals\{DeliveryRadiusSettings, PublicPickupDirectory};
use App\Models\{Location, Organization, PublicDeliveryLocation, PublicPickupPlace};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Gate};
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Services\Geocoding\{NominatimSearch, PlaceSearchUnavailable, PlaceSelection};

class PublicDeliveryLocationController extends Controller
{
    private const PRICE_MESSAGES = [
        'custom_delivery_fee.*' => 'Indica il prezzo complessivo di consegna e ritiro. Inserisci 0 se il servizio è gratuito.',
        'custom_delivery_rate_per_km.*' => 'Indica la tariffa in euro per chilometro, IVA inclusa, con al massimo due decimali.',
    ];

    private function priceRules(Request $request, bool $required, bool $disabled): array
    {
        $perKm = $request->input('delivery_pricing_mode') === PublicDeliveryLocation::PRICING_PER_KM;
        $amount = [Rule::requiredIf($required), 'nullable', 'numeric', 'between:0,100000', 'decimal:0,2'];

        return [
            'delivery_pricing_mode' => [Rule::excludeIf($disabled), 'sometimes', 'required',
                Rule::in([PublicDeliveryLocation::PRICING_FIXED, PublicDeliveryLocation::PRICING_PER_KM])],
            'custom_delivery_fee' => [Rule::excludeIf($disabled || $perKm), ...$amount],
            'custom_delivery_rate_per_km' => [Rule::excludeIf($disabled || !$perKm), ...$amount],
        ];
    }

    private function organizations(Request $request)
    {
        Gate::authorize('vehicle_pricing.update');
        abort_unless($request->user()->is_active && $request->user()->organization?->is_active, 403);
        return Organization::where('is_active', true)->when(!$request->user()->hasRole('admin'),
            fn ($q) => $q->whereKey($request->user()->organization_id));
    }

    public function index(Request $request, DeliveryRadiusSettings $radii)
    {
        $organizations = $this->organizations($request)->orderBy('name')->get();
        $request->validate(['organization_id' => ['nullable', 'integer'], 'base' => ['nullable', 'string', 'max:48']]);
        $selected = $organizations->firstWhere('id', $request->input('organization_id', $request->user()->organization_id));
        abort_unless($selected, 404);
        $deliveries = PublicDeliveryLocation::whereBelongsTo($selected)->with(['place', 'organization', 'origin'])->orderBy('id')->get();
        $activeGroups = $deliveries->filter(fn ($delivery) => $delivery->is_active && $delivery->fixed_pickup_enabled)
            ->map(fn ($delivery) => PublicPickupDirectory::groupForPlace($delivery->place))->filter()->unique()->values()->all();
        $origins = $selected->locations()->orderBy('name')->get();
        $bases = $radii->bases($selected, $origins, $deliveries);
        $radiusBaseKeys = $bases->filter(fn ($base) => $base['service'] !== null)
            ->mapWithKeys(fn ($base, $key) => [$base['service']->id => $key]);
        $standardLocations = $deliveries->filter(fn ($delivery) => PublicPickupDirectory::standardGroup($delivery->place) !== null)->pluck('location_id');
        $baseKey = $request->query('base', 'office');
        abort_unless($bases->has($baseKey), 404);
        return view('public-cars.delivery-locations', [
            'organizations' => $organizations, 'selected' => $selected, 'activeGroups' => $activeGroups,
            'origins' => $origins->whereNotIn('id', $standardLocations), 'bases' => $bases, 'radiusBaseKeys' => $radiusBaseKeys,
            'baseKey' => $baseKey, 'base' => $bases->get($baseKey),
            'deliveries' => $deliveries->reject(fn ($delivery) => PublicPickupDirectory::standardGroup($delivery->place) !== null
                || $delivery->place->kind === PublicPickupPlace::RADIUS_ORIGIN),
        ]);
    }

    public function saveAreas(Request $request, PublicPickupDirectory $directory)
    {
        $organizations = $this->organizations($request);
        $data = $request->validate([
            'organization_id' => ['required', 'integer'],
            'save_areas' => ['accepted'],
            'areas' => ['sometimes', 'array', 'max:3'],
            'areas.*' => ['required', 'string', 'distinct', Rule::in(array_keys(PublicPickupDirectory::BARI_GROUPS))],
        ]);
        $organization = $organizations->findOrFail($data['organization_id']);
        $directory->saveStandardAreas($organization, $data['areas'] ?? []);
        return redirect()->route('public-deliveries.index', ['organization_id' => $organization->id])
            ->with('status', 'Aree di ritiro salvate per '.$organization->name.'.');
    }

    public function saveRadius(Request $request, DeliveryRadiusSettings $radii)
    {
        $organizations = $this->organizations($request);
        $disable = $request->boolean('disable');
        $data = $request->validate([
            'organization_id' => ['required', 'integer'], 'base' => ['required', 'string', 'max:48'],
            'disable' => ['sometimes', 'boolean'], 'locate_origin' => ['sometimes', 'boolean'],
            'address_line' => ['nullable', 'string', 'max:191'], 'city' => ['nullable', 'string', 'max:128'],
            'delivery_radius_km' => [Rule::excludeIf($disable), 'required', 'numeric', 'min:0.01', 'max:999999.99', 'decimal:0,2'],
            'delivery_area' => ['nullable', 'string', 'max:500'], 'origin_query' => ['nullable', 'string', 'min:3', 'max:500'],
            'origin_choice' => ['nullable', 'uuid'],
        ] + $this->priceRules($request, true, $disable), self::PRICE_MESSAGES + [
            'delivery_radius_km.*' => 'Indica un raggio in km maggiore di zero con al massimo due decimali.',
        ]);
        $organization = $organizations->findOrFail($data['organization_id']);
        $key = $data['base'];
        $base = $radii->resolve($organization, $key);
        $origin = $base['origin'];
        if (!$disable && !$base['standard']) $radii->fillMissingOfficeAddress($origin, $data);
        $context = $radii->positionContext($organization, $key, $origin);
        $selection = app(PlaceSelection::class);
        $point = null;
        if (!$disable && !empty($data['origin_choice'])) {
            $point = $selection->resolve($data['origin_choice'], context: $context);
            if (!$point) throw ValidationException::withMessages(['origin_choice' => 'La posizione non è più valida per questa partenza. Cercala nuovamente.']);
        }
        if (!$disable && ($request->boolean('locate_origin') || (!$point && !$radii->positionIsValid($origin)))) {
            $query = $data['origin_query'] ?? implode(', ', array_filter([$base['standard'] ? $origin->name : $origin->address_line, $origin->city, $origin->country_code]));
            return $this->showOriginChoices($context, $query, $origin, $organization, route('public-deliveries.radius'),
                array_intersect_key($data, array_flip(['organization_id', 'base', 'address_line', 'city', 'delivery_radius_km',
                    'delivery_pricing_mode', 'custom_delivery_fee', 'custom_delivery_rate_per_km', 'delivery_area'])));
        }
        $radii->save($organization, $key, $data, $point, $context);
        return redirect()->to(route('public-deliveries.index', ['organization_id' => $organization->id, 'base' => $key]).'#delivery-radius')
            ->with('status', ($disable ? 'Raggio disattivato' : 'Raggio di consegna salvato').' per '.$base['label'].'.');
    }

    private function showOriginChoices(string $context, string $query, Location $origin, Organization $organization, string $action, array $fields)
    {
        $choices = [];
        $lookupError = null;
        try {
            $choices = app(PlaceSelection::class)->issue(app(NominatimSearch::class)->search($query), $context);
        } catch (PlaceSearchUnavailable $exception) {
            $lookupError = $exception->getMessage();
        }
        return response()->view('public-cars.delivery-origin', compact('choices', 'lookupError', 'query', 'origin', 'organization', 'action', 'fields'))
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function store(Request $request)
    {
        $organizations = $this->organizations($request);
        $request->validate(['pickup_group' => ['nullable', Rule::in(array_keys(PublicPickupDirectory::BARI_GROUPS))]]);
        $group = $request->input('pickup_group');
        /** Selecting a named area explicitly sets its city and type for a new meeting point. */
        if ($group && !$request->filled('place_id')) {
            $request->merge(['city' => 'Bari', 'country_code' => 'IT', 'kind' => PublicPickupDirectory::BARI_GROUPS[$group]['kind']]);
        }
        $data = $request->validate([
            'organization_id' => ['required', 'integer'],
            'place_id' => ['bail', 'nullable', 'integer', 'exists:public_pickup_places,id'],
            'name' => [Rule::excludeIf($request->filled('place_id')), 'required_without:place_id', 'string', 'max:191'],
            'city' => ['required_without:place_id', 'nullable', 'string', 'max:128'],
            'kind' => ['required_without:place_id', 'nullable', Rule::in(array_keys(PublicPickupPlace::KINDS))],
            'address_line' => [Rule::requiredIf($group && !$request->filled('place_id')), 'nullable', 'string', 'max:191'],
            'country_code' => ['required_without:place_id', 'nullable', 'string', 'regex:/^[A-Z]{2}$/'],
            'confirm_delivery' => ['accepted'],
        ], ['confirm_delivery.accepted' => 'Conferma che puoi consegnare e ritirare le auto in questo luogo alle condizioni delle offerte.',
            'name.required_without' => 'Indica il nome del nuovo luogo.', 'city.required_without' => 'Indica la città del nuovo luogo.']);
        $organization = $organizations->findOrFail($data['organization_id']);
        DB::transaction(function () use ($data, $organization, $group) {
            // Share the organization lock used when reserving a vehicle.
            Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            if (!empty($data['place_id'])) {
                $place = PublicPickupPlace::findOrFail($data['place_id']);
            } else {
                $fields = array_intersect_key($data, array_flip(['name', 'city', 'kind', 'address_line', 'country_code']));
                $fields = array_map(fn ($value) => is_string($value) ? preg_replace('/\s+/u', ' ', trim($value)) : $value, $fields);
                $place = PublicPickupPlace::firstOrCreate(['identity_key' => PublicPickupPlace::identity($fields)], $fields);
            }
            /** A renter can activate their service, but cannot reclassify a shared place used by other suppliers. */
            if ($group && PublicPickupDirectory::groupForPlace($place) !== $group) {
                throw ValidationException::withMessages(['place_id' => 'Il punto non appartiene all’area scelta. Se la classificazione del luogo esistente è errata, chiedi all’amministratore di verificarla.']);
            }
            if ($group && trim((string) $place->address_line) === '') {
                throw ValidationException::withMessages(['place_id' => 'Il punto selezionato non ha un indirizzo o punto d’incontro preciso. Aggiungi un punto completo prima di attivare l’area.']);
            }
            abort_if(PublicPickupDirectory::standardGroup($place) || $place->kind === PublicPickupPlace::RADIUS_ORIGIN, 422, 'Usa le impostazioni del servizio di consegna.');
            PublicDeliveryLocation::activateAt($organization, $place);
        });
        return redirect()->route('public-deliveries.index', ['organization_id' => $organization->id])->with('status', 'Luogo di consegna attivato.');
    }

    public function update(Request $request, int $delivery)
    {
        $organizations = $this->organizations($request);
        $model = PublicDeliveryLocation::whereIn('organization_id', $organizations->select('id'))->findOrFail($delivery);
        abort_if(PublicPickupDirectory::standardGroup($model->place) || $model->place->kind === PublicPickupPlace::RADIUS_ORIGIN, 422, 'Usa le impostazioni del servizio di consegna.');
        $enable = $request->boolean('custom_delivery_enabled');
        $disable = $request->has('custom_delivery_enabled') && !$enable;
        $skipCoverage = $disable && !$request->boolean('locate_origin') && !$request->filled('origin_choice');
        $changesPrice = $request->hasAny(['delivery_pricing_mode', 'custom_delivery_fee', 'custom_delivery_rate_per_km']);
        $data = $request->validate([
            'is_active' => ['required', 'boolean'], 'custom_delivery_enabled' => ['sometimes', 'boolean'],
            'place_kind' => ['sometimes', 'required', Rule::in(array_keys(PublicPickupPlace::KINDS))],
            'delivery_area' => ['nullable', 'required_if:custom_delivery_enabled,1', 'string', 'max:500'],
            'delivery_origin_location_id' => [Rule::excludeIf($skipCoverage), 'nullable', Rule::requiredIf($enable), 'required_with:delivery_radius_km', 'integer', 'min:1'],
            'delivery_radius_km' => [Rule::excludeIf($skipCoverage), 'nullable', Rule::requiredIf($enable), 'required_with:delivery_origin_location_id', 'numeric', 'min:0.01', 'max:999999.99', 'decimal:0,2'],
            'origin_choice' => ['nullable', 'uuid'], 'origin_query' => ['nullable', 'string', 'min:3', 'max:500'],
            'locate_origin' => ['nullable', 'boolean'],
        ] + $this->priceRules($request, $enable || ($model->custom_delivery_enabled && $changesPrice), $disable), self::PRICE_MESSAGES + [
            'delivery_origin_location_id.*' => 'Scegli la sede da cui parti per la consegna.',
            'delivery_radius_km.*' => 'Indica il raggio di consegna in chilometri, maggiore di zero e con al massimo due decimali.',
        ]);
        if (array_key_exists('place_kind', $data)) abort_unless($request->user()->hasRole('admin'), 403);
        $origin = empty($data['delivery_origin_location_id']) ? null
            : Location::where('organization_id', $model->organization_id)->findOrFail($data['delivery_origin_location_id']);
        $context = 'origin:'.$model->id.':'.$origin?->id;
        if ($request->boolean('locate_origin')) {
            if (!$origin) throw ValidationException::withMessages(['delivery_origin_location_id' => 'Scegli prima la sede di partenza.']);
            $query = $data['origin_query'] ?? implode(', ', array_filter([$origin->address_line, $origin->city, $origin->country_code]));
            return $this->showOriginChoices($context, $query, $origin, $model->organization, route('public-deliveries.update', $model),
                array_intersect_key($data, array_flip(['is_active', 'custom_delivery_enabled', 'delivery_area', 'delivery_origin_location_id',
                    'delivery_radius_km', 'delivery_pricing_mode', 'custom_delivery_fee', 'custom_delivery_rate_per_km'])));
        }
        $point = empty($data['origin_choice']) ? null : app(PlaceSelection::class)->resolve($data['origin_choice'], context: $context);
        if (!empty($data['origin_choice']) && !$point) {
            throw ValidationException::withMessages(['origin_choice' => 'La posizione selezionata è scaduta o appartiene a un’altra sede. Cercala nuovamente.']);
        }
        if (!$disable && $origin && !$point && (!is_numeric($origin->lat) || !is_numeric($origin->lng)
            || abs((float) $origin->lat) > 90 || abs((float) $origin->lng) > 180)) {
            throw ValidationException::withMessages(['origin_choice' => 'Cerca e conferma la posizione della sede con OpenStreetMap prima di salvare il raggio.']);
        }
        DB::transaction(function () use ($model, $data, $origin, $point, $disable) {
            Organization::whereKey($model->organization_id)->lockForUpdate()->firstOrFail();
            $model->refresh();
            /** A shared public place can be reclassified only by an administrator, preserving its identity and address. */
            if (array_key_exists('place_kind', $data)) $model->place()->firstOrFail()->update(['kind' => $data['place_kind']]);
            if ($point && $origin) {
                Location::where('organization_id', $model->organization_id)->whereKey($origin->id)->lockForUpdate()->firstOrFail()
                    ->update(['lat' => $point['lat'], 'lng' => $point['lng']]);
            }
            $attributes = ['is_active' => (bool) $data['is_active']];
            if (array_key_exists('custom_delivery_enabled', $data)) {
                $attributes['custom_delivery_enabled'] = (bool) $data['custom_delivery_enabled'];
            }
            if ($disable) {
                $model->update($attributes);
                return;
            }
            if (isset($attributes['custom_delivery_enabled'])) $attributes['delivery_area'] = $data['delivery_area'] ?? null;
            $coverage = array_intersect_key($data, array_flip(['delivery_origin_location_id', 'delivery_radius_km']));
            $mode = $data['delivery_pricing_mode'] ?? PublicDeliveryLocation::PRICING_FIXED;
            $field = $mode === PublicDeliveryLocation::PRICING_PER_KM ? 'custom_delivery_rate_per_km' : 'custom_delivery_fee';
            if (array_key_exists($field, $data)) {
                $coverage += $model->deliveryPriceAttributes($mode, $data[$field] === null ? null : (float) $data[$field]);
            }
            $model->update($attributes + $coverage);
        });
        return redirect()->route('public-deliveries.index', ['organization_id' => $model->organization_id])->with('status', array_key_exists('place_kind', $data)
            ? 'Classificazione del luogo aggiornata.'
            : (array_key_exists('custom_delivery_enabled', $data)
            ? 'Servizio di consegna aggiornato.'
            : ($model->is_active ? 'Luogo riattivato.' : 'Luogo disattivato per le nuove prenotazioni. Le prenotazioni già confermate restano valide.')));
    }
}
