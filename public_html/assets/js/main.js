document.addEventListener('DOMContentLoaded', () => {
  const isApplicationPage = document.body.classList.contains('admin-layout')
    || document.body.classList.contains('accounting-reference-layout');

  // Ordinary fields have a label, so example text in them only gets in the
  // way. A search box keeps its hint: it says what can be searched.
  if (isApplicationPage) {
    document.querySelectorAll('input[placeholder], textarea[placeholder]').forEach((field) => {
      if (field.closest('.chat-app') || field.matches('[type="search"], [name="q"], [name="search"]')) { return; }
      field.removeAttribute('placeholder');
    });
  }

  // A plain scroll box with a table in it is a list like any other.
  if (isApplicationPage) {
    document.querySelectorAll('div[style*="overflow-x"] > table').forEach((table) => {
      table.parentElement.classList.add('plain-tablewrap');
    });
  }

  const tableWrappers = document.querySelectorAll(
    '.mbw-tablewrap, .rc-table-scroll, .table-responsive, .reference-table-wrap, .inv-item-grid-scroll, .plain-tablewrap, .att-scroll'
  );

  tableWrappers.forEach((wrapper, tableIndex) => {
    const table = wrapper.querySelector('table');
    if (!table || table.matches('.frm-entries, .vch-table, .jw-lines')) {
      return;
    }

    // Long words wrap inside their column, so they never push the amounts off
    // the screen. Figures, dates and buttons stay on one line.
    table.querySelectorAll('tbody td').forEach((cell) => {
      const text = cell.textContent.replace(/\s+/g, ' ').trim();
      if (text.length > 22 && /[a-z]{3}/i.test(text) && !cell.querySelector('button, form, input, select, .button, .actions, .row-menu')) {
        cell.classList.add('cell-wrap');
      }
    });
    table.classList.add('fit-list');
    // When the columns do not all fit, the buttons stay in view on the right
    // and the rest slides under them.
    const rows = Array.from(table.querySelectorAll('tbody > tr')).filter((row) => row.children.length > 1);
    if (rows.length && !table.querySelector('.modal-overlay, td details:not(.row-menu)')
      && rows.some((row) => row.lastElementChild.querySelector('button, .button, .row-menu'))) {
      const keepActions = () => table.classList.toggle('has-fixed-actions', wrapper.scrollWidth > wrapper.clientWidth + 4);
      window.setTimeout(keepActions, 0);
      window.addEventListener('resize', keepActions);
    }
    table.classList.toggle('dense-list', table.querySelectorAll('thead tr:last-child th').length >= 7);

    // A table you type into stays a table. A small form inside one row, or a
    // window opened from it, does not make it one.
    const typedInto = Array.from(table.querySelectorAll('tbody select, tbody textarea, tbody input:not([type="checkbox"]):not([type="radio"]):not([type="hidden"])')).some((control) => {
      const form = control.closest('form');
      return !(form && table.contains(form)) && !control.hasAttribute('form') && !control.closest('dialog, .modal-overlay');
    });
    if (typedInto || table.querySelector('tbody td[rowspan]')) {
      return;
    }

    const headingCells = Array.from(table.querySelectorAll('thead tr:last-child th'));
    if (headingCells.length === 0) {
      return;
    }

    const headings = headingCells.map((heading) => heading.textContent.replace(/\s+/g, ' ').trim());
    const recordIndex = headings.findIndex((heading) => /^(#|sn|no\.?|record|voucher|code|item code)$/i.test(heading));
    const statusIndex = headings.findIndex((heading) => /^(status|state)$/i.test(heading));

    table.querySelectorAll('tbody tr, tfoot tr').forEach((row) => {
      // A report writes its own labels: its headings can span two rows.
      if (row.querySelector('[data-label]') !== null) {
        return;
      }
      let columnIndex = 0;
      Array.from(row.children).forEach((cell) => {
        const span = cell.colSpan || 1;
        if (span === 1) {
          cell.dataset.label = headings[columnIndex] || '';
          if (row.parentElement.tagName === 'TBODY') {
            if (columnIndex === (recordIndex >= 0 ? recordIndex : 0)) {
              cell.dataset.cardTitle = '';
            }
            if (columnIndex === statusIndex && !cell.querySelector('form, select')) {
              cell.dataset.statusCell = '';
            }
          }
        }
        columnIndex += span;
      });
    });
    table.classList.add('responsive-list');

    if (headingCells.length <= 8) {
      return;
    }

    table.classList.add('wide-list');
    if (wrapper.classList.contains('plain-tablewrap')) {
      return;
    }
    const secondaryIndexes = headings
      .map((heading, index) => index)
      .filter((index) => index > 5 && index !== statusIndex && index !== headings.length - 1);

    // A total that spans several columns has to shrink with the ones hidden
    // beneath it, or its figures slide under the wrong headings.
    const spanningCells = [];
    table.querySelectorAll('tr').forEach((row) => {
      let columnIndex = 0;
      Array.from(row.children).forEach((cell) => {
        const span = cell.colSpan || 1;
        const hidden = secondaryIndexes.filter((index) => index >= columnIndex && index < columnIndex + span).length;
        if (hidden === span) {
          cell.dataset.secondaryColumn = '';
        } else if (hidden > 0) {
          spanningCells.push({ cell, span, hidden });
        }
        columnIndex += span;
      });
    });

    const pageKey = window.location.pathname.replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '') || 'page';
    // A report shows every column until somebody asks for fewer: a stock
    // ledger without its balance is not a stock ledger. Lists start short.
    const usualMode = document.body.classList.contains('reports-center-page') || table.dataset.columns === 'all' ? 'all' : 'main';
    const storageKey = `column-choice:${pageKey}:${tableIndex}`;
    let columnMode = usualMode;
    try {
      columnMode = localStorage.getItem(storageKey) || usualMode;
    } catch (error) {
      columnMode = usualMode;
    }

    const control = document.createElement('div');
    control.className = 'column-view-control no-print';
    control.setAttribute('aria-label', 'Columns');
    control.innerHTML = '<span>Columns:</span><button type="button" class="button secondary" data-column-mode="main">Main</button><span>/</span><button type="button" class="button secondary" data-column-mode="all">All</button>';
    wrapper.before(control);

    const applyColumnMode = (mode) => {
      columnMode = mode === 'all' ? 'all' : 'main';
      table.classList.toggle('is-main-columns', columnMode === 'main');
      spanningCells.forEach(({ cell, span, hidden }) => { cell.colSpan = columnMode === 'main' ? span - hidden : span; });
      control.querySelectorAll('[data-column-mode]').forEach((button) => {
        button.setAttribute('aria-pressed', button.dataset.columnMode === columnMode ? 'true' : 'false');
      });
    };

    control.addEventListener('click', (event) => {
      const button = event.target.closest('[data-column-mode]');
      if (button) {
        applyColumnMode(button.dataset.columnMode);
        try {
          localStorage.setItem(storageKey, columnMode);
        } catch (error) {
          // Storage can be unavailable in private browsing.
        }
      }
    });
    applyColumnMode(columnMode);
    // Paper always gets every column; the screen gets its choice back after.
    let screenMode = columnMode;
    window.addEventListener('beforeprint', () => { screenMode = columnMode; applyColumnMode('all'); });
    window.addEventListener('afterprint', () => { applyColumnMode(screenMode); });
  });

  // Voucher lines carry their heading with them, for the stacked phone layout.
  document.querySelectorAll('.vch-grid table.frm-entries').forEach((table) => {
    const names = Array.from(table.querySelectorAll('thead th')).map((heading) => heading.textContent.replace('*', '').replace(/\s+/g, ' ').trim());
    const body = table.tBodies[0];
    if (!body) {
      return;
    }
    const label = () => Array.from(body.rows).forEach((row) => {
      Array.from(row.cells).forEach((cell, index) => { cell.dataset.label = names[index] || ''; });
    });
    label();
    new MutationObserver(label).observe(body, { childList: true });
  });

  const year = document.querySelector('[data-year]');
  if (year) {
    year.textContent = new Date().getFullYear();
  }

  const openButtons = document.querySelectorAll('[data-modal-open]');
  const closeButtons = document.querySelectorAll('[data-modal-close]');

  openButtons.forEach((button) => {
    button.addEventListener('click', () => {
      const modalId = button.getAttribute('data-modal-open');
      if (!modalId) {
        return;
      }

      const modal = document.querySelector(`[data-modal="${modalId}"]`);
      if (!modal) {
        return;
      }

      modal.classList.add('is-open');
    });
  });

  closeButtons.forEach((button) => {
    button.addEventListener('click', () => {
      const modalId = button.getAttribute('data-modal-close');
      if (!modalId) {
        return;
      }

      const modal = document.querySelector(`[data-modal="${modalId}"]`);
      if (!modal) {
        return;
      }

      modal.classList.remove('is-open');
    });
  });

  document.querySelectorAll('.modal-overlay').forEach((modal) => {
    modal.addEventListener('click', (event) => {
      if (event.target === modal) {
        modal.classList.remove('is-open');
      }
    });
  });

  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') {
      return;
    }

    document.querySelectorAll('.modal-overlay.is-open').forEach((modal) => {
      modal.classList.remove('is-open');
    });
  });

  const contactsFilterForm = document.getElementById('contacts-filter-form');
  const contactsApplyButton = document.getElementById('contacts-apply-button');
  if (contactsFilterForm && contactsApplyButton) {
    contactsFilterForm.addEventListener('submit', () => {
      contactsApplyButton.textContent = 'Loading...';
      contactsApplyButton.setAttribute('disabled', 'disabled');
    });
  }

  const contactCreateForm = document.getElementById('contact-create-form');
  const contactCreateSubmit = document.getElementById('contact-create-submit');
  const fileInputs = document.querySelectorAll('input[type="file"][name="attachment"]');
  const allowedExtensions = ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'txt', 'doc', 'docx'];
  const maxSizeBytes = 5 * 1024 * 1024;

  const ensureFieldError = (field, message) => {
    let error = field.parentElement?.querySelector('.field-error');
    if (!error) {
      error = document.createElement('p');
      error.className = 'field-error';
      field.parentElement?.appendChild(error);
    }
    error.textContent = message;
    field.classList.add('is-invalid');
  };

  const clearFieldError = (field) => {
    field.classList.remove('is-invalid');
    const error = field.parentElement?.querySelector('.field-error');
    if (error) {
      error.remove();
    }
  };

  const validateEmailInput = (input) => {
    const value = (input.value || '').trim();
    if (!value) {
      ensureFieldError(input, 'Email is required.');
      return false;
    }

    const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
    if (!emailRegex.test(value)) {
      ensureFieldError(input, 'Enter a valid email address.');
      return false;
    }

    clearFieldError(input);
    return true;
  };

  const validateRequiredInput = (input, message) => {
    if (!(input.value || '').trim()) {
      ensureFieldError(input, message);
      return false;
    }

    clearFieldError(input);
    return true;
  };

  fileInputs.forEach((input) => {
    input.addEventListener('change', () => {
      clearFieldError(input);
      const file = input.files && input.files[0] ? input.files[0] : null;
      if (!file) {
        return;
      }

      const extension = (file.name.split('.').pop() || '').toLowerCase();
      if (!allowedExtensions.includes(extension)) {
        ensureFieldError(input, 'Unsupported file type.');
        input.value = '';
        return;
      }

      if (file.size > maxSizeBytes) {
        ensureFieldError(input, 'File must be 5 MB or smaller.');
        input.value = '';
      }
    });
  });

  document.querySelectorAll('form[enctype="multipart/form-data"]').forEach((form) => {
    form.addEventListener('submit', (event) => {
      let isValid = true;

      const nameInput = form.querySelector('input[name="name"]');
      if (nameInput && !validateRequiredInput(nameInput, 'Name is required.')) {
        isValid = false;
      }

      const emailInput = form.querySelector('input[name="email"]');
      if (emailInput && !validateEmailInput(emailInput)) {
        isValid = false;
      }

      const subjectInput = form.querySelector('input[name="subject"]');
      if (subjectInput && !validateRequiredInput(subjectInput, 'Subject is required.')) {
        isValid = false;
      }

      const messageInput = form.querySelector('textarea[name="message"]');
      if (messageInput && !validateRequiredInput(messageInput, 'Message is required.')) {
        isValid = false;
      }

      const fileInput = form.querySelector('input[type="file"][name="attachment"]');
      if (fileInput && fileInput.files && fileInput.files[0]) {
        const file = fileInput.files[0];
        const extension = (file.name.split('.').pop() || '').toLowerCase();
        if (!allowedExtensions.includes(extension)) {
          ensureFieldError(fileInput, 'Unsupported file type.');
          isValid = false;
        }
        if (file.size > maxSizeBytes) {
          ensureFieldError(fileInput, 'File must be 5 MB or smaller.');
          isValid = false;
        }
      }

      if (!isValid) {
        event.preventDefault();
      }
    });
  });

  if (contactCreateForm && contactCreateSubmit) {
    contactCreateForm.addEventListener('submit', () => {
      contactCreateSubmit.textContent = 'Saving...';
      contactCreateSubmit.setAttribute('disabled', 'disabled');
    });
  }

  const usersFilterForm = document.getElementById('users-filter-form');
  const usersApplyButton = document.getElementById('users-apply-button');
  if (usersFilterForm && usersApplyButton) {
    usersFilterForm.addEventListener('submit', () => {
      usersApplyButton.textContent = 'Loading...';
      usersApplyButton.setAttribute('disabled', 'disabled');
    });
  }

  const userCreateForm = document.getElementById('user-create-form');
  const userCreateSubmit = document.getElementById('user-create-submit');
  const userEditForm = document.getElementById('user-edit-form');
  const userEditSubmit = document.getElementById('user-edit-submit');

  const validateUserForm = (form) => {
    let isValid = true;

    const nameInput = form.querySelector('input[name="name"]');
    if (nameInput && !validateRequiredInput(nameInput, 'Name is required.')) {
      isValid = false;
    }

    const emailInput = form.querySelector('input[name="email"]');
    if (emailInput && !validateEmailInput(emailInput)) {
      isValid = false;
    }

    const passwordInput = form.querySelector('input[name="password"]');
    if (passwordInput && (passwordInput.value || '').trim() !== '' && passwordInput.value.length < 8) {
      ensureFieldError(passwordInput, 'Password must be at least 8 characters.');
      isValid = false;
    }
    if (passwordInput && (passwordInput.value || '').trim() === '') {
      clearFieldError(passwordInput);
    }

    return isValid;
  };

  if (userCreateForm && userCreateSubmit) {
    userCreateForm.addEventListener('submit', (event) => {
      if (!validateUserForm(userCreateForm)) {
        event.preventDefault();
        return;
      }

      userCreateSubmit.textContent = 'Saving...';
      userCreateSubmit.setAttribute('disabled', 'disabled');
    });
  }

  if (userEditForm && userEditSubmit) {
    userEditForm.addEventListener('submit', (event) => {
      if (!validateUserForm(userEditForm)) {
        event.preventDefault();
        return;
      }

      userEditSubmit.textContent = 'Saving...';
      userEditSubmit.setAttribute('disabled', 'disabled');
    });
  }

  const portalCompanySelect = document.getElementById('portal-company');
  const portalFiscalYearSelect = document.getElementById('portal-fiscal-year');
  if (portalCompanySelect && portalFiscalYearSelect && window.portalFiscalYears) {
    portalCompanySelect.addEventListener('change', () => {
      const selectedCompanyId = portalCompanySelect.value;
      const fiscalYears = window.portalFiscalYears[selectedCompanyId] || [];

      while (portalFiscalYearSelect.firstChild) {
        portalFiscalYearSelect.removeChild(portalFiscalYearSelect.firstChild);
      }

      const placeholder = document.createElement('option');
      placeholder.value = '';
      placeholder.textContent = 'Select fiscal year';
      portalFiscalYearSelect.appendChild(placeholder);

      fiscalYears.forEach((fy) => {
        const option = document.createElement('option');
        option.value = String(fy.id);
        option.textContent = `${fy.label} (${fy.start_date} to ${fy.end_date})`;
        portalFiscalYearSelect.appendChild(option);
      });
    });
  }

  const voucherTypeSelect = document.getElementById('voucher_type_select');
  if (voucherTypeSelect && window.voucherLedgerData) {
    const rebuildLedgerOptions = (rowEl) => {
      const ledgerSelect = rowEl.querySelector('.voucher-ledger-select');
      const entryTypeSelect = rowEl.querySelector('.voucher-entrytype-select');
      if (!ledgerSelect) {
        return;
      }
      const voucherType = voucherTypeSelect.value;
      const entryType = entryTypeSelect ? entryTypeSelect.value : '';
      const restrictToCashBank =
        voucherType === 'contra' ||
        (voucherType === 'payment' && entryType === 'credit') ||
        (voucherType === 'receipt' && entryType === 'debit');
      const defaultMasterKey =
        voucherType === 'sales' && entryType === 'credit' ? 'direct_income' :
        voucherType === 'purchase' && entryType === 'debit' ? 'direct_expense' : null;

      const previousValue = ledgerSelect.value;
      ledgerSelect.innerHTML = '';
      const placeholder = document.createElement('option');
      placeholder.value = '';
      placeholder.textContent = 'Select ledger';
      ledgerSelect.appendChild(placeholder);

      const pool = restrictToCashBank
        ? window.voucherLedgerData.filter((l) => l.is_cash_or_bank)
        : window.voucherLedgerData;

      if (defaultMasterKey && !restrictToCashBank) {
        const suggested = pool.filter((l) => l.master_key === defaultMasterKey);
        if (suggested.length) {
          const grp = document.createElement('optgroup');
          grp.label = 'Suggested';
          suggested.forEach((l) => grp.appendChild(new Option(l.label, l.id)));
          ledgerSelect.appendChild(grp);
        }
      }

      pool.forEach((l) => ledgerSelect.appendChild(new Option(l.label, l.id)));

      if (pool.some((l) => String(l.id) === previousValue)) {
        ledgerSelect.value = previousValue;
      }
    };

    const allRows = () => document.querySelectorAll('.voucher-entry-row');
    const rebuildAll = () => allRows().forEach(rebuildLedgerOptions);

    voucherTypeSelect.addEventListener('change', rebuildAll);
    allRows().forEach((rowEl) => {
      const entryTypeSelect = rowEl.querySelector('.voucher-entrytype-select');
      if (entryTypeSelect) {
        entryTypeSelect.addEventListener('change', () => rebuildLedgerOptions(rowEl));
      }
    });
    rebuildAll();
  }

  // Creation forms are always visible now (modern fields, no Open form).
  if (document.body.classList.contains('admin-layout')) {
    document.querySelectorAll('details.feature-disclosure').forEach((disclosure) => {
      disclosure.setAttribute('open', '');
    });
  }

  // Collapsing the whole sidebar down to an icon rail.
  //
  // The initial class is set by an inline script in the header partial, before
  // first paint; everything from here on is the toggling. The rail hides the
  // labels with CSS, so the labels move to title attributes — hovering an icon
  // is then the only way left to read what it is.
  const sidebarStorageKey = 'mbwSidebarCollapsed';
  const sidebarToggles = Array.from(document.querySelectorAll('[data-sidebar-toggle]'));

  const setSidebarCollapsed = (collapsed) => {
    document.body.classList.toggle('sidebar-collapsed', collapsed);
    const action = collapsed ? 'Expand sidebar' : 'Collapse sidebar';
    sidebarToggles.forEach((button) => {
      button.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
      button.setAttribute('aria-label', action);
      button.setAttribute('title', action + ' (Ctrl + B)');
      const label = button.querySelector('.admin-sidebar-toggle-label');
      if (label) { label.textContent = collapsed ? 'Show sidebar' : 'Collapse sidebar'; }
    });
    try {
      // NOT REMEMBERED ON A PHONE. Under 900px this class drives a drawer, and
      // opening or shutting a drawer is a thing you do once, not a preference.
      // Persisting it wrote the phone's last tap into the same key the desktop
      // rail restores from — so a night spent on the phone came back as a
      // collapsed rail on the monitor next morning, with nothing to explain it.
      if (!(window.matchMedia && window.matchMedia('(max-width: 900px)').matches)) {
        localStorage.setItem(sidebarStorageKey, collapsed ? '1' : '0');
      }
    } catch (error) {
      // Private browsing denies storage; the rail still works this session.
    }
  };

  if (sidebarToggles.length) {
    document.querySelectorAll('.admin-nav a').forEach((link) => {
      // Only supply a tooltip where there is none already, and only from the
      // link's own text — an empty title on an icon is worse than no title.
      const label = link.textContent.trim();
      if (label !== '' && !link.hasAttribute('title')) {
        link.setAttribute('title', label);
      }
    });

    // Re-announce whatever the inline script restored, so the button's label
    // and aria-expanded match the state it is actually in.
    setSidebarCollapsed(document.body.classList.contains('sidebar-collapsed'));

    sidebarToggles.forEach((button) => {
      button.addEventListener('click', () => {
        setSidebarCollapsed(!document.body.classList.contains('sidebar-collapsed'));
      });
    });

    document.addEventListener('keydown', (event) => {
      if (!event.ctrlKey || event.altKey || event.metaKey || event.shiftKey) { return; }
      if (event.key !== 'b' && event.key !== 'B') { return; }
      // Never steal the key from somebody who is typing.
      if (event.target.closest('input, textarea, select, [contenteditable="true"]')) { return; }
      event.preventDefault();
      setSidebarCollapsed(!document.body.classList.contains('sidebar-collapsed'));
    });

    // ---- the phone drawer -------------------------------------------------
    // Under 900px the sidebar is a drawer OVER the page, not a column beside
    // it. Everything below is about getting out of it again: on a desktop the
    // sidebar has nothing on top of it, so none of this was ever needed.
    const isDrawer = () => window.matchMedia('(max-width: 900px)').matches;

    // Tapping the page behind it. The scrim is .admin-shell::before, a
    // pseudo-element, so it cannot carry a listener of its own — but it covers
    // everything except the drawer, so a press that lands outside the sidebar
    // while the drawer is open WAS a press on the scrim.
    document.addEventListener('click', (event) => {
      if (!isDrawer() || document.body.classList.contains('sidebar-collapsed')) { return; }
      if (event.target.closest('.admin-sidebar') || event.target.closest('[data-sidebar-toggle]')) { return; }
      setSidebarCollapsed(true);
    });

    // Escape, for a keyboard on a narrow window.
    document.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape' || !isDrawer()) { return; }
      if (!document.body.classList.contains('sidebar-collapsed')) {
        setSidebarCollapsed(true);
      }
    });

    // Following a link. The next page starts shut anyway — sidebar_boot.php
    // sees to that — but leaving it open until then means the drawer sits over
    // the page for the whole load, which reads as the tap not having worked.
    document.querySelectorAll('.admin-nav a[href]').forEach((link) => {
      link.addEventListener('click', () => {
        if (isDrawer()) { setSidebarCollapsed(true); }
      });
    });

    // Rotating a phone, or dragging a desktop window narrow, must not carry an
    // open drawer across the boundary: above 900px that same state is an
    // ordinary sidebar, below it a panel covering the screen.
    let wasDrawer = isDrawer();
    window.addEventListener('resize', () => {
      const nowDrawer = isDrawer();
      if (nowDrawer !== wasDrawer) {
        wasDrawer = nowDrawer;
        if (nowDrawer) { setSidebarCollapsed(true); }
      }
    });
  }

  // Sidebar collapsible groups, one open at a time.
  //
  // They used to toggle independently, so every group a user ever opened stayed
  // open and the sidebar grew until the item they wanted was below the fold.
  // Opening one now closes the rest.
  //
  // Only TOP-LEVEL groups take part: a group nested inside another belongs to
  // it, and closing its own ancestor when it opens would shut the child too.
  const navParents = Array.from(document.querySelectorAll('[data-nav-parent]')).filter(
    (parent) => !parent.parentElement || !parent.parentElement.closest('[data-nav-parent]')
  );

  const navStorageKey = (parent) => 'mbwNavOpen:' + parent.getAttribute('data-nav-parent');

  const setNavOpen = (parent, open) => {
    parent.classList.toggle('is-open', open);
    const toggle = parent.querySelector('[data-nav-toggle]');
    if (toggle) {
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    try {
      localStorage.setItem(navStorageKey(parent), open ? '1' : '0');
    } catch (error) {
      // Private browsing denies storage; the accordion still works, it just
      // will not be remembered.
    }
  };

  const openOnlyNav = (chosen) => {
    navParents.forEach((parent) => setNavOpen(parent, parent === chosen));
  };

  // Groups nested inside another group -- Jewellery and Hospitality inside
  // Client Accounting, and the five subject groups inside Jewellery. They
  // accordion against their OWN siblings, not against the top level, so opening
  // Workshop closes Trade and leaves Client Accounting exactly where it was.
  const nestedNavParents = Array.from(document.querySelectorAll('[data-nav-parent]')).filter(
    (parent) => parent.parentElement && parent.parentElement.closest('[data-nav-parent]')
  );
  const navSiblings = (parent) =>
    nestedNavParents.filter(
      (other) => other !== parent && other.parentElement === parent.parentElement
    );

  const navRemembered = (parent) => {
    try {
      return localStorage.getItem(navStorageKey(parent)) === '1';
    } catch (error) {
      return false;
    }
  };

  if (navParents.length) {
    // Which one to start with, in order of how much it is worth: the group
    // holding the page actually being looked at, then whatever the server
    // marked open, then whatever was open on the last visit.
    const initialNav = navParents.find((parent) => parent.querySelector('.mbw-subnav a.is-active'))
      || navParents.find((parent) => parent.classList.contains('is-open'))
      || navParents.find(navRemembered)
      || null;
    openOnlyNav(initialNav);

    navParents.forEach((parent) => {
      const toggle = parent.querySelector(':scope > [data-nav-toggle]');
      if (!toggle) {
        return;
      }
      toggle.addEventListener('click', (event) => {
        event.preventDefault();
        // On the collapsed rail the submenu has nowhere to appear, so pressing
        // a group would look like a dead click. Open the sidebar and the group
        // together instead.
        if (document.body.classList.contains('sidebar-collapsed')) {
          setSidebarCollapsed(false);
          openOnlyNav(parent);
          return;
        }
        if (parent.classList.contains('is-open')) {
          setNavOpen(parent, false);
        } else {
          openOnlyNav(parent);
        }
      });
    });

    // A nested group opens and closes on its own, closing only its siblings.
    // Without this its toggle was a dead link: the top-level handler skips
    // nested parents deliberately, and nothing else was listening.
    nestedNavParents.forEach((parent) => {
      const toggle = parent.querySelector(':scope > [data-nav-toggle]');
      if (!toggle) {
        return;
      }
      toggle.addEventListener('click', (event) => {
        event.preventDefault();
        event.stopPropagation();
        if (document.body.classList.contains('sidebar-collapsed')) {
          setSidebarCollapsed(false);
        }
        const open = !parent.classList.contains('is-open');
        navSiblings(parent).forEach((sibling) => setNavOpen(sibling, false));
        setNavOpen(parent, open);
      });
    });
  }

  // Select one destination; expandable headings are never active pages.
  document.querySelectorAll('.admin-nav, .site-header .nav').forEach((nav) => {
    const links = Array.from(nav.querySelectorAll('a'));
    const serverActive = links.filter(link => link.classList.contains('is-active'));
    links.forEach(link => {
      link.classList.remove('is-active');
      link.removeAttribute('aria-current');
    });
    if (document.body.dataset.navNeutral === 'true') return;
    const current = new URL(window.location.href);
    const destinations = links.filter(link => {
      const href = (link.getAttribute('href') || '').trim();
      return href && !href.startsWith('#') && !link.hasAttribute('data-nav-toggle');
    });
    const matches = destinations.map(link => {
      let target;
      try { target = new URL(link.href, current); } catch { return null; }
      if (target.origin !== current.origin || target.pathname !== current.pathname || target.hash) return null;
      for (const [key, value] of target.searchParams) {
        const actual = current.searchParams.get(key) ?? (key === 'tab' ? 'sales' : null);
        if (value !== actual) return null;
      }
      return { link, score: Array.from(target.searchParams).length };
    }).filter(Boolean).sort((a, b) => b.score - a.score);
    const selected = matches[0]?.link || destinations.find(link => serverActive.includes(link));
    if (selected) {
      selected.classList.add('is-active');
      selected.setAttribute('aria-current', 'page');
      // A long menu scrolls by itself: bring the page you are on into view.
      const box = nav.getBoundingClientRect();
      const at = selected.getBoundingClientRect();
      const foot = nav.querySelector('.admin-nav-foot');
      const low = box.bottom - (foot ? foot.offsetHeight : 0);
      if (at.height && at.bottom > low && !(foot && foot.contains(selected))) { nav.scrollTop += at.bottom - low + 40; }
    }
  });
});

