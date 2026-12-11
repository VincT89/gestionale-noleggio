<section class="amr-panel app-surface amr-option-section" id="option-coverage" aria-labelledby="option-coverage-heading">
    <h2 id="option-coverage-heading">Coperture e franchigie</h2>
    <p class="app-muted">{{ $isPlus
        ? 'Spunta le voci che cambiano con AMD Plus. Per ogni franchigia selezionata scegli come calcolare il nuovo importo.'
        : 'La RCA è sempre inclusa. Spunta le altre coperture effettivamente offerte e scegli come calcolare la franchigia.' }}</p>
    <div id="option-preview-picker" class="amr-option-preview" hidden>
        <label for="option-preview-vehicle">Veicolo di anteprima</label>
        <select class="app-field" id="option-preview-vehicle" aria-describedby="option-preview-help"></select>
        <p id="option-preview-help" class="app-muted">Scegli un’auto per vedere gli importi in euro. La configurazione vale per i destinatari selezionati sopra.</p>
    </div>
    <p id="option-preview-status" class="app-muted" role="status" hidden>Nessuna auto disponibile per l’anteprima.</p>
    <noscript><p class="app-muted">Per ogni franchigia compila un solo campo, importo fisso oppure moltiplicatore. Con Standard puoi lasciare entrambi vuoti per usare la scheda veicolo.</p></noscript>
    <div class="amr-option-coverages">
        @foreach(\App\Models\AmdRentOption::COVERAGES as $key => $coverageLabel)
            @php
                $mandatory = $isStandard && $key === 'rca';
                $included = $mandatory || $value('coverage.'.$key.'.included', array_key_exists($key, $currentCoverage));
            @endphp
            <div class="amr-coverage-row" @if($key !== 'assistenza') data-franchise-preview="{{ $key }}" @endif>
                @if($mandatory)
                    <strong>{{ $coverageLabel }} inclusa</strong>
                @else
                    <input type="hidden" name="coverage[{{ $key }}][included]" value="0">
                    <label class="amr-check">
                        <input name="coverage[{{ $key }}][included]" type="checkbox" value="1" @checked($included)>
                        <span>{{ $coverageLabel }}</span>
                    </label>
                @endif
                @if($key !== 'assistenza')
                    @php
                        $fixed = $value("coverage.$key.franchise", !$hasSubmission && isset($currentCoverage[$key]) ? $currentCoverage[$key] / 100 : '');
                        $suggested = $key === 'kasko' && !array_key_exists($key, $currentCoverage) ? ($isPlus ? '1.5' : '3') : '';
                        $factor = $value("coverage.$key.multiplier", !$hasSubmission && isset($franchiseMultipliers[$key]) ? $franchiseMultipliers[$key] / $multiplierScale : ((!$hasSubmission || !$included) ? $suggested : ''));
                        $method = $value("franchise_method.$key", (string) $fixed !== '' ? 'fixed' : ((string) $factor !== '' ? 'factor' : 'default'));
                    @endphp
                    <div data-franchise-editor>
                        <div class="amr-grid">
                            <div data-method-picker hidden>
                                <label for="option-method-{{ $key }}">Calcolo della franchigia</label>
                                <select class="app-field" id="option-method-{{ $key }}" name="franchise_method[{{ $key }}]" disabled>
                                    <option value="default" @selected($method === 'default')>{{ $isPlus ? 'Da definire' : 'Importo della scheda veicolo' }}</option>
                                    <option value="fixed" @selected($method === 'fixed')>Importo fisso (€)</option>
                                    <option value="factor" @selected($method === 'factor')>Moltiplicatore della franchigia del veicolo</option>
                                </select>
                            </div>
                            <div data-method-field="fixed">
                                <label for="option-franchise-{{ $key }}">Franchigia fissa (€)</label>
                                <input class="app-field" id="option-franchise-{{ $key }}" type="number" min="0" max="100000" step="0.01"
                                       name="coverage[{{ $key }}][franchise]" data-preview-fixed value="{{ $fixed }}">
                            </div>
                            <div data-method-field="factor">
                                <label for="option-franchise-multiplier-{{ $key }}">Moltiplicatore della franchigia</label>
                                <input class="app-field" id="option-franchise-multiplier-{{ $key }}" type="number" min="0" max="{{ $maxMultiplier }}" step="0.0001"
                                       name="coverage[{{ $key }}][multiplier]" data-preview-factor value="{{ $factor }}">
                            </div>
                        </div>
                        <dl class="amr-coverage-amounts" data-preview-amounts hidden>
                            <div><dt>Franchigia da scheda veicolo</dt><dd data-preview-base></dd></div>
                            <div><dt>{{ $isPlus ? 'Risultato con AMD Plus' : 'Risultato con Standard' }}</dt><dd data-preview-result aria-live="polite"></dd></div>
                        </dl>
                    </div>
                @endif
            </div>
        @endforeach
    </div>
    <p class="app-muted">Questi valori regolano quanto resta a carico del cliente in caso di danno. Con una franchigia base di 500 €, il moltiplicatore ×2 dà 1.000 €. Un importo fisso di 0 € azzera la franchigia.</p>
</section>
