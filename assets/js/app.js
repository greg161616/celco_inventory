'use strict';

(() => {
    const workspace = document.body;
    const menu = document.querySelector('#workspace-menu');
    const toggle = document.querySelector('[data-menu-toggle]');
    const overlay = document.querySelector('.sidebar-overlay');
    const mobile = window.matchMedia('(max-width: 900px)');
    const tones = ['info', 'success', 'warning', 'danger'];
    const colors = ['#0057b8', '#edb400', '#258375', '#64748b', '#a85b18', '#5472a4', '#704997'];

    function setDesktopPreference(compact) {
        try { localStorage.setItem('celco.sidebar.compact', compact ? '1' : '0'); } catch { /* Storage is optional. */ }
    }

    function closeMenu(restoreFocus = false) {
        workspace.classList.remove('menu-open');
        overlay.hidden = true;
        toggle.setAttribute('aria-expanded', String(!mobile.matches && !workspace.classList.contains('menu-compact')));
        if (restoreFocus) toggle.focus();
    }

    function initMenu() {
        if (!menu || !toggle || !overlay) return;
        try {
            workspace.classList.toggle('menu-compact', localStorage.getItem('celco.sidebar.compact') === '1');
        } catch { /* Use the full sidebar when browser storage is unavailable. */ }
        closeMenu();
        mobile.addEventListener('change', () => closeMenu());
        toggle.addEventListener('click', () => {
            if (!mobile.matches) {
                const compact = workspace.classList.toggle('menu-compact');
                toggle.setAttribute('aria-expanded', String(!compact));
                setDesktopPreference(compact);
                return;
            }
            workspace.classList.add('menu-open');
            overlay.hidden = false;
            toggle.setAttribute('aria-expanded', 'true');
            menu.querySelector('[data-menu-close]').focus();
        });
        document.querySelectorAll('[data-menu-close]').forEach(button => {
            button.addEventListener('click', () => closeMenu(true));
        });
        menu.addEventListener('keydown', event => {
            if (!workspace.classList.contains('menu-open')) return;
            if (event.key === 'Escape') closeMenu(true);
            if (event.key !== 'Tab') return;
            const links = menu.querySelectorAll('a[href],button');
            const first = links[0];
            const last = links[links.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        });
        const selected = menu.querySelector('[aria-current="page"]');
        if (selected && !mobile.matches) selected.scrollIntoView({block: 'nearest'});
    }

    async function fetchJSON(url, options = {}) {
        const response = await fetch(url, {
            ...options,
            credentials: 'same-origin',
            headers: {...options.headers, Accept: 'application/json'}
        });
        const type = response.headers.get('content-type') || '';
        if (!type.includes('application/json')) throw new Error('The server returned an unexpected response.');
        const result = await response.json();
        if (!response.ok || result.success !== true) {
            const error = new Error(result.message || 'The request could not be completed.');
            error.status = response.status;
            throw error;
        }
        return result.data;
    }

    function toast(message, level = 'info') {
        if (level === 'danger') return window.CelcoFeedback.show(message);
        const region = document.querySelector('.toast-region');
        if (!region) return;
        const tone = tones.includes(level) ? level : 'info';
        const item = document.createElement('div');
        item.className = 'celco-toast alert alert-' + tone;
        item.setAttribute('role', tone === 'danger' ? 'alert' : 'status');
        const content = document.createElement('span');
        content.textContent = message;
        const close = document.createElement('button');
        close.className = 'btn-close';
        close.type = 'button';
        close.setAttribute('aria-label', 'Dismiss message');
        close.addEventListener('click', () => item.remove());
        item.append(content, close);
        region.append(item);
        if (tone !== 'danger') window.setTimeout(() => item.remove(), 8000);
    }

    function confirmAction(title, detail = '', destructive = false, label = 'Confirm') {
        const dialog = document.querySelector('#decision-dialog');
        if (!dialog || typeof dialog.showModal !== 'function') return Promise.resolve(window.confirm(title));
        const heading = dialog.querySelector('#decision-title');
        const description = dialog.querySelector('#decision-detail');
        const accept = dialog.querySelector('[data-accept]');
        if (dialog.open) return Promise.resolve(false);
        heading.textContent = title;
        description.textContent = detail;
        description.hidden = !detail;
        accept.textContent = label;
        accept.className = 'btn ' + (destructive ? 'btn-danger' : 'btn-primary');
        return new Promise(resolve => {
            const listeners = new AbortController();
            const finish = accepted => {
                listeners.abort();
                if (dialog.open) dialog.close();
                resolve(accepted);
            };
            dialog.addEventListener('submit', event => {
                event.preventDefault();
                finish(event.submitter === accept);
            }, {signal:listeners.signal});
            dialog.addEventListener('cancel', event => {
                event.preventDefault();
                finish(false);
            }, {signal:listeners.signal});
            dialog.addEventListener('keydown', event => {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    event.stopPropagation();
                    finish(false);
                }
            }, {signal:listeners.signal});
            dialog.showModal();
            dialog.querySelector('[value="cancel"]').focus();
        });
    }

    function initForms() {
        document.addEventListener('click', event => {
            if (event.target.closest('[data-print]')) window.print();
        });
        document.querySelectorAll('[data-flash]').forEach(message => {
            const level = message.dataset.flash;
            if (level === 'success' || level === 'danger') window.CelcoFeedback.show(message.textContent.trim(), level);
            else toast(message.textContent.trim(), level);
            message.hidden = true;
        });
    }

    function initNotifications() {
        let pending = false;
        let expired = false;
        function notice(list, text) {
            const line = document.createElement('p');
            line.textContent = text;
            list.replaceChildren(line);
        }
        async function refresh() {
            const container = document.querySelector('[data-notifications]');
            if (!container || pending || expired || document.hidden) return;
            const badge = container.querySelector('.unread-count');
            const list = container.querySelector('.notification-items');
            const button = container.querySelector('button');
            pending = true;
            try {
                const data = await fetchJSON(container.dataset.notifications);
                const count = Math.max(0, Number(data.unread) || 0);
                badge.textContent = count > 99 ? '99+' : String(count);
                badge.hidden = count === 0;
                button.setAttribute('aria-label', 'Notifications, ' + count + ' unread');
                const entries = document.createDocumentFragment();
                for (const item of (data.items || []).slice(0, 6)) {
                    const row = document.createElement('div');
                    const title = document.createElement('strong');
                    title.textContent = item.title || 'Notification';
                    const message = document.createElement('small');
                    message.textContent = item.message || '';
                    row.append(title, message);
                    entries.append(row);
                }
                if (entries.childNodes.length) list.replaceChildren(entries);
                else notice(list, 'No notifications.');
            } catch (error) {
                expired = error.status === 401 || error.status === 403;
                notice(list, expired ? error.message : 'Notifications could not be loaded.');
            } finally {
                pending = false;
            }
        }
        refresh();
        document.addEventListener('show.bs.dropdown', event => {
            if (event.target.closest('[data-notifications]')) refresh();
        });
        document.addEventListener('celco:saved', refresh);
        window.setInterval(refresh, 60000);
    }

    function initChartsAndTables(root = document) {
        root.querySelectorAll('table[data-table]').forEach(table => {
            if (window.DataTable && !window.DataTable.isDataTable(table) && !table.querySelector('tbody [colspan]')) {
                new window.DataTable(table, {pageLength: 25, order: []});
            }
        });
        if (!window.Chart) return;
        window.Chart.defaults.font.family = 'Inter, Segoe UI, Roboto, Arial, sans-serif';
        window.Chart.defaults.color = '#52667b';
        root.querySelectorAll('canvas[data-chart]').forEach(canvas => {
            try {
                const config = JSON.parse(canvas.dataset.chart);
                const radial = ['doughnut', 'pie', 'polarArea'].includes(config.type);
                config.data.datasets.forEach((series, i) => {
                    series.backgroundColor ??= radial ? colors : colors[i % colors.length];
                    series.borderColor ??= radial ? '#fff' : colors[i % colors.length];
                    series.borderWidth ??= radial ? 2 : 1.5;
                    if (config.type === 'bar') series.borderRadius ??= 3;
                });
                config.options ??= {};
                config.options.responsive = true;
                config.options.maintainAspectRatio = false;
                config.options.animation = false;
                config.options.plugins ??= {};
                config.options.plugins.legend ??= {display: radial || config.data.datasets.length > 1, position: 'bottom'};
                new window.Chart(canvas, config);
            } catch {
                const message = document.createElement('p');
                message.className = 'empty-state';
                message.textContent = 'This chart could not be displayed.';
                canvas.replaceWith(message);
            }
        });
    }

    function initDashboard(root) {
        const filter = root.querySelector('[data-dashboard-filter]');
        const results = root.querySelector('#dashboard-results');
        if (!filter || !results) return;
        const button = filter.querySelector('button[type="submit"],button:not([type])');
        let pending = false;
        filter.addEventListener('submit', async event => {
            event.preventDefault();
            if (pending) return;
            pending = true;
            button.disabled = true;
            results.setAttribute('aria-busy', 'true');
            const query = new URLSearchParams(new FormData(filter));
            try {
                const data = await fetchJSON(workspace.dataset.baseUrl + '/api/dashboard.php?' + query);
                if (!filter.isConnected) return;
                if (typeof data.html !== 'string') throw new Error('The server returned an unexpected response.');
                results.querySelectorAll('canvas').forEach(canvas => window.Chart?.getChart(canvas)?.destroy());
                // This endpoint returns escaped markup from the same PHP renderer as the full page.
                results.innerHTML = data.html;
                initChartsAndTables(results);
                if (!filter.closest('dialog')) history.replaceState(history.state, '', location.pathname + '?' + query);
                toast('Overview updated.', 'success');
            } catch (error) {
                toast(error.message || 'The overview could not be updated.', 'danger');
            } finally {
                pending = false;
                results.removeAttribute('aria-busy');
                button.disabled = false;
            }
        });
    }

    function initPage(root) {
        initChartsAndTables(root);
        initDashboard(root);
    }

    function disposePage(root) {
        root.querySelectorAll('canvas[data-chart]').forEach(canvas => window.Chart?.getChart(canvas)?.destroy());
        root.querySelectorAll('table[data-table]').forEach(table => {
            if (window.DataTable?.isDataTable(table)) new window.DataTable(table).destroy();
        });
    }

    window.CelcoUI = Object.freeze({fetchJSON, toast, confirm: confirmAction, initPage, disposePage});
    document.addEventListener('change',async event=>{
        const department=event.target;
        if(department.name!=='department_id') return;
        const form=department.form;
        if(!form || (!form.elements.project_id && !form.elements.recipient_employee_id)) return;
        const selectedDepartment=department.value;
        try {
            const directory=await fetchJSON(workspace.dataset.baseUrl+'/api/directory.php?department_id='+encodeURIComponent(selectedDepartment));
            if(department.value!==selectedDepartment) return;
            for(const [name,records] of Object.entries(directory)){
                const select=form.elements[name];
                if(!(select instanceof HTMLSelectElement)) continue;
                const old=select.value;
                select.replaceChildren(new Option('Select…',''),...records.map(r=>new Option(r.label,r.id)));
                if(records.some(r=>String(r.id)===old)) select.value=old;
            }
        } catch(error){toast(error.message,'danger');}
    });
    initMenu();
    initForms();
    initNotifications();
    initPage(document);
})();
