<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

// Spatie Media Library
use Spatie\MediaLibrary\HasMedia as SpatieHasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Illuminate\Support\Str;
use Spatie\Image\Enums\Fit;

class Rental extends Model implements SpatieHasMedia
{
    use HasFactory, SoftDeletes;
    use InteractsWithMedia;

    protected $fillable = [
        'organization_id','vehicle_id','assignment_id','customer_id',
        'planned_pickup_at','planned_return_at','actual_pickup_at','actual_return_at',
        'pickup_location_id','return_location_id','status',
        'mileage_out','mileage_in','fuel_out_percent','fuel_in_percent',
        'notes','created_by', 'closed_at', 'closed_by',
        // facoltativi/denormalizzati se li usi:
        'amount','admin_fee_percent','admin_fee_amount','booking_channel','admin_fee_collected_amount','amd_extra_fee_percent',
        'second_driver_id',
        'final_amount_override',
        'number_id',
    ];

    protected $casts = [
        'planned_pickup_at' => 'datetime',
        'planned_return_at' => 'datetime',
        'actual_pickup_at'  => 'datetime',
        'actual_return_at'  => 'datetime',
        'closed_at'         => 'datetime',
        'closed_by'         => 'integer',
        'mileage_out'       => 'integer',
        'mileage_in'        => 'integer',
        'fuel_out_percent'  => 'integer',
        'fuel_in_percent'   => 'integer',
        'number_id'         => 'integer',
        'final_amount_override' => 'decimal:2',
    ];

    // -------------------------
    // Relazioni base
    // -------------------------
    public function organization()     { return $this->belongsTo(Organization::class); }
    public function vehicle()          { return $this->belongsTo(Vehicle::class); }
    public function assignment()       { return $this->belongsTo(VehicleAssignment::class); }
    public function customer()         { return $this->belongsTo(Customer::class); }
    public function pickupLocation()   { return $this->belongsTo(Location::class, 'pickup_location_id'); }
    public function returnLocation()   { return $this->belongsTo(Location::class, 'return_location_id'); }

    public function returnLocationLabel(): ?string
    {
        // An agreed public return address is kept until an operator associates
        // a verified location. Never substitute the supplier's pickup base.
        return $this->returnLocation?->name ?? ($this->contractSnapshot?->pricing_snapshot['return_address'] ?? null);
    }
    public function creator()          { return $this->belongsTo(User::class, 'created_by'); }

    public function publicBooking(): HasOne
    {
        return $this->hasOne(PublicBooking::class);
    }

