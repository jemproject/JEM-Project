/* Validate the event's registration capacity before an editor submits the form. */
(function (Joomla) {
    'use strict';

    Joomla.Jem = Joomla.Jem || {};

    function requiresInput(form) {
        const mode = Number(form.querySelector('#jform_registra')?.value || 0);
        const globalMode = Number(form.dataset.jemRegistrationMode);
        if (globalMode !== 1 && (globalMode !== 2 || mode === 0)) {
            return false;
        }
        // A venue configuration can supply the effective capacity during save.
        const allocation = form.querySelector('#jform_venue_allocation_mode')?.value;
        const capacityMode = form.querySelector('#jform_capacity_mode')?.value;
        return !(allocation && allocation !== 'none' && capacityMode && capacityMode !== 'classic');
    }

    /**
     * Mark the capacity field and reveal its tab when correcting a registration.
     * @param {HTMLFormElement} form Event edit form.
     * @return {boolean} Whether submission may continue.
     */
    Joomla.Jem.validateRegistrationCapacity = function (form) {
        const field = form.querySelector('#jform_maxplaces');
        if (!field) {
            return true;
        }

        const invalid = requiresInput(form) && !(Number.isInteger(field.valueAsNumber) && field.valueAsNumber > 0);
        let feedback = form.querySelector('#jem-registration-capacity-error');
        if (!invalid) {
            if (feedback) {
                feedback.remove();
                field.classList.remove('is-invalid');
                field.removeAttribute('aria-invalid');
                field.removeAttribute('aria-errormessage');
            }
            return true;
        }

        if (!feedback) {
            feedback = document.createElement('div');
            feedback.id = 'jem-registration-capacity-error';
            feedback.className = 'invalid-feedback d-block';
            feedback.role = 'alert';
            feedback.textContent = Joomla.Text._('COM_JEM_EVENT_REGISTRATION_CAPACITY_REQUIRED');
            field.insertAdjacentElement('afterend', feedback);
        }
        field.classList.add('is-invalid');
        field.setAttribute('aria-invalid', 'true');
        field.setAttribute('aria-errormessage', feedback.id);

        const tab = field.closest('joomla-tab-element');
        if (tab) {
            tab.closest('joomla-tab')?.activateTab(tab, false);
        }
        const panel = field.closest('.accordion-collapse');
        if (panel && window.bootstrap?.Collapse) {
            window.bootstrap.Collapse.getOrCreateInstance(panel, {toggle: false}).show();
        }
        field.focus();
        return false;
    };

    // Remove the inline warning as soon as the organiser corrects the value or turns registration off.
    function clearError(event) {
        const form = event.target.form;
        if (!form?.querySelector('#jem-registration-capacity-error')) {
            return;
        }
        if (event.target.id === 'jform_maxplaces' || event.target.id === 'jform_registra'
            || event.target.id === 'jform_venue_allocation_mode' || event.target.id === 'jform_capacity_mode') {
            Joomla.Jem.validateRegistrationCapacity(form);
        }
    }
    document.addEventListener('input', clearError);
    document.addEventListener('change', clearError);
    document.addEventListener('submit', function (event) {
        const form = event.target;
        if (form.matches('form[data-jem-registration-mode]') && form.elements.task?.value !== 'event.cancel'
            && !Joomla.Jem.validateRegistrationCapacity(form)) {
            event.preventDefault();
        }
    });
}(window.Joomla));
