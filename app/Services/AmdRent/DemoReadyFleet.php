<?php

namespace App\Services\AmdRent;

use App\Domain\Rentals\PublicPickupDirectory;
use App\Models\{AmdRentOption, PublicPickupPlace};
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use RuntimeException;

final class DemoReadyFleet
{
    public const LOCATION = 'ready-v1-bari';

    /** This namespace creates artificial examples; it never classifies or copies the operational fleet. */
    public function preview(string $target): array
    {
        $name = Str::squish($target);
        if (ctype_digit($name)) $name = (string) DB::table('organizations')->where('id', (int) $name)->value('name');
        if (!preg_match('/^DEMO\s+\S/iu', $name) || mb_strlen($name) > 120) {
            throw new RuntimeException('Indicare un nome esplicitamente dimostrativo, per esempio "DEMO AMD Rent".');
        }
        foreach (['organizations' => ['vat'], 'locations' => ['notes'], 'vehicles' => ['notes', 'vehicle_product_id', 'insurance_rca_cents', 'insurance_kasko_cents', 'insurance_furto_cents'],
            'vehicle_products' => ['public_rental_category'], 'vehicle_pricelists' => ['notes', 'driver_age_supplements', 'second_driver_daily_cents'],
            'amd_rent_options' => ['is_available', 'franchise_multipliers', 'price_multiplier_bps']] as $table => $columns) {
            foreach ($columns as $column) {
                if (!Schema::hasColumn($table, $column)) throw new RuntimeException('Migrazioni incomplete: manca '.$table.'.'.$column.'.');
            }
        }
        if (DB::connection()->getTablePrefix() !== '' || !in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb', 'sqlite'], true)) {
            throw new RuntimeException('Configurazione database non supportata dalla demo pronta.');
        }
        $matches = DB::table('organizations')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->get(['id', 'name', 'type', 'is_active', 'deleted_at', 'updated_at', 'vat']);
        $renter = $matches->first();
        $plan = ['version' => 1, 'renter' => ['id' => $renter?->id, 'name' => $renter?->name ?? $name],
            'database' => ['driver' => DB::connection()->getDriverName(), 'host' => DB::connection()->getConfig('host'), 'name' => DB::connection()->getDatabaseName()],
            'defaults' => ['vehicles' => DemoReadyDefaults::vehicles(), 'price' => DemoReadyDefaults::price(), 'options' => DemoReadyDefaults::options()],
            'already_prepared' => false, 'snapshot' => [], 'errors' => [], 'warnings' => []];
        if ($matches->count() > 1) $plan['errors'][] = 'Nome DEMO ambiguo: usare un nuovo nome univoco.';
        if (!$renter && DB::table('organizations')->where('vat', $this->vat($name))->exists()) {
            $plan['errors'][] = 'Identità della demo già presente con un altro nome: nessuna nuova copia.';
        }
        if ($renter) {
            $id = (int) $renter->id;
            $plan['snapshot']['organization'] = (array) $renter;
            if ($renter->type !== 'renter' || !$renter->is_active || $renter->deleted_at !== null) {
                $plan['errors'][] = 'Il destinatario deve essere un noleggiatore DEMO attivo e non eliminato.';
            }
            foreach (['customers', 'rentals', 'public_bookings', 'amd_rent_enquiries', 'public_rental_offers', 'vehicle_assignments'] as $table) {
                $ownerColumn = $table === 'vehicle_assignments' ? 'renter_org_id' : 'organization_id';
                if (Schema::hasTable($table) && DB::table($table)->where($ownerColumn, $id)->exists()) {
                    $plan['errors'][] = 'Il profilo contiene dati operativi: la demo pronta non viene applicata.';
                }
            }
            $tables = ['vehicles' => ['admin_organization_id', $id], 'locations' => ['organization_id', $id],
                'vehicle_pricelists' => ['renter_org_id', $id], 'public_delivery_locations' => ['organization_id', $id], 'amd_rent_options' => ['organization_id', $id]];
            foreach ($tables as $table => [$column, $value]) {
                $plan['snapshot'][$table] = DB::table($table)->where($column, $value)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
            }
            $hasRows = collect($tables)->keys()->contains(fn ($table) => $plan['snapshot'][$table] !== []);
            if ($hasRows) {
                try {
                    $this->validatePrepared($plan, $id);
                    $plan['already_prepared'] = true;
                } catch (RuntimeException $exception) {
                    $plan['errors'][] = $exception->getMessage();
                }
            }
        }
        $plan['warnings'] = array_values(array_unique($plan['warnings']));
        $plan['fingerprint'] = hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $plan;
    }

