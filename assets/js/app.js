'use strict';

(() => {
    const workspace = document.body;
    const menu = document.querySelector('#workspace-menu');
    const toggle = document.querySelector('[data-menu-toggle]');
    const overlay = document.querySelector('.sidebar-overlay');
    const mobile = window.matchMedia('(max-width: 900px)');
    const tones = ['info', 'success', 'warning', 'danger'];
    const colors = ['#0057b8', '#edb400', '#258375', '#64748b', '#a85b18', '#5472a4', '#704997'];

    // Short, non-blocking effects for elements updated in place.
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce), print');
    const effects = {
        reveal: [{opacity: .55}, 160],
        card: [{opacity: .65, translate: '0 6px'}, 200],
        metric: [{opacity: .55, translate: '0 4px'}, 240],
        select: [{scale: '.94', opacity: .65}, 150],
        scan: [{backgroundColor: '#cce6ff', boxShadow: 'inset 0 0 0 2px #2778c8'}, 400],
        quantity: [{backgroundColor: '#ffedac'}, 600],
        status: [{scale: '.94', boxShadow: '0 0 0 4px #1871cc36'}, 220]
    };
    function motion(element, effect = 'reveal', delay = 0) {
        if (!element?.animate || reducedMotion.matches) return;
        const [from, duration] = effects[effect];
        const current = element.getAnimations().find(animation => animation.id === 'celco-motion');
        current?.cancel();
        element.animate([from, {}], {id: 'celco-motion', duration, delay, fill: 'backwards', easing: 'ease-out'});
    }
    function finishMotion() {
        for (const animation of document.getAnimations()) {
            if (animation.id === 'celco-motion') animation.cancel();
        }
        for (const canvas of document.querySelectorAll('canvas[data-chart]')) {
            const chart = window.Chart?.getChart(canvas);
            if (!chart || !chart.options.animation) continue;
            chart.stop();
            chart.options.animation = false;
            chart.update('none');
        }
    }
    window.addEventListener('beforeprint', finishMotion);
    reducedMotion.addEventListener('change', () => {
        if (reducedMotion.matches) finishMotion();
    });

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
        workspace.classList.add('menu-ready');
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
        const region = document.querySelector('#record-dialog[open] .toast-region') || document.querySelector('.toast-region');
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
        if (tone === 'success') {
            const check = document.createElement('i');
            check.className = 'bi bi-check-circle-fill';
            check.setAttribute('aria-hidden', 'true');
            item.append(check);
        }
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
            if (level === 'danger') window.CelcoFeedback.show(message.textContent.trim(), level);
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
                const previous = badge.textContent;
                badge.textContent = count > 99 ? '99+' : String(count);
                badge.hidden = count === 0;
                if (count && previous !== badge.textContent) motion(badge, 'select');
                button.setAttribute('aria-label', 'Notifications, ' + count + ' unread');
                const entries = document.createDocumentFragment();
                for (const item of (data.items || []).slice(0, 6)) {
                    const row = document.createElement(item.url ? 'a' : 'div');
                    if (item.url) row.href = item.url;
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

    function initChartsAndTables(root, previousCharts) {
        root.querySelectorAll('table[data-table]').forEach(table => {
            if (window.DataTable && !window.DataTable.isDataTable(table) && !table.querySelector('tbody [colspan]')) {
                new window.DataTable(table, {pageLength: 25, order: []});
            }
        });
        if (window.Chart) {
            window.Chart.defaults.font.family = 'Inter, Segoe UI, Roboto, Arial, sans-serif';
            window.Chart.defaults.color = '#52667b';
        }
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
                const animate = !reducedMotion.matches && !previousCharts?.has(canvas.dataset.chart);
                config.options.animation = animate ? {duration: 380, easing: 'easeOutQuart'} : false;
                config.options.plugins ??= {};
                config.options.plugins.legend ??= {display: radial || config.data.datasets.length > 1, position: 'bottom'};
                new window.Chart(canvas, config);
            } catch {
                const message = document.createElement('p');
                message.className = 'empty-state';
                message.textContent = 'Chart unavailable. The figures are shown below.';
                const fallback = canvas.closest('section')?.querySelector('.chart-data');
                if (fallback) fallback.open = true;
                window.Chart?.getChart(canvas)?.destroy();
                (canvas.closest('.chart-box') || canvas).replaceWith(message);
            }
        });
    }

    function initPage(root, previous = null) {
        initChartsAndTables(root, previous?.charts);
        window.CelcoOperations?.init(root);
        // Keep the current totals readable throughout the transition, including zero.
        const metrics = root.querySelectorAll('[data-metric]');
        metrics.forEach((value, index) => {
            const prior = previous?.metrics.get(value.dataset.metric);
            if (prior === undefined) motion(value.parentElement, 'card', Math.min(index, 5) * 24);
            else if (prior !== value.textContent) motion(value, 'metric');
        });
        if (!previous) return;
        if (!metrics.length) motion(root);
        // Only compare matching records. A new search order or warehouse is not a stock change.
        if (!previous.values.size) return;
        for (const node of root.querySelectorAll('[data-update-key]')) {
            const prior = previous.values.get(node.dataset.updateKey);
            if (prior !== undefined && prior !== node.textContent) {
                motion(node, node.hasAttribute('data-status') ? 'status' : 'quantity');
            }
        }
    }

    function disposePage(root) {
        const values = new Map();
        const metrics = new Map();
        const charts = new Set();
        for (const node of root.querySelectorAll('[data-update-key]')) values.set(node.dataset.updateKey, node.textContent);
        for (const node of root.querySelectorAll('[data-metric]')) metrics.set(node.dataset.metric, node.textContent);
        root.querySelectorAll('canvas[data-chart]').forEach(canvas => {
            charts.add(canvas.dataset.chart);
            window.Chart?.getChart(canvas)?.destroy();
        });
        root.querySelectorAll('table[data-table]').forEach(table => {
            if (window.DataTable?.isDataTable(table)) new window.DataTable(table).destroy();
        });
        return {values, metrics, charts};
    }

    window.CelcoUI = Object.freeze({fetchJSON, motion, toast, confirm: confirmAction, initPage, disposePage});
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

    // Session expiry warning — fires 2 minutes before timeout
    (function initSessionWarning() {
        const timeout = parseInt(document.body.dataset.sessionTimeout || '0', 10);
        if (!timeout || timeout < 3) return;
        const warnAt = (timeout - 2) * 60 * 1000;
        setTimeout(() => {
            if (typeof window.CelcoUI !== 'undefined' && window.CelcoUI.toast) {
                window.CelcoUI.toast('Your session expires in 2 minutes. Keep working to stay signed in.', 'warning');
            }
        }, warnAt);
    })();
})();
