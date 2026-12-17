<section class="amr-panel app-surface amr-option-section" id="option-coverage" aria-labelledby="option-coverage-heading">
    <h2 id="option-coverage-heading">Coperture e franchigie</h2>
    <p class="app-muted">{{ $isPlus
        ? 'Per le coperture incluse nella Standard, AMD Plus divide per 3 le franchigie di RCA, Kasko e Cristalli e riduce di 2.000 € quella di Furto e incendio, fino a 0 €.'
        : 'La RCA è sempre inclusa. Seleziona le altre coperture offerte. Le franchigie vengono lette dalla scheda di ciascuna auto.' }}</p>
    <div id="option-preview-picker" class="amr-option-preview" hidden>
        <label for="option-preview-vehicle">Veicolo di anteprima</label>
        <select class="app-field" id="option-preview-vehicle" aria-describedby="option-preview-help"></select>
        <p id="option-preview-help" class="app-muted">Scegli un’auto per vedere gli importi in euro.</p>
    </div>
    <p id="option-preview-status" class="app-muted" role="status" hidden>Nessuna auto disponibile per l’anteprima.</p>
    <div class="amr-option-coverages">
        @foreach(\App\Models\AmdRentOption::COVERAGES as $key => $coverageLabel)
            @php
                $mandatory = $isStandard && $key === 'rca';
                $included = $mandatory || $value('coverage.'.$key.'.included', array_key_exists($key, $currentCoverage));
            @endphp
            <div class="amr-coverage-row" @if($key !== 'assistenza') data-franchise-preview="{{ $key }}" @endif>
                @if($isPlus && $key !== 'assistenza')
                    <strong>{{ $coverageLabel }}</strong>
                @elseif($mandatory)
                    <strong>{{ $coverageLabel }} inclusa</strong>
                @else
                    <input type="hidden" name="coverage[{{ $key }}][included]" value="0">
                    <label class="amr-check">
                        <input name="coverage[{{ $key }}][included]" type="checkbox" value="1" @checked($included)>
                        <span>{{ $isPlus ? 'Aggiungi assistenza stradale con AMD Plus' : $coverageLabel }}</span>
                    </label>
                @endif
                @if($key !== 'assistenza')
                    <dl class="amr-coverage-amounts" data-preview-amounts hidden>
                        <div><dt>Franchigia dalla scheda auto</dt><dd data-preview-base></dd></div>
                        @if($isPlus)
                            <div><dt>Con AMD Plus se la copertura è inclusa nella Standard</dt><dd data-preview-plus></dd></div>
                        @endif
                    </dl>
                @endif
            </div>
        @endforeach
    </div>
</section>
