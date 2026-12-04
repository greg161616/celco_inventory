(() => {
  const materialRequests = new WeakMap();

  function refreshMaterials(form, {delay = 0, page = null, trigger = null} = {}) {
    const previous = materialRequests.get(form);
    if (previous) {
      clearTimeout(previous.timer);
      previous.controller.abort();
    }
    const controller = new AbortController();
    const results = form.parentElement.querySelector('[data-material-results]');
    const url = new URL(form.action);
    for (const [key, value] of new FormData(form)) {
      if (value !== '') url.searchParams.set(key, value);
    }
    if (page && !previous) url.searchParams.set('page', page);
    results.setAttribute('aria-busy', 'true');

    async function update() {
      try {
        const response = await fetch(url, {signal: controller.signal, credentials: 'same-origin'});
        const html = await response.text();
        if (controller.signal.aborted || !form.isConnected) return;
        if (new URL(response.url).pathname.endsWith('/auth/login.php')) {
          location.assign(response.url);
          return;
        }
        const documentResult = new DOMParser().parseFromString(html, 'text/html');
        const next = documentResult.querySelector('[data-material-results]');
        if (!response.ok || !next) {
          throw new Error(documentResult.querySelector('main p')?.textContent || 'Could not load materials. Try again.');
        }
        // Pager links are relative to the catalog, including when it is open inside a dialog.
        next.querySelectorAll('a[href]').forEach(link => {
          link.href = new URL(link.getAttribute('href'), url).href;
        });
        const restoreFocus = trigger && document.activeElement === trigger && results.contains(trigger);
        results.replaceChildren(...Array.from(next.children));
        form.parentElement.querySelector('[data-material-count]').textContent = results.querySelector('.pagination-bar small').textContent;
        const dialog = form.closest('.record-dialog');
        if (dialog) dialog.dataset.url = url.href;
        else history.replaceState(history.state, '', url);
        if (restoreFocus) {
          const replacement = Array.from(results.querySelectorAll('a')).find(link => link.href === trigger.href);
          (replacement || form.elements.q).focus({preventScroll: true});
        }
      } catch (error) {
        if (!controller.signal.aborted && form.isConnected) window.CelcoUI.toast(error.message, 'danger');
      } finally {
        if (!controller.signal.aborted) {
          materialRequests.delete(form);
          results.removeAttribute('aria-busy');
        }
      }
    }
    const timer = setTimeout(update, delay);
    materialRequests.set(form, {controller, timer});
  }

  document.addEventListener('input', event => {
    if (!event.isComposing && event.target.matches('[data-material-filters] input[name="q"]')) {
      refreshMaterials(event.target.form, {delay: 250});
    }
  });
  document.addEventListener('change', event => {
    if (event.target.matches('[data-material-filters] select')) refreshMaterials(event.target.form);
  });
  document.addEventListener('submit', event => {
    if (event.target.matches('[data-material-filters]')) {
      event.preventDefault();
      refreshMaterials(event.target);
    }
  });

  function initialize(form) {
    if (form.dataset.linesInitialized) return;
    const lines = form.querySelector('[data-lines]');
    let next = 1;
    const template = lines.querySelector('[data-line]').cloneNode(true);
    form.dataset.linesInitialized = 'true';
    form.querySelector('[data-add-line]').addEventListener('click', () => {
      const line = template.cloneNode(true);
      line.querySelectorAll('[name]').forEach(el => { el.name = el.name.replace('[0]', '[' + next + ']'); });
      next++;
      lines.append(line);
      line.querySelector('input,select')?.focus();
    });
    form.addEventListener('click', async event => {
      const remove = event.target.closest('[data-remove-line]');
      if (remove && lines.children.length > 1) {
        const line = remove.closest('[data-line]');
        const material = line.querySelector('[name$="[material_id]"]');
        if (await window.CelcoUI.confirm('Remove this material line?', material.value ? material.selectedOptions[0].text : '', true, 'Remove line')) {
          line.remove();
          form.dispatchEvent(new Event('input', {bubbles:true}));
          form.querySelector('[data-add-line]').focus();
        }
      }
      const serial = event.target.closest('[data-add-serial]');
      if (serial) {
        const target = serial.closest('[data-line]').querySelector('[name$="[serials]"]');
        const current = target.value.split(/[\n,]+/).map(s => s.trim()).filter(Boolean);
        if (!current.includes(serial.dataset.addSerial)) target.value = [...current, serial.dataset.addSerial].join('\n');
      }
    });
    async function lookup(params) {
      const url = new URL(form.dataset.lookup, location.href);
      Object.entries(params).forEach(([k,v]) => url.searchParams.set(k,v));
      const response = await fetch(url, {headers:{Accept:'application/json'}});
      const body = await response.json();
      if(!response.ok || !body.success) throw Error(body.message || 'Search unavailable.');
      return body.data;
    }
    const prefill = JSON.parse(form.dataset.linesPrefill || '[]');
    prefill.forEach((item,index) => {
      if(index) form.querySelector('[data-add-line]').click();
      const line=lines.lastElementChild;
      for(const element of line.querySelectorAll('[name]')){
        const key=element.name.match(/\[([^\]]+)\]$/)?.[1];
        if(!key || !(key in item)) continue;
        if(key==='material_id' && ![...element.options].some(o=>o.value===String(item[key]))) element.add(new Option(item.material,item[key]));
        element.value=item[key] ?? '';
      }
    });
    async function loadRequest() {
      if (!form.dataset.requestId) return;
      const response = await fetch(form.dataset.requestUrl + '?id=' + encodeURIComponent(form.dataset.requestId));
      const result = await response.json();
      if (!response.ok || !result.success) throw Error(result.message);
      const {header,lines: requested} = result.data;
      for(const key of ['department_id','project_id']) form.elements[key].value=header[key] ?? '';
      requested.forEach((item,index)=>{
        if(index) form.querySelector('[data-add-line]').click();
        const line=lines.lastElementChild;
        const material=line.querySelector('[name$="[material_id]"]');
        if(![...material.options].some(o=>o.value===String(item.material_id))) material.add(new Option(item.material,item.material_id));
        material.value=item.material_id;
        line.querySelector('[name$="[requisition_item_id]"]').value=item.requisition_item_id;
        line.querySelector('[name$="[from_warehouse_id]"]').value=header.warehouse_id;
        line.querySelector('[name$="[quantity]"]').value=item.remaining_qty;
        material.dispatchEvent(new Event('change',{bubbles:true}));
      });
    }
    loadRequest().catch(error=>{form.querySelector('[data-stock-info]').textContent=error.message;});
    form.addEventListener('input', async event => {
      if(!event.target.matches('[data-material-search]')) return;
      const field=event.target, line=field.closest('[data-line]'), q=field.value;
      const select=line.querySelector('[name$="[material_id]"]');
      try {
        const options=await lookup({kind:'material', q});
        if(field.value!==q) return;
        select.replaceChildren(new Option('Select material…',''),...options.map(v=>new Option(v.label,v.id)));
      } catch(e){line.querySelector('[data-stock-info]').textContent=e.message;}
    });
    form.addEventListener('change', async event => {
      const line = event.target.closest('[data-line]');
      if(!line) return;
      const material=line.querySelector('[name$="[material_id]"]').value;
      const warehouse=line.querySelector('[name$="[from_warehouse_id]"]')?.value || '';
      const info=line.querySelector('[data-stock-info]');
      if(!info || !material) return;
      try {
        const [stock,serials]=await Promise.all([lookup({kind:'stock',material,warehouse}),lookup({kind:'serial',material,warehouse})]);
        if(material!==line.querySelector('[name$="[material_id]"]').value) return;
        info.textContent=stock.map(s=>s.warehouse+' · '+s.stock_condition+' '+s.quantity+' '+s.unit).join(' | ') || 'No recorded stock.';
        if(line.querySelector('[name$="[serials]"]')) for(const s of serials){
          const btn=document.createElement('button');btn.type='button';btn.className='btn btn-light';btn.dataset.addSerial=s.id;btn.textContent=s.label;info.append(' ',btn);
        }
      }catch(e){info.textContent=e.message;}
    });
  }

  function init(root = document) {
    if (root instanceof HTMLFormElement && root.matches('[data-lines-form]')) {
      initialize(root);
      return;
    }
    root.querySelectorAll('[data-lines-form]').forEach(initialize);
  }

  window.CelcoForms = Object.freeze({init, refreshMaterials});
  init();
})();
