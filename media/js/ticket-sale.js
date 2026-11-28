/** Desk forms retain server-side identity, code state and price review. */
document.querySelectorAll('[data-desk-form]').forEach(form => {
    const buyer = form.querySelector('[data-desk-buyer]');
    const update = () => {
        const guest = buyer.value === 'guest';
        form.querySelector('[data-desk-user]').hidden = guest;
        form.elements.identity.required = !guest;
        form.elements.guest_name.required = guest;
        form.querySelectorAll('[data-desk-guest]').forEach(node => { node.hidden = !guest; });
    };
    if (buyer) { buyer.addEventListener('change', update); update(); }
    let busy = false;
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || !form.reportValidity()) return;
        busy = true;
        const error = form.querySelector('[data-desk-error]');
        error.textContent = '';
        form.querySelector('button[type="submit"]').disabled = true;
        try {
            const response = await fetch(form.action, {method: 'POST', credentials: 'same-origin', body: new FormData(form)});
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error(result.message || Joomla.Text._('COM_JEM_DESK_UNAVAILABLE'));
            window.location.assign(result.data.redirect);
        } catch (failure) {
            error.textContent = failure.message;
        } finally {
            busy = false;
            form.querySelector('button[type="submit"]').disabled = false;
        }
    });
});
// A completed sale opens the existing cashier workflow with its exact reservation, never an arbitrary account.
const deskReference = document.querySelector('[data-desk-reference]');
if (deskReference) {
    const desk = document.querySelector('[data-ticket-desk]');
    desk.querySelector('[name="reference"]').value = deskReference.textContent;
    const events = desk.querySelector('[name="event_id"]');
    if (events.options.length === 2) events.selectedIndex = 1;
}