document.addEventListener('DOMContentLoaded', () => {
  const isMobileView = () => window.matchMedia('(max-width: 992px)').matches;

  const closeAllDropdowns = (except) => {
    document.querySelectorAll('.has-dropdown[data-open]').forEach((item) => {
      if (item !== except) {
        item.removeAttribute('data-open');
        const toggle = item.querySelector('.dropdown-toggle');
        if (toggle) {
          toggle.setAttribute('aria-expanded', 'false');
        }
      }
    });
  };

  document.querySelectorAll('.has-dropdown > .dropdown-toggle').forEach((toggle) => {
    toggle.addEventListener('click', (event) => {
      event.preventDefault();
      const item = toggle.closest('.has-dropdown');
      const isOpen = item.hasAttribute('data-open');
      closeAllDropdowns(item);
      if (isOpen) {
        item.removeAttribute('data-open');
        toggle.setAttribute('aria-expanded', 'false');
      } else {
        item.setAttribute('data-open', '');
        toggle.setAttribute('aria-expanded', 'true');
      }
    });
  });

  document.addEventListener('click', (event) => {
    if (!event.target.closest('.has-dropdown')) {
      closeAllDropdowns();
    }
  });

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      closeAllDropdowns();
      // :focus-within keeps the panel visible, so release focus too.
      if (document.activeElement && document.activeElement.closest('.has-dropdown')) {
        document.activeElement.blur();
      }
      const nav = document.querySelector('[data-main-nav].is-open');
      if (nav) {
        closeMobileNav();
      }
    }
  });

  const mainNav = document.querySelector('[data-main-nav]');
  const openButton = document.querySelector('[data-mobile-menu-open]');
  const overlay = document.querySelector('[data-mobile-menu-overlay]');

  const closeMobileNav = () => {
    if (!mainNav) {
      return;
    }
    mainNav.classList.remove('is-open');
    document.body.classList.remove('mobile-nav-locked');
    if (overlay) {
      overlay.hidden = true;
    }
    if (openButton) {
      openButton.setAttribute('aria-expanded', 'false');
    }
  };

  if (mainNav && openButton) {
    openButton.addEventListener('click', () => {
      mainNav.classList.add('is-open');
      document.body.classList.add('mobile-nav-locked');
      if (overlay) {
        overlay.hidden = false;
      }
      openButton.setAttribute('aria-expanded', 'true');
    });

    document.querySelectorAll('[data-mobile-menu-close]').forEach((btn) => {
      btn.addEventListener('click', closeMobileNav);
    });

    if (overlay) {
      overlay.addEventListener('click', closeMobileNav);
    }

    mainNav.querySelectorAll('a').forEach((link) => {
      link.addEventListener('click', () => {
        if (isMobileView()) {
          closeMobileNav();
        }
      });
    });
  }

  const siteHeader = document.querySelector('[data-site-header]');
  if (siteHeader) {
    const onScroll = () => {
      siteHeader.classList.toggle('is-scrolled', window.scrollY > 12);
    };
    window.addEventListener('scroll', onScroll, { passive: true });
    onScroll();
  }

  // --- Toast notifications -------------------------------------------------
  // Server-rendered flash notices slide in as toasts instead of pushing the
  // page down. Errors stay longer; both can be dismissed. Only one-shot flash
  // messages (tagged .flash-notice by the header partials) float; contextual
  // in-page notices stay where the page rendered them.
  const flashNotices = document.querySelectorAll('.notice.flash-notice');
  if (flashNotices.length) {
    const toastRoot = document.createElement('div');
    toastRoot.id = 'toast-root';
    document.body.appendChild(toastRoot);
    flashNotices.forEach((notice) => {
      const holder = notice.parentElement;
      notice.classList.add('toast');
      const close = document.createElement('button');
      close.type = 'button';
      close.className = 'toast-close';
      close.setAttribute('aria-label', 'Dismiss');
      close.innerHTML = '&times;';
      notice.appendChild(close);
      toastRoot.appendChild(notice);
      if (holder && holder.classList.contains('container') && holder.children.length === 0) {
        holder.remove();
      }
      const dismiss = () => {
        notice.classList.add('toast-out');
        window.setTimeout(() => notice.remove(), 300);
      };
      const ttl = notice.classList.contains('error') ? 9000 : 5500;
      const timer = window.setTimeout(dismiss, ttl);
      close.addEventListener('click', () => { window.clearTimeout(timer); dismiss(); });
    });
  }

  // --- Confirmation for destructive actions --------------------------------
  document.addEventListener('submit', (event) => {
    const form = event.target.closest('form[data-confirm]');
    if (form && !window.confirm(form.getAttribute('data-confirm') || 'Are you sure?')) {
      event.preventDefault();
    }
  }, true);
  document.addEventListener('click', (event) => {
    const link = event.target.closest('a[data-confirm]');
    if (link && !window.confirm(link.getAttribute('data-confirm') || 'Are you sure?')) {
      event.preventDefault();
    }
  });

  // --- Friendly empty states ------------------------------------------------
  document.querySelectorAll('td[colspan]').forEach((cell) => {
    const text = cell.textContent.trim();
    if (/^(no |none |nothing |start typing|not available)/i.test(text)) {
      cell.classList.add('empty-cell');
    }
  });

  // --- Password strength meter ----------------------------------------------
  document.querySelectorAll('input[type="password"][data-strength]').forEach((input) => {
    const meter = document.createElement('div');
    meter.className = 'pw-meter';
    meter.innerHTML = '<span class="pw-meter-track"><span class="pw-meter-bar"></span></span><small class="pw-meter-label"></small>';
    input.insertAdjacentElement('afterend', meter);
    const bar = meter.querySelector('.pw-meter-bar');
    const label = meter.querySelector('.pw-meter-label');
    input.addEventListener('input', () => {
      const value = input.value;
      let score = 0;
      if (value.length >= 8) score++;
      if (value.length >= 12) score++;
      if (/[a-z]/.test(value) && /[A-Z]/.test(value)) score++;
      if (/\d/.test(value)) score++;
      if (/[^A-Za-z0-9]/.test(value)) score++;
      const levels = [
        ['', ''],
        ['is-weak', 'Weak password'],
        ['is-weak', 'Weak password'],
        ['is-fair', 'Fair password'],
        ['is-good', 'Good password'],
        ['is-strong', 'Strong password'],
      ];
      meter.className = 'pw-meter ' + (value ? levels[score][0] : '');
      bar.style.width = (score * 20) + '%';
      label.textContent = value ? levels[score][1] : '';
    });
  });

  // --- Password confirmation match -------------------------------------------
  // Pair inside one form: [data-confirm-source] = the password being set,
  // [data-confirm-target] = the repeat field. Blocks submit until they match.
  document.querySelectorAll('input[type="password"][data-confirm-target]').forEach((confirm) => {
    const form = confirm.closest('form');
    const source = form ? form.querySelector('input[type="password"][data-confirm-source]') : null;
    if (!source) return;
    const validate = () => {
      confirm.setCustomValidity(confirm.value && confirm.value !== source.value ? 'Passwords do not match.' : '');
    };
    confirm.addEventListener('input', validate);
    source.addEventListener('input', validate);
  });
});

