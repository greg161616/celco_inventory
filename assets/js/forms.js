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
  document.addEventListener('click', event => {
    const clear = event.target.closest('[data-clear-material-search]');
    if (clear) {
      const form = clear.closest('[data-material-filters]');
      if (!form) return;
      form.elements.q.value = '';
      refreshMaterials(form);
      return;
    }
    const link = event.target.closest('[data-material-results] .pagination-bar a[href]');
    if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    const form = link.closest('main')?.querySelector('[data-material-filters]');
    if (!form) return;
    event.preventDefault();
    const url = new URL(link.href);
    refreshMaterials(form, {page: url.searchParams.get('page'), trigger: link});
  });
  document.addEventListener('submit', event => {
    if (event.target.matches('[data-material-filters]')) {
      event.preventDefault();
      refreshMaterials(event.target);
    }
  });

  function updateInstallationField(line) {
    const field = line.querySelector('[name$="[installation_name]"]');
    if (!field) return;
    const material = line.querySelector('[name$="[material_id]"]');
    const isMeter = material.selectedOptions[0]?.dataset.unit?.toUpperCase() === 'M';
    field.closest('label').hidden = !isMeter;
    field.disabled = !isMeter;
    field.required = isMeter;
    if (!isMeter) field.value = '';
  }

  function initialize(form) {
    if (form.dataset.linesInitialized) return;
    const lines = form.querySelector('[data-lines]');
    let next = 1;
    const template = lines.querySelector('[data-line]').cloneNode(true);
    const materialSelector = '[name$="[material_id]"]';
    const materialTemplate = template.querySelector(materialSelector);
    const requisitionWarehouse = form.hasAttribute('data-requisition-form') ? form.elements.warehouse_id : null;
    const stockLocations = JSON.parse(materialTemplate.dataset.stockLocations || 'null');
    materialTemplate.removeAttribute('data-stock-locations');
    const stockRequests = new WeakMap();

    function filterMaterials(line) {
      if (!stockLocations) return;
      const direction = line.querySelector('[name$="[direction]"]');
      const useSource = !direction || direction.value === 'OUT';
      const warehouse = requisitionWarehouse ? requisitionWarehouse.value : useSource && line.querySelector('[name$="[from_warehouse_id]"]')?.value;
      const condition = useSource && line.querySelector('[name$="[from_condition]"]')?.value;
      const material = line.querySelector(materialSelector);
      const previous = material.value;
      const needsWarehouse = requisitionWarehouse && !warehouse;
      const options = needsWarehouse ? [materialTemplate.options[0]] : Array.from(materialTemplate.options).filter(option => !option.value ||
        stockLocations[option.value].some(([id, state]) => (!warehouse || id === warehouse) && (!condition || state === condition)));
      material.replaceChildren(...options.map(option => option.cloneNode(true)));
      material.value = previous;
      if (!material.value) material.selectedIndex = 0;
      if (options.length === 1) material.options[0].text = needsWarehouse ? 'Choose a warehouse first' : 'No materials in stock';
    }

    function restoreMaterial(line, item) {
      filterMaterials(line);
      const material = line.querySelector(materialSelector);
      if (!stockLocations && !Array.from(material.options).some(option => option.value === String(item.material_id))) {
        material.add(new Option(item.material, item.material_id));
      }
      material.value = item.material_id;
      if (material.value) {
        refreshStock(line);
      } else {
        material.selectedIndex = 0;
        line.querySelector('[data-stock-info]').textContent = item.material + ' is unavailable for this line.';
      }
    }

    form.dataset.linesInitialized = 'true';
    filterMaterials(lines.firstElementChild);
    form.querySelector('[data-add-line]').addEventListener('click', () => {
      const line = template.cloneNode(true);
      line.querySelectorAll('[name]').forEach(el => { el.name = el.name.replace('[0]', '[' + next + ']'); });
      next++;
      lines.append(line);
      filterMaterials(line);
      updateInstallationField(line);
      line.querySelector('input,select')?.focus();
    });
    form.addEventListener('click', async event => {
      const remove = event.target.closest('[data-remove-line]');
      if (remove && lines.children.length > 1) {
        const line = remove.closest('[data-line]');
        const material = line.querySelector('[name$="[material_id]"]');
        if (await window.CelcoUI.confirm('Remove this material line?', material.value ? material.selectedOptions[0].text : '', true, 'Remove line')) {
          stockRequests.get(line)?.abort();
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
    async function lookup(params, signal) {
      const url = new URL(form.dataset.lookup, location.href);
      Object.entries(params).forEach(([k,v]) => url.searchParams.set(k,v));
      const response = await fetch(url, {headers:{Accept:'application/json'}, signal});
      const body = await response.json();
      if(!response.ok || !body.success) throw Error(body.message || 'Search unavailable.');
      return body.data;
    }

    function refreshStock(line) {
      stockRequests.get(line)?.abort();
      const picker = line.querySelector(materialSelector);
      const material = picker.value;
      const info = line.querySelector('[data-stock-info]');
      const serialOptions = line.querySelector('[data-serial-options]');
      info.replaceChildren();
      serialOptions?.replaceChildren();
      if (!material) return;

      const controller = new AbortController();
      stockRequests.set(line, controller);
      const {signal} = controller;
      const source = line.querySelector('[name$="[from_warehouse_id]"]');
      const direction = line.querySelector('[name$="[direction]"]');
      const useSource = source && (!direction || direction.value === 'OUT');
      const side = useSource ? 'from' : 'to';
      const warehouse = line.querySelector('[name$="[' + side + '_warehouse_id]"]')?.value ?? form.elements.warehouse_id?.value ?? '';
      const condition = line.querySelector('[name$="[' + side + '_condition]"]')?.value ?? 'GOOD';
      const unit = picker.selectedOptions[0].dataset.unit || '';
      info.textContent = 'Checking stock…';

      lookup({kind:'stock', material, warehouse}, signal).then(stock => {
        if (signal.aborted) return;
        const available = stock.filter(row => Number(row.quantity) > 0 && (!condition || row.stock_condition === condition));
        const heading = document.createElement('strong');
        heading.textContent = 'Available stock';
        info.replaceChildren(heading);
        for (const row of available) {
          const balance = document.createElement('div');
          balance.textContent = [row.quantity + ' ' + row.unit, row.warehouse, row.stock_condition].join(' · ');
          info.append(balance);
        }
        if (!available.length) info.append(' · ' + ('0 ' + unit).trim());
      }).catch(error => {
        if (!signal.aborted) info.textContent = 'Could not load available stock. ' + error.message;
      });

      if (serialOptions) {
        lookup({kind:'serial', material, warehouse:source?.value || ''}, signal).then(serials => {
          if (signal.aborted) return;
          for (const serial of serials) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-light';
            button.dataset.addSerial = serial.id;
            button.textContent = serial.label;
            serialOptions.append(button, ' ');
          }
        }).catch(error => {
          if (!signal.aborted) serialOptions.textContent = 'Could not load serial numbers. ' + error.message;
        });
      }
    }
    const prefill = JSON.parse(form.dataset.linesPrefill || '[]');
    prefill.forEach((item,index) => {
      if(index) form.querySelector('[data-add-line]').click();
      const line=lines.lastElementChild;
      for(const element of line.querySelectorAll('[name]')){
        const key=element.name.match(/\[([^\]]+)\]$/)?.[1];
        if(!key || key==='material_id' || !(key in item)) continue;
        element.value=item[key] ?? '';
      }
      restoreMaterial(line, item);
    });
    lines.querySelectorAll('[data-line]').forEach(updateInstallationField);
    if (form.querySelector('[data-installation-field]')) {
      form.addEventListener('submit', event => {
        // Autofill can restore a material without firing its change event.
        lines.querySelectorAll('[data-line]').forEach(updateInstallationField);
        if (!form.reportValidity()) event.preventDefault();
      });
    }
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
        line.querySelector('[name$="[requisition_item_id]"]').value=item.requisition_item_id;
        line.querySelector('[name$="[from_warehouse_id]"]').value=header.warehouse_id;
        line.querySelector('[name$="[quantity]"]').value=item.remaining_qty;
        restoreMaterial(line, item);
      });
    }
    loadRequest().catch(error=>{form.querySelector('[data-stock-info]').textContent=error.message;});
    form.addEventListener('change', event => {
      if(event.target.matches('[name="warehouse_id"]')){
        lines.querySelectorAll('[name$="[to_warehouse_id]"]').forEach(field=>{field.value=event.target.value;});
        for (const line of lines.querySelectorAll('[data-line]')) {
          if (requisitionWarehouse) {
            filterMaterials(line);
            updateInstallationField(line);
          }
          refreshStock(line);
        }
        return;
      }
      const line = event.target.closest('[data-line]');
      if(!line) return;
      if (event.target.matches(materialSelector)) {
        updateInstallationField(line);
      } else if (event.target.matches('[name$="[from_warehouse_id]"], [name$="[from_condition]"], [name$="[direction]"]')) {
        filterMaterials(line);
      } else if (!event.target.matches('[name$="[to_warehouse_id]"], [name$="[to_condition]"]')) return;
      refreshStock(line);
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
