const bookingForm = document.querySelector('[data-options-base]');

if (bookingForm) {
    const choices = [...bookingForm.querySelectorAll('[data-extra-price]')];
    const { optionsBase, optionsDays, optionsDepositBps } = bookingForm.dataset;
    const base = Number(optionsBase);
    const days = Number(optionsDays);
    const depositBps = Number(optionsDepositBps);
    const serviceFee = bookingForm.dataset.optionsService === '1';
    const money = new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR', useGrouping: 'always' });
    const summary = bookingForm.closest('[data-options-layout]') || bookingForm.closest('.amd-booking-layout');
    const amountInput = bookingForm.querySelector('[name="displayed_total_cents"]');
    const acceptance = bookingForm.querySelector('[name="accept_summary"]');
    const submit = bookingForm.querySelector('[data-checkout-submit]');
    const isDeliveryRequest = Boolean(bookingForm.querySelector('input[name="request_delivery"][value="1"]'));

    const setPrice = (selector, cents, suffix = '') => {
        summary.querySelectorAll(selector).forEach(node => { node.textContent = money.format(cents / 100) + suffix; });
    };

    const update = () => {
        const selected = choices.filter(choice => choice.checked);
        const extraTotal = selected.reduce((sum, choice) => sum + Number(choice.dataset.extraPrice), 0);
        const depositable = selected.filter(choice => choice.dataset.extraDepositable === '1')
            .reduce((sum, choice) => sum + Number(choice.dataset.extraPrice), 0);
        const total = base + extraTotal;
        const online = Math.floor(((serviceFee ? total : base + depositable) * depositBps + 5000) / 10000);
        if (amountInput) amountInput.value = String(total);
        const customerTotal = total + (serviceFee ? online : 0);
        setPrice('[data-options-total]', customerTotal);
        setPrice('[data-options-daily]', customerTotal / days, ' al giorno in media.');
        setPrice('[data-options-rental-total]', total);
        setPrice('[data-options-subtotal]', extraTotal);
        setPrice('[data-options-online]', online);
        if (serviceFee && days >= 30) {
            summary.querySelectorAll('[data-options-balance]').forEach(node => { node.textContent = 'Primo periodo al ritiro, successivi ogni 30 giorni o secondo accordi scritti.'; });
        } else {
            setPrice('[data-options-balance]', serviceFee ? total : total - online);
        }
        const extraSummary = summary.querySelector('[data-extra-summary]');
        if (extraSummary) extraSummary.hidden = selected.length === 0;
        summary.querySelectorAll('[data-options-online-summary]').forEach(node => { node.hidden = online === 0; });
        summary.querySelectorAll('[data-options-pickup-summary]').forEach(node => { node.hidden = online > 0; });
        if (submit && !isDeliveryRequest) {
            submit.textContent = online > 0 ? 'Prosegui al pagamento' : 'Conferma prenotazione';
        }
    };

    choices.forEach(choice => choice.addEventListener('change', () => {
        if (acceptance) acceptance.checked = false;
        update();
    }));
    window.addEventListener('pageshow', update);
    update();
}