    public function checklists(): HasMany
    {
        return $this->hasMany(RentalChecklist::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(RentalPhoto::class);
    }

    public function damages(): HasMany
    {
        return $this->hasMany(RentalDamage::class);
    }

    /**
     * Seconda guida (Customer) opzionale.
     */
    public function secondDriver()
    {
        return $this->belongsTo(Customer::class, 'second_driver_id');
    }

    // Helper per accesso diretto alle due checklist canoniche
    public function pickupChecklist(): HasOne
    {
        return $this->hasOne(RentalChecklist::class)->where('type', 'pickup');
    }

    public function returnChecklist(): HasOne
    {
        return $this->hasOne(RentalChecklist::class)->where('type', 'return');
    }
    
    /**
     * Snapshot contrattuale congelato (freeze-once).
     */
    public function contractSnapshot(): HasOne
    {
        return $this->hasOne(RentalContractSnapshot::class);
    }

    public function extensions(): HasMany
    {
        return $this->hasMany(RentalExtension::class);
    }

    public function contractRevision(): int
    {
        return (int) $this->extensions()->max('id');
    }

    public function currentCustomerSignature(): ?Media
    {
        $signature = $this->getFirstMedia('signature_customer');
        return $signature && (int) $signature->getCustomProperty('rental_extension_id', 0) === $this->contractRevision()
            ? $signature : null;
    }

    public function currentContractDocument(string $collection): ?Media
    {
        $revision = $this->contractRevision();
        return $this->getMedia($collection)->sortByDesc('id')->first(
            fn (Media $media) => (int) $media->getCustomProperty('rental_extension_id', 0) === $revision
        );
    }

    // -------------------------
    // Righe economiche (pagamenti eseguiti)
    // -------------------------
    public function charges(): HasMany
    {
        return $this->hasMany(RentalCharge::class);
    }

    public function commissionableCharges(): HasMany
    {
        return $this->charges()->where('is_commissionable', true);
    }

    // -------------------------
    // Accessor aggregati utili
    // -------------------------
    public function getChargesTotalAttribute(): string
    {
        $sum = (float) $this->charges()->sum('amount');
        return number_format($sum, 2, '.', '');
    }

    public function getCommissionableTotalAttribute(): string
    {
        $sum = (float) $this->commissionableCharges()->sum('amount');
        return number_format($sum, 2, '.', '');
    }

    public function getChargesPaidTotalAttribute(): string
    {
        $sum = (float) $this->charges()->where('payment_recorded', true)->sum('amount');
        return number_format($sum, 2, '.', '');
    }

    public function getBasePaidTotalAttribute(): string
    {
        $sum = $this->charges()->paid()
            ->whereIn('kind', [RentalCharge::KIND_BASE, RentalCharge::KIND_ACCONTO])
            ->sum('amount');

        return number_format((float) $sum, 2, '.', '');
    }

    public function getHasCombinedPaymentAttribute(): bool
    {
        return $this->charges()->paid()
            ->where('kind', RentalCharge::KIND_BASE_PLUS_DISTANCE_OVERAGE)->exists();
    }

    // -------------------------
    // Gate/flag per la UX (checkout/close)
    // -------------------------

    /** True se esiste almeno una riga pagata di tipo BASE */
    public function getHasBasePaymentAttribute(): bool
    {
        return $this->charges()
            ->paid()
            ->whereIn('kind', [
                RentalCharge::KIND_BASE,
                RentalCharge::KIND_BASE_PLUS_DISTANCE_OVERAGE,
            ])
            ->exists();
    }

    public function getBasePaymentAtAttribute(): ?Carbon
    {
        $row = $this->charges()
            ->paid()
            ->whereIn('kind', [
                RentalCharge::KIND_BASE,
                RentalCharge::KIND_BASE_PLUS_DISTANCE_OVERAGE,
            ])
            ->latest('payment_recorded_at')
            ->first();

        return $row?->payment_recorded_at;
    }

    /**
     * Km eccedenti:
     * - Preferisce i km delle checklist (campo "mileage"), fallback su mileage_in/out del rental.
     * - I km inclusi vengono risolti da snapshot contrattuale (freeze-once) se presente,
     *   un limite assente o illimitato non genera eccedenze.
     */
    public function getDistanceOverageKmAttribute(): int
    {
        // ✅ Checklist: nel tuo progetto il campo è "mileage" (non "odometer")
        $pickupKm = optional($this->pickupChecklist)->mileage ?? $this->mileage_out;
        $returnKm = optional($this->returnChecklist)->mileage ?? $this->mileage_in;

        $includedKm = $this->resolveIncludedKm();
        if ($includedKm === null) {
            return 0;
        }

        // Se mancano dati km, niente overage
        if ($pickupKm === null || $returnKm === null) {
            return 0;
        }

        // Se per qualche motivo i km tornano "invertiti", non generiamo overage
        $deltaRaw = (int) $returnKm - (int) $pickupKm;
        if ($deltaRaw <= 0) {
            return 0;
        }

        $delta = $deltaRaw - $includedKm;

        return $delta > 0 ? $delta : 0;
    }

/**
 * Risolve i km inclusi nel noleggio.
 * Fonte preferita: snapshot (freeze-once) -> campo JSON pricing_snapshot.
 *
 * Regola:
 * - Se nello snapshot esistono km_daily_limit e days (o days derivabile dalle date),
 *   allora gli inclusi sono: km_daily_limit * days.
 * - Altrimenti usa i campi legacy (included_km_total / included_km / km_included_total).
 *
 * @return int|null
 */
protected function resolveIncludedKm(): ?int
{
    $snapModel = null;

    if ($this->relationLoaded('contractSnapshot')) {
        $snapModel = $this->getRelation('contractSnapshot');
    }

    if (!$snapModel) {
        try {
            $snapModel = $this->contractSnapshot()->first();
        } catch (\Throwable $e) {
            // Valore accessorio: non deve mai bloccare.
            $snapModel = null;
        }
    }

    if (!$snapModel) {
        return null;
    }

    /** @var array $snap */
    $snap = is_array($snapModel->pricing_snapshot ?? null) ? $snapModel->pricing_snapshot : [];

    /** The documents do not define a proportional monthly allowance: an automatic daily total would invent one. */
    if (($snap['mileage_policy'] ?? null) === \App\Services\AmdRent\MileageTerms::CURRENT) return null;

    // Il contratto rappresenta un limite giornaliero esplicitamente nullo come illimitato.
    if (array_key_exists('km_daily_limit', $snap) && $snap['km_daily_limit'] === null) {
        return null;
    }

    /**
     * ✅ PRIORITÀ: se lo snapshot è giornaliero, il totale incluso è:
     * km_daily_limit * days
     */
    $kmDaily = $snap['km_daily_limit'] ?? null;
    $daysRaw = $snap['days'] ?? null;

    // Normalizza days dallo snapshot (se presente)
    $days = is_numeric($daysRaw) ? max(1, (int) $daysRaw) : null;

    // Fallback days: derivazione dalle date del rental (se nello snapshot manca "days")
    if ($days === null) {
        $from = $this->planned_pickup_at ?? $this->actual_pickup_at;
        $to   = $this->planned_return_at ?? $this->actual_return_at;

        if ($from && $to && method_exists($from, 'diffInDays')) {
            $days = max(1, (int) $from->diffInDays($to));
        }
    }

    // Se ho km giornalieri e giorni, ricostruisco SEMPRE il totale incluso
    if (is_numeric($kmDaily) && $days !== null) {
        $computed = (int) $kmDaily * $days;
        return $computed > 0 ? $computed : 0;
    }

    /**
     * ✅ Fallback legacy:
     * - included_km_total
     * - included_km
     * - km_included_total
     *
     * Nota: se questi valori nel tuo snapshot sono "giornalieri" ma non hai km_daily_limit/days,
     * allora qui NON possiamo moltiplicare in modo affidabile.
     */
    $candidates = [
        $snap['included_km_total'] ?? null,
        $snap['included_km'] ?? null,
        $snap['km_included_total'] ?? null,
    ];

    foreach ($candidates as $v) {
        if (is_numeric($v)) {
            $n = (int) $v;
            return $n > 0 ? $n : 0;
        }
    }

    return null;
}

    /** Serve un pagamento per overage? */
    public function getNeedsDistanceOveragePaymentAttribute(): bool
    {
        return $this->distance_overage_km > 0;
    }

    /** True se esiste almeno una riga pagata di tipo DISTANCE_OVERAGE */
    public function getHasDistanceOveragePaymentAttribute(): bool
    {
        return $this->charges()
            ->paid()
            ->whereIn('kind', [RentalCharge::KIND_DISTANCE_OVERAGE, RentalCharge::KIND_BASE_PLUS_DISTANCE_OVERAGE])
            ->exists();
    }

    /** Comodo per la UI: posso fare checkout? */
    public function getCanCheckoutAttribute(): bool
    {
        return in_array($this->status, ['draft','reserved'], true)
            && $this->has_base_payment;
    }

    /** Comodo per la UI: posso chiudere? */
    public function getCanCloseAttribute(): bool
    {
        if ($this->status !== 'checked_in') return false;

        // se ci sono km extra, deve esserci la riga di overage
        if ($this->needs_distance_overage_payment && !$this->has_distance_overage_payment) {
            return false;
        }
        return true;
    }

    /**
     * Numero contratto “da mostrare” in UI.
     * - Usa number_id se presente (progressivo per organization_id)
     * - Fallback su id (compatibilità con contratti vecchi / edge-case)
     *
     * @return int
     */
    public function getDisplayNumberAttribute(): int
    {
        return (int) ($this->number_id ?? $this->id ?? 0);
    }

    /**
     * Numero contratto formattato per UI (prefisso #).
     *
     * @return string
     */
    public function getDisplayNumberLabelAttribute(): string
    {
        return '#'.$this->display_number;
    }

    // -------------------------
    // Media Library
    // -------------------------
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('contract')->useDisk(config('filesystems.default'));
        $this->addMediaCollection('signatures')->useDisk(config('filesystems.default'));
        $this->addMediaCollection('documents')->useDisk(config('filesystems.default'));
        $this->addMediaCollection('signature_customer')->singleFile();
        $this->addMediaCollection('signature_lessor')->singleFile();
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        if ($media && !Str::startsWith($media->mime_type, 'image/')) {
            return;
        }

        $this->addMediaConversion('thumb')
            ->fit(Fit::Crop, 256, 256)
            ->nonQueued();

        $this->addMediaConversion('preview')
            ->fit(Fit::Max, 1024, 1024)
            ->keepOriginalImageFormat()
            ->nonQueued();

        $this->addMediaConversion('hd')
            ->fit(Fit::Max, 1920, 1920)
            ->keepOriginalImageFormat()
            ->performOnCollections('signatures','documents', 'id_card', 'driver_license', 'privacy')
            ->nonQueued();
    }

