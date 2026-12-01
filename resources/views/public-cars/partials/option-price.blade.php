<span class="amd-option-price" @if($priceId ?? null) id="{{ $priceId }}" @endif>
    @if($extra['price_unit'] === 'multiplier' && $extra['total_cents'] > 0)
        +{{ $money($extra['total_cents']) }} per il noleggio
    @else
        @if($extra['price_unit'] === 'day' && $extra['price_cents'] > 0)
            {{ $money($extra['price_cents']) }} al giorno ·
        @endif
        {{ $extra['total_cents'] === 0 ? 'Gratuito' : $money($extra['total_cents']).' per il noleggio' }}
    @endif
</span>