// ---------------------------------------------------------------------------
// "+ Add new…" at the end of every master-data dropdown
// ---------------------------------------------------------------------------
//
// A clerk halfway through a bill discovers the customer is not on the list, or
// the purity they need was never set up. Without this the only way out is to
// abandon the document, go and create the record, and start again.
//
// One option is appended to the END of each list — the end, so it is never
// picked by accident when someone is arrowing through — and choosing it opens
// the master screen in a NEW TAB and puts the dropdown back where it was.
// Nothing typed on the page is lost, which is the whole point.
//
// WHERE IT APPEARS is deliberately narrow:
//   - data-entry forms only. A GET form is a filter, and "add new" in a filter
//     is meaningless.
//   - never inside the filter bar, and never on a report page. The user asked
//     for exactly this exclusion, and it is also just correct: those lists are
//     for narrowing what you are looking at, not for creating anything.
//
// The map is keyed by module first because the same field name means different
// things in different places — item_id is a jewellery item on one page and an
// inventory item on another, and sending someone to the wrong master screen is
// worse than not offering the link.
(function () {
  const MASTERS = {
    jewellery: {
      item_id: 'admin/jewellery.php?view=items',
      'l_item_id[]': 'admin/jewellery.php?view=items',
      'x_item_id[]': 'admin/jewellery.php?view=items',
      advance_item_id: 'admin/jewellery.php?view=items',
      received_item_id: 'admin/jewellery.php?view=items',
      purity_id: 'admin/jewellery.php?view=masters#purity-grades',
      'l_purity_id[]': 'admin/jewellery.php?view=masters#purity-grades',
      'x_purity_id[]': 'admin/jewellery.php?view=masters#purity-grades',
      advance_purity_id: 'admin/jewellery.php?view=masters#purity-grades',
      received_purity_id: 'admin/jewellery.php?view=masters#purity-grades',
      unit_id: 'admin/jewellery.php?view=masters#weight-units',
      'l_unit_id[]': 'admin/jewellery.php?view=masters#weight-units',
      'x_unit_id[]': 'admin/jewellery.php?view=masters#weight-units',
      advance_unit_id: 'admin/jewellery.php?view=masters#weight-units',
      metal_id: 'admin/jewellery.php?view=masters#metals-stones',
      category: 'admin/jewellery.php?view=masters#item-categories',
      karigar_id: 'admin/jewellery-workshop.php?view=karigars',
      'l_karigar_id[]': 'admin/jewellery-workshop.php?view=karigars',
      party_id: 'admin/create-account.php',
      ledger_id: 'admin/create-account.php',
      settle_ledger_id: 'admin/create-account.php',
    },
    accounting: {
      party_id: 'admin/create-account.php',
      ledger_id: 'admin/create-account.php',
      item_id: 'admin/items.php?section=item',
      'value_item[]': 'admin/items.php?section=item',
      group_id: 'admin/create-account.php?level=group',
      // The specialised voucher screens name each ledger slot for the job it
      // does — the bank a payment leaves, the head a sale credits — so every
      // one has to be listed for itself.
      'ledger_id[]': 'admin/create-account.php',
      'tender_ledger[]': 'admin/create-account.php',
      'line_ledger[]': 'admin/create-account.php',
      'value_ledger[]': 'admin/create-account.php',
      contra_from_ledger: 'admin/create-account.php',
      contra_to_ledger: 'admin/create-account.php',
      settlement_ledger_id: 'admin/create-account.php',
      tax_ledger_id: 'admin/create-account.php',
    },
    hospitality: {
      ingredient_id: 'admin/hospitality.php?view=ingredients',
      menu_item_id: 'admin/hospitality.php?view=menu-items',
      sales_item_id: 'admin/hospitality.php?view=menu-items',
      recipe_id: 'admin/hospitality.php?view=recipes',
      ledger_id: 'admin/create-account.php',
    },
    assets: {
      category_id: 'admin/fixed-assets.php?view=categories',
      buyer_party_id: 'admin/create-account.php',
      lessor_party_id: 'admin/create-account.php',
      ledger_id: 'admin/create-account.php',
    },
    hr: {
      leave_type_id: 'admin/hr.php?view=leave',
      client_id: 'admin/workspace.php?view=clients',
    },
    payroll: {
      employee_id: 'admin/payroll-employees.php',
      ledger_id: 'admin/create-account.php',
    },
    workspace: {
      client_id: 'admin/add-client.php',
      team_id: 'admin/workspace.php?view=teams',
      contract_id: 'admin/workspace.php?view=contracts',
      compliance_type_id: 'admin/compliance.php?view=types',
      type_id: 'admin/compliance.php?view=types',
      fine_ledger_id: 'admin/create-account.php',
      party_id: 'admin/create-account.php',
    },
  };

  // Which module this page belongs to, for the map above. Most specific first:
  // "accounting-inventory" contains "accounting", and a page that matches two
  // patterns should get the narrower one.
  const MODULE_OF = [
    ['jewellery', 'jewellery'],
    ['hospitality', 'hospitality'],
    ['fixed-assets', 'assets'],
    ['payroll', 'payroll'],
    ['hr.php', 'hr'],
    ['workspace', 'workspace'],
    ['compliance', 'workspace'],
    ['tickets', 'workspace'],
    ['service-agreements', 'workspace'],
    ['documents', 'workspace'],
    ['accounting', 'accounting'],
    ['invoice', 'accounting'],
    ['voucher', 'accounting'],
    ['banking', 'accounting'],
    ['chart-', 'accounting'],
  ];
  const path = window.location.pathname;
  let moduleKey = null;
  for (let i = 0; i < MODULE_OF.length; i += 1) {
    if (path.indexOf(MODULE_OF[i][0]) !== -1) { moduleKey = MODULE_OF[i][1]; break; }
  }
  if (!moduleKey) { return; }

  // Reports never get it, however their selects are named.
  if (path.indexOf('report') !== -1) { return; }

  const map = MASTERS[moduleKey];
  // Set when somebody picks "+ Add new", read when this tab comes back.
  let pendingRefresh = false;

  document.querySelectorAll('select[name]').forEach((select) => {
    const target = map[select.getAttribute('name')];
    if (!target) { return; }
    // Filters are for narrowing a list, not for creating a record.
    const form = select.closest('form');
    if (!form || (form.getAttribute('method') || 'get').toLowerCase() !== 'post') { return; }
    if (select.closest('.jw-filter, [data-filter-bar]')) { return; }
    if (select.multiple) { return; }

    // Remember what is selected NOW, before anyone touches it. Without this, a
    // user whose FIRST action is picking "add new" — on an edit form where the
    // field already had a value — would find it silently reset to blank.
    select.setAttribute('data-last-value', select.value);

    const option = document.createElement('option');
    option.value = '__add_new__';
    option.textContent = '+ Add new…';
    option.setAttribute('data-add-new', target);
    select.appendChild(option);

    select.addEventListener('change', function () {
      if (select.value !== '__add_new__') {
        // Remember what was chosen, so picking "add new" can come back to it.
        select.setAttribute('data-last-value', select.value);
        return;
      }
      // A new tab, so the half-filled document on this one survives.
      // The app is mounted at the domain root — every stylesheet and script
      // on the page is linked the same way.
      window.open('/' + target, '_blank', 'noopener');
      select.value = select.getAttribute('data-last-value') || '';
      pendingRefresh = true;
    });
  });

  // Coming BACK is the half that matters.
  //
  // Opening the master screen in a new tab kept the half-filled bill intact,
  // but the new customer still was not in the dropdown on return — and the only
  // way to get them there was a reload, which threw the bill away. The feature
  // saved the form and then made you lose it anyway.
  //
  // So when this tab regains focus after an "add new", the page is fetched
  // again in the background and any options that appeared since are merged in.
  // Nothing on screen is touched apart from adding options: what was typed, and
  // what was already chosen, stay exactly as they are.
  //
  // Only the path and its view/tab parameter are re-fetched, never the whole
  // query. A URL like ?delete=5 or ?edit=12 would re-run on the server, and a
  // background request that quietly repeats an action is far worse than a
  // dropdown being one option short.
  window.addEventListener('focus', () => {
    if (!pendingRefresh) { return; }
    pendingRefresh = false;

    const current = new URLSearchParams(window.location.search);
    const safe = new URLSearchParams();
    ['view', 'tab'].forEach((key) => {
      if (current.has(key)) { safe.set(key, current.get(key)); }
    });
    const query = safe.toString();

    window.fetch(window.location.pathname + (query ? '?' + query : ''), {
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
    })
      .then((response) => (response.ok ? response.text() : Promise.reject(response.status)))
      .then((html) => {
        const fresh = new DOMParser().parseFromString(html, 'text/html');
        document.querySelectorAll('select[name]').forEach((select) => {
          if (!map[select.getAttribute('name')]) { return; }
          const source = fresh.querySelector('select[name="' + CSS.escape(select.name) + '"]');
          if (!source) { return; }
          const have = new Set(Array.from(select.options).map((option) => option.value));
          const addNew = select.querySelector('option[data-add-new]');
          Array.from(source.options).forEach((option) => {
            if (have.has(option.value) || option.value === '' || option.value === '__add_new__') { return; }
            const fresher = document.createElement('option');
            fresher.value = option.value;
            fresher.textContent = option.textContent;
            // Inserted BEFORE "+ Add new", so that stays last on the list.
            select.insertBefore(fresher, addNew);
          });
        });
      })
      .catch(() => { /* offline, or the session needs a login — leave the form alone */ });
  });
})();

