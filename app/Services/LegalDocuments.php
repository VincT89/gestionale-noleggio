<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use RuntimeException;

class LegalDocuments
{
    private const BOOKING_IDS = ['amd-rent', 'allegato-a'];
    private const PREVIOUS_BOOKING_IDS = [
        ['integrazione', 'era', 'allegato-a'],
        ['integrazione', 'allegato-a'],
        ['integrazione', 'amd-rent', 'allegato-a'],
    ];
    private const OFFLINE_CONTRACT_IDS = ['era', 'allegato-a'];
    private const CONTRACT_IDS = [
        self::OFFLINE_CONTRACT_IDS,
        ['era', 'amd-rent', 'allegato-a'],
        ['era', 'integrazione', 'allegato-a'],
        ['era', 'integrazione', 'amd-rent', 'allegato-a'],
    ];
    private const LEGACY_ONLINE_CONTRACT_PDF_LAYOUT = 'era-only';
    private const CONTRACT_PDF_LAYOUT = 'era-articles-only';

    public function bookingSnapshot(DateTimeInterface|string|null $acceptedAt = null): array
    {
        return $this->snapshot($this->currentReferences(self::BOOKING_IDS), $acceptedAt ?? now());
    }

    public function contractSnapshot(?array $bookingSnapshot = null): array
    {
        if ($bookingSnapshot !== null) {
            /** A contract keeps the exact online conditions that were accepted, even after a later release. */
            $this->documentsForSnapshot($bookingSnapshot, 'booking');
            $bookingReferences = array_column($bookingSnapshot['documents'], null, 'id');
            $era = $bookingReferences['era'] ?? $this->currentReferences(['era'])[0];
            unset($bookingReferences['era']);
            $references = [$era, ...array_values($bookingReferences)];
        } else {
            /** Il riferimento al tariffario resta nella pratica anche quando le pagine non vengono stampate. */
            $references = $this->currentReferences(self::OFFLINE_CONTRACT_IDS);
        }

        $snapshot = $this->snapshot($references, null);
        /** Il formato memorizzato preserva le appendici dei contratti già generati. */
        $snapshot['pdf_layout'] = self::CONTRACT_PDF_LAYOUT;
        if ($bookingSnapshot !== null) {
            $snapshot['booking_accepted_at'] = $bookingSnapshot['accepted_at'];
            $snapshot['booking_version'] = $bookingSnapshot['version'];
        }

        return $snapshot;
    }

    public function currentBookingVersion(): string
    {
        return $this->version($this->currentReferences(self::BOOKING_IDS));
    }

    public function contractForFirstPdf(?array $snapshot): array
    {
        if (empty($snapshot)) {
            return $this->contractSnapshot();
        }

        /** Le pratiche ancora senza PDF mantengono le condizioni acquisite e usano il layout corrente. */
        $snapshot['pdf_layout'] = self::CONTRACT_PDF_LAYOUT;

        return $snapshot;
    }

    public function bookingUrl(?array $snapshot = null): string
    {
        if ($snapshot !== null) {
            $this->documentsForSnapshot($snapshot, 'booking');
        }

        return route('public-site.rental-conditions', ['version' => $snapshot['version'] ?? $this->currentBookingVersion()]);
    }

    public function publicBookingDocuments(?string $version = null): array
    {
        $version ??= $this->currentBookingVersion();
        return $this->documentsForSnapshot($this->publicBookingSnapshot($version));
    }

    public function currentDocument(string $id): array
    {
        if (!in_array($id, self::BOOKING_IDS, true)) {
            throw new InvalidArgumentException('Documento pubblico non disponibile.');
        }

        return $this->document($id, (string) config('legal_documents.current.'.$id));
    }

    public function documentsForSnapshot(?array $snapshot, string $context = 'booking'): array
    {
        /** Missing snapshots identify historical records: never attach today's conditions to them. */
        if ($snapshot === null || $snapshot === []) {
            return [];
        }
        $allowedSequences = match ($context) {
            'booking' => [self::BOOKING_IDS, ...self::PREVIOUS_BOOKING_IDS],
            'contract' => self::CONTRACT_IDS,
            default => throw new InvalidArgumentException('Contesto documentale non valido.'),
        };
        if (($snapshot['schema'] ?? null) !== 1 || !is_array($snapshot['documents'] ?? null)
            || ($snapshot['version'] ?? null) !== $this->version($snapshot['documents'])) {
            throw new RuntimeException('Versione delle condizioni congelate non valida.');
        }
        if (!in_array(array_column($snapshot['documents'], 'id'), $allowedSequences, true)) {
            throw new RuntimeException('Elenco delle condizioni congelate non valido.');
        }

        return array_map(fn (array $reference) => $this->document($reference['id'], $reference['sha256']), $snapshot['documents']);
    }

