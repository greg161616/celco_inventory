'use strict';

(() => {
    const sessions = new WeakMap();

    function initCount(form) {
        if (sessions.has(form)) return;
        // A submit button named "action" masks the browser's form.action property.
        const endpoint = new URL(form.getAttribute('action') || location.href, location.href);
        form.setAttribute('action', endpoint.href);
        const results = form.closest('[data-filter-results]');
        const message = form.querySelector('[data-count-message]');
        const pending = new Map();
        let timer;
        let writing;

        async function saveLine(line, revision) {
            const id = line.dataset.countLine;
            const status = line.querySelector('[data-count-state]');
            const data = new FormData();
            data.set('csrf', form.elements.csrf.value);
            data.set('action', 'autosave');
            for (const field of line.querySelectorAll('[name]')) data.set(field.name, field.value);
            status.textContent = 'Saving…';
            status.setAttribute('aria-busy', 'true');
            try {
                const response = await window.CelcoFeedback.request(endpoint, {
                    method:'POST', body:data, headers:{Accept:'application/json'}
                });
                const result = await response.json();
                if (!result.success || !result.data?.progress) throw Error('Save unconfirmed. Choose Save this page to check again.');
                const version = result.data.versions[id];
                if (version) line.querySelector('[data-count-version]').value = version;
                const {completed, total} = result.data.progress;
                const label = results.querySelector('[data-count-progress]');
                const summary = completed + ' / ' + total + ' materials complete';
                if (label.textContent !== summary) {
                    label.textContent = summary;
                    const fill = results.querySelector('[data-count-fill]');
                    if (fill && total > 0) fill.style.transform = 'scaleX(' + completed / total + ')';
                    window.CelcoUI.motion(label, 'metric');
                }
                results.querySelector('[data-stale-count]').hidden = !result.data.stale;
                if (pending.get(line) !== revision) return;
                pending.delete(line);
                line.querySelectorAll('[aria-invalid=true]').forEach(field => window.CelcoForms.markError(line, field.name, ''));
                line.classList.remove('count-unsaved');
                const difference = result.data.differences?.[id];
                line.classList.toggle('count-difference', !!difference);
                status.textContent = !version ? 'Uncounted' : difference ? 'Saved · difference' : 'Saved';
                if (version) {
                    status.setAttribute('data-saved', '');
                    window.CelcoUI.motion(status, 'status');
                    window.CelcoUI.motion(line.querySelector('input[name$="[quantity]"]'), 'quantity');
                    form.dispatchEvent(new CustomEvent('celco:count-saved', {bubbles:true}));
                }
            } catch (error) {
                if (pending.get(line) !== revision) return;
                status.textContent = 'Unsaved';
                const name = error.data?.field;
                if (name) window.CelcoForms.markError(form, name, error.message);
                message.textContent = error.message || 'Could not save. Check the connection and try again.';
            } finally {
                status.removeAttribute('aria-busy');
            }
        }

        async function flush() {
            clearTimeout(timer);
            if (writing) return writing;
            writing = (async () => {
                const attempted = new Map();
                while (form.isConnected) {
                    const next = [...pending].find(([line,revision]) => attempted.get(line) !== revision);
                    if (!next) break;
                    attempted.set(...next);
                    await saveLine(...next);
                }
                if (!pending.size) {
                    delete form.dataset.unsaved;
                    message.textContent = 'All changes saved · ' + new Date().toLocaleTimeString();
                }
                return !pending.size;
            })();
            try { return await writing; } finally { writing = null; }
        }

        form.addEventListener('input', event => {
            const line = event.target.closest('[data-count-line]');
            if (!line) return;
            form.dataset.unsaved = 'true';
            line.classList.add('count-unsaved');
            pending.set(line, Symbol());
            const status = line.querySelector('[data-count-state]');
            status.removeAttribute('data-saved');
            status.textContent = 'Unsaved';
            message.textContent = 'Changes pending';
            clearTimeout(timer);
            timer = setTimeout(flush, 850);
        });
        form.addEventListener('keydown', event => {
            if (event.key === 'Enter' && event.target.tagName === 'INPUT') {
                event.preventDefault();
                flush();
            }
        });
        sessions.set(form, flush);
    }

    async function flushCounts(host) {
        const form = host.querySelector('form[data-count-form][data-unsaved]');
        if (!form) return true;
        const saved = await sessions.get(form)?.();
        if (!saved && form.isConnected) {
            const first = form.querySelector('.count-unsaved [aria-invalid=true]') || form.querySelector('.count-unsaved input:not([type=hidden])');
            first?.focus();
            first?.scrollIntoView({block:'center'});
        }
        return !!saved;
    }

    function useScan(field, text) {
        const code = text.trim();
        if (!code || code.length > 100 || /[\r\n]/.test(code)) {
            window.CelcoFeedback.show('Use one material code or serial number at a time.');
            return;
        }
        if (field.tagName === 'TEXTAREA') {
            const previous = field.value.split(/[\n,]/).map(value => value.trim()).filter(Boolean);
            if (code.includes(',') || previous.some(value => value.toLowerCase() === code.toLowerCase())) {
                window.CelcoFeedback.show('Scan a single serial that has not already been entered.');
                return;
            }
            field.value = [...previous,code].join('\n');
            field.dispatchEvent(new Event('input', {bubbles:true}));
            window.CelcoUI.motion(field, 'scan');
        } else {
            field.value = code;
            if (field.matches('[data-material-search]')) field.dispatchEvent(new Event('celco:scan', {bubbles:true}));
            else {
                window.CelcoUI.motion(field, 'scan');
                field.form.requestSubmit();
            }
        }
    }

    async function scanCamera(field) {
        const dialog = document.createElement('dialog');
        dialog.className = 'scan-camera';
        dialog.setAttribute('aria-label','Scan barcode or QR code');
        dialog.innerHTML = '<h2>Scan a code</h2><video muted autoplay playsinline></video><p role="status">Place one barcode or QR code inside the camera view.</p><button type="button" class="btn btn-light">Cancel</button>';
        const video = dialog.querySelector('video');
        const close = dialog.querySelector('button');
        document.body.append(dialog);
        let stream;
        let timer;
        const stop = () => {
            clearTimeout(timer);
            stream?.getTracks().forEach(track => track.stop());
            window.removeEventListener('pagehide', stop);
            document.removeEventListener('visibilitychange', hide);
            dialog.remove();
        };
        const hide = () => { if (document.hidden) dialog.close(); };
        dialog.addEventListener('close',stop,{once:true});
        close.addEventListener('click',() => dialog.close());
        window.addEventListener('pagehide',stop);
        document.addEventListener('visibilitychange',hide);
        dialog.showModal();
        try {
            const detector = new window.BarcodeDetector();
            stream = await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'}}, audio:false});
            if (!dialog.open || !dialog.isConnected) return stop();
            video.srcObject = stream;
            await video.play();
            async function read() {
                if (!dialog.open || !field.isConnected) return stop();
                try {
                    const codes = await detector.detect(video);
                    if (!dialog.open || !field.isConnected) return;
                    if (codes.length === 1) {
                        dialog.close();
                        useScan(field, codes[0].rawValue);
                        return;
                    }
                    timer = setTimeout(read, 200);
                } catch {
                    dialog.querySelector('p').textContent = 'Camera decoding failed. Enter the code manually or use a handheld scanner.';
                    stream.getTracks().forEach(track => track.stop());
                }
            }
            read();
        } catch {
            stream?.getTracks().forEach(track => track.stop());
            dialog.querySelector('p').textContent = 'Camera unavailable. You can enter a code or use a handheld scanner.';
        }
    }

    function installScanner(field) {
        if (!field || field.dataset.scanReady || !window.BarcodeDetector || !navigator.mediaDevices?.getUserMedia) return;
        const label = field.closest('.field');
        if (!label) return;
        const wrapper = document.createElement('div');
        wrapper.className = 'scan-field';
        label.before(wrapper);
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-light btn-sm scan-button';
        button.innerHTML = '<i class="bi bi-upc-scan" aria-hidden="true"></i> Scan';
        button.addEventListener('click',() => { if (!field.disabled) scanCamera(field); });
        wrapper.append(label,button);
        field.dataset.scanReady = 'true';
    }

    function init(root) {
        root.querySelectorAll('[data-count-form]').forEach(initCount);
        root.querySelectorAll('[data-count-line] input[name$="[quantity]"]').forEach(field => { field.inputMode = 'decimal'; });
        root.querySelectorAll('[data-material-search], [data-count-filters] input[name=q], [data-serial-search] input[name=q], textarea[name$="[serials]"]').forEach(installScanner);
    }
    window.addEventListener('beforeunload',event => {
        if (document.querySelector('[data-count-form][data-unsaved]')) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
    document.addEventListener('change',event => {
        const mapping = event.target.closest('[data-employee-mapping]');
        if (!mapping) return;
        const confirm = mapping.querySelector('[value=confirm]');
        if (confirm) confirm.disabled = true;
        const update = mapping.querySelector('button[value=map]');
        if (update) update.textContent = 'Update preview to continue';
    });
    window.CelcoOperations = Object.freeze({init,installScanner,flushCounts});
    init(document);
})();