// ---------------------------------------------------------------------------
// Collapsible workspace sections
// ---------------------------------------------------------------------------
//
// Settings, Masters and the stock screens stack a dozen cards on one page, so
// finding the one you want means scrolling past all the others every time.
//
// Any card marked data-collapsible folds to its heading. The state is kept per
// page and per heading, so a shop that always works in Taxes finds Taxes open
// and the rest out of the way — and it survives a save, which is when a page
// reloads and would otherwise throw the arrangement away.
//
// A card containing the field that is currently focused, or one holding a
// validation error, opens itself: a section that hides the reason a save failed
// is worse than a long page.
(function () {
  const cards = document.querySelectorAll('[data-collapsible]');
  if (!cards.length) { return; }

  const pageKey = 'mbwSection:' + window.location.pathname + window.location.search.replace(/[?&]edit=\d+/, '');

  cards.forEach((card) => {
    const head = card.querySelector('.mbw-card-head, .jw-card-head');
    const title = head ? (head.querySelector('h2') || head).textContent.trim().slice(0, 60) : '';
    if (!head || title === '') { return; }

    const key = pageKey + '|' + title;
    const body = document.createElement('div');
    body.className = 'mbw-card-body';
    // Everything after the heading becomes the collapsible body — kept in the
    // heading's OWN parent, because on some screens the heading sits inside the
    // form rather than beside it, and lifting its fields out of the form would
    // stop them being submitted at all.
    const host = head.parentNode;
    while (head.nextSibling) { body.appendChild(head.nextSibling); }
    host.appendChild(body);

    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'mbw-card-toggle';
    toggle.setAttribute('aria-label', 'Show or hide ' + title);
    head.appendChild(toggle);

    // A name the card can be linked to. "Purity Grades (14)" becomes
    // #purity-grades, so "+ Add new" on a purity dropdown can point at the
    // section that adds one rather than at the top of a page of folded cards.
    if (!card.id) {
      const slug = title
        .replace(/\(.*?\)/g, ' ')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
      if (slug !== '') { card.id = slug; }
    }

    const apply = (open) => {
      card.classList.toggle('is-collapsed', !open);
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    };

    let open = true;
    try {
      const stored = localStorage.getItem(key);
      if (stored !== null) { open = stored === '1'; }
      else if (card.hasAttribute('data-collapsed')) { open = false; }
    } catch (error) {
      open = !card.hasAttribute('data-collapsed');
    }
    // Never hide a problem, or the field somebody is already in.
    if (body.querySelector('.notice, .field-error, .is-invalid, [autofocus]')) { open = true; }
    // Nor the section somebody was sent here to use. This beats both a folded
    // default AND a fold the user set earlier — arriving at a link that appears
    // to do nothing is worse than either.
    const wanted = window.location.hash.slice(1);
    if (wanted !== '' && (card.id === wanted || body.querySelector('#' + CSS.escape(wanted)))) {
      open = true;
      window.setTimeout(() => { card.scrollIntoView({ block: 'start', behavior: 'smooth' }); }, 60);
    }
    apply(open);

    const flip = () => {
      const next = card.classList.contains('is-collapsed');
      apply(next);
      try { localStorage.setItem(key, next ? '1' : '0'); } catch (error) { /* private mode */ }
    };
    toggle.addEventListener('click', flip);

    // On a panel you can drag by its heading, the heading is NOT also a collapse
    // target: dragging it and letting go is a click, and the card would fold
    // every time somebody moved it. There the chevron is the only way in.
    if (!card.hasAttribute('data-draggable')) {
      head.addEventListener('click', (event) => {
        // A link or button in the heading keeps doing its own job.
        if (event.target.closest('a, button:not(.mbw-card-toggle), input, select')) { return; }
        flip();
      });
      head.classList.add('is-collapsible');
    }
  });
})();

