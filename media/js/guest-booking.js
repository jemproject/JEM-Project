/** The email challenge identifies a guest. Only the final confirmation reserves inventory. */
document.querySelectorAll('[data-jem-guest-booking]').forEach((panel) => {
    const [identity, verify, selection, booking] = panel.querySelectorAll('form');
    const forms = [identity, verify, selection, booking];
    const message = panel.querySelector('[data-guest-message]');
    let operation = '';
    let review = '';
    function show(current) {
        forms.forEach(form => { form.hidden = form !== current; });
        current?.querySelector('input:not([type=hidden]), button')?.focus();
    }
    function restart() {
        operation = review = '';
        verify.reset();
        message.textContent = '';
        show(identity);
    }
    verify.querySelector('[data-guest-restart]').addEventListener('click', restart);
    booking.querySelector('[data-guest-back]').addEventListener('click', () => {
        review = '';
        message.textContent = '';
        show(selection);
    });
    for (const form of forms) {
        form.addEventListener('submit', async (event) => {
            if (event.defaultPrevented) return;
            event.preventDefault();
            const button = form.querySelector('[type=submit]');
            if (button.disabled) return;
            const data = new FormData(identity);
            if (form !== identity) {
                data.delete('guest_name');
                data.delete('guest_email');
                data.delete('consent');
                new FormData(form).forEach((value, key) => data.set(key, value));
                data.set('operation', operation);
            }
            if (form === booking) data.set('review', review);
            button.disabled = true;
            try {
                const response = await fetch(form.action, {method: 'POST', mode: 'same-origin', credentials: 'same-origin', body: data});
                const result = await response.json();
                message.textContent = result.success ? result.data.message : result.message;
                if (!result.success) {
                    if (result.loginRequired) {
                        operation = review = '';
                        verify.reset();
                        show(null);
                        const login = panel.closest('.jem-registration-methods')?.querySelector('[data-jem-account-login]');
                        if (login) {
                            const link = login.cloneNode(true);
                            message.append(' ', link);
                            link.focus();
                        }
                    } else if (result.manualSeatArea) {
                        review = '';
                        show(selection);
                        selection.dispatchEvent(new CustomEvent('jem:manual-seats', {detail: result.manualSeatArea}));
                    } else if (result.restart) {
                        verify.reset();
                        show(identity);
                    }
                    return;
                }
                if (form === identity) {
                    operation = result.data.operation;
                    show(verify);
                } else if (form === verify) {
                    verify.reset();
                    show(selection);
                } else if (form === selection) {
                    review = result.data.review;
                    show(booking);
                } else {
                    if (result.data.sent) show(null);
                    else booking.querySelector('[data-guest-back]').hidden = true;
                }
            } catch {
                message.textContent = message.dataset.fallback;
            } finally {
                button.disabled = false;
            }
        });
    }
});