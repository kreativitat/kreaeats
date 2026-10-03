/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
(() => {
    const panel = document.getElementById('weekly-analysis');
    if (!panel) return;
    const form = panel.querySelector('form');
    const status = panel.querySelector('[role="status"]');
    const result = panel.querySelector('.ke-analysis-result');
    const button = form.querySelector('button');
    const date = value => new Date(value + 'T12:00:00').toLocaleDateString('pt-PT');
    let busy = false;
    async function load(event) {
        if (event) event.preventDefault();
        if (busy || !form.reportValidity()) return;
        busy = true;
        button.disabled = true;
        result.hidden = true;
        status.textContent = status.dataset.loading;
        panel.setAttribute('aria-busy', 'true');
        try {
            const body = new URLSearchParams(new FormData(form));
            body.set('entity', panel.dataset.entity);
            body.set('token', panel.dataset.token);
            const response = await fetch(panel.dataset.endpoint, {method: 'POST', credentials: 'same-origin', body});
            const payload = await response.json();
            if (!response.ok || !payload.result) throw new Error(payload.error || status.dataset.error);
            const analysis = payload.result;
            panel.querySelector('.ke-analysis-period').textContent = date(analysis.period.start) + ' — ' + date(analysis.period.end);
            panel.querySelectorAll('[data-section]').forEach(node => { node.textContent = analysis.sections[node.dataset.section] || ''; });
            const saved = panel.querySelector('.ke-analysis-saved');
            saved.textContent = saved.dataset.label + ' ' + new Date(analysis.generated_at).toLocaleString('pt-PT');
            status.textContent = '';
            result.hidden = false;
        } catch (error) {
            status.textContent = error instanceof SyntaxError || error instanceof TypeError ? status.dataset.error : error.message;
        } finally {
            busy = false;
            button.disabled = false;
            panel.setAttribute('aria-busy', 'false');
        }
    }
    form.addEventListener('submit', load);
    load();
})();
