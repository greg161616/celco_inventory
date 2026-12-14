'use strict';

(() => {
    const dialog = document.querySelector('#record-dialog');
    if (!dialog) return;
    const title = dialog.querySelector('#record-dialog-title');
    const content = dialog.querySelector('.record-content');
    const close = dialog.querySelector('[data-dismiss-record]');
    const pending = new WeakSet();
    const nativeSubmit = new WeakSet();
    let opener = null;
    let request = null;
    let saving = false;
    let changed = false;
    let dirty = false;
    let refreshNumber = 0;

    function showError(message) {
        content.querySelector('[data-dialog-error]')?.remove();
        const error = document.createElement('div');
        error.className = 'alert alert-danger';
        error.dataset.dialogError = '';
        error.setAttribute('role', 'alert');
        error.tabIndex = -1;
        error.textContent = message;
        content.prepend(error);
        error.focus();
    }

    function standalone(url) {
        return url.origin !== location.origin || url.pathname.endsWith('/export.php')
            || ['pdf','xlsx','csv'].includes(url.searchParams.get('format'));
    }

    function allowDiscard() {
        return !dirty || window.CelcoUI.confirm('Discard unsaved changes?', '', true, 'Discard changes');
    }

    function render(main, url) {
        delete dialog.dataset.paper;
        title.textContent = main.querySelector('.page-heading h1')?.textContent.trim() || 'Record details';
        main.querySelector('.page-heading')?.remove();
        main.querySelectorAll('script').forEach(script => script.remove());
        main.querySelectorAll('.stock-history-link').forEach(link => link.remove());
        main.querySelectorAll('a[href]').forEach(link => {
            link.href = new URL(link.getAttribute('href'), url).href;
        });
        main.querySelectorAll('form').forEach(form => {
            form.setAttribute('action', new URL(form.getAttribute('action') || url.href, url).href);
        });
        content.replaceChildren(...Array.from(main.childNodes, node => document.importNode(node, true)));
        dialog.dataset.url = url.href;
        window.CelcoForms.init(content);
        content.scrollTop = 0;
        dirty = false;
        title.focus();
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

    async function load(url, body = null, action = '') {
        if (saving) return;
        request?.abort();
        const controller = new AbortController();
        request = controller;
        saving = body !== null;
        close.disabled = saving;
        content.inert = true;
        content.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, {
                method: saving ? 'POST' : 'GET', body, credentials:'same-origin', signal:controller.signal
            });
            const result = new URL(response.url);
            if (result.origin !== location.origin) throw Error('This response came from outside the workspace.');
            if (result.pathname.endsWith('/auth/login.php')) {
                location.assign(result.href);
                return;
            }
            const html = await response.text();
            if (request !== controller || !dialog.open) return;
            const page = new DOMParser().parseFromString(html, 'text/html');
            if (!response.ok) throw Error(page.querySelector('main p')?.textContent.trim() || (response.status === 403 ? 'Access denied or session expired. Reopen the form.' : 'The request could not be completed.'));
            if (page.querySelector('.paper-sheet') && page.querySelector('.paper-tools')) {
                renderPaper(page,result);
                return;
            }
            const main = page.querySelector('#main-content');
            if (!main) throw Error('The requested record could not be displayed.');
            const error = main.querySelector('[data-flash="danger"], .alert-danger[role="alert"]');
            if (saving && error) throw Error(error.textContent.trim());
            const success = main.querySelector('[data-flash="success"]');
            if (saving && success) changed = true;
            if (saving && success && action === 'confirm' && /\/(materials|employees)\/import\.php$/.test(url.pathname)) {
                title.textContent = 'Import complete';
                content.replaceChildren(document.importNode(success, true));
                dirty = false;
                title.focus();
                return;
            }
            if (saving && action === 'delete') {
                // Return to the original filtered list after deletion.
                if (location.pathname === result.pathname && new URL(location.href).searchParams.has('id')) location.assign(result.href);
                else dialog.close();
                return;
            }
            render(main, result);
        } catch (error) {
            if (request === controller && error.name !== 'AbortError') showError(error.message || 'The request could not be completed.');
        } finally {
            if (request === controller) {
                request = null;
                saving = false;
                close.disabled = false;
                content.inert = false;
                content.removeAttribute('aria-busy');
            }
        }
    }

    async function dismiss() {
        if (!saving && await allowDiscard()) dialog.close();
    }

    async function refreshList(trigger) {
        const main = document.querySelector('#main-content');
        const url = new URL(location.href);
        const materialFilters = main.querySelector('[data-material-filters]');
        if (materialFilters) {
            window.CelcoForms.refreshMaterials(materialFilters, {page: url.searchParams.get('page'), trigger});
            return;
        }
        if (['id','new','edit'].some(key => url.searchParams.has(key)) || !main.querySelector('table')
            || main.querySelector('[data-dashboard-filter]') || url.pathname.endsWith('/reports/index.php')) {
            location.reload();
            return;
        }
        const revision = ++refreshNumber;
        const scroll = window.scrollY;
        main.setAttribute('aria-busy','true');
        try {
            const response = await fetch(url, {credentials:'same-origin'});
            const next = new DOMParser().parseFromString(await response.text(),'text/html').querySelector('#main-content');
            if (!response.ok || response.redirected || !next) { location.reload(); return; }
            if (revision !== refreshNumber) return;
            next.querySelectorAll('script').forEach(node => node.remove());
            main.replaceChildren(...Array.from(next.childNodes,node => document.importNode(node,true)));
            if (!dialog.open) {
                const replacement = Array.from(main.querySelectorAll('a[href]')).find(link => link.href === trigger?.href);
                (replacement || (trigger?.isConnected ? trigger : main)).focus({preventScroll:true});
                window.scrollTo(0,scroll);
            }
        } catch {
            location.reload();
        } finally {
            if (revision === refreshNumber) main.removeAttribute('aria-busy');
        }
    }

    document.addEventListener('click', async event => {
        const link = event.target.closest('a[href]');
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey
            || !link || link.hasAttribute('download') || (link.target && link.target !== '_self')) return;
        const inside = content.contains(link);
        if (!inside && !link.hasAttribute('data-open-dialog')) return;
        const url = new URL(link.href);
        if (standalone(url)) return;
        event.preventDefault();
        if (saving || (inside && !await allowDiscard())) return;
        // A record's list link returns to the list as originally filtered and paginated.
        const isList = !['id','new','edit','page','print','q','section'].some(key => url.searchParams.has(key));
        if (inside && isList && !link.hasAttribute('data-open-dialog') && url.pathname === location.pathname
            && (url.searchParams.get('type') || '') === (new URL(location.href).searchParams.get('type') || '')) {
            dialog.close();
            return;
        }
        if (!dialog.open) {
            opener = link;
            if (document.body.classList.contains('menu-open')) document.querySelector('.sidebar-overlay')?.click();
            title.textContent = link.textContent.trim() || 'Record';
            content.replaceChildren();
            dialog.showModal();
        }
        await load(url);
    });

    document.addEventListener('submit', async event => {
        const form = event.target;
        if (event.defaultPrevented || !(form instanceof HTMLFormElement) || form.method === 'dialog'
            || nativeSubmit.has(form) || (form.target && form.target !== '_self')) return;
        const inside = content.contains(form);
        const submitter = event.submitter || form.querySelector('button[type="submit"],button:not([type]),input[type="submit"]');
        const prompt = submitter?.dataset.confirm || form.dataset.confirm;
        const post = form.method.toLowerCase() === 'post';
        const url = new URL(form.getAttribute('action') || location.href, location.href);
        const data = submitter ? new FormData(form, submitter) : new FormData(form);
        if (!post) {
            url.search = new URLSearchParams(data).toString();
        }
        const printPreview = !post
            && url.pathname.endsWith('/modules/reports/document.php')
            && url.searchParams.get('format') === 'print';
        if (printPreview) {
            event.preventDefault();
            if (pending.has(form) || saving) return;
            pending.add(form);
            try {
                if (!dialog.open) {
                    opener = submitter || form;
                    title.textContent = 'Print preview';
                    content.replaceChildren();
                    dialog.showModal();
                }
                await load(url);
            } finally {
                pending.delete(form);
            }
            return;
        }
        if (!inside && !prompt) return;
        if (!post) {
            if (standalone(url)) return;
        }
        event.preventDefault();
        if (pending.has(form) || saving) return;
        pending.add(form);
        try {
            if (prompt && !await window.CelcoUI.confirm(prompt, submitter?.dataset.confirmDetail || '',
                submitter?.hasAttribute('data-destructive'), submitter?.textContent.trim() || 'Confirm')) return;
            if (inside) {
                await load(url, post ? data : null, submitter?.value);
            } else {
                nativeSubmit.add(form);
                try { submitter ? form.requestSubmit(submitter) : form.requestSubmit(); }
                finally { nativeSubmit.delete(form); }
                // Keep the submitter successful during native serialization and block duplicate clicks until navigation.
                form.inert = true;
                form.dataset.nativePending = '';
            }
        } finally {
            pending.delete(form);
        }
    });
    window.addEventListener('pageshow', () => {
        document.querySelectorAll('form[data-native-pending]').forEach(form => {
            form.inert = false;
            delete form.dataset.nativePending;
        });
    });
    content.addEventListener('input', event => {
        if (event.target.closest('form[method="post"]')) dirty = true;
    });
    close.addEventListener('click', dismiss);
    dialog.addEventListener('cancel', event => { event.preventDefault(); dismiss(); });
    dialog.addEventListener('close', () => {
        request?.abort();
        request = null;
        saving = false;
        close.disabled = false;
        content.inert = false;
        content.removeAttribute('aria-busy');
        content.replaceChildren();
        delete dialog.dataset.url;
        delete dialog.dataset.paper;
        dirty = false;
        const trigger = opener;
        if (trigger?.isConnected) trigger.focus();
        opener = null;
        if (changed) {
            changed = false;
            refreshList(trigger);
        }
    });
})();
