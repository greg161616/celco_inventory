(() => {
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
    const issue = form.dataset.transaction === 'ISSUE';
    const sourceFilter = ['ISSUE','TRANSFER','DISPOSAL'].includes(form.dataset.transaction)
      ? form.elements.source_warehouse_id : null;
    const materialPickerPanel = form.querySelector('[data-material-picker]');
    const materialDetailsPanel = form.querySelector('[data-material-details]');
    const materialSavePanel = form.querySelector('[data-material-save]');
    const materialCount = form.querySelector('[data-material-count]');
    let materialMatches = null;
    materialTemplate.removeAttribute('data-stock-locations');
    const stockRequests = new WeakMap();
    if (materialWizard) lines.replaceChildren();

    const typeButtons = Array.from(form.querySelectorAll('[data-material-type]'));
    const choices = Array.from(form.querySelectorAll('[data-material-choice]'));
    let activeType = choices.find(input => input.checked)?.dataset.supplyType;

    function updateMaterialCount() {
      if (!materialCount) return;
      const selected = choices.filter(input => input.checked);
      const total = selected.length;
      materialPickerPanel.querySelector('[data-material-proceed]').disabled = !total;
      if (requisitionSupplyType) {
        const visible = choices.some(input => !input.closest('[hidden]'));
        materialCount.textContent = total ? total + ' material' + (total === 1 ? '' : 's') + ' selected.'
          : !requisitionSupplyType.value ? 'Select a supply type before choosing materials.'
          : visible ? 'Select one or more materials.' : materialMatches ? 'No matching materials in this selection.' : 'No eligible materials in this warehouse.';
        return;
      }
      if (!total) {
        materialCount.textContent = returnWizard ? 'Select issued lines to return.' : 'Select one or more materials.';
        return;
      }
      const unit = returnWizard ? 'issued line' : 'item';
      const summary = total + ' ' + unit + (total === 1 ? '' : 's') + ' selected';
      const fieldCount = selected.filter(input => input.dataset.supplyType === 'Field Materials').length;
      materialCount.textContent = summary + ' · ' + fieldCount + ' field · ' + (total - fieldCount) + ' office';
    }

    function filterMaterialChoices(preferAvailable = false) {
      if (!materialWizard || !materialPickerPanel || materialPickerPanel.hidden) return;
      const warehouse = requisitionWarehouse?.value || sourceFilter?.value || '';
      const query = materialMatches && materialPickerPanel.querySelector('[data-material-search]').value.trim().toLocaleLowerCase();
      const totals = new Map();
      for (const input of choices) {
        const option = input.closest('[data-material-option]');
        const issueGroup = option.closest('[data-issuance-group]');
        const locations = JSON.parse(input.dataset.stockLocations || '[]');
        const stock = warehouse && locations.find(([id]) => id === warehouse);
        input.disabled = !!issueGroup?.hidden || (!!warehouse && !stock)
          || (!!requisitionSupplyType && input.dataset.supplyType !== requisitionSupplyType.value);
        if (input.disabled) input.checked = false;
        if (issue || requisitionWarehouse) {
          const unit = input.dataset.unit;
          option.querySelector('small').textContent = stock ? stock[2] + ' ' + unit + ' available' : unit;
        }
        const id = input.dataset.returnMaterialId || input.value;
        const returnText = issueGroup && (issueGroup.querySelector('[data-issuance-number]').textContent + ' ' + option.textContent);
        const matches = !materialMatches || materialMatches.has(id) || (returnText && returnText.toLocaleLowerCase().includes(query));
        option.hidden = input.disabled || !matches;
        if (!option.hidden) {
          const type = input.dataset.supplyType;
          totals.set(type, (totals.get(type) || 0) + 1);
        }
      }
      if (typeButtons.length) updateSupplyGroups(totals, preferAvailable);
      updateMaterialCount();
    }

    function updateSupplyGroups(totals, preferAvailable) {
      if (!activeType || (preferAvailable && !totals.has(activeType) && !materialMatches)) {
        const first = typeButtons.find(button => totals.has(button.dataset.materialType)) || typeButtons[0];
        activeType = first.dataset.materialType;
      }
      for (const button of typeButtons) {
        const type = button.dataset.materialType;
        button.setAttribute('aria-pressed', String(type === activeType));
        button.querySelector('[data-type-total]').textContent = totals.get(type) || 0;
      }
      // Switching groups changes only visibility. Keep picks from both groups.
      for (const input of choices) {
        if (input.dataset.supplyType !== activeType) input.closest('[data-material-option]').hidden = true;
      }
      const empty = materialPickerPanel.querySelector('[data-material-empty]');
      empty.hidden = totals.has(activeType);
      materialPickerPanel.querySelector('[data-material-choice-list]').hidden = !empty.hidden;
      if (!empty.hidden) {
        const reason = materialMatches ? 'No matching items in this group.'
          : returnWizard ? 'No returnable items in this group.'
          : sourceFilter?.value ? 'No eligible items in this group at this warehouse.' : 'No items in this group.';
        empty.textContent = reason + (totals.size ? ' Try the other supply type.' : '');
      }
    }

    for (const button of typeButtons) {
      button.addEventListener('click', () => {
        const nextType = button.dataset.materialType;
        if (nextType === activeType) return;
        activeType = nextType;
        filterMaterialChoices();
        const list = materialPickerPanel.querySelector('[data-material-choice-list]');
        list.scrollTop = 0;
        window.CelcoUI.motion(list.hidden ? materialPickerPanel.querySelector('[data-material-empty]') : list);
      });
    }

    function showMaterialDetails() {
      materialPickerPanel.hidden = true;
      materialDetailsPanel.hidden = false;
      materialSavePanel.hidden = false;
      window.CelcoUI.motion(materialDetailsPanel);
      materialDetailsPanel.querySelector('[name$="[quantity]"]')?.focus();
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
        const option = new Option(item.material, item.material_id);
        option.dataset.unit = item.unit || '';
        material.add(option);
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
      for (const group of line.querySelectorAll('.condition-btn-group-field')) {
        const hidden = group.querySelector('input');
        group.querySelector('.condition-btn-group').id = hidden.id + '-group';
        group.querySelectorAll('button').forEach(button => { button.dataset.conditionTarget = hidden.id; });
      }
      const sourceWarehouse = form.elements.source_warehouse_id;
      const lineSourceWarehouse = line.querySelector('[name$="[from_warehouse_id]"]');
      if (sourceWarehouse && lineSourceWarehouse) lineSourceWarehouse.value = sourceWarehouse.value;
      const returnWarehouse = form.elements.return_warehouse_id;
      const lineDestWarehouse = line.querySelector('[name$="[to_warehouse_id]"]');
      if (returnWarehouse && lineDestWarehouse) lineDestWarehouse.value = returnWarehouse.value;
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
        window.CelcoUI.motion(line);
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
              const choice = choices.find(input => input.value === selectionKey);
              if (choice) choice.checked = false;
            }
            if (!lines.children.length && !form.hasAttribute('data-edit-posted') && !form.hasAttribute('data-request-linked')) {
              materialDetailsPanel.hidden = true;
              materialSavePanel.hidden = true;
              materialPickerPanel.hidden = false;
              filterMaterialChoices();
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
        if (!current.some(value => value.toLowerCase() === serial.dataset.addSerial.toLowerCase())) {
          target.value = [...current, serial.dataset.addSerial].join('\n');
          target.dispatchEvent(new Event('input', {bubbles:true}));
          window.CelcoUI.motion(target, 'scan');
        }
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

    // ── Return wizard — issue-select step ────────────────────────────────────
    if (returnWizard) {
      const issueSelectPanel = form.querySelector('[data-issue-select]');
      const issueList = form.querySelector('[data-issue-list]');
      const issueSearch = form.querySelector('[data-issue-search]');
      const returnMaterialsPicker = form.querySelector('[data-return-materials-picker]');
      const headerHeading = form.querySelector('[data-return-header-heading]');
      const headerFields = form.querySelector('[data-return-header-fields]');
      let issueSearchTimer = null;
      let issueController = null;

      function esc(str) {
        return String(str ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
      }

      function renderIssueList(issues) {
        issueList.replaceChildren();
        if (!issues.length) {
          issueList.innerHTML = '<p class="empty-state"><i class="bi bi-inbox" aria-hidden="true"></i> No returnable issuances found.</p>';
          return;
        }
        for (const issue of issues) {
          const item = document.createElement('div');
          item.className = 'issue-select-item';
          item.setAttribute('role', 'listitem');
          item.dataset.issueId = issue.id;
          item.dataset.issueDocNo = issue.document_no;
          item.dataset.issueDepartmentId = issue.department_id ?? '';
          item.dataset.issueEmployeeId = issue.recipient_employee_id ?? '';
          item.dataset.issueProjectId = issue.project_id ?? '';
          item.dataset.issueWarehouseId = issue.warehouse_id ?? '';
          item.dataset.issueEmployee = issue.employee ?? '';
          item.dataset.issueDepartment = issue.department ?? '';
          item.dataset.issueProject = issue.project ?? '';
          const meta = [issue.department, issue.employee, issue.project, issue.document_date].filter(Boolean).join(' · ');
          item.innerHTML =
            `<div><strong>${esc(issue.document_no)}</strong>` +
            `<small>${esc(meta)} — ${esc(String(issue.material_count))} material(s)</small></div>` +
            `<button type="button" class="btn btn-primary btn-sm">Select</button>`;
          issueList.append(item);
        }
      }

      async function loadIssues(q = '') {
        if (issueController) issueController.abort();
        const controller = new AbortController();
        issueController = controller;
        issueList.setAttribute('aria-busy', 'true');
        try {
          const data = await lookup({kind:'issue', q}, controller.signal);
          if (!controller.signal.aborted && form.isConnected) {
            renderIssueList(data);
            window.CelcoUI.motion(issueList);
          }
        } catch (err) {
          if (!controller.signal.aborted && form.isConnected) {
            issueList.innerHTML = `<p class="empty-state">${esc(err.message)}</p>`;
          }
        } finally {
          if (issueController === controller) issueList.removeAttribute('aria-busy');
        }
      }

      function selectIssue(item) {
        // Populate the hidden header selects with data from the chosen issuance.
        const deptSelect = form.elements.department_id;
        const empSelect = form.elements.recipient_employee_id;
        const projSelect = form.elements.project_id;
        if (deptSelect) deptSelect.value = item.dataset.issueDepartmentId;
        if (empSelect) empSelect.value = item.dataset.issueEmployeeId;
        if (projSelect) projSelect.value = item.dataset.issueProjectId;
        // Auto-select the destination warehouse from the issue's source warehouse.
        const whSelect = form.elements.return_warehouse_id;
        if (whSelect && item.dataset.issueWarehouseId) {
          whSelect.value = item.dataset.issueWarehouseId;
          // Sync into any already-rendered line hidden fields.
          lines.querySelectorAll('[name$="[to_warehouse_id]"]').forEach(f => { f.value = whSelect.value; });
        }

        // Show or update the selected-issue banner above the material list.
        let banner = form.querySelector('[data-selected-issue-banner]');
        if (!banner) {
          banner = document.createElement('div');
          banner.className = 'selected-issue-banner';
          banner.dataset.selectedIssueBanner = '';
          const strong = document.createElement('strong');
          const changeBtn = document.createElement('button');
          changeBtn.type = 'button';
          changeBtn.className = 'btn btn-outline-primary btn-sm';
          changeBtn.textContent = 'Change issuance';
          changeBtn.addEventListener('click', () => {
            issueSelectPanel.hidden = false;
            if (returnMaterialsPicker) returnMaterialsPicker.hidden = true;
            if (materialDetailsPanel) materialDetailsPanel.hidden = true;
            if (materialSavePanel) materialSavePanel.hidden = true;
            if (headerHeading) headerHeading.hidden = true;
            if (headerFields) headerFields.hidden = true;
            banner.remove();
            choices.forEach(ch => { ch.checked = false; });
            lines.replaceChildren();
            next = 0;
            updateMaterialCount();
          });
          banner.append(strong, changeBtn);
          issueSelectPanel.after(banner);
        }
        const summary = [item.dataset.issueDepartment, item.dataset.issueEmployee].filter(Boolean).join(', ');
        banner.querySelector('strong').textContent =
          'Returning from: ' + item.dataset.issueDocNo + (summary ? ' — ' + summary : '');

        // Filter the material-choice-list groups to only show lines from this issuance.
        const chosenDocNo = item.dataset.issueDocNo;
        form.querySelectorAll('[data-issuance-group]').forEach(group => {
          const groupDocNo = group.querySelector('[data-issuance-number]')
            ?.textContent?.replace(/^Issuance\s+/, '').trim();
          group.hidden = groupDocNo !== chosenDocNo;
        });

        issueSelectPanel.hidden = true;
        if (returnMaterialsPicker) returnMaterialsPicker.hidden = false;
        if (headerHeading) headerHeading.hidden = false;
        if (headerFields) headerFields.hidden = false;
        activeType = null;
        const search = materialPickerPanel.querySelector('[data-material-search]');
        search.value = '';
        search.dispatchEvent(new Event('input', {bubbles:true}));
      }

      issueList.addEventListener('click', event => {
        const item = event.target.closest('.issue-select-item');
        if (item) selectIssue(item);
      });

      if (issueSearch) {
        issueSearch.addEventListener('input', () => {
          clearTimeout(issueSearchTimer);
          issueController?.abort();
          issueSearchTimer = setTimeout(() => { if (form.isConnected) loadIssues(issueSearch.value.trim()); }, 280);
        });
      }

      loadIssues();
    }
    // ─────────────────────────────────────────────────────────────────────────

    // Damaged-material condition warning on return forms
    if (returnWizard) {
      form.addEventListener('change', event => {
        if (!event.target.matches('[name$="[to_condition]"]')) return;
        const line = event.target.closest('[data-line]');
        if (!line) return;
        const warning = line.querySelector('[data-damaged-warning]');
        if (!warning) return;
        // Show when condition is NOT Good — the user has already chosen a damaged condition.
        // Hide when Good (the default) to keep the form clean.
        warning.hidden = event.target.value === 'GOOD';
      });
    }

    function previewIssue(line) {
      if (!issue || form.hasAttribute('data-edit-posted')) return;
      const field = line.querySelector('[name$="[quantity]"]');
      const defer = line.querySelector('[data-defer]')?.checked;
      const info = line.querySelector('[data-stock-info]');
      let preview = info.querySelector('[data-issue-preview]');
      if (!preview) {
        preview = document.createElement('div');
        preview.dataset.issuePreview = '';
        info.append(preview);
      }
      const qty = Number(field.value);
      const available = Number(line.dataset.available);
      const open = Number(line.dataset.remaining);
      const unit = line.querySelector(materialSelector).selectedOptions[0]?.dataset.unit || '';
      const rounded = n => (Math.round(n * 100) / 100) + ' ' + unit;
      const valid = qty > 0 && Number.isFinite(qty);
      const messages = [];
      if (defer) messages.push('This line will stay open on the request.');
      else {
        if (Number.isFinite(open)) messages.push(valid && qty <= open && qty <= available ? rounded(open - qty) + ' still needed' : rounded(open) + ' open on request');
        if (valid && qty > open) messages.push('Exceeds remaining approval');
        if (valid && qty > available && available > 0) messages.push('Issue up to ' + rounded(Math.min(available, Number.isFinite(open) ? open : available)));
        if (valid && Number.isFinite(available)) messages.push(qty > available ? 'Short by ' + rounded(qty - available) : rounded(available - qty) + ' after issue');
      }
      preview.classList.toggle('stock-level-low', !defer && (qty > available || qty > open));
      const description = messages.join(' · ');
      if (description !== preview.textContent) {
        preview.textContent = description;
        if (description) window.CelcoUI.motion(preview, 'quantity');
      }
    }

    function refreshStock(line) {
      stockRequests.get(line)?.abort();
      const picker = line.querySelector(materialSelector);
      const material = picker.value;
      const serialField = line.querySelector('textarea[name$="[serials]"]');
      if (serialField) {
        serialField.closest('.field').hidden = picker.selectedOptions[0]?.dataset.tracked === '0' && !serialField.value;
        window.CelcoOperations?.installScanner(serialField);
      }
      const info = line.querySelector('[data-stock-info]');
      const serialOptions = line.querySelector('[data-serial-options]');
      delete line.dataset.available;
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
        heading.textContent = issue || requisitionWarehouse ? 'Available for issue' : 'Stock in this condition';
        info.replaceChildren(heading);
        for (const row of available) {
          const balance = document.createElement('div');
          balance.textContent = [row.quantity + ' ' + row.unit, row.warehouse, row.stock_condition].join(' · ');
          info.append(balance);
        }
        if (!available.length) info.append(' · ' + ('0 ' + unit).trim());
        const balance = info.textContent;
        if (info.dataset.balance && info.dataset.balance !== balance) window.CelcoUI.motion(info, 'quantity');
        info.dataset.balance = balance;
        if (issue && warehouse) {
          line.dataset.available = available[0]?.quantity || '0';
          previewIssue(line);
        }
      }).catch(error => {
        if (!signal.aborted) info.textContent = 'Could not load available stock. ' + error.message;
      });

      if (serialOptions && !serialField?.closest('.field').hidden && form.dataset.transaction !== 'RECEIPT') {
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
      for (const button of line.querySelectorAll('.condition-btn')) {
        const active = button.dataset.conditionValue === button.closest('.condition-btn-group-field').querySelector('input').value;
        button.classList.toggle('active', active);
        button.setAttribute('aria-pressed', String(active));
      }
      if (item.remaining_qty != null) line.dataset.remaining = item.remaining_qty;
      restoreMaterial(line, item);
      if (materialWizard) {
        const destination = line.querySelector('[name$="[to_warehouse_id]"]');
        if (destination && form.elements.warehouse_id && !item.to_warehouse_id) destination.value = form.elements.warehouse_id.value;
        line.querySelector('legend').textContent = line.querySelector(materialSelector).selectedOptions[0].textContent;
      }
    });
    updateMaterialLineRemoveButtons();
    if (materialWizard) {
      filterMaterialChoices(true);
      if (prefill.length) showMaterialDetails();
      let searchTimer;
      let searchController;
      function cancelSearch() {
        clearTimeout(searchTimer);
        searchController?.abort();
        materialPickerPanel.removeAttribute('aria-busy');
      }
      function scanCode(input) {
        const code = input.value.trim().toLowerCase();
        if (!code) return;
        cancelSearch();
        materialMatches = null;
        filterMaterialChoices();
        const matches = choices.filter(choice => !choice.disabled && choice.dataset.code?.toLowerCase() === code);
        const scannedType = matches[0]?.dataset.supplyType;
        if (typeButtons.length && scannedType && scannedType !== activeType) {
          activeType = scannedType;
          filterMaterialChoices();
        }
        if (matches.length !== 1) {
          input.dispatchEvent(new Event('input', {bubbles:true}));
          materialCount.textContent = matches.length ? 'Several lines have this code. Choose the intended line.' : 'No exact eligible code. Check the search results.';
          input.select();
          return;
        }
        const choice = matches[0];
        const existing = choice.checked;
        choice.checked = true;
        input.value = '';
        updateMaterialCount();
        materialCount.textContent += ' ' + choice.dataset.code + (existing ? ' already selected.' : ' added.');
        const option = choice.closest('[data-material-option]');
        option.scrollIntoView({block:'nearest'});
        window.CelcoUI.motion(option, 'scan');
        choice.dispatchEvent(new Event('input', {bubbles:true}));
        input.focus({preventScroll:true});
      }
      materialPickerPanel.addEventListener('celco:scan', event => scanCode(event.target));
      materialPickerPanel.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.isComposing && event.target.matches('[data-material-search]')) {
          event.preventDefault();
          scanCode(event.target);
        }
      });
      materialPickerPanel.addEventListener('input', event => {
        if (!event.target.matches('[data-material-search]')) return;
        cancelSearch();
        if (event.isComposing) return;
        const query = event.target.value.trim();
        if (!query) {
          materialMatches = null;
          filterMaterialChoices();
          return;
        }
        const controller = new AbortController();
        searchController = controller;
        searchTimer = setTimeout(async () => {
          if (!form.isConnected) return;
          materialPickerPanel.setAttribute('aria-busy', 'true');
          try {
            const ids = await lookup({kind: 'material-choice', q: query}, controller.signal);
            if (controller.signal.aborted || !form.isConnected) return;
            materialMatches = new Set(ids.map(String));
            filterMaterialChoices();
            window.CelcoUI.motion(materialPickerPanel.querySelector('[data-material-choice-list]'));
          } catch (error) {
            if (!controller.signal.aborted && form.isConnected) materialCount.textContent = error.message;
          } finally {
            if (searchController === controller) materialPickerPanel.removeAttribute('aria-busy');
          }
        }, 250);
      });
      materialPickerPanel.addEventListener('change', event => {
        if (event.target.matches('[data-material-choice]')) {
          updateMaterialCount();
          window.CelcoUI.motion(event.target, 'select');
          window.CelcoUI.motion(materialCount);
        }
      });
      if (form.hasAttribute('data-request-linked') && addLineButton) addLineButton.hidden = true;
      form.addEventListener('keydown', event => {
        if (event.key === 'Enter' && event.target.matches('[data-material-search],[data-issue-search]')) event.preventDefault();
      });
      materialPickerPanel.querySelector('[data-material-proceed]').addEventListener('click', () => {
        const selected = choices.filter(input => input.checked);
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
          const destination = line.querySelector('[name$="[to_warehouse_id]"]');
          if (destination && form.elements.warehouse_id) destination.value = form.elements.warehouse_id.value;
          line.querySelector('legend').textContent = input.closest('[data-material-option]').querySelector('strong').textContent;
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
        window.CelcoUI.motion(materialPickerPanel);
        materialPickerPanel.querySelector('[data-material-search]').focus();
      });
      form.addEventListener('submit', event => {
        if (form.dataset.pendingSave) return;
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
        if (form.dataset.pendingSave) return;
        // Autofill can restore a material without firing its change event.
        lines.querySelectorAll('[data-line]').forEach(updateInstallationField);
        if (!form.reportValidity()) event.preventDefault();
      });
    }
    form.addEventListener('input', event => {
      if (event.target.matches('[name$="[quantity]"]')) previewIssue(event.target.closest('[data-line]'));
    });
    form.addEventListener('change', event => {
      if (!event.target.matches('[data-defer]')) return;
      const line = event.target.closest('[data-line]');
      for (const field of line.querySelectorAll('input:not([type=hidden],[data-defer]),textarea')) {
        field.disabled = event.target.checked;
      }
      previewIssue(line);
    });
    form.addEventListener('change', event => {
      if (event.target.matches('[name="source_warehouse_id"]')) {
        filterMaterialChoices(true);
        for (const line of lines.querySelectorAll('[data-line]')) {
          const sourceWarehouse = line.querySelector('[name$="[from_warehouse_id]"]');
          if (sourceWarehouse) sourceWarehouse.value = event.target.value;
          refreshStock(line);
        }
        return;
      }
      if (event.target.matches('[name="return_warehouse_id"]')) {
        lines.querySelectorAll('[name$="[to_warehouse_id]"]').forEach(field => { field.value = event.target.value; });
        lines.querySelectorAll('[data-line]').forEach(refreshStock);
        return;
      }
      if(event.target.matches('[name="warehouse_id"]')){
        lines.querySelectorAll('[name$="[to_warehouse_id]"]').forEach(field=>{field.value=event.target.value;});
        filterMaterialChoices(true);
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

  // Condition button group — click handler
  document.addEventListener('click', event => {
    const btn = event.target.closest('.condition-btn[data-condition-value]');
    if (!btn) return;
    const hidden = btn.closest('.condition-btn-group-field')?.querySelector('input[type=hidden]');
    if (!hidden) return;
    // Update sibling buttons
    const group = btn.closest('.condition-btn-group');
    group?.querySelectorAll('.condition-btn').forEach(b => {
      const active = b === btn;
      b.classList.toggle('active', active);
      b.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
    // Write value to hidden input and fire change so other listeners react
    hidden.value = btn.dataset.conditionValue;
    hidden.dispatchEvent(new Event('change', {bubbles: true}));
  });

  document.addEventListener('input', event => {
    if (event.target.matches('.field input,.field select,.field textarea')) clearFieldError(event.target);
  });
  document.addEventListener('change', event => {
    if (event.target.matches('.field input,.field select,.field textarea')) clearFieldError(event.target);
  });

  window.CelcoForms = Object.freeze({init, markError});
  init();
  const firstInvalid = document.querySelector('[aria-invalid="true"]');
  if (firstInvalid) {
    firstInvalid.focus({preventScroll: true});
    firstInvalid.scrollIntoView({block: 'center'});
  }
})();
