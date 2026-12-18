<?php

namespace Tests\Feature;

use App\Services\LegalDocuments;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Support\PublicCarsTestCase;

class LegalDocumentsTest extends PublicCarsTestCase
{
    private const PREVIOUS_BOOKING_VERSION = 'ed9de04100db3d7af14a605d3112fc3c9d8e9fbbe01c0c45e568a06737b1260a';
    private const BOOKING_VERSION_WITHOUT_GENERAL_TERMS = '6899c311cc9de911a3224483be8b37fc8789680b004f772032336f5d63c4f80b';
    private const PREVIOUS_AMD_RENT = '4be9310fd762fb4c11a7f311ad53d876c5806f9f5d42cf420d41293b6443901c';
    private const PREVIOUS_ERA = '926fdd15393ff648633534444aa386d48738d3ecccd2a0b0f6fda079a9edeb19';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_public_conditions_show_only_the_amd_rent_articles_and_tariff_annex(): void
    {
        $service = app(LegalDocuments::class);
        $documents = $service->publicBookingDocuments();
        $this->assertSame(['amd-rent', 'allegato-a'], array_column($documents, 'id'));
        $this->assertSame(config('legal_documents.current.amd-rent'), $documents[0]['sha256']);
        $this->assertCount(10, $documents[0]['pages']);
        $this->assertCount(4, $documents[1]['pages']);
        $this->get($service->bookingUrl())->assertOk()
            ->assertSee('Condizioni della prenotazione')
            ->assertSee('data-legal-document-viewer', false)
            ->assertSee('css/legal-documents.css')
            ->assertSee('id="document-amd-rent"', false)
            ->assertSee('id="document-allegato-a"', false)
            ->assertSee('Condizioni generali AMD Rent')
            ->assertDontSee('id="document-integrazione"', false)
            ->assertDontSee('id="document-era"', false)
            ->assertDontSee('Condizioni generali ERA')
            ->assertSee('draggable="false"', false)
            ->assertDontSee('<iframe', false)->assertDontSee('<object', false)
            ->assertDontSee('.pdf')->assertDontSee('Articolo 1 – Requisiti per il noleggio')
            ->assertDontSee('download');
        $html = $this->get(route('public-site.rental-conditions'))->assertOk()->getContent();
        $this->assertSame(count($this->pages($documents)), substr_count($html, '<figure class="amd-rental-document-page">'));
        foreach ($this->pages($documents) as $page) {
            $this->assertStringContainsString($page['path'], $html);
        }
        $this->get(route('public-site.rental-conditions', ['version' => str_repeat('f', 64)]))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_new_snapshots_record_accepted_time_and_preserve_known_versions_after_current_configuration_changes(): void
    {
        $service = app(LegalDocuments::class);
        $snapshot = $service->bookingSnapshot('2026-12-04T10:15:00+01:00');
        $this->assertSame('2026-12-04T09:15:00+00:00', $snapshot['accepted_at']);
        $this->assertSame(['amd-rent', 'allegato-a'], array_column($snapshot['documents'], 'id'));
        $this->assertSame($snapshot['version'], $service->currentBookingVersion());
        config(['legal_documents.current.amd-rent' => self::PREVIOUS_AMD_RENT]);
        $this->assertNotSame($snapshot['version'], $service->currentBookingVersion());
        $this->assertCount(2, $service->documentsForSnapshot($snapshot));
        $this->get($service->bookingUrl($snapshot))->assertOk();
        $contract = $service->contractSnapshot($snapshot);
        $this->assertSame(['era', 'amd-rent', 'allegato-a'], array_column($contract['documents'], 'id'));
        $this->assertSame($snapshot['documents'], array_slice($contract['documents'], 1));
        $this->assertSame($snapshot['accepted_at'], $contract['booking_accepted_at']);
        $this->assertSame($snapshot['version'], $contract['booking_version']);
        $this->assertNull($contract['accepted_at']);
    }

    public function test_previous_booking_links_and_contracts_keep_the_original_two_online_documents(): void
    {
        $service = app(LegalDocuments::class);
        $version = 'c1ea0627ec890594056f6b47889652314f7af9c432267834bde6abe8ddf0c8a0';
        $original = config('legal_documents.booking_versions.'.$version);
        $snapshot = ['schema' => 1, 'accepted_at' => '2026-12-04T09:15:00Z', 'version' => $version, 'documents' => $original];
        $this->assertSame(['amd-rent', 'allegato-a'], array_column($service->publicBookingDocuments($version), 'id'));
        $contract = $service->contractSnapshot($snapshot);
        $this->assertSame(['era', 'amd-rent', 'allegato-a'], array_column($contract['documents'], 'id'));
        $contract['pdf_layout'] = 'era-only';
        $this->get($service->contractBookingUrl($contract))->assertOk()->assertSee('id="document-amd-rent"', false)->assertDontSee('id="document-era"', false);
    }

    public function test_historical_online_terms_without_general_conditions_keep_their_original_documents(): void
    {
        $service = app(LegalDocuments::class);
        $version = self::BOOKING_VERSION_WITHOUT_GENERAL_TERMS;
        $references = config('legal_documents.booking_versions.'.$version);
        $snapshot = ['schema' => 1, 'accepted_at' => '2026-12-17T09:15:00Z', 'version' => $version, 'documents' => $references];
        config(['legal_documents.current.era' => self::PREVIOUS_ERA]);

        $this->assertNotSame($version, $service->currentBookingVersion());
        $this->assertSame(['integrazione', 'allegato-a'], array_column($service->publicBookingDocuments($version), 'id'));
        $contract = $service->contractSnapshot($snapshot);
        $this->assertSame(['era', 'integrazione', 'allegato-a'], array_column($contract['documents'], 'id'));
        $this->assertSame([['id' => 'era', 'sha256' => self::PREVIOUS_ERA], ...$references], $contract['documents']);
        $this->assertNull($service->contractBookingUrl($contract));
        $this->get($service->bookingUrl($snapshot))->assertOk()->assertDontSee('id="document-era"', false);
    }

    public function test_previous_booking_and_contract_keep_the_documents_frozen_before_the_update(): void
    {
        $service = app(LegalDocuments::class);
        $current = config('legal_documents.current');
        $previousReferences = config('legal_documents.booking_versions.'.self::PREVIOUS_BOOKING_VERSION);
        config(['legal_documents.current.era' => self::PREVIOUS_ERA]);
        $bookingSnapshot = ['schema' => 1, 'accepted_at' => '2026-12-12T09:15:00Z', 'version' => self::PREVIOUS_BOOKING_VERSION,
            'documents' => $previousReferences];
        $contractSnapshot = $service->contractSnapshot($bookingSnapshot);
        /** Riproduce un contratto congelato prima dell’introduzione del PDF compatto. */
        unset($contractSnapshot['pdf_layout']);
        config(['legal_documents.current' => $current]);

        $this->assertSame(self::PREVIOUS_BOOKING_VERSION, $bookingSnapshot['version']);
        $this->assertNotSame($bookingSnapshot['version'], $service->currentBookingVersion());
        $this->assertNotSame(self::PREVIOUS_ERA, $current['era']);
        $this->assertSame($previousReferences, $bookingSnapshot['documents']);
        $this->assertSame($current['allegato-a'], array_column($previousReferences, 'sha256', 'id')['allegato-a']);
        $previousPublicDocuments = $service->documentsForSnapshot($bookingSnapshot);
        $previousHtml = $this->get($service->bookingUrl($bookingSnapshot))->assertOk()->getContent();
        foreach ($this->pages($previousPublicDocuments) as $page) {
            $this->assertStringContainsString($page['path'], $previousHtml);
        }

        $previousContractDocuments = $service->documentsForSnapshot($contractSnapshot, 'contract');
        $this->assertSame(self::PREVIOUS_ERA, $previousContractDocuments[0]['sha256']);
        $this->assertSame($previousReferences, array_map(fn (array $document) => [
            'id' => $document['id'], 'sha256' => $document['sha256'],
        ], array_slice($previousContractDocuments, 1)));
        $contractHtml = view('contracts.rental', $this->contractData() + ['legal_documents_snapshot' => $contractSnapshot])->render();
        $this->assertRenderedDocumentPages($contractHtml, $previousContractDocuments);
    }

    public function test_unknown_frozen_versions_are_rejected_instead_of_replaced_by_current_conditions(): void
    {
        $service = app(LegalDocuments::class);
        $snapshot = $service->bookingSnapshot();
        $snapshot['documents'][0]['sha256'] = str_repeat('a', 64);
        $snapshot['version'] = hash('sha256', json_encode($snapshot['documents'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('non è disponibile');
        $service->documentsForSnapshot($snapshot);
    }

    public function test_asset_integrity_is_checked_before_conditions_can_be_accepted(): void
    {
        $sha = config('legal_documents.current.amd-rent');
        config(['legal_documents.documents.amd-rent.'.$sha.'.pages.0.sha256' => str_repeat('0', 64)]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('integrità');
        app(LegalDocuments::class)->bookingSnapshot();
    }

    public function test_historical_records_keep_existing_clauses_and_receive_no_new_appendices(): void
    {
        $service = app(LegalDocuments::class);
        $this->assertSame([], $service->documentsForSnapshot(null, 'booking'));
        $this->assertSame([], $service->documentsForSnapshot(null, 'contract'));
        $html = view('contracts.rental', $this->contractData())->render();
        $this->assertStringContainsString('25 anni', $html);
        $this->assertStringContainsString('€ 600,00', $html);
        $this->assertStringNotContainsString('data:image/png;base64,', $html);
        $this->assertCount(13, config('rental.clauses.sections'));
        $this->assertStringContainsString('27 anni con patente da almeno 12 mesi', config('rental.clauses.sections.0.body'));
        $this->assertStringContainsString('categorie particolari di dati personali', config('rental.clauses.sections.12.body'));
    }

    public function test_new_online_contracts_print_only_era_articles_and_keep_booking_acceptance(): void
    {
        $service = app(LegalDocuments::class);
        $accepted = $service->bookingSnapshot('2026-12-04T10:15:00+01:00');
        $snapshot = $service->contractSnapshot($accepted);
        $documents = $service->documentsForSnapshot($snapshot, 'contract');
        $this->assertSame('era-articles-only', $snapshot['pdf_layout']);
        $this->assertSame(['era', 'amd-rent', 'allegato-a'], array_column($documents, 'id'));
        $this->assertSame(config('legal_documents.current.era'), $documents[0]['sha256']);
        $this->assertSame($accepted['version'], $snapshot['booking_version']);
        $this->assertSame($accepted['accepted_at'], $snapshot['booking_accepted_at']);
        config(['legal_documents.current.era' => self::PREVIOUS_ERA]);
        $html = view('contracts.rental', $this->contractData() + ['legal_documents_snapshot' => $snapshot])->render();
        $this->assertRenderedDocumentPages($html, [$documents[0]]);
        $this->assertStringNotContainsString('href="'.e($service->bookingUrl($accepted)).'"', $html);
        $this->assertStringContainsString('04/12/2026 10:15:00', $html);
        $this->assertStringNotContainsString('alt="Condizioni generali AMD Rent', $html);
        $this->assertStringNotContainsString('25 anni', $html);
        $this->assertStringNotContainsString('€ 600,00', $html);
        $this->assertStringContainsString('Firma cliente', $html);
        $this->assertStringContainsString('Firma noleggiante', $html);
        $this->renderPdfPreview($html, 'fullcontract-online.pdf', 5);
    }

    public function test_new_offline_contracts_print_only_era_articles_and_keep_the_tariff_reference(): void
    {
        $service = app(LegalDocuments::class);
        $snapshot = $service->contractSnapshot();
        $this->assertSame(['era', 'allegato-a'], array_column($snapshot['documents'], 'id'));
        $this->assertNull($snapshot['accepted_at']);
        $this->assertArrayNotHasKey('booking_accepted_at', $snapshot);
        $documents = $service->documentsForSnapshot($snapshot, 'contract');
        $html = view('contracts.rental', $this->contractData() + ['legal_documents_snapshot' => $snapshot])->render();
        $this->assertRenderedDocumentPages($html, [$documents[0]]);
        $this->assertStringNotContainsString('Condizioni generali AMD Rent', $html);
        $this->assertStringNotContainsString('25 anni', $html);
        $this->assertStringContainsString('Firma cliente', $html);
        $this->renderPdfPreview($html, 'fullcontract-offline.pdf', 5);

        /** Una ristampa di un contratto già emesso conserva le pagine del tariffario. */
        unset($snapshot['pdf_layout']);
        $legacyHtml = view('contracts.rental', $this->contractData() + ['legal_documents_snapshot' => $snapshot])->render();
        $this->assertRenderedDocumentPages($legacyHtml, $documents);
    }

    public function test_current_contract_mileage_does_not_invent_a_proportional_monthly_allowance(): void
    {
        foreach ([100, null] as $daily) {
            $data = $this->contractData();
            $data['pricing'] = ['days' => 10, 'km_daily_limit' => $daily, 'extra_km_rate' => '0,30',
                'mileage_policy' => \App\Services\AmdRent\MileageTerms::CURRENT, 'monthly_km_limit' => 2600];
            $html = view('contracts.rental', $data)->render();
            $this->assertStringContainsString('Massimo 2.600 km mensili.', $html);
            $this->assertStringContainsString($daily === null ? 'nessun limite giornaliero' : '100 km al giorno', $html);
            $this->assertStringContainsString('Chilometri eccedenti: 0,30 €/km.', $html);
            $this->assertStringNotContainsString('Illimitato.', $html);
            $this->assertStringNotContainsString('km inclusi totali', $html);
        }
    }

    public function test_previous_booking_with_era_articles_keeps_its_versioned_viewer(): void
    {
        $service = app(LegalDocuments::class);
        $version = 'c18894fe79abaaaea5207f54e991f62b8cf8b23511db81c4b414f494db259d2e';
        $this->assertSame(['integrazione', 'era', 'allegato-a'], array_column($service->publicBookingDocuments($version), 'id'));
        $this->get(route('public-site.rental-conditions', ['version' => $version]))->assertOk()
            ->assertSee('id="document-era"', false)->assertDontSee('id="document-amd-rent"', false);
    }

    private function pages(array $documents): array
    {
        return array_merge(...array_column($documents, 'pages'));
    }

    private function assertRenderedDocumentPages(string $html, array $documents): void
    {
        preg_match_all('~src="data:image/png;base64,([^"]+)"~', $html, $matches);
        $hashes = array_map(fn (string $encoded) => hash('sha256', base64_decode($encoded, true)), $matches[1]);
        $this->assertSame(array_column($this->pages($documents), 'sha256'), $hashes);
    }

    private function renderPdfPreview(string $html, string $filename, int $expectedPages): void
    {
        /** Use the real renderer and bundled DejaVu Sans; these fixtures need no network fonts or font substitutes. */
        $pdf = new Dompdf(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
        $pdf->setPaper('a4', 'portrait');
        $pdf->loadHtml($html);
        $pdf->render();
        /** Export before asserting the count so any layout regression remains available for visual inspection. */
        $this->writePreview($filename, $pdf->output());
        $this->assertSame($expectedPages, $pdf->getCanvas()->get_page_count(), $filename);
    }

    private function contractData(): array
    {
        return [
            'org' => ['name' => 'Agenzia dimostrativa'], 'rental' => ['number_label' => 'DEMO-1'],
            'customer' => ['name' => 'Cliente dimostrativo'], 'vehicle' => ['make' => 'Auto dimostrativa'],
            'pricing' => ['days' => 1], 'coverages' => [], 'franchigie' => [], 'clauses' => [],
            'second_driver' => null, 'pricing_totals' => [],
        ];
    }

    private function writePreview(string $filename, string $binary): void
    {
        $directory = getenv('ADM_ERA_LEGAL_PREVIEW_DIR');
        if (!$directory) return;
        $resolved = realpath($directory);
        $temporary = realpath(sys_get_temp_dir());
        if (!$resolved || !$temporary || dirname($resolved) !== $temporary || !str_starts_with(basename($resolved), 'amd-legal-qa-')) {
            throw new RuntimeException('Directory anteprime non consentita.');
        }
        file_put_contents($resolved.DIRECTORY_SEPARATOR.$filename, $binary);
    }
}
