/** Confirm recurrence replacement before submitting either JEM event editor. */
(() => {
    'use strict';
    const initialise = () => {
        const dialog = document.querySelector('.jem-recurrence-change');
        if (!dialog || !window.Joomla || !Joomla.submitform) return;
        const form = dialog.closest('form');
        const original = Joomla.submitform;
        let submitting = false;
        const submitOriginal = function (...args) {
            submitting = true;
            try { return original.apply(this, args); } finally { submitting = false; }
        };
        let pending = false;
        let resume = null;
        const choice = form.elements.namedItem('jem_recurrence_choice');
        const fingerprint = form.elements.namedItem('jem_recurrence_fingerprint');
        const proceed = dialog.querySelector('[data-recurrence-continue]');
        const cancel = () => {
            choice.value = '';
            fingerprint.value = '';
            pending = false;
            resume = null;
        };
        dialog.addEventListener('cancel', cancel);
        dialog.querySelector('[data-recurrence-cancel]').addEventListener('click', () => {
            cancel();
            dialog.close();
        });
        dialog.addEventListener('change', () => {
            proceed.disabled = !dialog.querySelector('input[type="radio"]:checked:not(:disabled)');
        });
        proceed.addEventListener('click', () => {
            const selected = dialog.querySelector('input[type="radio"]:checked:not(:disabled)');
            if (!selected || !resume) return;
            choice.value = selected.value;
            dialog.close();
            const submit = resume;
            resume = null;
            submit();
        });
        /**
         * Send Gregorian preview dates independently of the AJAX request language.
         * @param {FormData} body Scalar preview data; the visible fields remain unchanged.
         * @returns {void} Legacy calendars keep their existing localised transport.
         * @throws {Error} When the displayed date cannot be parsed without rollover.
         */
        const normalisePreviewDates = body => {
            const dates = [];
            for (const name of ['dates', 'enddates', 'recurrence_limit_date']) {
                const key = 'jform[' + name + ']';
                if (!body.has(key)) continue;
                const field = form.elements.namedItem(key);
                const wrapper = field && field.closest && field.closest('.field-calendar');
                const calendar = wrapper && wrapper._joomlaCalendar;
                const value = String(body.get(key)).trim();
                if (value === '') {
                    dates.push([key, '']);
                    continue;
                }
                // Do not guess the format of an override or a non-Gregorian calendar.
                if (!calendar || calendar.params.dateType !== 'gregorian'
                    || typeof Date.parseFieldDate !== 'function') return;
                const parsed = Date.parseFieldDate(value, calendar.params.dateFormat,
                    calendar.params.dateType, calendar.strings, true);
                if (!parsed || parsed.print(calendar.params.dateFormat, calendar.params.dateType,
                    true, calendar.strings) !== value) {
                    throw new Error(field.getAttribute('data-validation-text')
                        || Joomla.Text._('COM_JEM_RECURRENCE_CHANGE_REVIEW'));
                }
                // Calendar arithmetic uses the displayed day, without a UTC conversion.
                dates.push([key, parsed.print('%Y-%m-%d', 'gregorian', false, calendar.strings)]);
            }
            dates.forEach(([key, value]) => body.set(key, value));
            body.set('jem_recurrence_date_format', 'iso');
        };
        // Advisory only. The save action repeats this check inside its transaction.
        const venue = form.elements.namedItem('jform[locid]');
        if (venue) {
            const notice = document.createElement('div');
            notice.setAttribute('role', 'status');
            notice.setAttribute('aria-live', 'polite');
            notice.hidden = true;
            (venue.closest('.control-group, li, .js-modal-content-select-field') || venue.parentElement).after(notice);
            const show = (type, message) => {
                notice.className = 'alert mt-2 py-2 alert-' + type;
                notice.textContent = message;
                notice.hidden = !message;
            };
            let timer, pendingCheck;
            const update = () => {
                clearTimeout(timer);
                pendingCheck?.abort();
                show('info', '');
                if (!(Number(venue.value) > 0) || !form.elements.namedItem('jform[dates]')?.value) return;
                timer = setTimeout(async () => {
                    const {signal} = pendingCheck = new AbortController();
                    show('info', Joomla.Text._('COM_JEM_OCCUPANCY_CHECKING'));
                    try {
                        const body = new FormData();
                        for (const [key, value] of new FormData(form)) {
                            if (typeof value !== 'string') continue;
                            if (/^jform\[(dates|enddates|times|endtimes|locid|parent_event_id|registra|reservedplaces|published|event_status|event_schedule|timezone|timezone_mode|venue_allocation_mode|venue_configuration_key|venue_assignment_ids|recurrence_type|recurrence_end_mode|recurrence_occurrences|recurrence_limit_date|recurrence_exclusions|cats)\](\[\])?$/.test(key)
                                || /^(start|end)(hours|minutes)$/.test(key)
                                || /^(recurrence_(number|byday|bylastday|weekly_days)|custom_schedule_json|custom_series_scope)$/.test(key)
                                || /^[a-f0-9]{32}$/i.test(key)) body.append(key, value);
                        }
                        normalisePreviewDates(body);
                        body.set('jform[id]', form.elements.namedItem('jem_recurrence_event_id').value);
                        body.set('jem_venue_preview', '1');
                        body.set('task', 'event.recurrencePreview');
                        body.set('format', 'html');
                        const url = new URL(form.action, window.location.href);
                        url.searchParams.set('task', 'event.recurrencePreview');
                        url.searchParams.set('format', 'html');
                        const response = await fetch(url, {
                            method: 'POST', body, signal, credentials: 'same-origin', headers: {'Accept': 'application/json'}
                        });
                        const result = await response.json();
                        if (signal.aborted) return;
                        const data = result.data;
                        if (!response.ok || !result.success || !data || data.status === 'unknown') throw new Error();
                        if (data.status === 'free') show('success', Joomla.Text._('COM_JEM_OCCUPANCY_FREE'));
                        else show(data.status === 'block' ? 'danger' : 'warning', data.message);
                    } catch (error) {
                        if (!signal.aborted) show('warning', Joomla.Text._('COM_JEM_OCCUPANCY_UNKNOWN'));
                    }
                }, 450);
            };
            form.addEventListener('change', update);
            form.addEventListener('jem:venue-configuration-change', update);
            form.addEventListener('input', event => {
                if (/^(start|end|recurrence_|custom_schedule|jform\[(dates|enddates|recurrence_|event_schedule))/.test(event.target.name || '')) update();
            });
            update();
        }
        // Use the server's recurrence calculator, including the site's actual Special Days.
        const summary = form.querySelector('[data-jem-count-summary]');
        if (summary) {
            const progress = form.querySelector('[data-jem-session-progress]');
            const skipped = form.querySelector('[data-jem-skipped]');
            const render = ({summary: message = '', progressLabel = '', skippedLabel = '', skipped: lines = []}) => {
                summary.textContent = message;
                if (progress) progress.textContent = progressLabel;
                if (!skipped) return;
                skipped.hidden = !skippedLabel;
                skipped.querySelector('summary').textContent = skippedLabel;
                skipped.querySelector('ul').replaceChildren(...lines.map(line => {
                    const item = document.createElement('li');
                    item.textContent = line;
                    return item;
                }));
            };
            let timer;
            let request;
            const updateEstimate = () => {
                clearTimeout(timer);
                if (request) request.abort();
                const mode = form.elements.namedItem('jform[recurrence_end_mode]');
                const count = document.getElementById('jform_recurrence_occurrences');
                const start = document.getElementById('jform_dates');
                const end = document.getElementById('jform_recurrence_limit_date');
                render({});
                const type = document.getElementById('jform_recurrence_type');
                if (!type || !/^[1-6]$/.test(type.value) || !mode || mode.disabled || !start || !start.value) return;
                if (mode.value === 'count') {
                    if (!count || count.disabled || !count.value || !count.validity.valid) return;
                } else if (!end || end.disabled || !end.value || !skipped) {
                    return;
                }

                summary.textContent = Joomla.Text._('COM_JEM_RECURRENCE_COUNT_LOADING');
                timer = setTimeout(async () => {
                    const {signal} = request = new AbortController();
                    try {
                        const body = new FormData();
                        for (const [key, value] of new FormData(form)) {
                            if (typeof value !== 'string') continue;
                            if (/^jform\[(dates|enddates|published|recurrence_type|recurrence_end_mode|recurrence_limit_date|recurrence_occurrences|recurrence_exclusions|cats)\](\[\])?$/.test(key)
                                || /^recurrence_(number|byday|bylastday|weekly_days)$/.test(key)
                                || /^[a-f0-9]{32}$/i.test(key)) body.append(key, value);
                        }
                        normalisePreviewDates(body);
                        body.set('jform[id]', form.elements.namedItem('jem_recurrence_event_id').value);
                        body.set('jem_occurrence_estimate', '1');
                        body.set('task', 'event.recurrencePreview');
                        body.set('format', 'html');
                        const url = new URL(form.action, window.location.href);
                        url.searchParams.set('task', 'event.recurrencePreview');
                        url.searchParams.set('format', 'html');
                        const response = await fetch(url, {
                            method: 'POST', body, signal, credentials: 'same-origin', headers: {'Accept': 'application/json'}
                        });
                        if (!response.ok) throw new Error(Joomla.Text._('COM_JEM_RECURRENCE_CHANGE_REVIEW'));
                        const result = await response.json();
                        if (!signal.aborted) render(result.success ? result.data : {summary: result.message});
                    } catch (error) {
                        if (!signal.aborted) summary.textContent = Joomla.Text._('COM_JEM_RECURRENCE_COUNT_RULE');
                    }
                }, 350);
            };
            const onInput = event => {
                if (event.target.closest('#counter_row, #recurrence_output, #jform_recurrence_type, #jform_dates, #jform_enddates, '
                    + '#jform_recurrence_exclusions, #jform_recurrence_limit_date, #jform_published, #jem-series-inherit')) updateEstimate();
            };
            form.addEventListener('change', onInput);
            form.addEventListener('input', onInput);
            setTimeout(updateEstimate, 0);
        }

        Joomla.submitform = function (task, target, ...args) {
            target = target || document.getElementById('adminForm');
            const id = form.elements.namedItem('jem_recurrence_event_id');
            if (target !== form || !id || !Number(id.value)
                || !['event.save', 'event.apply', 'event.save2new'].includes(task)) {
                return submitOriginal.call(this, task, target, ...args);
            }
            if (pending) return false;
            pending = true;
            choice.value = '';
            fingerprint.value = '';
            const body = new FormData();
            // Preview sends scalar form data, never uploads or editor file contents.
            for (const [key, value] of new FormData(form)) {
                if (typeof value === 'string') body.append(key, value);
            }
            try {
                normalisePreviewDates(body);
            } catch (error) {
                cancel();
                window.alert(error.message || Joomla.Text._('COM_JEM_RECURRENCE_CHANGE_REVIEW'));
                return false;
            }
            body.set('task', 'event.recurrencePreview');
            body.set('jform[id]', id.value);
            body.set('format', 'html');
            const url = new URL(form.action, window.location.href);
            url.searchParams.set('task', 'event.recurrencePreview');
            url.searchParams.set('format', 'html');
            fetch(url, {method: 'POST', body, credentials: 'same-origin', headers: {'Accept': 'application/json'}})
                .then(response => { if (!response.ok) throw new Error(Joomla.Text._('COM_JEM_RECURRENCE_CHANGE_REVIEW')); return response.json(); })
                .then(response => {
                    if (!response.success) throw new Error(response.message);
                    const plan = response.data;
                    const submit = () => submitOriginal.call(this, task, target, ...args);
                    if (!plan.required) { submit(); return; }
                    fingerprint.value = plan.fingerprint;
                    dialog.querySelector('[data-recurrence-keep-label]').textContent = plan.keepLabel;
                    dialog.querySelector('[data-recurrence-message]').textContent = plan.message;
                    dialog.querySelector('[data-recurrence-blocked]').textContent = plan.blocked;
                    dialog.querySelector('[data-recurrence-delete]').hidden = !plan.count;
                    for (const radio of dialog.querySelectorAll('input[type="radio"]')) {
                        radio.checked = false;
                        radio.disabled = radio.value === 'keep' ? !plan.keepAllowed : !plan.deleteAllowed;
                    }
                    proceed.disabled = true;
                    resume = submit;
                    dialog.showModal();
                })
                .catch(error => { cancel(); window.alert(error.message || Joomla.Text._('COM_JEM_RECURRENCE_CHANGE_REVIEW')); });
            return false;
        };
        // Stop native submit/Enter from bypassing the same confirmation path.
        form.addEventListener('submit', event => {
            if (submitting) return;
            event.preventDefault();
            Joomla.submitbutton('event.save');
        });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialise);
    else initialise();
})();
