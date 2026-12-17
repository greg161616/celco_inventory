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
        let response;
        try {
            response = await fetch(url, {
                ...options,
                credentials: 'same-origin',
                mode: 'same-origin',
                headers: {...options.headers, 'X-Requested-With': 'XMLHttpRequest'}
            });
        } catch (error) {
            if (!(error instanceof TypeError)) throw error;
            const message = options.method === 'POST'
                ? 'The connection failed. Check the latest record before trying again.'
                : 'Could not reach the server. Check your connection and try again.';
            throw new Error(message, {cause: error});
        }
        if (response.ok) return response;
        let message = 'The server returned HTTP ' + response.status + '.';
        let data = null;
        const type = response.headers.get('Content-Type') || '';
        if (type.includes('application/json')) {
            const result = await response.json();
            message = result.message || message;
            data = result.data;
            if (response.status === 403 && data?.profile_url) location.assign(data.profile_url);
        } else if (type.includes('text/html')) {
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            message = page.querySelector('main p')?.textContent.trim() || message;
        }
        throw Object.assign(new Error(message), {status: response.status, data});
    }

    // Keep the submit button's size and original label while the request is pending.
    async function withSubmission(form, submitter, send) {
        const button = submitter || form.querySelector('button[type=submit],button:not([type])');
        const status = document.createElement('span');
        status.className = 'submission-status';
        status.setAttribute('role', 'status');
        form.after(status);
        form.setAttribute('aria-busy', 'true');
        const delay = setTimeout(() => {
            button?.setAttribute('data-submitting', '');
            status.textContent = form.dataset.pendingSave ? 'Checking save status…' : 'Processing…';
        }, 160);
        try {
            return await send();
        } finally {
            clearTimeout(delay);
            button?.removeAttribute('data-submitting');
            form.removeAttribute('aria-busy');
            status.remove();
        }
    }

    async function submit(url, data, headers = {}) {
        const response = await request(url, {method: 'POST', body: data, headers: {Accept: 'application/json', ...headers}});
        if (!response.headers.get('Content-Type')?.includes('application/json')) {
            throw Error('The server did not confirm the result. Check the record before submitting again.');
        }
        const result = await response.json();
        if (result.success !== true || !result.data?.url) throw Error(result.message || 'The server did not confirm the result.');
        return result;
    }

    async function report(error) {
        const message = error instanceof TypeError ? 'The page could not be updated. Refresh the page to continue.' : error.message;
        if (error instanceof TypeError) console.error(error);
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
        if (field.name && field.closest('.field') && window.CelcoForms) {
            window.CelcoForms.markError(field.form, field.name, field.validationMessage);
            field.focus();
            setTimeout(() => { invalidField = null; }, 0);
            return;
        }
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
            const result = await withSubmission(form, event.submitter, () => submit(form.action, data));
            if (result.message) await show(result.message, 'success');
            location.assign(result.data.url);
        } catch (error) {
            await report(error);
            form.inert = false;
            form.querySelector('input:not([type="hidden"])')?.focus();
        }
    });

    window.CelcoFeedback = Object.freeze({show, request, submit, report, withSubmission});
})();
