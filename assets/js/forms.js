(() => {
  const materialRequests = new WeakMap();
  const reportFilterTimers = new WeakMap();

  function fieldId(name) {
    return 'field-' + name.replace(/[^A-Za-z0-9_-]+/g, '-').replace(/^-+|-+$/g, '');
  }

  function clearFieldError(element) {
    const field = element.closest('.field');
    field?.querySelector('[data-field-error]')?.remove();
    element.classList.remove('is-invalid');
    element.removeAttribute('aria-invalid');
    element.removeAttribute('aria-describedby');
  }

  function setFieldError(element, message) {
    const field = element.closest('.field');
    if (!field || !message) return;
    const id = fieldId(element.name);
    element.id = id;
    element.classList.add('is-invalid');
    element.setAttribute('aria-invalid', 'true');
    element.setAttribute('aria-describedby', id + '-error');
    const error = document.createElement('small');
    error.id = id + '-error';
    error.className = 'invalid-feedback d-block';
    error.dataset.fieldError = '';
    error.setAttribute('role', 'alert');
    error.textContent = message;
    field.append(error);
  }

  function markError(root, name, message) {
    const control = Array.from(root.querySelectorAll('[name]')).find(element => element.name === name);
    if (control) {
      clearFieldError(control);
      setFieldError(control, message);
    }
    return control;
  }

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
    if (page) url.searchParams.set('page', page);
    results.setAttribute('aria-busy', 'true');

    async function update() {
      try {
        const response = await window.CelcoFeedback.request(url, {signal: controller.signal});
        const html = await response.text();
        if (controller.signal.aborted || !form.isConnected) return;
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
        if (!controller.signal.aborted && form.isConnected) window.CelcoFeedback.report(error);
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
    if (!event.isComposing && event.target.matches('[data-report-filters] input[name="q"]')) {
      clearTimeout(reportFilterTimers.get(event.target.form));
      const timer = setTimeout(() => { if (event.target.isConnected) event.target.form.requestSubmit(); }, 350);
      reportFilterTimers.set(event.target.form, timer);
    }
  });
  document.addEventListener('change', event => {
    if (event.target.matches('[data-material-filters] select')) refreshMaterials(event.target.form);
    if (event.target.matches('[data-report-filters] select')) {
      const form = event.target.form;
      const month = form.elements.month?.value ?? '';
      const year = form.elements.year?.value ?? '';
      if ((month === '' && year === '') || (month !== '' && year !== '')) {
        form.requestSubmit();
      }
    }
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
    const form = link.closest('.record-content,main')?.querySelector('[data-material-filters]');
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
    const materialWizard = form.hasAttribute('data-material-wizard');
    const returnWizard = form.hasAttribute('data-return-wizard');
    const formErrors = JSON.parse(form.dataset.formErrors || '{}');
    let next = materialWizard ? 0 : 1;
    const template = lines.querySelector('[data-line]').cloneNode(true);
    const materialSelector = '[name$="[material_id]"]';
    const materialTemplate = template.querySelector(materialSelector);
    const requisitionWarehouse = form.hasAttribute('data-requisition-form') ? form.elements.warehouse_id : null;
    const requisitionSupplyType = form.hasAttribute('data-requisition-form') ? form.elements.supply_type : null;
    const stockLocations = JSON.parse(materialTemplate.dataset.stockLocations || 'null');
    const requestLinesByMaterial = new Map();
    let requestWarehouse = '';
    const materialPickerPanel = form.querySelector('[data-material-picker]');
    const materialDetailsPanel = form.querySelector('[data-material-details]');
    const materialSavePanel = form.querySelector('[data-material-save]');
    const materialCount = form.querySelector('[data-material-count]');
    materialTemplate.removeAttribute('data-stock-locations');
    const stockRequests = new WeakMap();
    if (materialWizard) lines.replaceChildren();

    function materialChoices() {
      return Array.from(form.querySelectorAll('[data-material-choice]'));
    }

    function updateMaterialCount() {
      if (!materialCount) return;
      const selected = materialChoices().filter(input => input.checked).length;
      const visible = form.querySelectorAll('[data-material-option]:not([hidden])').length;
      const proceed = materialPickerPanel?.querySelector('[data-material-proceed]');
      if (returnWizard) {
        materialCount.textContent = selected
          ? selected + ' issued line' + (selected === 1 ? '' : 's') + ' selected.'
          : visible ? 'Select one or more issued lines to return.' : 'No issued materials are available to return.';
        return;
      }
      if (requisitionSupplyType) {
        proceed.disabled = !requisitionSupplyType.value || selected === 0;
      }
      materialCount.textContent = selected
        ? selected + ' material' + (selected === 1 ? '' : 's') + ' selected.'
        : requisitionSupplyType && !requisitionSupplyType.value ? 'Select a supply type before choosing materials.'
        : visible ? 'Select one or more materials.' : requisitionWarehouse ? 'No materials with GOOD stock in the selected warehouse.' : 'No materials available.';
    }

    function filterMaterialChoices() {
      if (!materialWizard || !materialPickerPanel || materialPickerPanel.hidden) return;
      const warehouse = requisitionWarehouse?.value || '';
      const supplyType = requisitionSupplyType?.value || '';
      for (const input of materialChoices()) {
        const locations = JSON.parse(input.dataset.stockLocations || '[]');
        const available = (!requisitionSupplyType || !!supplyType)
          && (!requisitionSupplyType || input.dataset.supplyType === supplyType)
          && (!warehouse || locations.some(([id]) => id === warehouse));
        input.closest('[data-material-option]').hidden = !available;
        if (!available) input.checked = false;
      }
      updateMaterialCount();
    }

    function showMaterialDetails() {
      materialPickerPanel.hidden = true;
      materialDetailsPanel.hidden = false;
      materialSavePanel.hidden = false;
      materialDetailsPanel.querySelector('[name$="[quantity]"]')?.focus();
    }

    function ensureMaterialChoice(item) {
      const existing = materialChoices().find(input => input.value === String(item.material_id));
      if (existing) return existing;
      const option = document.createElement('label');
      option.className = 'material-choice-option';
      option.dataset.materialOption = '';
      const checkbox = document.createElement('input');
      checkbox.type = 'checkbox';
      checkbox.value = item.material_id;
      checkbox.dataset.materialChoice = '';
      checkbox.dataset.unit = item.unit || '';
      const text = document.createElement('span');
      const name = document.createElement('strong');
      name.textContent = item.material;
      const unit = document.createElement('small');
      unit.textContent = item.unit || '';
      text.append(name, unit);
      option.append(checkbox, text);
      materialPickerPanel.querySelector('[data-material-choice-list]').append(option);
      return checkbox;
    }

    function filterMaterials(line) {
      if (!stockLocations || materialWizard) return;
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
      if ((!stockLocations || materialWizard) && !Array.from(material.options).some(option => option.value === String(item.material_id))) {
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

    function appendLine(formIndex = null) {
      const line = template.cloneNode(true);
      const index = formIndex === null ? next : Number(formIndex);
      line.querySelectorAll('[name]').forEach(el => {
        el.name = el.name.replace('[0]', '[' + index + ']');
        clearFieldError(el);
        el.id = fieldId(el.name);
        setFieldError(el, formErrors[el.name]);
      });
      const sourceWarehouse = form.elements.source_warehouse_id;
      const lineSourceWarehouse = line.querySelector('[name$="[from_warehouse_id]"]');
      if (sourceWarehouse && lineSourceWarehouse) lineSourceWarehouse.value = sourceWarehouse.value;
      next = Math.max(next, index + 1);
      lines.append(line);
      filterMaterials(line);
      updateInstallationField(line);
      return line;
    }

    function updateMaterialLineRemoveButtons() {
      if (!materialWizard) return;
      const removeLastLine = !form.hasAttribute('data-edit-posted') || lines.children.length > 1;
      lines.querySelectorAll('.material-line-remove').forEach(button => {
        button.hidden = !removeLastLine || form.hasAttribute('data-request-linked');
      });
    }

    form.dataset.linesInitialized = 'true';
    if (!materialWizard) filterMaterials(lines.firstElementChild);
    const addLineButton = form.querySelector('[data-add-line]');
    if (addLineButton) addLineButton.addEventListener('click', () => {
      const line = appendLine();
      updateMaterialLineRemoveButtons();
      if (materialWizard) {
        line.dataset.materialExtraLine = '';
        line.querySelector('legend').textContent = 'Additional material line';
        const destination = line.querySelector('[name$="[to_warehouse_id]"]');
        if (destination && form.elements.warehouse_id) destination.value = form.elements.warehouse_id.value;
        line.querySelector(materialSelector).focus();
      } else {
        line.querySelector('input,select')?.focus();
      }
    });
    form.addEventListener('click', async event => {
      const remove = event.target.closest('[data-remove-line]');
      if (remove && (materialWizard || lines.children.length > 1)) {
        const line = remove.closest('[data-line]');
        const material = line.querySelector('[name$="[material_id]"]');
        const canRemoveLast = !materialWizard || !form.hasAttribute('data-edit-posted');
        const confirmed = materialWizard || await window.CelcoUI.confirm('Remove this material line?', material.value ? material.selectedOptions[0].text : '', true, 'Remove line');
        if (confirmed && (lines.children.length > 1 || canRemoveLast)) {
          const selectionKey = returnWizard
            ? line.querySelector('[name$="[return_of_line_id]"]')?.value
            : material.value;
          stockRequests.get(line)?.abort();
          line.remove();
          if (materialWizard && selectionKey) {
            const stillSelected = Array.from(lines.querySelectorAll('[data-line]')).some(remaining => {
              const key = returnWizard
                ? remaining.querySelector('[name$="[return_of_line_id]"]')?.value
                : remaining.querySelector(materialSelector)?.value;
              return key === selectionKey;
            });
            if (!stillSelected) {
              const choice = materialChoices().find(input => input.value === selectionKey);
              if (choice) choice.checked = false;
            }
            if (!lines.children.length && !form.hasAttribute('data-edit-posted') && !form.hasAttribute('data-request-linked')) {
              materialDetailsPanel.hidden = true;
              materialSavePanel.hidden = true;
              materialPickerPanel.hidden = false;
              materialPickerPanel.querySelector('[data-material-search]')?.focus();
            }
            updateMaterialCount();
            updateMaterialLineRemoveButtons();
          }
          form.dispatchEvent(new Event('input', {bubbles:true}));
          if (!materialWizard) form.querySelector('[data-add-line]')?.focus();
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
      let line;
      if (materialWizard) {
        line = appendLine(item._form_index ?? null);
        if (form.hasAttribute('data-edit-posted') && !form.hasAttribute('data-request-linked')) line.dataset.materialExtraLine = '';
      } else {
        if (index) addLineButton.click();
        line = lines.lastElementChild;
      }
      for(const element of line.querySelectorAll('[name]')){
        const key=element.name.match(/\[([^\]]+)\]$/)?.[1];
        if(!key || key==='material_id' || !(key in item)) continue;
        element.value=item[key] ?? '';
      }
      restoreMaterial(line, item);
      if (materialWizard) {
        const destination = line.querySelector('[name$="[to_warehouse_id]"]');
        if (destination && form.elements.warehouse_id && !item.to_warehouse_id) destination.value = form.elements.warehouse_id.value;
        line.querySelector('legend').textContent = line.querySelector(materialSelector).selectedOptions[0].textContent;
      }
    });
    updateMaterialLineRemoveButtons();
    if (materialWizard) {
      filterMaterialChoices();
      updateMaterialCount();
      if (prefill.length) showMaterialDetails();
      materialPickerPanel.addEventListener('input', event => {
        if (!event.target.matches('[data-material-search]')) return;
        const query = event.target.value.trim().toLocaleLowerCase();
        form.querySelectorAll('[data-material-option]').forEach(option => {
          const issue = option.closest('[data-issuance-group]');
          const issueNumber = issue?.querySelector('[data-issuance-number]')?.textContent || '';
          option.hidden = !(issueNumber + ' ' + option.textContent).toLocaleLowerCase().includes(query);
        });
      });
      materialPickerPanel.addEventListener('change', event => {
        if (event.target.matches('[data-material-choice]')) updateMaterialCount();
      });
      if ((form.dataset.requestId || form.hasAttribute('data-request-linked')) && addLineButton) addLineButton.hidden = true;
      if (form.dataset.requestId) {
        materialPickerPanel.querySelector('[data-material-proceed]').disabled = true;
        materialCount.textContent = 'Loading approved request materials…';
      }
      materialPickerPanel.querySelector('[data-material-proceed]').addEventListener('click', () => {
        const selected = materialChoices().filter(input => input.checked);
        if (!selected.length) {
          materialCount.textContent = 'Select at least one material before proceeding.';
          window.CelcoFeedback.show(materialCount.textContent);
          return;
        }
        lines.replaceChildren();
        next = 0;
        selected.forEach(input => {
          const line = appendLine();
          const material = line.querySelector(materialSelector);
          const selectedMaterialId = returnWizard ? input.dataset.returnMaterialId : input.value;
          if (returnWizard) {
            const option = new Option(input.dataset.materialLabel, selectedMaterialId);
            option.dataset.unit = input.dataset.unit || '';
            material.replaceChildren(material.options[0].cloneNode(true), option);
            material.value = selectedMaterialId;
            line.querySelector('[name$="[return_of_line_id]"]').value = input.dataset.returnLineId;
            line.querySelector('[name$="[quantity]"]').value = input.dataset.returnQuantity;
          } else {
            material.value = selectedMaterialId;
          }
          const requestLine = requestLinesByMaterial.get(input.value);
          if (requestLine) {
            const material = line.querySelector(materialSelector);
            if (!material.selectedOptions[0]?.value) {
              const option = new Option(requestLine.material, requestLine.material_id);
              option.dataset.unit = requestLine.unit || '';
              material.add(option);
              material.value = requestLine.material_id;
            }
            line.querySelector('[name$="[requisition_item_id]"]').value = requestLine.requisition_item_id;
            line.querySelector('[name$="[from_warehouse_id]"]').value = requestWarehouse;
            line.querySelector('[name$="[quantity]"]').value = requestLine.remaining_qty;
          }
          const destination = line.querySelector('[name$="[to_warehouse_id]"]');
          if (destination && form.elements.warehouse_id) destination.value = form.elements.warehouse_id.value;
          line.querySelector('legend').textContent = input.closest('[data-material-option]').querySelector('strong').textContent;
          if (requestLine) restoreMaterial(line, requestLine);
          updateInstallationField(line);
          refreshStock(line);
        });
        showMaterialDetails();
      });
      materialDetailsPanel.querySelector('[data-material-back]').addEventListener('click', async () => {
        const confirmed = await window.CelcoUI.confirm('Change selected materials?', 'Material line details will be cleared.', true, 'Change materials');
        if (!confirmed) return;
        lines.replaceChildren();
        next = 0;
        materialPickerPanel.hidden = false;
        materialDetailsPanel.hidden = true;
        materialSavePanel.hidden = true;
        filterMaterialChoices();
        materialPickerPanel.querySelector('[data-material-search]').focus();
      });
      form.addEventListener('submit', event => {
        if (materialDetailsPanel.hidden || !lines.children.length) {
          event.preventDefault();
          window.CelcoFeedback.show('Select the materials and complete their line details before saving.');
          materialPickerPanel.querySelector('[data-material-proceed]').focus();
        }
      });
    }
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
      if (materialWizard) {
        requestWarehouse = String(header.warehouse_id);
        if (form.elements.source_warehouse_id) form.elements.source_warehouse_id.value = requestWarehouse;
        const allowed = new Set();
        requested.forEach(item => {
          const materialId = String(item.material_id);
          allowed.add(materialId);
          requestLinesByMaterial.set(materialId, item);
          const choice = ensureMaterialChoice(item);
          choice.checked = true;
          choice.closest('[data-material-option]').hidden = false;
        });
        for (const choice of materialChoices()) {
          if (!allowed.has(choice.value)) {
            choice.checked = false;
            choice.closest('[data-material-option]').hidden = true;
          }
        }
        updateMaterialCount();
        const proceed = materialPickerPanel.querySelector('[data-material-proceed]');
        proceed.disabled = requested.length === 0;
        if (!requested.length) materialCount.textContent = 'This request has no remaining materials to issue.';
        return;
      }
      requested.forEach((item,index)=>{
        if(index) form.querySelector('[data-add-line]').click();
        const line=lines.lastElementChild;
        line.querySelector('[name$="[requisition_item_id]"]').value=item.requisition_item_id;
        line.querySelector('[name$="[from_warehouse_id]"]').value=header.warehouse_id;
        line.querySelector('[name$="[quantity]"]').value=item.remaining_qty;
        restoreMaterial(line, item);
      });
    }
    loadRequest().catch(error=>{
      if (materialCount) materialCount.textContent = error.message;
      else window.CelcoUI.toast(error.message, 'danger');
    });
    form.addEventListener('change', event => {
      if (event.target.matches('[name="source_warehouse_id"]')) {
        for (const line of lines.querySelectorAll('[data-line]')) {
          const sourceWarehouse = line.querySelector('[name$="[from_warehouse_id]"]');
          if (sourceWarehouse) sourceWarehouse.value = event.target.value;
          refreshStock(line);
        }
        return;
      }
      if(event.target.matches('[name="warehouse_id"]')){
        lines.querySelectorAll('[name$="[to_warehouse_id]"]').forEach(field=>{field.value=event.target.value;});
        filterMaterialChoices();
        for (const line of lines.querySelectorAll('[data-line]')) {
          if (requisitionWarehouse) {
            filterMaterials(line);
            updateInstallationField(line);
          }
          refreshStock(line);
        }
        return;
      }
      if (event.target.matches('[name="supply_type"]')) {
        filterMaterialChoices();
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

  document.addEventListener('input', event => {
    if (event.target.matches('.field input,.field select,.field textarea')) clearFieldError(event.target);
  });
  document.addEventListener('change', event => {
    if (event.target.matches('.field input,.field select,.field textarea')) clearFieldError(event.target);
  });

  window.CelcoForms = Object.freeze({init, refreshMaterials, markError});
  init();
  const firstInvalid = document.querySelector('[aria-invalid="true"]');
  if (firstInvalid) {
    firstInvalid.focus({preventScroll: true});
    firstInvalid.scrollIntoView({block: 'center'});
  }
})();
