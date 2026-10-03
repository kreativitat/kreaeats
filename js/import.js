/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
(() => {
    const form = document.getElementById('ke-range-import');
    const progress = document.getElementById('ke-range-progress');
    if (!form || !progress) return;
    const labels = JSON.parse(progress.dataset.labels);
    const status = progress.querySelector('[role="status"]');
    const list = progress.querySelector('ol');
    const refreshLink = progress.querySelector('a');
    let running = false;
    document.getElementById('ke-six-months').addEventListener('click', event => {
        form.elements.start.value = event.currentTarget.dataset.start;
        form.elements.end.value = event.currentTarget.dataset.end;
    });
    async function send(base, action, part) {
        const body = new FormData();
        for (const [key, value] of base.entries()) body.append(key, value);
        body.set('ajax', '1'); body.set('action', action);
        if (part) {
            body.set('start', part.start); body.set('end', part.end);
            body.set('refresh', part.refresh ? '1' : '0');
        }
        const response = await fetch(form.getAttribute('action') || window.location.href, {method: 'POST', body, credentials: 'same-origin'});
        if (!(response.headers.get('content-type') || '').includes('application/json')) throw new Error(labels.error);
        const data = await response.json();
        if (data.token) {
            base.set('token', data.token);
            document.querySelectorAll('input[name="token"]').forEach(input => { input.value = data.token; });
        }
        if (!response.ok || data.error) throw new Error(data.error || labels.error);
        return data;
    }
    function show(part, result) {
        for (const item of result.results || [result]) {
            const row = document.createElement('li');
            row.textContent = `${item.start || part.start} — ${item.end || part.end}: ${labels[item.state] || labels.error}`;
            list.appendChild(row);
        }
    }
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (running || !form.reportValidity()) return;
        running = true;
        const base = new FormData(form);
        const historyUrl = new URL(refreshLink.href, window.location.href);
        historyUrl.searchParams.set('start', base.get('start'));
        historyUrl.searchParams.set('end', base.get('end'));
        refreshLink.href = historyUrl.href;
        const controls = [...form.querySelectorAll('input, button')];
        const states = controls.map(control => control.disabled);
        controls.forEach(control => { control.disabled = true; });
        progress.hidden = false; list.replaceChildren(); refreshLink.hidden = true;
        status.textContent = labels.working;
        let failures = 0;
        try {
            const data = await send(base, 'plan');
            for (let index = 0; index < data.plan.length; index++) {
                const part = data.plan[index];
                status.textContent = `${labels.working} ${index + 1} / ${data.plan.length}`;
                if (part.state === 'preserved') { show(part, part); continue; }
                try { show(part, await send(base, 'sync', part)); }
                catch (error) {
                    failures++;
                    const row = document.createElement('li');
                    row.textContent = `${part.start} — ${part.end}: ${error.message || labels.error}`;
                    list.appendChild(row);
                }
            }
            status.textContent = failures ? labels.error : labels.done;
        } catch (error) { status.textContent = error.message || labels.error; }
        finally {
            controls.forEach((control, index) => { control.disabled = states[index]; });
            refreshLink.hidden = false; running = false;
        }
    });
})();
