<?php

namespace App\Services\AmdRent;

use App\Models\{PublicBooking, Rental, RentalChecklist, User, VehicleProduct};
use Illuminate\Validation\ValidationException;

final class DriverHandover
{
    public static function applies(?PublicBooking $booking): bool
    {
        return ($booking?->quote_snapshot['driver_age_policy'] ?? null) === DriverAgePricing::CURRENT;
    }

    /** The caller locks the rental before the checklist. The declaration and the actual vehicle are read from the database. */
    public function verify(Rental $rental, RentalChecklist $checklist, ?string $answer = null, ?User $operator = null): void
    {
        if ($checklist->type !== 'pickup' || $rental->booking_channel !== 'amd_rent') return;
        $booking = $rental->publicBooking()->lockForUpdate()->first();
        if (!self::applies($booking)) return;
        if ($booking->payment_method === 'stripe' && $booking->payment_status !== 'paid') {
            throw ValidationException::withMessages(['driverCheck' => 'Verifica il pagamento AMD Rent prima della consegna.']);
        }

        $vehicle = $rental->vehicle()->lockForUpdate()->firstOrFail();
        $category = $vehicle->product()->lockForUpdate()->value('public_rental_category');
        $declared = $booking->quote_snapshot['novice_driver'] ?? null;
        if (!is_bool($declared) || !isset(VehicleProduct::PUBLIC_RENTAL_CATEGORIES[$category])) {
            throw ValidationException::withMessages(['driverCheck' => 'Verifica la dichiarazione del conducente e la categoria del veicolo assegnato prima della consegna.']);
        }
        $record = $checklist->driver_verification;
        $sameVehicle = is_bool($record['verified_novice'] ?? null) && ($record['vehicle_id'] ?? null) === (int) $vehicle->id
            && ($record['plate'] ?? null) === $vehicle->plate && ($record['category'] ?? null) === $category;
        if ($answer === null && $sameVehicle) {
            $novice = $record['verified_novice'];
        } elseif ($operator && in_array($answer, ['yes', 'no'], true)) {
            $novice = $answer === 'yes';
        } else {
            throw ValidationException::withMessages(['driverCheck' => 'Nella checklist di ritiro verifica documenti e veicolo, poi scegli l’esito.']);
        }
        if ($category === 'luxury' && ($declared || $novice)) {
            throw ValidationException::withMessages(['driverCheck' => 'Consegna bloccata. Per un neopatentato occorre un veicolo compatibile Standard o SUV.']);
        }
        if ($sameVehicle && $record['verified_novice'] === $novice) return;

        $checklist->driver_verification = [
            'vehicle_id' => (int) $vehicle->id, 'plate' => $vehicle->plate, 'category' => $category,
            'declared_novice' => $declared, 'verified_novice' => $novice,
            'operator_id' => (int) $operator->id, 'operator_name' => $operator->name,
            'verified_at' => now()->toIso8601String(),
        ];
    }
}
