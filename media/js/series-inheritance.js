/** Recurrence controls follow the global inheritance choice; server validation is authoritative. */
document.addEventListener('DOMContentLoaded', () => {
    const toggle = document.getElementById('jem-series-inherit');
    if (!toggle) return;
    const selector = '#jform_recurrence_type, [name="recurrence_number"], [name="recurrence_byday"], [name="recurrence_byday[]"], [name="recurrence_bylastday"], #jform_recurrence_limit_date, #jform_recurrence_end_mode, #jform_recurrence_occurrences';
    const controls = [...document.querySelectorAll(selector)];
    const sync = () => {
        document.querySelectorAll('[data-jem-inherited-value]').forEach(node => node.remove());
        controls.forEach(control => {
            control.disabled = toggle.checked;
            const mode = document.getElementById('jform_recurrence_end_mode');
            if (mode && control.id === (mode.value === 'count' ? 'jform_recurrence_limit_date' : 'jform_recurrence_occurrences')) return;
            if (toggle.checked && control.name && (!['checkbox', 'radio'].includes(control.type) || control.checked)) {
                const mirror = document.createElement('input');
                mirror.type = 'hidden';
                mirror.name = control.name;
                mirror.value = control.value;
                mirror.dataset.jemInheritedValue = '1';
                control.after(mirror);
            }
        });
        const type = document.getElementById('jform_recurrence_type');
        if (type && typeof updateRecurrenceEnd === 'function') updateRecurrenceEnd(type.value);
    };
    toggle.addEventListener('change', sync);
    sync();
});