    // -------------------------
    // Coperture noleggio (1:1)
    // -------------------------
    public function coverage(): HasOne
    {
        return $this->hasOne(RentalCoverage::class);
    }

    public function ensureCoverage(): RentalCoverage
    {
        return $this->coverage()->firstOrCreate([
            'rental_id' => $this->getKey(),
        ], [
            'rca' => true, 'kasko' => false, 'furto_incendio' => false, 'cristalli' => false, 'assistenza' => false,
            'franchise_rca' => null, 'franchise_kasko' => null, 'franchise_furto_incendio' => null, 'franchise_cristalli' => null,
            'notes' => null,
        ]);
    }

    /**
     * Risoluzione firma noleggiante da usare nel contratto:
     * - prima prova a prendere l’override sul noleggio
     * - se manca, usa la firma aziendale dell’organizzazione noleggiante
     */
    public function resolveLessorSignatureMedia(): ?Media
    {
        $order = config('rental.signatures.lessor_precedence', ['organization', 'rental']);

        foreach ($order as $source) {
            if ($source === 'organization') {
                $org = $this->organization ?? null;
                if ($org) {
                    $m = $org->getFirstMedia('signature_company');
                    if ($m) return $m;
                }
            }

            if ($source === 'rental') {
                $m = $this->getFirstMedia('signature_lessor'); // override sul noleggio
                if ($m) return $m;
            }
        }

        return null;
    }

    /**
     * URL firma noleggiante da usare nel contratto (se esiste).
     */
    public function resolveLessorSignatureUrl(): ?string
    {
        $m = $this->resolveLessorSignatureMedia();

        // Se usi il tuo endpoint protetto "open":
        return $m ? route('media.open', $m) : null;
        // In alternativa (se tutto è pubblico):
        // return $m ? $m->getUrl() : null;
    }
}