    /** Stable IDs keep a renamed accessory from becoming a duplicate at the next invocation. */
    public static function manifest(string $notes, int $renter): array
    {
        $prefix = DemoFleet::marker($renter, 'location', self::LOCATION)."\n";
        if (!str_starts_with($notes, $prefix)) throw new RuntimeException('La sede non appartiene alla demo pronta riconosciuta.');
        try { $manifest = json_decode(substr($notes, strlen($prefix)), true, 16, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new RuntimeException('Registro della demo pronta non valido.'); }
        if (!is_array($manifest) || ($manifest['ready_demo'] ?? null) !== 1) throw new RuntimeException('Registro della demo pronta non valido.');
        foreach (['vehicles', 'options', 'places'] as $key) {
            if (!is_array($manifest[$key] ?? null)) throw new RuntimeException('Registro della demo pronta incompleto.');
        }
        return $manifest;
    }

    private function validatePrepared(array &$plan, int $id): void
    {
        $rows = $plan['snapshot'];
        if (count($rows['locations']) !== 1) throw new RuntimeException('Profilo con sedi estranee alla demo pronta: scegliere un nuovo nome DEMO.');
        $location = $rows['locations'][0];
        $manifest = self::manifest((string) $location['notes'], $id);
        $examples = DemoReadyDefaults::vehicles();
        $categories = DemoReadyDefaults::categories();
        if (count($rows['vehicles']) !== count($examples) || count($rows['vehicle_pricelists']) !== count($examples)
            || count($manifest['vehicles']) !== count($examples) || array_diff(array_keys($examples), array_keys($manifest['vehicles'])) !== []
            || count(array_unique(array_column($manifest['vehicles'], 'vehicle'))) !== count($examples)
            || count(array_unique(array_column($manifest['vehicles'], 'pricelist'))) !== count($examples)) {
            throw new RuntimeException('Flotta modificata, incompleta o appartenente a un’altra demo: nessuna riscrittura automatica.');
        }
        $productRows = [];
        foreach ($examples as $slot => $example) {
            $category = $example['category'];
            $ids = $manifest['vehicles'][$slot];
            foreach (['vehicle', 'product', 'pricelist'] as $key) {
                if (!is_int($ids[$key] ?? null) || $ids[$key] < 1) throw new RuntimeException('Riferimenti della demo non validi.');
            }
            $vehicle = collect($rows['vehicles'])->firstWhere('id', $ids['vehicle']);
            $price = collect($rows['vehicle_pricelists'])->firstWhere('id', $ids['pricelist']);
            $marker = DemoFleet::marker($id, 'vehicle', 'ready-v1-'.$slot);
            if (!$vehicle || !$price || $vehicle['notes'] !== $marker || !empty($vehicle['vin'])
                || $vehicle['plate'] !== self::plate($marker) || (int) $vehicle['vehicle_product_id'] !== $ids['product']
                || (int) $price['vehicle_id'] !== $ids['vehicle']) throw new RuntimeException('Auto o listino non riconosciuto: nessuna modifica.');
            $product = DB::table('vehicle_products')->where('id', $ids['product'])->first();
            if (!$product || $product->description !== DemoFleet::marker($id, 'product', hash('sha256', 'ready-v1-'.$category))
                || DB::table('vehicles')->where('vehicle_product_id', $ids['product'])->where('admin_organization_id', '!=', $id)->exists()
                || DB::table('vehicle_pricelists')->where('vehicle_id', $ids['vehicle'])->where('renter_org_id', '!=', $id)->exists()) {
                throw new RuntimeException('Segmento o auto condivisi fuori dalla demo: nessuna modifica.');
            }
            if (isset($productRows[$category]) && $productRows[$category]['id'] !== $product->id) {
                throw new RuntimeException('Segmenti della demo non coerenti: nessuna modifica.');
            }
            $productRows[$category] = (array) $product;
            if (!$vehicle['is_active'] || $vehicle['deleted_at'] !== null || !$price['active_flag'] || $price['status'] !== 'active'
                || !in_array($product->public_rental_category, $categories, true)
                || ($price['km_included_per_day'] !== null && (int) $price['km_included_per_day'] !== 100) || $price['extra_km_cents'] === null) {
                $plan['warnings'][] = 'Una configurazione manuale limita la visibilità di '.$category.': viene conservata.';
            }
        }
        $plan['snapshot']['vehicle_products'] = $productRows;
        $places = [];
        foreach (PublicPickupDirectory::BARI_GROUPS as $group => $definition) {
            $ids = $manifest['places'][$group] ?? [];
            $link = collect($rows['public_delivery_locations'])->firstWhere('id', $ids['delivery'] ?? null);
            $place = DB::table('public_pickup_places')->where('id', $ids['place'] ?? 0)->first();
            if (!$link || !$place || (int) $link['location_id'] !== (int) $location['id']
                || (int) $link['public_pickup_place_id'] !== (int) $place->id
                || DB::table('public_delivery_locations')->where('public_pickup_place_id', $place->id)->where('organization_id', '!=', $id)->exists()) {
                throw new RuntimeException('Luogo assente o condiviso fuori dalla demo: nessuna modifica.');
            }
            $places[] = (array) $place;
            if (!$link['is_active']) $plan['warnings'][] = $definition['name'].': disponibilità disattivata manualmente, conservata.';
        }
        $plan['snapshot']['public_pickup_places'] = $places;
        foreach (DemoReadyDefaults::options() as $key => $default) {
            $option = collect($rows['amd_rent_options'])->firstWhere('id', $manifest['options'][$key] ?? null);
            if (!$option || $option['kind'] !== $default['kind']) throw new RuntimeException('Protezione o accessorio rimosso: nessuna ricreazione automatica.');
        }
        if (DB::table('public_delivery_locations')->where('location_id', $location['id'])->where('organization_id', '!=', $id)->exists()) {
            throw new RuntimeException('Sede condivisa fuori dalla demo: nessuna modifica.');
        }
    }

    public function apply(string $target, string $fingerprint): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $fingerprint)) throw new RuntimeException('Serve l’impronta completa dell’anteprima.');
        $before = $this->preview($target);
        if ($before['errors']) throw new RuntimeException(implode(' ', $before['errors']));
        return DB::transaction(function () use ($target, $fingerprint, $before) {
            /** Establish the snapshot after locking: an earlier consistent read could hide a concurrent MySQL commit. */
            DB::table('organizations')->whereIn('type', ['admin', 'renter'])->where('name', $before['renter']['name'])
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $plan = $this->preview($target);
            if ($plan['errors']) throw new RuntimeException(implode(' ', $plan['errors']));
            if (!hash_equals($plan['fingerprint'], $fingerprint)) throw new RuntimeException('L’anteprima è cambiata: ripeterla prima di applicare.');
            if ($plan['already_prepared']) return ['renter' => $plan['renter']['id'], 'created' => false, 'vehicles' => count(DemoReadyDefaults::vehicles())];
            $id = $plan['renter']['id'] ?? $this->insert('organizations', ['name' => $plan['renter']['name'], 'type' => 'renter',
                'is_active' => true, 'vat' => $this->vat($plan['renter']['name'])]);
            $location = $this->insert('locations', ['organization_id' => $id, 'name' => 'DEMO - Sede dimostrativa Bari',
                'city' => 'Bari', 'country_code' => 'IT', 'address_line' => DemoPickupGroups::ADDRESS,
                'notes' => DemoFleet::marker($id, 'location', self::LOCATION)]);
            $manifest = ['ready_demo' => 1, 'vehicles' => [], 'options' => [], 'places' => []];
            $products = [];
            foreach (DemoReadyDefaults::vehicles() as $slot => $example) {
                $category = $example['category'];
                $products[$category] ??= $this->insert('vehicle_products', ['name' => 'DEMO '.$id.' - '.$example['label'],
                    'name_key' => mb_strtolower('DEMO '.$id.' - '.$example['label']), 'public_rental_category' => $category,
                    'description' => DemoFleet::marker($id, 'product', hash('sha256', 'ready-v1-'.$category))]);
                $product = $products[$category];
                $marker = DemoFleet::marker($id, 'vehicle', 'ready-v1-'.$slot);
                $plate = self::plate($marker);
                if (DB::table('vehicles')->where('plate', $plate)->exists()) throw new RuntimeException('Targa demo già presente: nessuna nuova copia.');
                $vehicle = $this->insert('vehicles', ['admin_organization_id' => $id, 'default_pickup_location_id' => $location,
                    'vehicle_product_id' => $product, 'plate' => $plate, 'vin' => null, 'make' => $example['make'], 'model' => $example['model'],
                    'year' => 2026, 'seats' => 5, 'fuel_type' => 'petrol', 'transmission' => $category === 'luxury' ? 'automatic' : 'manual',
                    'is_active' => true, 'notes' => $marker, 'insurance_rca_cents' => 50000, 'insurance_kasko_cents' => 100000,
                    'insurance_furto_cents' => 150000, 'lt_rental_monthly_cents' => 0]);
                $price = $this->insert('vehicle_pricelists', DemoReadyDefaults::price() + ['vehicle_id' => $vehicle, 'renter_org_id' => $id,
                    'km_included_per_day' => $example['km_per_day'], 'name' => 'DEMO - '.$example['label'], 'status' => 'active',
                    'active_flag' => true, 'is_active' => true, 'version' => 1, 'published_at' => now(),
                    'notes' => DemoFleet::marker($id, 'price', 'ready-v1-'.$slot)]);
                $manifest['vehicles'][$slot] = ['vehicle' => $vehicle, 'product' => $product, 'pricelist' => $price];
            }
            foreach (DemoReadyDefaults::options() as $key => $attributes) {
                $manifest['options'][$key] = AmdRentOption::create($attributes + ['organization_id' => $id])->id;
            }
            foreach (PublicPickupDirectory::BARI_GROUPS as $group => $definition) {
                $attributes = ['name' => 'DEMO '.$id.' - '.$definition['name'], 'city' => 'Bari', 'country_code' => 'IT',
                    'kind' => $definition['kind'], 'address_line' => DemoPickupGroups::ADDRESS];
                $attributes['identity_key'] = PublicPickupPlace::identity($attributes);
                if (DB::table('public_pickup_places')->where('identity_key', $attributes['identity_key'])->exists()) {
                    throw new RuntimeException('Un punto demo è già presente: nessun punto esistente viene riutilizzato automaticamente.');
                }
                $place = $this->insert('public_pickup_places', $attributes);
                $delivery = $this->insert('public_delivery_locations', ['organization_id' => $id, 'location_id' => $location,
                    'public_pickup_place_id' => $place, 'is_active' => true, 'custom_delivery_enabled' => true,
                    'delivery_area' => DemoMap::NOTICE, 'delivery_origin_location_id' => $location, 'delivery_radius_km' => null, 'custom_delivery_fee_cents' => 0]);
                $manifest['places'][$group] = ['place' => $place, 'delivery' => $delivery];
            }
            DB::table('locations')->where('id', $location)->update(['notes' => DemoFleet::marker($id, 'location', self::LOCATION)."\n".json_encode($manifest, JSON_THROW_ON_ERROR)]);
            return ['renter' => $id, 'created' => true, 'vehicles' => count($manifest['vehicles'])];
        });
    }

    public static function plate(string $marker): string
    {
        return 'DEMO'.strtoupper(substr(hash('sha256', $marker), 0, 12));
    }

    private function vat(string $name): string
    {
        /** The unique synthetic identifier serializes concurrent creation without assigning a real tax identifier. */
        return 'DEMO'.substr(hash('sha256', 'ready-v1:'.mb_strtolower($name)), 0, 28);
    }

    private function insert(string $table, array $attributes): int
    {
        foreach ($attributes as &$value) if (is_array($value)) $value = json_encode($value, JSON_THROW_ON_ERROR);
        unset($value);
        return DB::table($table)->insertGetId($attributes + ['created_at' => now(), 'updated_at' => now()]);
    }
}
