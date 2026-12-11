<address class="{{ !empty($primaryButton) ? 'amd-contact-cards' : 'amd-footer-contacts' }}">
    @if($mobile = config('public_cars.contact_mobile'))
        <a class="amd-contact-card amd-contact-mobile" href="tel:{{ preg_replace('/[^+0-9]/', '', $mobile) }}">
            <span class="amd-contact-kind">Cellulare</span>
            <strong class="amd-contact-value">{{ $mobile }}</strong>
            @if(!empty($primaryButton))<span class="amd-contact-call">Chiama</span>@endif
        </a>
    @endif
    @if($phone = config('public_cars.contact_phone'))
        <a class="amd-contact-card" href="tel:{{ preg_replace('/[^+0-9]/', '', $phone) }}">
            <span class="amd-contact-kind">Telefono fisso</span>
            <strong class="amd-contact-value">{{ $phone }}</strong>
        </a>
    @endif
    @if($email = config('public_cars.contact_email'))
        <a class="amd-contact-card" href="mailto:{{ $email }}">
            <span class="amd-contact-kind">Email</span>
            <strong class="amd-contact-value">{{ $email }}</strong>
        </a>
    @endif
</address>
