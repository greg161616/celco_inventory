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
    let opener = null;
    let saving = false;
    let refreshOnClose = null;
    let dirty = false;

    function standalone(url) {
        return url.origin !== location.origin || url.pathname.endsWith('/export.php')
            || ['pdf','pdf-preview','xlsx','csv'].includes(url.searchParams.get('format'))
            || url.searchParams.get('template') === '1';
    }

    function allowDiscard() {
        return !dirty || window.CelcoUI.confirm('Discard unsaved changes?', '', true, 'Discard changes');
    }

    function renderRecord(main, url) {
        delete dialog.dataset.paper;
        title.textContent = main.querySelector('.page-heading h1')?.textContent.trim() || 'Record details';
        main.querySelector('.page-heading')?.remove();
        main.querySelectorAll('.stock-history-link').forEach(link => link.remove());
        main.querySelectorAll('a[href]').forEach(link => {
            link.href = new URL(link.getAttribute('href'), url).href;
        });
        main.querySelectorAll('form').forEach(form => {
            form.setAttribute('action', new URL(form.getAttribute('action') || url.href, url).href);
        });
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
        const search = document.activeElement;
        const typing = search.matches('[data-report-filters] input[name="q"]')
            && search.form === (trigger?.form || trigger);
        const caret = typing ? search.selectionStart : null;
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
        const newSearch = typing && main.querySelector('[data-report-filters] input[name="q"]');
        if (newSearch) {
            const needsUpdate = newSearch.value !== search.value;
            newSearch.value = search.value;
            newSearch.focus({preventScroll: true});
            if (caret !== null) newSearch.setSelectionRange(caret, caret);
            if (needsUpdate) newSearch.dispatchEvent(new Event('input', {bubbles: true}));
        } else if (!dialog.open && !document.querySelector('#feedback-dialog').open) {
            const link = trigger?.href && Array.from(main.querySelectorAll('a[href]')).find(item => item.href === trigger.href);
            (link || main).focus({preventScroll: true});
        }
        window.scrollTo(0, historyMode === 'replace' || typing ? scroll : 0);
    }

    async function load(url, host, {historyMode = 'push', trigger = null} = {}) {
        reads.get(host)?.abort();
        const controller = new AbortController();
        reads.set(host, controller);
        host.setAttribute('aria-busy', 'true');
        try {
            const response = await feedback.request(url, {signal: controller.signal});
            const result = new URL(response.url);
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (controller.signal.aborted) return;
            if (page.querySelector('.paper-sheet') && page.querySelector('.paper-tools')) {
                openRecord(trigger);
                window.CelcoUI.disposePage(content);
                renderPaper(page, result);
                return;
            }
            const next = page.querySelector('#main-content');
            if (!next) throw Error('The server did not return the requested page.');
            next.querySelectorAll('script').forEach(node => node.remove());
            window.CelcoUI.disposePage(host);
            if (host === content) renderRecord(next, result);
            else renderWorkspace(page, next, result, historyMode, trigger);
            window.CelcoForms.init(host);
            window.CelcoUI.initPage(host);
        } catch (error) {
            if (!controller.signal.aborted) throw error;
        } finally {
            if (reads.get(host) === controller) {
                reads.delete(host);
                host.removeAttribute('aria-busy');
            }
        }
    }

    function navigate(url, host, options) {
        return load(url, host, options).catch(feedback.report);
    }

    function dismiss() {
        if (!saving) Promise.resolve(allowDiscard()).then(allowed => { if (allowed) dialog.close(); });
    }

    document.addEventListener('click', async event => {
        const link = event.target.closest('a[href]');
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey
            || !link || link.hasAttribute('download') || (link.target && link.target !== '_self')) return;
        const url = new URL(link.href);
        if (standalone(url) || url.hash || !url.pathname.startsWith(document.body.dataset.baseUrl + '/')) return;
        const inside = content.contains(link);
        const record = inside || link.hasAttribute('data-open-dialog');
        event.preventDefault();
        if (saving || (inside && !await allowDiscard())) return;
        const isList = !['id','new','edit','page','print','q','section'].some(key => url.searchParams.has(key));
        if (inside && isList && !link.hasAttribute('data-open-dialog') && url.pathname === location.pathname
            && (url.searchParams.get('type') || '') === (new URL(location.href).searchParams.get('type') || '')
            && !['id','new','edit'].some(key => new URL(location.href).searchParams.has(key))) {
            dialog.close();
            return;
        }
        if (record) openRecord(link);
        if (document.body.classList.contains('menu-open')) document.querySelector('.sidebar-overlay').click();
        await navigate(url, record ? content : main);
    });

    async function save(form, url, data, action, host, trigger) {
        const result = await feedback.submit(url, data);
        const destination = new URL(result.data.url, location.href);
        if (destination.pathname.endsWith('/auth/login.php')) {
            location.assign(destination);
            return;
        }
        if (result.message) {
            document.dispatchEvent(new Event('celco:saved'));
            feedback.show(result.message, 'success');
        }
        if (!form.isConnected) return;
        if (host === content && result.message) {
            const background = new URL(location.href);
            const deletedBackground = action === 'delete' && background.pathname === url.pathname
                && background.searchParams.get('id') === url.searchParams.get('id');
            refreshOnClose = deletedBackground ? destination : background;
            if (action === 'delete' || (action === 'confirm' && url.pathname.endsWith('/import.php'))) {
                dialog.close();
                return;
            }
        }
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
            if (url.searchParams.get('format') === 'print') openRecord(trigger);
            await navigate(url, dialog.open ? content : host, {trigger: trigger || form});
            return;
        }

        saving = true;
        close.disabled = true;
        try {
            const prompt = trigger?.dataset.confirm || form.dataset.confirm;
            if (prompt && !await window.CelcoUI.confirm(prompt, trigger?.dataset.confirmDetail || '',
                trigger?.hasAttribute('data-destructive'), trigger?.textContent.trim() || 'Confirm')) return;
            form.inert = true;
            form.setAttribute('aria-busy', 'true');
            await save(form, url, data, data.get('action'), host, trigger);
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
            await feedback.report(error);
            field?.focus();
        } finally {
            form.inert = false;
            form.removeAttribute('aria-busy');
            saving = false;
            close.disabled = false;
        }
    });

    window.addEventListener('popstate', () => {
        refreshOnClose = null;
        if (dialog.open) dialog.close();
        navigate(new URL(location.href), main, {historyMode: 'replace'});
    });
    content.addEventListener('input', event => {
        if (event.target.closest('form[method="post"]')) dirty = true;
    });
    close.addEventListener('click', dismiss);
    dialog.addEventListener('cancel', event => { event.preventDefault(); dismiss(); });
    dialog.addEventListener('close', () => {
        reads.get(content)?.abort();
        window.CelcoUI.disposePage(content);
        content.replaceChildren();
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
