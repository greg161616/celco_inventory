'use strict';

(() => {
    const dialog = document.querySelector('#record-dialog');
    if (!dialog) return;
    const title = dialog.querySelector('#record-dialog-title');
    const content = dialog.querySelector('.record-content');
    const close = dialog.querySelector('[data-dismiss-record]');
    const main = document.querySelector('#main-content');
    const feedback = window.CelcoFeedback;
    const reads = new Map();
    const filterTimers = new WeakMap();
    let opener = null;
    let saving = false;
    let refreshOnClose = null;
    let dirty = false;

    function standalone(url) {
        return url.origin !== location.origin || url.pathname.endsWith('/export.php')
            || ['pdf','pdf-preview','xlsx','csv'].includes(url.searchParams.get('format'))
            || url.searchParams.get('template') === '1';
    }

    const unsavedCount = '[data-count-form][data-unsaved]';
    async function allowDiscard() {
        if (content.querySelector(unsavedCount) && !await window.CelcoOperations.flushCounts(content)) {
            return window.CelcoUI.confirm('Discard unsaved count entries?', 'Saved lines will stay on this count.', true, 'Discard entries');
        }
        return !dirty || window.CelcoUI.confirm('Discard unsaved changes?', '', true, 'Discard changes');
    }

    function resolveLinks(root, url) {
        root.querySelectorAll('a[href]').forEach(link => {
            link.href = new URL(link.getAttribute('href'), url).href;
        });
        root.querySelectorAll('form').forEach(form => {
            form.setAttribute('action', new URL(form.getAttribute('action') || url.href, url).href);
        });
    }

    function renderRecord(main, url) {
        delete dialog.dataset.paper;
        title.textContent = main.querySelector('.page-heading h1')?.textContent.trim() || 'Record details';
        main.querySelector('.page-heading')?.remove();
        main.querySelectorAll('.stock-history-link').forEach(link => link.remove());
        resolveLinks(main, url);
        content.replaceChildren(...Array.from(main.childNodes, node => document.importNode(node, true)));
        dialog.dataset.url = url.href;
        content.scrollTop = 0;
        dirty = false;
        if (!document.querySelector('#feedback-dialog').open) title.focus();
    }

    function renderPaper(page, url) {
        const sheet = page.querySelector('.paper-sheet');
        const toolbar = document.importNode(page.querySelector('.paper-tools'), true);
        toolbar.className = 'dialog-paper-tools no-print';
        toolbar.querySelectorAll('a').forEach(link => {
            link.href = new URL(link.getAttribute('href'), url).href;
            link.className = 'btn btn-outline-primary';
        });
        const print = toolbar.querySelector('[data-paper-print]');
        print.className = 'btn btn-primary';
        print.setAttribute('data-print','');
        const host = document.createElement('div');
        const shadow = host.attachShadow({mode:'open'});
        const css = document.createElement('link');
        css.rel = 'stylesheet';
        css.href = document.body.dataset.baseUrl + '/assets/css/paper.css';
        const preview = document.createElement('div');
        preview.className = page.body.className;
        const paper = document.createElement('main');
        paper.tabIndex = 0;
        paper.setAttribute('aria-label','Paper preview');
        paper.append(document.importNode(sheet,true));
        preview.append(paper);
        shadow.append(css,preview);
        dialog.dataset.paper = page.body.classList.contains('landscape') ? 'landscape' : 'portrait';
        dialog.dataset.url = url.href;
        content.replaceChildren(toolbar,host);
        content.scrollTop = 0;
        title.textContent = sheet.querySelector('h1').textContent;
        dirty = false;
        title.focus();
    }

    function openRecord(trigger) {
        if (dialog.open) return;
        opener = trigger;
        if (document.body.classList.contains('menu-open')) document.querySelector('.sidebar-overlay').click();
        title.textContent = trigger?.textContent.trim() || 'Record';
        dialog.showModal();
    }

    function renderWorkspace(page, next, url, historyMode, trigger) {
        const scroll = window.scrollY;
        if (url.href !== location.href) {
            if (historyMode === 'replace') history.replaceState(null, '', url);
            else history.pushState(null, '', url);
        }
        document.title = page.title;
        main.replaceChildren(...next.childNodes);
        for (const selector of ['.sidebar-nav', '.page-crumb', '.profile-dropdown']) {
            const current = document.querySelector(selector);
            const replacement = page.querySelector(selector);
            if (current && replacement) current.replaceChildren(...replacement.childNodes);
        }
        const currentBell = document.querySelector('[data-notifications]');
        const nextBell = page.querySelector('[data-notifications]');
        if (currentBell && !nextBell) currentBell.remove();
        if (!currentBell && nextBell) {
            document.querySelector('.topbar-right').prepend(nextBell);
            document.dispatchEvent(new Event('celco:saved'));
        }
        if (!dialog.open && !document.querySelector('#feedback-dialog').open) {
            const link = trigger?.href && Array.from(main.querySelectorAll('a[href]')).find(item => item.href === trigger.href);
            (link || main).focus({preventScroll: true});
        }
        window.scrollTo(0, historyMode === 'replace' ? scroll : 0);
    }

    // Only compare matching records. A new search order or warehouse is not a stock change.
    function beforeRefresh(root) {
        const values = new Map();
        for (const node of root.querySelectorAll('[data-update-key]')) {
            values.set(node.dataset.updateKey, node.textContent);
        }
        return () => {
            window.CelcoUI.motion(root);
            if (!values.size) return;
            for (const node of root.querySelectorAll('[data-update-key]')) {
                const previous = values.get(node.dataset.updateKey);
                if (previous !== undefined && previous !== node.textContent) {
                    window.CelcoUI.motion(node, node.hasAttribute('data-status') ? 'status' : 'quantity');
                }
            }
        };
    }

    async function updateResults(form, results, url, signal, trigger) {
        let next;
        if (form.dataset.filterEndpoint) {
            const endpoint = new URL(form.dataset.filterEndpoint, location.href);
            endpoint.search = url.search;
            const response = await feedback.request(endpoint, {signal});
            const body = await response.json();
            if (!body.success || typeof body.data?.html !== 'string') throw Error(body.message || 'Could not load results.');
            next = new DOMParser().parseFromString(body.data.html, 'text/html').body;
        } else {
            const response = await feedback.request(url, {signal});
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            next = page.querySelector('#main-content [data-filter-results]');
            if (!next) throw Error('The server did not return the requested results.');
        }
        if (signal.aborted || !form.isConnected || results.querySelector(unsavedCount)) return;
        resolveLinks(next, url);
        const restoreFocus = results.contains(document.activeElement);
        const showChanges = beforeRefresh(results);
        window.CelcoUI.disposePage(results);
        results.replaceChildren(...next.childNodes);
        window.CelcoUI.initPage(results);
        showChanges();
        if (content.contains(form)) dialog.dataset.url = url.href;
        else history.replaceState(history.state, '', url);
        let status = form.querySelector('[data-filter-status]');
        if (!status) {
            status = document.createElement('span');
            status.className = 'visually-hidden';
            status.dataset.filterStatus = '';
            status.setAttribute('role', 'status');
            form.append(status);
        }
        status.textContent = results.querySelector('.pagination-bar small,.work-list h2')?.textContent || 'Results updated.';
        if (form.matches('[data-count-filters]') && trigger && form.contains(trigger)) {
            const code = form.elements.q.value.trim().toLowerCase();
            const match = [...results.querySelectorAll('[data-count-material]')].find(group => group.dataset.code.toLowerCase() === code);
            const fields = [...(match?.querySelectorAll('input[name$="[quantity]"]') || [])];
            (fields.find(field => !field.value) || fields[0])?.focus();
            window.CelcoUI.motion(match, 'scan');
        }
        if (restoreFocus) {
            const replacement = Array.from(results.querySelectorAll('.pagination-bar a')).find(link => link.textContent === trigger?.textContent);
            (replacement || form.querySelector('input:not([type=hidden]),select,button'))?.focus({preventScroll: true});
        }
    }

    async function load(url, host, {historyMode = 'push', trigger = null, filterForm = null} = {}) {
        clearTimeout(filterTimers.get(host));
        reads.get(host)?.abort();
        const controller = new AbortController();
        reads.set(host, controller);
        const results = filterForm && host.querySelector('[data-filter-results]');
        const busy = results || host;
        busy.setAttribute('aria-busy', 'true');
        controller.signal.addEventListener('abort', () => busy.removeAttribute('aria-busy'), {once: true});
        try {
            let discarded = null;
            if (host.querySelector(unsavedCount) && !await window.CelcoOperations.flushCounts(host)) {
                if (controller.signal.aborted || filterForm || !trigger?.href) return;
                if (!await window.CelcoUI.confirm('Leave without saving these count entries?', 'Saved lines will stay on this count.', true, 'Leave')) return;
                discarded = host.querySelector(unsavedCount);
            }
            if (controller.signal.aborted) return;
            if (results) {
                await updateResults(filterForm, results, url, controller.signal, trigger);
                return;
            }
            const response = await feedback.request(url, {signal: controller.signal});
            const result = new URL(response.url);
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (controller.signal.aborted || (host.querySelector(unsavedCount) && !discarded)) return;
            if (page.querySelector('.paper-sheet') && page.querySelector('.paper-tools')) {
                openRecord(trigger);
                window.CelcoUI.disposePage(content);
                renderPaper(page, result);
                return;
            }
            const next = page.querySelector('#main-content');
            if (!next) throw Error('The server did not return the requested page.');
            next.querySelectorAll('script').forEach(node => node.remove());
            const showChanges = beforeRefresh(host);
            window.CelcoUI.disposePage(host);
            if (host === content) renderRecord(next, result);
            else renderWorkspace(page, next, result, historyMode, trigger);
            window.CelcoForms.init(host);
            window.CelcoUI.initPage(host);
            showChanges();
        } catch (error) {
            if (!controller.signal.aborted) throw error;
        } finally {
            if (reads.get(host) === controller) {
                reads.delete(host);
                busy.removeAttribute('aria-busy');
            }
        }
    }

    function navigate(url, host, options) {
        return load(url, host, options).catch(feedback.report);
    }

    function filterUrl(form) {
        const url = new URL(form.action);
        url.search = '';
        for (const [key, value] of new FormData(form)) {
            if (value !== '') url.searchParams.append(key, value);
        }
        return url;
    }

    function filterChange(event) {
        const field = event.target;
        const form = field.form;
        if (event.type === 'change' && field.matches('[data-report-choice]')) {
            if (field.value) form.requestSubmit();
            return;
        }
        if (!form?.matches('[data-live-filters]')) return;
        const text = field.matches('input[type=text],input[type=search]');
        if ((event.type === 'input') !== text) return;
        const host = content.contains(form) ? content : main;
        clearTimeout(filterTimers.get(host));
        reads.get(host)?.abort();
        const clear = form.querySelector('[data-clear-search]');
        if (clear) clear.hidden = !form.elements.q.value;
        const {month, year, from, to} = form.elements;
        if (event.isComposing || !form.matches(':valid') || (Boolean(month?.value) !== Boolean(year?.value))
            || (from?.value && to?.value && from.value > to.value)) return;
        const url = filterUrl(form);
        if (field.name === 'snapshot') {
            if (!['overview', 'materials', 'meters'].includes(form.elements.view.value)) url.searchParams.delete('view');
            navigate(url, host, {historyMode: 'replace'});
            return;
        }
        const refresh = () => { if (form.isConnected) navigate(url, host, {filterForm: form}); };
        if (text) filterTimers.set(host, setTimeout(refresh, 250));
        else refresh();
    }

    document.addEventListener('input', event => {
        if (!event.target.matches('[data-report-search]')) return;
        const select = event.target.form.querySelector('[data-report-choice]');
        const query = event.target.value.trim().toLowerCase();
        let first = null;
        for (const option of select.options) {
            option.hidden = !option.text.toLowerCase().includes(query);
            option.disabled = option.hidden;
            if (!option.hidden) first ??= option;
        }
        if (!select.selectedOptions[0] || select.selectedOptions[0].hidden) select.value = first?.value || '';
        select.setCustomValidity(first ? '' : 'No matching report. Change your search.');
    });
    document.addEventListener('input', filterChange);
    document.addEventListener('change', filterChange);

    function dismiss() {
        if (!saving) Promise.resolve(allowDiscard()).then(allowed => { if (allowed) dialog.close(); });
    }

    document.addEventListener('click', async event => {
        const clear = event.target.closest('[data-clear-search]');
        if (clear) {
            clear.form.elements.q.value = '';
            clear.form.elements.q.focus();
            clear.hidden = true;
            clear.form.requestSubmit();
            return;
        }
        const link = event.target.closest('a[href]');
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey
            || !link || link.hasAttribute('download') || (link.target && link.target !== '_self')) return;
        const url = new URL(link.href);
        if (standalone(url) || url.hash || !url.pathname.startsWith(document.body.dataset.baseUrl + '/')) return;
        const inside = content.contains(link);
        const record = inside || link.hasAttribute('data-open-dialog');
        event.preventDefault();
        if (saving || (inside && dirty && !await allowDiscard())) return;
        const host = inside ? content : main;
        const form = host.querySelector('[data-live-filters]');
        if (form && link.closest('[data-filter-results] .pagination-bar')) {
            const filtered = filterUrl(form);
            filtered.searchParams.set('page', url.searchParams.get('page'));
            await navigate(filtered, host, {filterForm: form, trigger: link});
            return;
        }
        if (form && link.closest('[data-filter-tabs]')) {
            for (const [name, value] of new FormData(form)) {
                if (value && !form.querySelector('input[type=hidden][name="' + CSS.escape(name) + '"]')) url.searchParams.set(name, value);
            }
            await navigate(url, host, {trigger: link});
            return;
        }
        if (form?.contains(link)) {
            await navigate(url, host, {historyMode: 'replace', trigger: link});
            return;
        }
        const isList = !['id','new','edit','page','print','q','section'].some(key => url.searchParams.has(key));
        if (inside && isList && !link.hasAttribute('data-open-dialog') && url.pathname === location.pathname
            && (url.searchParams.get('type') || '') === (new URL(location.href).searchParams.get('type') || '')
            && !['id','new','edit'].some(key => new URL(location.href).searchParams.has(key))) {
            if (!content.querySelector(unsavedCount) || await allowDiscard()) dialog.close();
            return;
        }
        if (record) openRecord(link);
        if (document.body.classList.contains('menu-open')) document.querySelector('.sidebar-overlay').click();
        await navigate(url, record ? content : main, {trigger: link});
    });

    async function requestSave(form, url, data) {
        let action = data.get('action');
        const key = form.dataset.pendingSave || Array.from(crypto.getRandomValues(new Uint8Array(16)),
            byte => byte.toString(16).padStart(2, '0')).join('');
        const headers = {'X-Celco-Submission': key};
        let result;
        if (!form.dataset.pendingSave) {
            try {
                result = await feedback.submit(url, data, headers);
            } catch (error) {
                if (error.status && error.status < 500) throw error;
                form.dataset.pendingSave = key;
                form.dataset.pendingAction = action || '';
            }
        }
        if (form.dataset.pendingSave) {
            // A second submit while offline only checks the previous save.
            try {
                const response = await feedback.request(document.body.dataset.baseUrl + '/api/save-status.php', {headers});
                result = await response.json();
                if (result.success !== true) throw Error();
            } catch (error) {
                if (error.status === 401) throw error;
                let check = form.querySelector('[data-check-save]');
                if (!check) {
                    check = document.createElement('button');
                    check.type = 'submit';
                    check.formNoValidate = true;
                    check.className = 'btn btn-outline-primary';
                    check.dataset.checkSave = '';
                    check.textContent = 'Check save status';
                    form.append(check);
                }
                check.scrollIntoView({block:'center'});
                throw Error('Save status is unknown. Reconnect and choose Check save status. This will not resubmit your changes.');
            }
            action = form.dataset.pendingAction;
            delete form.dataset.pendingSave;
            delete form.dataset.pendingAction;
            form.querySelector('[data-check-save]')?.remove();
            if (!result.data?.url) {
                throw Error('No save confirmation was found. Check the latest record or history before trying again. Your form is still here.');
            }
        }
        return {result, action};
    }

    async function save(form, url, data, host, trigger) {
        const {result, action} = await feedback.withSubmission(form, trigger, () => requestSave(form, url, data));
        if (action === 'cancel') host.querySelector(unsavedCount)?.removeAttribute('data-unsaved');
        const destination = new URL(result.data.url, location.href);
        if (destination.pathname.endsWith('/auth/login.php')) {
            location.assign(destination);
            return;
        }
        if (result.message) {
            document.dispatchEvent(new Event('celco:saved'));
        }
        if (!form.isConnected) return;
        if (host === content && result.message && dialog.open) {
            const background = new URL(location.href);
            const deletedBackground = action === 'delete' && background.pathname === url.pathname
                && background.searchParams.get('id') === url.searchParams.get('id');
            refreshOnClose = deletedBackground ? destination : background;
            if (action === 'delete' || (action === 'confirm' && url.pathname.endsWith('/import.php'))) {
                dialog.close();
                window.CelcoUI.toast(result.message, 'success');
                return;
            }
        }
        if (result.message) window.CelcoUI.toast(result.message, 'success');
        try {
            await load(destination, host, {historyMode: action === 'delete' ? 'replace' : 'push', trigger});
            const issues = host.querySelector('[data-import-errors]');
            if (issues) {
                feedback.show(Array.from(issues.querySelectorAll('p,li'), item => item.textContent.trim()).join('\n'));
            }
        } catch (error) {
            // A completed write must not leave a stale submit button available for a second write.
            if (form.isConnected) {
                const retry = document.createElement('a');
                retry.href = destination;
                retry.textContent = 'Open the updated view';
                form.replaceWith(retry);
            }
            throw error;
        }
    }

    document.addEventListener('submit', async event => {
        const form = event.target;
        if (event.defaultPrevented || !(form instanceof HTMLFormElement) || form.method === 'dialog'
            || (form.target && form.target !== '_self')) return;
        const trigger = event.submitter;
        const post = form.method === 'post';
        const url = new URL(form.getAttribute('action') || location.href, location.href);
        const data = new FormData(form, trigger);
        if (!post) url.search = new URLSearchParams(data).toString();
        if (standalone(url)) return;
        event.preventDefault();
        if (saving) return;
        const host = content.contains(form) ? content : main;
        if (!post) {
            if (form.matches('[data-live-filters]')) {
                await navigate(filterUrl(form), host, {filterForm: form, trigger: trigger || form});
                return;
            }
            if (url.searchParams.get('format') === 'print') openRecord(trigger);
            await navigate(url, dialog.open ? content : host, {trigger: trigger || form});
            return;
        }

        if (form.matches('[data-count-form]')) {
            if (!form.hasAttribute('data-unsaved')) form.querySelector('[data-count-message]').textContent = 'No pending changes.';
            else await window.CelcoOperations.flushCounts(host);
            return;
        }
        const sheet = host.querySelector('[data-count-form]');
        saving = true;
        close.disabled = true;
        try {
            if (sheet && data.get('action') !== 'cancel' && !await window.CelcoOperations.flushCounts(host)) return;
            const prompt = trigger?.dataset.confirm || form.dataset.confirm;
            if (!form.dataset.pendingSave && prompt && !await window.CelcoUI.confirm(prompt, trigger?.dataset.confirmDetail || '',
                trigger?.hasAttribute('data-destructive'), trigger?.textContent.trim() || 'Confirm')) return;
            if (sheet) sheet.inert = true;
            form.inert = true;
            await save(form, url, data, host, trigger);
        } catch (error) {
            form.inert = false;
            let field;
            if (error.data?.field) {
                const name = error.data.field;
                field = window.CelcoForms.markError(host, name, error.message);
                // Count review can identify an incomplete line on another page.
                const correction = new URL(error.data.url, url);
                if (!field && correction.href !== url.href) {
                    await navigate(correction, host);
                    field = window.CelcoForms.markError(host, name, error.message);
                }
            }
            if (field?.getClientRects().length && field.closest('.field')) {
                field.focus();
                field.scrollIntoView({block:'center'});
            } else {
                await feedback.report(error);
            }
        } finally {
            form.inert = false;
            if (sheet) sheet.inert = false;
            saving = false;
            close.disabled = false;
        }
    });

    window.addEventListener('popstate', async () => {
        if (dialog.open && content.querySelector(unsavedCount) && !await allowDiscard()) return;
        if (main.querySelector(unsavedCount) && !await window.CelcoOperations.flushCounts(main)) {
            history.pushState(null, '', main.querySelector(unsavedCount).getAttribute('action'));
            return;
        }
        refreshOnClose = null;
        if (dialog.open) dialog.close();
        navigate(new URL(location.href), main, {historyMode: 'replace'});
    });
    content.addEventListener('celco:count-saved', () => { refreshOnClose = new URL(location.href); });
    content.addEventListener('input', event => {
        if (event.target.closest('form[method="post"]:not([data-count-form])')) dirty = true;
    });
    close.addEventListener('click', dismiss);
    dialog.addEventListener('cancel', event => { event.preventDefault(); dismiss(); });
    dialog.addEventListener('close', () => {
        clearTimeout(filterTimers.get(content));
        reads.get(content)?.abort();
        window.CelcoUI.disposePage(content);
        content.replaceChildren();
        dialog.querySelector('.toast-region')?.replaceChildren();
        delete dialog.dataset.url;
        delete dialog.dataset.paper;
        dirty = false;
        const trigger = opener;
        opener = null;
        if (trigger?.isConnected) trigger.focus({preventScroll: true});
        if (refreshOnClose) {
            const url = refreshOnClose;
            refreshOnClose = null;
            navigate(url, main, {historyMode: 'replace', trigger});
        }
    });
})();
