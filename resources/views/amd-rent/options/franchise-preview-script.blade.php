@push('scripts')
    <script>
        (() => {
            const unit = document.getElementById('option-unit');
            const state = document.getElementById('option-published');
            const coverage = document.getElementById('option-coverage');

            function updatePriceFields() {
                if (!unit) return;
                for (const group of unit.form.querySelectorAll('[data-price-field]')) {
                    const input = group.querySelector('input');
                    const active = group.dataset.priceField === 'multiplier'
                        ? unit.value === 'multiplier'
                        : ['day', 'rental'].includes(unit.value) || (unit.value === '' && input.value !== '');
                    group.hidden = !active;
                    input.disabled = !active;
                    input.required = active && state.value === '1' && unit.value !== '';
                }
            }

            unit?.addEventListener('change', updatePriceFields);
            state.addEventListener('change', updatePriceFields);
            updatePriceFields();
            if (!coverage) return;

            const vehicles = @js($previewVehicles);
            const currency = new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR', useGrouping: 'always' });
            const scope = document.getElementById('option-scope');
            const picker = document.getElementById('option-preview-vehicle');
            const pickerField = document.getElementById('option-preview-picker');
            const empty = document.getElementById('option-preview-status');
            const rows = Array.from(coverage.querySelectorAll('[data-franchise-preview]'), row => ({
                key: row.dataset.franchisePreview,
                amounts: row.querySelector('[data-preview-amounts]'),
                base: row.querySelector('[data-preview-base]'),
                plus: row.querySelector('[data-preview-plus]'),
            }));

            function formatCents(cents) {
                return cents === null ? 'Da verificare nella scheda auto' : currency.format(Number(cents) / 100);
            }

            function refreshAmounts() {
                const vehicle = vehicles.find(item => item.id === picker.value);
                for (const row of rows) {
                    row.amounts.hidden = !vehicle;
                    if (!vehicle) continue;

                    row.base.textContent = formatCents(vehicle.franchises[row.key]);
                    if (row.plus) {
                        row.plus.textContent = formatCents(vehicle.reducedFranchises[row.key]);
                    }
                }
            }

            function refreshVehicles() {
                const target = scope.value;
                const single = target.startsWith('vehicle:');
                const available = vehicles.filter(vehicle =>
                    target === 'all' || vehicle.group === target || `vehicle:${vehicle.id}` === target);
                const vehicle = single ? available[0] : available.find(item => item.id === picker.value);
                picker.replaceChildren(new Option('Scegli un’auto', ''), ...available.map(item => new Option(item.label, item.id)));
                picker.value = vehicle?.id ?? '';
                pickerField.hidden = single || available.length === 0;
                empty.hidden = available.length !== 0;
                refreshAmounts();
            }

            scope.addEventListener('change', refreshVehicles);
            picker.addEventListener('change', refreshAmounts);
            refreshVehicles();
        })();
    </script>
@endpush