    public function pdfDocumentsForSnapshot(?array $snapshot, string $context): array
    {
        $documents = $this->documentsForSnapshot($snapshot, $context);
        if ($context === 'contract' && in_array($snapshot['pdf_layout'] ?? null,
            [self::CONTRACT_PDF_LAYOUT, self::LEGACY_ONLINE_CONTRACT_PDF_LAYOUT], true)) {
            $documents = array_slice($documents, 0, 1);
        }
        foreach ($documents as &$document) {
            foreach ($document['pages'] as &$page) {
                $page['data_uri'] = 'data:image/png;base64,'.base64_encode(file_get_contents($page['absolute_path']));
            }
            unset($page);
        }
        unset($document);

        return $documents;
    }

    public function contractBookingUrl(array $snapshot): ?string
    {
        if (($snapshot['pdf_layout'] ?? null) !== self::LEGACY_ONLINE_CONTRACT_PDF_LAYOUT) {
            return null;
        }

        $booking = $this->publicBookingSnapshot($snapshot['booking_version']);
        $contractHashes = array_column($snapshot['documents'], 'sha256', 'id');
        $bookingHashes = array_column($booking['documents'], 'sha256', 'id');
        if (array_diff_assoc($bookingHashes, $contractHashes) !== []) {
            throw new RuntimeException('Le condizioni della prenotazione non corrispondono al contratto.');
        }

        return $this->bookingUrl($booking);
    }

    private function publicBookingSnapshot(string $version): array
    {
        $references = config('legal_documents.booking_versions.'.$version);
        if (!is_array($references)) {
            throw new InvalidArgumentException('Versione delle condizioni non disponibile.');
        }

        return ['schema' => 1, 'version' => $version, 'documents' => $references];
    }

    private function currentReferences(array $ids): array
    {
        return array_map(function (string $id): array {
            $sha256 = (string) config('legal_documents.current.'.$id);
            $this->document($id, $sha256);

            return compact('id', 'sha256');
        }, $ids);
    }

    private function snapshot(array $references, DateTimeInterface|string|null $acceptedAt): array
    {
        return [
            'schema' => 1,
            'version' => $this->version($references),
            'accepted_at' => $acceptedAt === null ? null : CarbonImmutable::parse($acceptedAt)->utc()->toIso8601String(),
            'recorded_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            'documents' => $references,
        ];
    }

    private function version(array $references): string
    {
        return hash('sha256', json_encode($references, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function document(string $id, string $sha256): array
    {
        if (!preg_match('/\A[a-z-]+\z/', $id) || !preg_match('/\A[a-f0-9]{64}\z/', $sha256)) {
            throw new RuntimeException('Identificativo delle condizioni non valido.');
        }
        $document = config('legal_documents.documents.'.$id.'.'.$sha256);
        if (!is_array($document) || ($document['id'] ?? null) !== $id || ($document['sha256'] ?? null) !== $sha256
            || empty($document['pages'])) {
            /** An unavailable historical version must be restored; substituting another would change the agreement. */
            throw new RuntimeException('La versione delle condizioni concordate non è disponibile.');
        }
        foreach ($document['pages'] as &$page) {
            $expected = 'legal-documents/'.$id.'/'.$sha256.'/page-'.str_pad((string) $page['number'], 2, '0', STR_PAD_LEFT).'.png';
            if (($page['path'] ?? null) !== $expected) {
                throw new RuntimeException('Percorso delle condizioni non valido.');
            }
            $path = public_path($expected);
            if (!is_file($path) || !hash_equals((string) $page['sha256'], (string) hash_file('sha256', $path))) {
                throw new RuntimeException('Verifica integrità delle condizioni non riuscita.');
            }
            $page['absolute_path'] = $path;
        }
        unset($page);

        return $document;
    }
}