/* Row "Actions" menus (<details class="row-menu">): one open at a time. The
   open list is lifted to the end of the page so a scrolling table cannot cut
   it off, then put back when it closes. Closes on a click elsewhere, Escape,
   scrolling or resizing. */
(function () {
    function listOf(menu) {
        if (!menu._rowMenuList) { menu._rowMenuList = menu.querySelector('.row-menu-list'); }
        return menu._rowMenuList;
    }
    function place(menu) {
        var toggle = menu.querySelector('.row-menu-toggle');
        var list = listOf(menu);
        if (!toggle || !list) { return; }
        list._rowMenu = menu;
        document.body.appendChild(list);
        list.classList.add('is-open');
        var r = toggle.getBoundingClientRect();
        var w = list.offsetWidth, h = list.offsetHeight, gap = 6;
        var left = Math.min(Math.max(8, r.right - w), window.innerWidth - w - 8);
        var top = r.bottom + gap;
        if (top + h > window.innerHeight - 8 && r.top - gap - h > 8) { top = r.top - gap - h; }
        list.style.left = left + 'px';
        list.style.top = top + 'px';
    }
    function putBack(menu) {
        var list = listOf(menu);
        if (list && list.parentNode !== menu) { list.classList.remove('is-open'); menu.appendChild(list); }
    }
    function closeAll(except) {
        document.querySelectorAll('details.row-menu[open]').forEach(function (m) { if (m !== except) { m.open = false; } });
    }
    document.addEventListener('toggle', function (e) {
        var menu = e.target;
        if (!menu.classList || !menu.classList.contains('row-menu')) { return; }
        if (!menu.open) { putBack(menu); return; }
        closeAll(menu);
        place(menu);
    }, true);
    document.addEventListener('click', function (e) {
        var item = e.target.closest('.row-menu-item');
        if (item) {
            var list = item.closest('.row-menu-list');
            var owner = list && list._rowMenu;
            if (owner) { setTimeout(function () { owner.open = false; }, 0); }
            return;
        }
        if (!e.target.closest('details.row-menu') && !e.target.closest('.row-menu-list')) { closeAll(null); }
    });
    document.addEventListener('keydown', function (e) {
        var open = document.querySelector('details.row-menu[open]');
        if (!open) { return; }
        if (e.key === 'Escape') {
            open.open = false;
            var t = open.querySelector('.row-menu-toggle');
            if (t) { t.focus(); }
            return;
        }
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            var items = Array.prototype.slice.call(listOf(open).querySelectorAll('.row-menu-item'));
            if (!items.length) { return; }
            var i = items.indexOf(document.activeElement);
            i = e.key === 'ArrowDown' ? (i + 1) % items.length : (i <= 0 ? items.length - 1 : i - 1);
            items[i].focus();
            e.preventDefault();
        }
    });
    // Scrolling or resizing (a phone's address bar hiding counts) moves the open
    // list with its button; it closes only when the button leaves the screen.
    function follow(e) {
        if (e && e.target && e.target.closest && e.target.closest('.row-menu-list')) { return; }
        var open = document.querySelector('details.row-menu[open]');
        if (!open) { return; }
        var r = open.querySelector('.row-menu-toggle').getBoundingClientRect();
        if (r.bottom < 0 || r.top > window.innerHeight) { open.open = false; return; }
        place(open);
    }
    window.addEventListener('scroll', follow, true);
    window.addEventListener('resize', follow);
})();

