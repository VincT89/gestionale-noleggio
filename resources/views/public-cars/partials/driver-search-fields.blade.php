<div class="amd-field amd-search-age-field">
    <label for="{{ $fieldId }}-driver-age">Fascia di età al ritiro</label>
    <select id="{{ $fieldId }}-driver-age" name="driver_age_band" required>
        <option value="">Scegli la fascia</option>
        @foreach(\App\Services\AmdRent\DriverAgePricing::BANDS as $key => $label)
            <option value="{{ $key }}" @selected($band === $key)>{{ $label }}</option>
        @endforeach
    </select>
</div>
<fieldset class="amd-novice-choice">
    <legend>Il conducente è neopatentato?</legend>
    <div class="amd-novice-buttons">
    @foreach([1 => 'Sì', 0 => 'No'] as $answer => $label)
        <label><input type="radio" name="novice_driver" value="{{ $answer }}" @checked((string) $novice === (string) $answer) required><span>{{ $label }}</span></label>
    @endforeach
    </div>
</fieldset>
