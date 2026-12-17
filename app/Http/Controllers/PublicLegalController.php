<?php

namespace App\Http\Controllers;

use App\Services\LegalDocuments;
use Illuminate\View\View;

class PublicLegalController extends Controller
{
    public function rentalConditions(LegalDocuments $documents, ?string $version = null): View
    {
        try {
            $pages = $documents->publicBookingDocuments($version);
        } catch (\InvalidArgumentException $exception) {
            abort(404);
        }

        return view('public-legal.rental-conditions', [
            'documents' => array_map(static fn (array $document) => $document['id'] === 'era'
                ? array_replace($document, ['title' => 'Condizioni generali di noleggio'])
                : $document, $pages),
        ]);
    }

    public function privacy(): View
    {
        return view('public-legal.privacy', $this->details());
    }

    public function cookies(): View
    {
        return view('public-legal.cookies', $this->details());
    }

    private function details(): array
    {
        $privacy = config('public_privacy');
        $required = [
            'controller_name', 'controller_address', 'privacy_email', 'hosting',
            'email_provider', 'supplier_roles', 'international_transfers',
            'retention_enquiries', 'retention_accounts', 'retention_bookings',
            'retention_documents', 'retention_logs',
        ];
        $draft = !$privacy['reviewed'];
        foreach ($required as $field) {
            if (!filled($privacy[$field] ?? null)) $draft = true;
        }
        if (!filter_var($privacy['privacy_email'], FILTER_VALIDATE_EMAIL)) $draft = true;

        return compact('privacy', 'draft');
    }
}