/* Tables everywhere: a row with two or more action buttons gets one "Actions"
   menu instead (coloured items with icons), like the hand-built menus above.
   The buttons and forms themselves are moved, not copied, so what each one
   does is unchanged; a button that belongs to a larger form keeps that form.
   Left as they are: rows with fields to fill in (inline editing, reason
   boxes), script-driven buttons (type="button"), icon-only buttons, and any
   table or cell marked data-no-row-menu. */
(function () {
    var ICONS = {"eye":"<svg class=\"ui-icon\" data-icon=\"eye\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z\"></path><path d=\"M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6\"></path></svg>","edit":"<svg class=\"ui-icon\" data-icon=\"edit\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M12 20h9\"></path><path d=\"M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4z\"></path></svg>","trash":"<svg class=\"ui-icon\" data-icon=\"trash\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M3.5 6h17\"></path><path d=\"M9.5 6V4.5a1 1 0 0 1 1-1h3a1 1 0 0 1 1 1V6\"></path><path d=\"M5.5 6l.9 13.1a1.5 1.5 0 0 0 1.5 1.4h8.2a1.5 1.5 0 0 0 1.5-1.4L18.5 6\"></path><path d=\"M10 10.5v6\"></path><path d=\"M14 10.5v6\"></path></svg>","badge-check":"<svg class=\"ui-icon\" data-icon=\"badge-check\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M3.85 8.62a4 4 0 0 1 4.78-4.77 4 4 0 0 1 6.74 0 4 4 0 0 1 4.78 4.78 4 4 0 0 1 0 6.74 4 4 0 0 1-4.77 4.78 4 4 0 0 1-6.75 0 4 4 0 0 1-4.78-4.77 4 4 0 0 1 0-6.76\"></path><path d=\"m9 12 2 2 4-4\"></path></svg>","close":"<svg class=\"ui-icon\" data-icon=\"close\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M18 6L6 18\"></path><path d=\"M6 6l12 12\"></path></svg>","lock":"<svg class=\"ui-icon\" data-icon=\"lock\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M5 11h14a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2z\"></path><path d=\"M7 11V7a5 5 0 0 1 10 0v4\"></path></svg>","printer":"<svg class=\"ui-icon\" data-icon=\"printer\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M6 9V3h12v6\"></path><path d=\"M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2\"></path><path d=\"M6 14h12v7H6z\"></path></svg>","download":"<svg class=\"ui-icon\" data-icon=\"download\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4\"></path><path d=\"M7 10l5 5 5-5\"></path><path d=\"M12 15V3\"></path></svg>","reports":"<svg class=\"ui-icon\" data-icon=\"reports\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M4 19h16\"></path><path d=\"M7 16V8\"></path><path d=\"M12 16V5\"></path><path d=\"M17 16v-3\"></path></svg>","history":"<svg class=\"ui-icon\" data-icon=\"history\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M3 12a9 9 0 1 0 2.64-6.36L3 8\"></path><path d=\"M3 3v5h5\"></path><path d=\"M12 7v5l3 2\"></path></svg>","messages":"<svg class=\"ui-icon\" data-icon=\"messages\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z\"></path></svg>","external":"<svg class=\"ui-icon\" data-icon=\"external\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6\"></path><path d=\"M15 3h6v6\"></path><path d=\"M10 14L21 3\"></path></svg>","key":"<svg class=\"ui-icon\" data-icon=\"key\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M21 2l-2 2\"></path><path d=\"M15.5 7.5L19 4\"></path><path d=\"M21 2l-8.6 8.6\"></path><path d=\"M11.4 10.6a5 5 0 1 0 2 2z\"></path></svg>","calendar":"<svg class=\"ui-icon\" data-icon=\"calendar\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M8 2v4\"></path><path d=\"M16 2v4\"></path><path d=\"M3 6a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z\"></path><path d=\"M3 10h18\"></path></svg>","journal":"<svg class=\"ui-icon\" data-icon=\"journal\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M4 19.5A2.5 2.5 0 0 1 6.5 17H20\"></path><path d=\"M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z\"></path><path d=\"M9 7h7\"></path><path d=\"M9 11h5\"></path></svg>","upload":"<svg class=\"ui-icon\" data-icon=\"upload\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4\"></path><path d=\"M17 8l-5-5-5 5\"></path><path d=\"M12 3v12\"></path></svg>","link":"<svg class=\"ui-icon\" data-icon=\"link\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7\"></path><path d=\"M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7\"></path></svg>","save":"<svg class=\"ui-icon\" data-icon=\"save\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M5 3h11l3 3v15a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z\"></path><path d=\"M8 3v6h7V3\"></path><path d=\"M8 15h8\"></path></svg>","plus":"<svg class=\"ui-icon\" data-icon=\"plus\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M12 5v14\"></path><path d=\"M5 12h14\"></path></svg>","chevron-right":"<svg class=\"ui-icon\" data-icon=\"chevron-right\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M9 6l6 6-6 6\"></path></svg>"};
    // A chosen look brings its own drawings (app/themes.php).
    Object.assign(ICONS, window.MBW_ICONS || {});
    var RULES = [
        [/\b(force delete|delete|remove|discard|void)\b/, 'red', 'trash'],
        [/\b(reject|decline|terminate|disconnect)\b/, 'red', 'close'],
        [/\b(suspend|deactivate|unpublish|unpost|reverse|cancel|close|waive|lock|archive|switch (?:company )?off|ignore|reopen)\b/, 'amber', 'lock'],
        [/\b(approve|accept|activate|publish|complete|confirm|post|connect|receive|hand over|mark (?:read|replied)|restore|unlock|switch (?:company )?on)\b/, 'green', 'badge-check'],
        [/\b(print|tag)\b/, 'teal', 'printer'],
        [/\b(download|pdf|excel|export|csv|xlsx|\.zpl)\b/, 'teal', 'download'],
        [/\b(history|log|audit)\b/, 'gray', 'history'],
        [/\b(journal|ledger|statement|report|salary sheet|payslip|invoice|recipes?)\b/, 'teal', 'journal'],
        [/\b(reply|message|send)\b/, 'blue', 'messages'],
        [/\b(edit|modify|rename|move|split|map|change)\b/, 'purple', 'edit'],
        [/\b(view|open|preview|details|show|books)\b/, 'blue', 'eye'],
        [/\b(new|add|create|record)\b/, 'green', 'plus'],
        [/\b(duplicate|copy|clone)\b/, 'blue', 'plus'],
        [/\b(upload|version)\b/, 'blue', 'upload'],
        [/\b(save)\b/, 'green', 'save']
    ];
    var STYLE_CLASSES = ['button', 'btn', 'secondary', 'soft', 'ghost', 'danger', 'danger-outline', 'success', 'primary',
        'is-compact', 'small', 'sm', 'btn-sm', 'btn-secondary', 'btn-danger', 'btn-success', 'btn-primary', 'is-small',
        'coa-action', 'mbw-view-all', 'reference-link', 'mbw-delete-action'];
    var ACTION = 'a.button, a.btn, a.coa-action, a.mbw-view-all, a.reference-link, button, input[type="submit"]';
    var FIELD = 'input:not([type="hidden"]):not([type="submit"]):not([type="button"]):not([type="checkbox"]):not([type="radio"]), select, textarea';
    var formSeq = 0;

    function labelOf(el) {
        var text = (el.tagName === 'INPUT' ? el.value : el.textContent) || '';
        text = text.replace(/\s+/g, ' ').trim();
        return text || el.getAttribute('aria-label') || el.getAttribute('title') || '';
    }
    function isAction(el) {
        if (el.closest('.row-menu, .row-menu-list')) { return false; }
        if (el.tagName === 'BUTTON' && (el.getAttribute('type') || '').toLowerCase() === 'button') { return false; }
        if (el.classList.contains('is-icon') || el.classList.contains('is-square')) { return false; }
        if (el.hidden) { return false; }
        return labelOf(el) !== '' && (el.tagName === 'INPUT' ? el.value.trim() !== '' : el.textContent.trim() !== '');
    }
    function toneFor(el, label) {
        var text = label.toLowerCase();
        if (el.classList.contains('danger') || el.classList.contains('btn-danger') || el.classList.contains('mbw-delete-action')) { return ['red', 'trash']; }
        for (var i = 0; i < RULES.length; i++) { if (RULES[i][0].test(text)) { return [RULES[i][1], RULES[i][2]]; } }
        return ['slate', 'chevron-right'];
    }
    function restyle(el, label) {
        var tone = toneFor(el, label);
        STYLE_CLASSES.forEach(function (c) { el.classList.remove(c); });
        el.classList.add('row-menu-item', 'tone-' + tone[0]);
        el.setAttribute('role', 'menuitem');
        if (el.tagName === 'INPUT') { return; }
        el.querySelectorAll('svg, .ui-icon').forEach(function (icon) { icon.remove(); });
        el.insertAdjacentHTML('afterbegin', ICONS[tone[1]] || '');
        if (el.tagName === 'A' && el.target === '_blank' && !el.querySelector('.row-menu-ext')) {
            el.insertAdjacentHTML('beforeend', ' <span class="row-menu-ext">&#8599;</span>');
        }
    }
    /* What to move for one action: its own small form if the form holds nothing
       else visible, otherwise the element itself (keeping its form by id). */
    function unitOf(el, cell) {
        var form = el.form || el.closest('form');
        if (form && cell.contains(form) && !form.querySelector(FIELD)) {
            var visible = Array.prototype.filter.call(form.querySelectorAll(ACTION), isAction);
            if (visible.length <= 1 || visible.every(function (b) { return b.form === form; })) { return form; }
        }
        if ((el.tagName === 'BUTTON' || el.tagName === 'INPUT') && el.form && !cell.contains(el.form)) {
            if (!el.form.id) { el.form.id = 'rowmenu-form-' + (++formSeq); }
            el.setAttribute('form', el.form.id);
        }
        return el;
    }
    function enhanceCell(cell) {
        if (cell.dataset.rowMenuDone || cell.closest('[data-no-row-menu]') || cell.querySelector('.row-menu')) { return; }
        var row = cell.closest('tr');
        if (!row || row.querySelector(FIELD)) { return; }
        var actions = Array.prototype.filter.call(cell.querySelectorAll(ACTION), isAction);
        if (actions.length < 2) { return; }
        cell.dataset.rowMenuDone = '1';
        var menu = document.createElement('details');
        menu.className = 'row-menu row-menu-auto';
        var summary = document.createElement('summary');
        summary.className = 'row-menu-toggle';
        summary.setAttribute('aria-label', 'Actions');
        summary.innerHTML = 'Actions ' + (ICONS['chevron-down'] || '<svg class="ui-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"></path></svg>');
        var list = document.createElement('div');
        list.className = 'row-menu-list';
        list.setAttribute('role', 'menu');
        menu.appendChild(summary);
        menu.appendChild(list);
        var anchor = actions[0];
        var firstUnit = unitOf(anchor, cell);
        firstUnit.parentNode.insertBefore(menu, firstUnit);
        var moved = [];
        actions.forEach(function (el) {
            var unit = unitOf(el, cell);
            if (moved.indexOf(unit) === -1) { moved.push(unit); list.appendChild(unit); }
            restyle(el, labelOf(el));
        });
        // Wrappers left empty (e.g. <div class="actions">) are tidied away.
        Array.prototype.slice.call(cell.querySelectorAll('div, span, p')).forEach(function (box) {
            if (!box.contains(menu) && !box.textContent.trim() && !box.querySelector('img, svg, input, select, textarea, button, a')) { box.remove(); }
        });
    }
    /* Menus a page built itself (e.g. the voucher register) get the same icons and colours. */
    function decorate(root) {
        (root || document).querySelectorAll('.voucher-action-item:not([data-row-menu-done])').forEach(function (item) {
            item.setAttribute('data-row-menu-done', '1');
            var label = labelOf(item);
            var tone = item.classList.contains('is-danger') ? ['red', 'trash'] : toneFor(item, label);
            item.classList.add('row-menu-item', 'tone-' + tone[0]);
            if (item.tagName !== 'INPUT') { item.insertAdjacentHTML('afterbegin', ICONS[tone[1]] || ''); }
        });
    }
    function enhance(root) {
        (root || document).querySelectorAll('table td').forEach(enhanceCell);
        decorate(root);
    }
    var pending = false;
    function schedule() {
        if (pending) { return; }
        pending = true;
        (window.requestAnimationFrame || setTimeout)(function () { pending = false; enhance(document); });
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { enhance(document); }); }
    else { enhance(document); }
    if (window.MutationObserver) {
        new MutationObserver(function (records) {
            for (var i = 0; i < records.length; i++) {
                for (var j = 0; j < records[i].addedNodes.length; j++) {
                    var n = records[i].addedNodes[j];
                    if (n.nodeType === 1 && !(n.classList && (n.classList.contains('row-menu-list') || n.classList.contains('row-menu')))
                        && (n.tagName === 'TR' || n.tagName === 'TBODY' || n.tagName === 'TABLE' || (n.querySelector && n.querySelector('table')))) { schedule(); return; }
                }
            }
        }).observe(document.body, { childList: true, subtree: true });
    }
})();

