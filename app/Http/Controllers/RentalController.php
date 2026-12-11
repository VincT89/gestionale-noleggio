<?php

namespace App\Http\Controllers;

use App\Models\Rental;
use App\Models\RentalCharge;
use App\Models\RentalChecklist;
use App\Domain\Pricing\VehiclePricingService;
use App\Domain\Rentals\Guards\CloseRentalGuard;
use App\Domain\Fees\AdminFeeResolver;
use App\Services\AmdRent\OutboundMail;
use App\Services\Rentals\RentalPaymentService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use PDF; // Assicurati di avere una libreria PDF installata, es. barryvdh/laravel-dompdf

/**
 * Controller Resource: Rental (Contratti)
 */
class RentalController extends Controller
{
    public function __construct()
    {
        // Parametro rotta: {rental}
        $this->authorizeResource(Rental::class, 'rental');
    }

    public function index()   { return view('pages.rentals.index'); }
    public function create()  { return view('pages.rentals.create'); }
    public function show(Rental $rental) { return view('pages.rentals.show', compact('rental')); }
    public function edit(Rental $rental) { return view('pages.rentals.edit', compact('rental')); }

    public function store(Request $request)
    {
        // TODO: valida e crea Rental
        return redirect()->route('rentals.index');
    }

    public function update(Request $request, Rental $rental)
    {
        // TODO: valida e aggiorna Rental
        return redirect()->route('rentals.show', $rental);
    }

    public function destroy(Rental $rental)
    {
        // TODO: elimina/chiude Rental
        return redirect()->route('rentals.index');
    }

