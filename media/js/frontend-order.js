/** Review current admission prices and seats before committing an unpaid reservation. */
(() => {
    'use strict';
    document.querySelectorAll('[data-jem-order]').forEach((form) => {
        const config = JSON.parse(form.dataset.orderConfig);
        const inputs = form.querySelector('[data-order-inputs]');
        const review = form.querySelector('[data-order-review]');
        const summary = form.querySelector('[data-order-summary]');
        const error = form.querySelector('[data-order-error]');
        const confirm = form.querySelector('[data-order-confirm]');
        let key = '';
        let busy = false;
        function reset() {
            key = '';
            inputs.hidden = false;
            review.hidden = true;
        }
        form.addEventListener('change', reset);
        form.addEventListener('input', reset);
        form.querySelector('[data-order-back]').addEventListener('click', reset);
        async function send(action) {
            if (busy) return;
            busy = true;
            error.textContent = '';
            form.querySelectorAll('button').forEach((button) => { button.disabled = true; });
            try {
                const body = new FormData(form);
                if (action === 'confirm') body.set('review_key', key);
                const response = await fetch(config.url + action, {method: 'POST', credentials: 'same-origin', body});
                const result = await response.json();
                if (!result.success && result.manualSeatArea) {
                    reset();
                    form.dispatchEvent(new CustomEvent('jem:manual-seats', {detail: result.manualSeatArea}));
                }
                if (!response.ok || !result.success) throw new Error(result.message || config.labels.failed);
                if (action === 'confirm') {
                    window.location.assign(result.data.redirect);
                    return;
                }
                summary.replaceChildren();
                const paragraph = (text) => {
                    const p = document.createElement('p');
                    p.textContent = text;
                    summary.append(p);
                };
                const quote = result.data.quote;
                if (result.data.seats.length) {
                    const table = document.createElement('table');
                    table.className = 'table jem-seat-order-table';
                    const header = table.createTHead().insertRow();
                    [config.labels.seat, config.labels.ticket, config.labels.price].forEach(text => {
                        const cell = document.createElement('th'); cell.scope = 'col'; cell.textContent = text; header.append(cell);
                    });
                    const body = table.createTBody();
                    result.data.seats.forEach(seat => {
                        const row = body.insertRow();
                        const values = [`${seat.area_name ?? seat.area_code ?? ''} — ${seat.zone ? seat.zone + ' / ' : ''}${seat.row_label} / ${seat.seat_label}`,
                            seat.ticket_type, `${seat.unit_gross} ${quote.currency}`];
                        values.forEach((value, index) => {
                            const cell = row.insertCell(); cell.textContent = value;
                            cell.dataset.label = [config.labels.seat, config.labels.ticket, config.labels.price][index];
                        });
                    });
                    const wheelchairNotice = form.querySelector('[data-wheelchair-notice]');
                    const restrictedNotice = form.querySelector('[data-restricted-notice]');
                    if (restrictedNotice && result.data.seats.some(seat => seat.restricted_view)) {
                        paragraph(restrictedNotice.textContent);
                    }
                    if (wheelchairNotice && result.data.seats.some(seat => seat.seat_type === 'wheelchair')) {
                        paragraph(wheelchairNotice.textContent);
                    }
                    summary.append(table);
                } else {
                    quote.lines.forEach(line => paragraph(`${line.name} × ${line.quantity}: ${line.line_gross} ${quote.currency}`));
                }
                (quote.adjustment_items || []).forEach(line =>
                    paragraph(`${line.item_name} × ${line.quantity}: ${line.line_gross} ${quote.currency}`));
                paragraph(`${config.labels.places}: ${quote.quantity}`);
                const fee = quote.management_fee;
                if (fee) {
                    paragraph(`${config.labels.admissions}: ${quote.admission_gross} ${quote.currency}`);
                    paragraph(`${config.labels.fee} · ${fee.quantity} × ${fee.unit_gross} = ${fee.line_gross} ${quote.currency} (${config.labels.feeTax} ${fee.line_tax} ${quote.currency})`);
                }
                (quote.tax_summary || []).forEach(group =>
                    paragraph(`${config.labels.tax} (${group.rate}%): ${group.tax} ${quote.currency}`));
                paragraph(`${config.labels.total}: ${quote.grand_total} ${quote.currency}`);
                paragraph(quote.inventory_state === 'waiting_list' ? config.labels.waiting : config.labels.unpaid);
                key = result.data.key;
                inputs.hidden = true;
                review.hidden = false;
                confirm.focus();
            } catch (failure) {
                reset();
                error.textContent = failure.message || config.labels.failed;
            } finally {
                busy = false;
                form.querySelectorAll('button').forEach((button) => { button.disabled = false; });
            }
        }
        form.addEventListener('submit', (event) => {
            if (event.defaultPrevented) return;
            event.preventDefault();
            send('preview');
        });
        confirm.addEventListener('click', () => { if (key) send('confirm'); });
    });
})();