/* Chat-style Messages: search, auto-scroll, growing box, Enter to send, file name, Client/Team switch. */
(function () {
  var app = document.querySelector('[data-chat-app]');
  if (!app) { return; }
  var body = app.querySelector('[data-chat-body]');
  var fit = function () {
    var top = app.getBoundingClientRect().top + window.scrollY;
    app.style.height = Math.max(420, window.innerHeight - top - 28) + 'px';
  };
  fit();
  window.addEventListener('resize', fit);
  if (body) { body.scrollTop = body.scrollHeight; }

  var filter = app.querySelector('[data-chat-filter]');
  if (filter) {
    filter.addEventListener('input', function () {
      var q = filter.value.trim().toLowerCase();
      app.querySelectorAll('.chat-item').forEach(function (item) {
        item.hidden = q !== '' && (item.getAttribute('data-chat-search') || '').indexOf(q) === -1;
      });
    });
  }

  // One press, one message: sending takes a moment while the email goes out.
  app.querySelectorAll('form[method="post"]').forEach(function (f) {
    var btn = f.querySelector('button[type="submit"]');
    var sending = false;
    f.addEventListener('submit', function (e) {
      if (sending) { e.preventDefault(); return; }
      sending = true;
      if (btn) { setTimeout(function () { btn.disabled = true; }, 0); }
    });
    window.addEventListener('pageshow', function () {
      sending = false;
      if (btn) { btn.disabled = false; }
    });
  });

  var composer = app.querySelector('[data-chat-composer]');
  if (composer) {
    var text = composer.querySelector('[data-chat-text]');
    var grow = function () { text.style.height = 'auto'; text.style.height = Math.min(text.scrollHeight, 140) + 'px'; };
    text.addEventListener('input', grow);
    text.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && !e.shiftKey && !e.isComposing && window.matchMedia('(hover: hover)').matches) {
        e.preventDefault();
        if (text.value.trim() !== '') { composer.requestSubmit ? composer.requestSubmit() : composer.submit(); }
      }
    });
    var file = composer.querySelector('[data-chat-file]');
    var fileName = composer.querySelector('[data-chat-file-name]');
    if (file && fileName) {
      file.addEventListener('change', function () {
        var f = file.files && file.files[0];
        fileName.hidden = !f;
        fileName.textContent = f ? '📎 ' + f.name : '';
      });
    }
    if (!('ontouchstart' in window)) { text.focus({ preventScroll: true }); }
  }

  var form = app.querySelector('[data-chat-new]');
  if (form) {
    var sync = function () {
      var kind = (form.querySelector('[data-chat-kind]:checked') || {}).value || 'client';
      form.querySelectorAll('[data-chat-for]').forEach(function (el) {
        el.hidden = el.getAttribute('data-chat-for') !== kind;
      });
    };
    form.querySelectorAll('[data-chat-kind]').forEach(function (r) { r.addEventListener('change', sync); });
    sync();
  }
})();