    /**
     * Transizione: reserved/draft → checked_out
     * Requisiti:
     *  - Checklist pickup presente e completa
     *  - Contratto presente (e se policy lo impone: firmato)
     */
    public function checkout(Request $request, Rental $rental)
    {
        $this->authorize('checkout', $rental);

        // Verifiche di business (mvp)
        $pickup = $rental->checklists()->where('type', 'pickup')->first();
        if (!$pickup) {
            return response()->json(['ok' => false, 'message' => 'Checklist di pickup mancante.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Contratto presente su Rental
        $hasContract = (bool) $rental->currentContractDocument('contract');
        if (!$hasContract) {
            return response()->json(['ok' => false, 'message' => 'Contratto non presente sul rental.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Se vuoi imporre la firma: contratti firmati su Rental e su Checklist(pickup)
        $signedOnRental = (bool) $rental->currentContractDocument('signatures');
        $signedOnChecklist= $pickup->getMedia('checklist_pickup_signed')->isNotEmpty();
        if (!$signedOnChecklist) {
            return response()->json(['ok' => false, 'message' => 'Checklist pickup firmata assente.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        } else if (!$signedOnRental) {
            return response()->json(['ok' => false, 'message' => 'Contratto firmato assente.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Transizione di stato
        DB::transaction(function () use ($rental) {
            // ✅ Eliminato "checked_out": se il veicolo esce, è già "in_use"
            $locked = Rental::lockForUpdate()->findOrFail($rental->id);
            abort_unless(in_array($locked->status, ['draft', 'checked_out', 'reserved'], true), 409, 'Lo stato del noleggio è cambiato.');
            $pickup = $locked->checklists()->where('type', 'pickup')->lockForUpdate()->firstOrFail();
            app(\App\Services\AmdRent\DriverHandover::class)->verify($locked, $pickup);
            $rental->status = 'in_use';

            // Se mantieni i timestamp operativi:
            if (empty($rental->actual_pickup_at)) {
                $rental->actual_pickup_at = now();
            }

            $rental->save();
        });

        return response()->json(['ok' => true, 'status' => $rental->status], Response::HTTP_OK);
    }

    /**
     * Transizione: checked_out → in_use (se usi lo step intermedio)
     */
    public function inuse(Request $request, Rental $rental)
    {
        $this->authorize('inuse', $rental);

        // Verifiche di business (mvp)
        $pickup = $rental->checklists()->where('type', 'pickup')->first();
        if (!$pickup) {
            return response()->json(['ok' => false, 'message' => 'Checklist di pickup mancante.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Contratto presente su Rental
        $hasContract = (bool) $rental->currentContractDocument('contract');
        if (!$hasContract) {
            return response()->json(['ok' => false, 'message' => 'Contratto non presente sul rental.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Se vuoi imporre la firma: contratti firmati su Rental e su Checklist(pickup)
        $signedOnRental = (bool) $rental->currentContractDocument('signatures');

        /**
         * ✅ Maggiore copertura: la firma pickup può essere salvata in collection diverse in base al flusso.
         * - "checklist_pickup_signed" (specifica pickup)
         * - "signatures" (generico)
         */
        $signedOnChecklist = $pickup->getMedia('checklist_pickup_signed')->isNotEmpty()
            || $pickup->getMedia('signatures')->isNotEmpty();

        if (!$signedOnChecklist) {
            return response()->json(['ok' => false, 'message' => 'Checklist pickup firmata assente.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        } else if (!$signedOnRental) {
            return response()->json(['ok' => false, 'message' => 'Contratto firmato assente.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (!in_array($rental->status, ['draft', 'checked_out', 'reserved'], true)) {
            return response()->json(['ok' => false, 'message' => 'Stato non valido per passare a in_use.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        DB::transaction(function () use ($rental) {
            $locked = Rental::lockForUpdate()->findOrFail($rental->id);
            abort_unless(in_array($locked->status, ['draft', 'checked_out', 'reserved'], true), 409, 'Lo stato del noleggio è cambiato.');
            $pickup = $locked->checklists()->where('type', 'pickup')->lockForUpdate()->firstOrFail();
            app(\App\Services\AmdRent\DriverHandover::class)->verify($locked, $pickup);
            $rental->status = 'in_use';

            if (empty($rental->actual_pickup_at)) {
                $rental->actual_pickup_at = now();
            }

            $rental->save();
        });

        return response()->json(['ok' => true, 'status' => $rental->status], Response::HTTP_OK);
    }

    /**
     * Transizione: in_use/checked_out → checked_in
     * Requisiti:
     *  - Checklist return presente e completa
     *  - Se ci sono danni nuovi, devono avere almeno una foto
     */
    public function checkin(Request $request, Rental $rental)
    {
        $this->authorize('checkin', $rental);

        if (!in_array($rental->status, ['in_use', 'checked_out'], true)) {
            return response()->json([
                'ok' => false,
                'message' => 'Stato non valido per effettuare il check-in.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $returnChecklist = $rental->checklists()->where('type', 'return')->first();
        if (!$returnChecklist) {
            return response()->json(['ok' => false, 'message' => 'Checklist di return mancante.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Se ci sono danni segnalati nel rientro, verifica almeno una foto per danno
        $damages = $rental->damages()->whereIn('phase', ['return', 'during'])->get();
        foreach ($damages as $damage) {
            $hasPhoto = $damage->getMedia('photos')->isNotEmpty();
            if (!$hasPhoto) {
                return response()->json(['ok' => false, 'message' => "Foto mancanti per il danno ID {$damage->id}."], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        DB::transaction(function () use ($rental) {
            $rental->status = 'checked_in';
            if (empty($rental->actual_return_at)) {
                $rental->actual_return_at = now();
            }
            $rental->save();
        });

        return response()->json(['ok' => true, 'status' => $rental->status], Response::HTTP_OK);
    }

    /**
     * Transizione: checked_in → closed
     * Requisiti (MVP):
     *  - Checklist return presente
     *  - Contratto firmato presente su Rental e su Checklist pickup (se policy attiva)
     *  - (Opzionale) payment_recorded = true
     */
    public function close(Request $request, Rental $rental, AdminFeeResolver $fees, CloseRentalGuard $guard)
    {
        // 1) Permesso
        $this->authorize('view', $rental);
        $this->authorize('close', $rental);

        // 2) Regole (qui niente config: imposta tu i default/override)
        $rules = [
            'require_signed'       => false, // cambia a true se vuoi
            'require_base_payment' => true,  // nuova logica "charges"
            'grace_minutes'        => 0,     // ricalcolo snapshot disattivato
        ];

        // 3) Verifica regole
        $res = $guard->check($rental, $rules);

        // Consenti override SOLO se il codice è "snapshot_locked"
        if (!$res['ok']) {
            $canOverride = ($res['code'] === 'snapshot_locked') && auth()->user()->can('rentals.close.override');
            if (!$canOverride) {
                return response()->json([
                    'ok' => false, 'code' => $res['code'], 'message' => $res['message'],
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        // 4) Chiusura + snapshot fee admin (solo se org = renter)
        DB::transaction(function () use ($rental, $fees, $guard, $rules) {
            $rental = Rental::query()->lockForUpdate()->findOrFail($rental->id);
            $this->authorize('view', $rental);
            $this->authorize('close', $rental);
            abort_if($rental->status !== 'checked_in', 409, 'Lo stato del noleggio è cambiato. Aggiorna la pagina.');

            // Un pagamento potrebbe essere stato eliminato mentre attendevamo il lock.
            $currentCheck = $guard->check($rental, $rules);
            $canOverride = $currentCheck['code'] === 'snapshot_locked' && auth()->user()->can('rentals.close.override');
            if (!$currentCheck['ok'] && !$canOverride) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'ok' => false, 'code' => $currentCheck['code'], 'message' => $currentCheck['message'],
                ], Response::HTTP_UNPROCESSABLE_ENTITY));
            }

            $isFirstClose = is_null($rental->closed_at);
            $closedAt     = $isFirstClose ? now() : $rental->closed_at;

            $rental->loadMissing('organization');
            $isRenter = optional($rental->organization)->type === 'renter';

            if ($isRenter) {
                $calc = $fees->calculateForRental($rental, $rental->actual_return_at ?: $closedAt);
                if ($rental->booking_channel === 'amd_rent') $rental->amd_extra_fee_percent = $calc['extra_percent'];

                $rental->forceFill([
                    'admin_fee_percent' => $calc['percent'], // es. float|null
                    'admin_fee_amount'  => $calc['amount'],  // es. decimal(10,2)
                    'status'            => 'closed',
                    'closed_at'         => $closedAt,
                    'closed_by'         => $isFirstClose ? optional(auth()->user())->id : $rental->closed_by,
                ])->save();
            } else {
                $rental->forceFill([
                    'status'    => 'closed',
                    'closed_at' => $closedAt,
                    'closed_by' => $isFirstClose ? optional(auth()->user())->id : $rental->closed_by,
                ])->save();
            }
        });

        $rental->refresh();

        return response()->json([
            'ok'     => true,
            'status' => $rental->status,
            'flags'  => [
                'has_base_payment'             => $rental->has_base_payment,
                'needs_distance_overage'       => $rental->needs_distance_overage_payment,
                'has_distance_overage_payment' => $rental->has_distance_overage_payment,
            ],
            'admin_fee' => [
                'percent' => $rental->admin_fee_percent,
                'amount'  => $rental->admin_fee_amount,
            ],
            'closed_at' => optional($rental->closed_at)->toIso8601String(),
        ], Response::HTTP_OK);
    }

    /**
     * Transizione: reserved/draft → cancelled.
     *
     * Quando una prenotazione viene annullata prima dell'uso reale del veicolo,
     * eventuali timestamp effettivi già valorizzati devono essere ripuliti.
     * In questo modo il planner non userà actual_pickup_at / actual_return_at
     * per posizionare una prenotazione che non è mai partita.
     */
    public function cancel(Request $request, Rental $rental)
    {
        $this->authorize('cancel', $rental);

        if (!in_array($rental->status, ['draft', 'reserved'], true)) {
            return response()->json([
                'ok' => false,
                'message' => 'Cancellabile solo da draft/reserved.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $rental = DB::transaction(function () use ($request, $rental) {
            $rental = Rental::lockForUpdate()->findOrFail($rental->id);
            abort_unless(in_array($rental->status, ['draft', 'reserved'], true), 409, 'Lo stato del noleggio è cambiato.');
            $this->recordCancellation($request, $rental, false);
            $rental->forceFill([
                'status'           => 'cancelled',

                /**
                 * Prenotazione annullata prima dell'utilizzo:
                 * gli orari effettivi non devono restare valorizzati,
                 * altrimenti planner e controlli disponibilità useranno date sbagliate.
                 */
                'actual_pickup_at' => null,
                'actual_return_at' => null,
            ])->save();
            return $rental;
        });

        return response()->json([
            'ok' => true,
            'status' => $rental->status,
        ], Response::HTTP_OK);
    }

    /**
     * Transizione: reserved/draft → cancelled (ex no_show).
     *
     * Nota: lo stato "no_show" viene ricondotto a "cancelled".
     * Anche in questo caso azzeriamo gli actual perché il noleggio
     * non deve risultare iniziato o rientrato realmente.
     */
    public function noshow(Request $request, Rental $rental)
    {
        $this->authorize('noshow', $rental);

        // Consenti solo dai casi pre-uso.
        if (!in_array($rental->status, ['draft', 'reserved'], true)) {
            return response()->json([
                'ok' => false,
                'message' => 'No-show (ora annullamento) consentito solo da draft/reserved.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $rental = DB::transaction(function () use ($request, $rental) {
            $rental = Rental::lockForUpdate()->findOrFail($rental->id);
            abort_unless(in_array($rental->status, ['draft', 'reserved'], true), 409, 'Lo stato del noleggio è cambiato.');
            $this->recordCancellation($request, $rental, true);
            $rental->forceFill([
                'status'           => 'cancelled',

                /**
                 * No-show/annullamento prima dell'uso:
                 * rimuoviamo eventuali timestamp operativi sporchi
                 * per evitare che planner e availability usino date effettive non valide.
                 */
                'actual_pickup_at' => null,
                'actual_return_at' => null,
            ])->save();
            return $rental;
        });

        return response()->json([
            'ok' => true,
            'status' => $rental->status,
        ], Response::HTTP_OK);
    }

    private function recordCancellation(Request $request, Rental $rental, bool $noShow): void
    {
        if ($rental->booking_channel !== 'amd_rent') return;
        $booking = $rental->publicBooking()->lockForUpdate()->first();
        if (!$booking) return;
        if (!\App\Services\AmdRent\DriverHandover::applies($booking) && $booking->cancellation_requested_at === null) {
            app(OutboundMail::class)->forBooking('booking_cancelled', $booking);
            return;
        }
        abort_if(in_array($booking->payment_status, ['pending', 'review'], true), 409, 'Verifica prima il pagamento in AMD Rent.');
        $data = $request->validate([
            'cancellation_cause' => [$noShow ? 'exclude' : 'required', Rule::in(['customer', 'supplier', 'driver_mismatch', 'other'])],
            'cancellation_note' => [Rule::requiredIf(!$noShow && $request->input('cancellation_cause') !== 'customer'), 'nullable', 'string', 'max:1000'],
        ], ['cancellation_cause.required' => 'Indica chi ha richiesto la cancellazione.',
            'cancellation_note.required' => 'Descrivi il motivo per la verifica di AMD.']);
        /** Keep the original payment and any refund reported by Stripe as separate facts. */
        $booking->cancellation_details = [
            'cause' => $noShow ? 'no_show' : $data['cancellation_cause'], 'note' => $data['cancellation_note'] ?? null,
            'operator_id' => $request->user()->id, 'recorded_at' => now()->toIso8601String(),
        ];
        $booking->save();
        app(OutboundMail::class)->forBooking('booking_cancelled', $booking);
    }

    /**
     * Vista creazione checklist pickup/return
     */
    public function createChecklist(Request $request, Rental $rental)
    {
        // 1) Il renter deve poter vedere quel Rental
        $this->authorize('view', $rental);

        // 2) Deve avere il permesso di creare una checklist
        $this->authorize('create', RentalChecklist::class);

        return view('pages.rentals.checklist.create', compact('rental'));
    }

    /**
     * Registra pagamento sul noleggio
     */
    public function storePayment(Request $request, Rental $rental, RentalPaymentService $payments)
    {
        $this->authorize('update', $rental);

        $validKinds = [
            RentalCharge::KIND_BASE,
            RentalCharge::KIND_DISTANCE_OVERAGE,
            RentalCharge::KIND_DAMAGE,
            RentalCharge::KIND_SURCHARGE,
            RentalCharge::KIND_FINE,
            RentalCharge::KIND_OTHER,
            RentalCharge::KIND_ACCONTO,
            RentalCharge::KIND_BASE_PLUS_DISTANCE_OVERAGE,
        ];

        $data = $request->validate([
            'kind'              => [
                'required', 
                Rule::in($validKinds), 
            ],
            'amount'            => ['required','numeric','decimal:0,2','min:0.01','max:9999999999.99'],
            'payment_method'    => ['required', Rule::in(['cash', 'pos', 'bank_transfer', 'other'])],
            'request_key'       => ['required', 'uuid'],
            'payment_notes'     => ['nullable','string','max:255'], // note dal modale (UI)
            'payment_reference' => ['nullable','string','max:255'], // riferimento dal modale (UI)
            'description'       => ['nullable','string','max:255'],
        ],
        [
            'amount.min'  => 'L\'importo deve essere almeno :min.',
            'amount.required' => 'L\'importo è obbligatorio.',
            'amount.decimal' => 'L\'importo può avere al massimo due decimali.',
            'amount.max' => 'L\'importo supera il limite consentito.',
            'kind.in' => 'Seleziona un tipo di pagamento valido.',
            'payment_method.in' => 'Seleziona un metodo di pagamento valido.',
            'request_key.required' => 'Pagina non aggiornata. Ricarica la pagina prima di registrare il pagamento.',
            'request_key.uuid' => 'Richiesta di pagamento non valida. Ricarica la pagina prima di riprovare.',
            'payment_method.required' => 'Il metodo di pagamento è obbligatorio.',
            'payment_method.string' => 'Il metodo di pagamento deve essere una stringa.',
            'payment_method.max' => 'Il metodo di pagamento non può superare i :max caratteri.',
        ]);

        $payment = $payments->record($rental, $data, $request->user());

        // aggiorna flag per la UI
        $rental->refresh();

        return response()->json([
            'ok'      => true,
            'message' => 'Pagamento registrato con successo.',
            'payment_id' => $payment->id,
            'base_paid_total' => (float) $rental->base_paid_total,
            'has_combined_payment' => $rental->has_combined_payment,
            'flags'   => [
                'has_base_payment'             => $rental->has_base_payment,
                'needs_distance_overage'       => $rental->needs_distance_overage_payment,
                'has_distance_overage_payment' => $rental->has_distance_overage_payment,
            ],

            /**
             * ✅ Totale acconti PAGATI sul noleggio (serve alla UI per calcolare il residuo quota base).
             * Lo ricalcoliamo sempre a DB dopo il refresh così è fonte unica e aggiornata.
             */
            'acconto_paid_total' => (float) $rental->charges()
                ->where('kind', RentalCharge::KIND_ACCONTO)
                ->where('payment_recorded', true)
                ->sum('amount'),

            'status'  => $rental->status,
        ], Response::HTTP_OK);
    }

    /**
     * Calcola l'addebito per km eccedenti
     * - Ritorna anche "has_payment" per allineare UI/JS e prevenire codice morto.
     */
    public function distanceOverage(Rental $rental)
    {
        $this->authorize('update', $rental);

        /**
         * ✅ Fonte unica: flag "overage pagato?"
         * (manteniamo lo stesso comportamento UI)
         */
        $hasPayment = (bool) $rental->has_distance_overage_payment;

        /**
         * ✅ Fonte unica: km extra calcolati dal Model
         * Il Model:
         * - usa mileage checklist se presenti, fallback su mileage_in/out
         * - usa snapshot per inclusi (km_daily_limit * days)
         */
        $kmExtra = (int) $rental->distance_overage_km;

        // Se non ci sono km extra, rispondo in modo "vuoto" ma coerente
        if ($kmExtra <= 0) {
            return response()->json([
                'ok'        => true,
                'has_data'  => true,
                'km_extra'  => 0,
                'cents'     => 0,
                'amount'    => 0,
                'has_payment' => $hasPayment,
            ]);
        }

        /**
         * ✅ Prezzo al km (cents) dallo snapshot congelato.
         * Nel tuo esempio: extra_km_cents = 59
         */
        $snap = (array) ($rental->contractSnapshot?->pricing_snapshot ?? []);
        $extraKmCents = (int) ($snap['extra_km_cents'] ?? 0);

        // Se manca la tariffa extra, meglio non inventare importi
        if ($extraKmCents <= 0) {
            return response()->json([
                'ok'        => true,
                'has_data'  => true,
                'km_extra'  => $kmExtra,
                'cents'     => 0,
                'amount'    => 0,
                'has_payment' => $hasPayment,
            ]);
        }

        $cents  = $kmExtra * $extraKmCents;
        $amount = round($cents / 100, 2);

        return response()->json([
            'ok'        => true,
            'has_data'  => true,
            'km_extra'  => $kmExtra,
            'cents'     => $cents,
            'amount'    => $amount,
            'has_payment' => $hasPayment,
        ]);
    }
}
