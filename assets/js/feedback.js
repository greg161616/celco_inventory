'use strict';

(() => {
    const dialog = document.getElementById('feedback-dialog');
    let previous = Promise.resolve();

    function show(message, level = 'danger') {
        const dismissed = previous.then(() => new Promise(resolve => {
            dialog.dataset.level = level;
            const success = level === 'success';
            dialog.querySelector('.feedback-icon').textContent = success ? '✓' : '✕';
            dialog.querySelector('h2').textContent = success ? 'Success' : 'Error';
            dialog.querySelector('p').textContent = message;
            dialog.addEventListener('close', resolve, {once: true});
            dialog.showModal();
        }));
        previous = dismissed;
        return dismissed;
    }

    async function request(url, options = {}) {
        const response = await fetch(url, {
            ...options,
            credentials: 'same-origin',
            mode: 'same-origin',
            headers: {...options.headers, 'X-Requested-With': 'XMLHttpRequest'}
        });
        if (response.ok) return response;
        let message = 'The server returned HTTP ' + response.status + '.';
        let data = null;
        const type = response.headers.get('Content-Type') || '';
        if (type.includes('application/json')) {
            const result = await response.json();
            message = result.message || message;
            data = result.data;
        } else if (type.includes('text/html')) {
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            message = page.querySelector('main p')?.textContent.trim() || message;
        }
        throw Object.assign(new Error(message), {status: response.status, data});
    }

    async function submit(url, data) {
        const response = await request(url, {method: 'POST', body: data, headers: {Accept: 'application/json'}});
        if (!response.headers.get('Content-Type')?.includes('application/json')) {
            throw Error('The server did not confirm the result. Check the record before submitting again.');
        }
        const result = await response.json();
        if (result.success !== true || !result.data?.url) throw Error(result.message || 'The server did not confirm the result.');
        return result;
    }

    async function report(error) {
        const message = error instanceof TypeError ? 'The connection failed. Check your connection and the latest record before trying again.' : error.message;
        await show(message || 'The request could not be completed.');
        if (error.status === 401 && error.data?.url) location.assign(error.data.url);
    }

    // Constraint validation runs before submit and can emit several invalid events for one attempt.
    let invalidField = null;
    document.addEventListener('invalid', event => {
        const field = event.target;
        if (!field.form || field.form.method !== 'post') return;
        event.preventDefault();
        if (invalidField) return;
        invalidField = field;
        const label = field.labels?.[0];
        const name = label?.querySelector('span')?.textContent.trim() || label?.firstChild?.textContent.trim() || field.name;
        show([name, field.validationMessage].filter(Boolean).join(' — ')).then(() => {
            invalidField = null;
            if (field.isConnected) field.focus();
        });
    }, true);

    document.querySelector('[data-account-form]')?.addEventListener('submit', async event => {
        event.preventDefault();
        const form = event.currentTarget;
        if (form.inert) return;
        const data = new FormData(form);
        form.inert = true;
        try {
            const result = await submit(form.action, data);
            if (result.message) await show(result.message, 'success');
            location.assign(result.data.url);
        } catch (error) {
            await report(error);
            form.inert = false;
            form.querySelector('input:not([type="hidden"])')?.focus();
        }
    });

    window.CelcoFeedback = Object.freeze({show, request, submit, report});
})();