/* Before printing a page: put the company, the page name, the date and the
   chosen filters on top, and leave out columns that only hold buttons. */
(function () {
    var content = document.querySelector('.admin-content');
    if (!content) { return; }
    var BUTTONS = 'button, .button, .btn, .coa-action, .mbw-view-all, .row-menu, .actions, .no-print, input[type="submit"], input[type="checkbox"], script, template';

    function text(el) { return el ? el.textContent.replace(/\s+/g, ' ').trim() : ''; }
    function filters() {
        var out = [];
        content.querySelectorAll('form').forEach(function (form) {
            if ((form.getAttribute('method') || 'get').toLowerCase() !== 'get' || form.querySelector('table')) { return; }
            form.querySelectorAll('select, input').forEach(function (field) {
                if (!field.name || /^(hidden|submit|button|checkbox|radio)$/.test(field.type) || field.value === '' || field.value === 'all') { return; }
                if (/^(sort|per_page|page)$/.test(field.name)) { return; }
                var label = field.closest('label') || (field.id && content.querySelector('label[for="' + field.id + '"]'));
                var name = '';
                if (label) {
                    var copy = label.cloneNode(true);
                    copy.querySelectorAll('select, input, button, svg, ul, datalist, .searchable-select').forEach(function (x) { x.remove(); });
                    name = text(copy);
                }
                var value = field.tagName === 'SELECT' ? text(field.options[field.selectedIndex]) : field.value;
                if (value) { out.push((name ? name + ': ' : '') + value); }
            });
        });
        return out.filter(function (v, i) { return out.indexOf(v) === i; });
    }
    function head() {
        var box = content.querySelector('.print-head');
        if (!box) {
            box = document.createElement('div');
            box.className = 'print-head';
            box.innerHTML = '<strong></strong><span></span><small></small>';
            content.prepend(box);
        }
        box.children[0].textContent = text(document.querySelector('.admin-sidebar-context strong, .company-shell-name'));
        box.children[1].textContent = text(content.querySelector('.admin-breadcrumb strong')) || document.title;
        var today = text(document.querySelector('.admin-topbar .mbw-pill, .admin-topbar [title*="Bikram"]'));
        var now = new Date();
        box.children[2].textContent = filters().concat('Printed ' + now.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) + (/BS/.test(today) ? ' (' + today + ')' : '')).join('  |  ');
    }
    function columns() {
        content.querySelectorAll('table').forEach(function (table) {
            var last = table.tHead && table.tHead.rows[table.tHead.rows.length - 1];
            if (!last || table.querySelector('[rowspan]:not([rowspan="1"])')) { return; }
            // Every row by column place, so a total that spans columns shrinks too.
            var rows = Array.prototype.map.call(table.rows, function (row) {
                var at = 0;
                return Array.prototype.map.call(row.cells, function (cell) { var place = { cell: cell, from: at, span: cell.colSpan, body: row.parentElement.tagName === 'TBODY' }; at += cell.colSpan; return place; });
            });
            var count = last.cells.length, columnAt = 0;
            table.classList.toggle('print-dense', count >= 12);
            Array.prototype.forEach.call(last.cells, function (heading) {
                var index = columnAt;
                columnAt += heading.colSpan;
                if (heading.colSpan > 1) { return; }
                var cells = [], onlyButtons = false, places = [];
                rows.forEach(function (row) {
                    row.forEach(function (place) {
                        if (index < place.from || index >= place.from + place.span) { return; }
                        places.push(place);
                        if (place.span === 1 && place.body) { cells.push(place.cell); }
                    });
                });
                var empty = cells.length > 0 && cells.every(function (cell) {
                    if (cell.querySelector(BUTTONS)) { onlyButtons = true; }
                    if (cell.querySelector('input:not([type="hidden"]):not([type="checkbox"]):not([type="submit"]), select, textarea, img')) { return false; }
                    var copy = cell.cloneNode(true);
                    copy.querySelectorAll(BUTTONS).forEach(function (x) { x.remove(); });
                    return text(copy) === '';
                });
                if (!(empty && onlyButtons) && !/^actions?$/i.test(text(heading))) { return; }
                places.forEach(function (place) {
                    if (place.span === 1) { place.cell.classList.add('print-hide'); return; }
                    if (!place.cell.dataset.printSpan) { place.cell.dataset.printSpan = place.span; }
                    place.cell.colSpan = Math.max(1, place.cell.colSpan - 1);
                });
            });
        });
    }
    // A box that held only filters, tabs or buttons would print empty.
    function boxes() {
        content.querySelectorAll('.mbw-card, .card, .form-card, .panel').forEach(function (box) {
            var copy = box.cloneNode(true);
            copy.querySelectorAll(BUTTONS + ', .page-tabs, .mbw-tabbar, .reference-tabs, .mbw-filter-bar, .filter-card, .filters-card, dialog, details:not([open]), [hidden], .jw-modal, .modal-overlay').forEach(function (x) { x.remove(); });
            copy.querySelectorAll('form').forEach(function (x) { if ((x.getAttribute('method') || 'get').toLowerCase() === 'get' && !x.querySelector('table')) { x.remove(); } });
            if (text(copy) === '' && !copy.querySelector('input:not([type="hidden"]), select, textarea, img, canvas, table')) { box.classList.add('print-hide'); }
        });
    }
    window.addEventListener('beforeprint', function () { head(); columns(); boxes(); });
    window.addEventListener('afterprint', function () {
        content.querySelectorAll('.print-hide').forEach(function (cell) { cell.classList.remove('print-hide'); });
        content.querySelectorAll('[data-print-span]').forEach(function (cell) { cell.colSpan = Number(cell.dataset.printSpan); delete cell.dataset.printSpan; });
    });
})();
