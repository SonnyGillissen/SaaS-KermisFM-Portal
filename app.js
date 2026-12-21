const icon = (name) => {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.classList.add('icon');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
    use.setAttribute('href', `icons.svg#${name}`);
    svg.append(use);
    return svg;
};

const requestError = (response, fallback) => {
    if (response.status !== 429) return new Error(fallback);
    const retry = response.headers.get('Retry-After');
    const seconds = retry && /^\d+$/.test(retry) ? Number(retry) : Math.ceil((Date.parse(retry) - Date.now()) / 1000);
    return new Error(`The hosting server is rate-limiting requests (HTTP 429). ${seconds > 0 ? `Wait ${seconds} seconds` : 'Wait a moment'} before trying again. No automatic retry will be made.`);
};

const authType = document.getElementById('api-auth-type');
if (authType) {
    const showAuthFields = () => {
        document.querySelectorAll('[data-auth-mode]').forEach((fieldset) => {
            fieldset.hidden = fieldset.dataset.authMode !== authType.value;
            fieldset.querySelectorAll('input, select').forEach((control) => {
                if (control.type !== 'checkbox') control.required = !fieldset.hidden && ['api_key_header', 'oauth_token_url', 'oauth_client_id'].includes(control.name);
            });
        });
    };
    authType.addEventListener('change', showAuthFields);
    showAuthFields();
}

const menuToggle = document.querySelector('.menu-toggle');
if (menuToggle) {
    const header = menuToggle.closest('header');
    menuToggle.hidden = false;
    header.classList.add('has-menu');
    const closeMenu = () => {
        menuToggle.setAttribute('aria-expanded', 'false');
        header.classList.remove('menu-open');
    };
    menuToggle.addEventListener('click', () => {
        const expanded = menuToggle.getAttribute('aria-expanded') !== 'true';
        menuToggle.setAttribute('aria-expanded', String(expanded));
        header.classList.toggle('menu-open', expanded);
    });
    header.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && header.classList.contains('menu-open')) {
            closeMenu();
            menuToggle.focus();
        }
    });
    document.addEventListener('click', (event) => {
        if (!header.contains(event.target)) closeMenu();
    });
    matchMedia('(max-width: 700px)').addEventListener('change', closeMenu);
}

document.querySelectorAll('table[data-list]').forEach((table) => {
    const serverList = table.hasAttribute('data-message-list');
    const isDays = new URL(location.href).searchParams.get('page') === 'days';
    const currentYear = String(new Date().getFullYear());
    const body = table.tBodies[0];
    const rows = [...body.rows].filter((row) => row.cells.length > 0 && !row.querySelector('td[colspan]'));
    const columns = [...table.tHead.rows[0].cells]
        .map((cell, index) => ({index, label: cell.textContent.trim()}))
        .filter(({label}) => label && !['Action', 'Actions'].includes(label));
    const toolbar = serverList ? document.querySelector('[data-message-controls]') : document.createElement('section');
    toolbar.className = 'list-toolbar enhanced-controls';
    toolbar.setAttribute('aria-label', 'List controls');
    const controls = serverList ? toolbar.querySelector('.list-controls') : document.createElement('div');
    controls.className = 'list-controls';
    controls.id = serverList ? 'message-filters' : 'list-filters';
    if (!serverList) toolbar.append(controls);
    const filterToggle = document.createElement('button');
    filterToggle.type = 'button';
    filterToggle.className = 'filter-toggle';
    filterToggle.append(icon('search'), ' Filters & ordering');
    filterToggle.setAttribute('aria-controls', controls.id);
    filterToggle.setAttribute('aria-expanded', 'false');
    filterToggle.addEventListener('click', () => {
        const expanded = filterToggle.getAttribute('aria-expanded') !== 'true';
        filterToggle.setAttribute('aria-expanded', String(expanded));
        toolbar.classList.toggle('filters-open', expanded);
    });
    toolbar.prepend(filterToggle);
    const field = (label, element, iconName) => {
        const wrapper = document.createElement('label');
        if (iconName) wrapper.append(icon(iconName), ' ');
        wrapper.append(document.createTextNode(label), element);
        controls.append(wrapper);
        return element;
    };
    const search = serverList ? controls.querySelector('[name="q"]') : field('Search this list', document.createElement('input'), 'search');
    search.type = 'search';
    search.placeholder = 'Search all columns…';
    const filters = columns.filter(({label}) => !serverList && ['Type', 'Channel', 'Live', 'Day', 'Year', 'Role', 'Open'].includes(label))
        .map((column) => {
            const select = field(column.label, document.createElement('select'));
            select.add(new Option('All', ''));
            const defaultValue = isDays && column.label === 'Year' ? currentYear : '';
            const values = new Set(rows.map((row) => row.cells[column.index].textContent.trim()));
            if (defaultValue) values.add(defaultValue);
            [...values]
                .sort((a, b) => a.localeCompare(b, undefined, {numeric: true}))
                .forEach((value) => select.add(new Option(value, value)));
            select.value = defaultValue;
            return {...column, select, defaultValue};
        });
    const order = serverList ? controls.querySelector('[name="order"]') : field('Order by', document.createElement('select'), 'sort');
    if (!serverList) {
        order.add(new Option(isDays ? 'Default (day name ascending)' : 'Default order', ''));
        columns.forEach(({index, label}) => {
            order.add(new Option(`${label} Ascending`, `${index}:asc`));
            order.add(new Option(`${label} Descending`, `${index}:desc`));
        });
    }
    const dayColumn = isDays ? columns.find(({label}) => label === 'Day') : null;
    const defaultOrder = dayColumn ? `${dayColumn.index}:asc` : '';
    if (!serverList) order.value = defaultOrder;
    const reset = document.createElement('button');
    reset.type = 'button';
    reset.textContent = 'Reset filters';
    if (!serverList) controls.append(reset);
    const count = serverList ? toolbar.querySelector('[data-message-count]') : document.createElement('p');
    count.className = 'list-count';
    count.setAttribute('role', 'status');
    toolbar.append(count);
    const container = table.closest('form') || table.closest('.table-wrap') || table;
    container.before(toolbar);
    let currentPage = 1;
    const pagination = document.createElement('nav');
    pagination.className = 'list-pagination';
    pagination.setAttribute('aria-label', 'List pagination');
    const sizeLabel = document.createElement('label');
    sizeLabel.textContent = 'Rows per page';
    const pageSize = document.createElement('select');
    [25, 50, 100].forEach((size) => pageSize.add(new Option(String(size), String(size))));
    sizeLabel.append(pageSize);
    const previous = document.createElement('button');
    previous.type = 'button';
    previous.append(icon('left'), ' Previous');
    const pageStatus = document.createElement('span');
    pageStatus.setAttribute('role', 'status');
    const next = document.createElement('button');
    next.type = 'button';
    next.append('Next ', icon('right'));
    pagination.append(sizeLabel, previous, pageStatus, next);
    if (!serverList) (table.closest('.table-wrap') || table).after(pagination);
    const selectAll = table.querySelector('.select-all');
    let selectionCount;
    let batchUpdateButton;
    if (selectAll) {
        const selectionLabel = serverList ? 'Select all messages on this page' : 'Select all filtered records (all pages)';
        selectAll.setAttribute('aria-label', selectionLabel);
        const caption = document.createElement('span');
        caption.className = 'mobile-selection-label';
        caption.textContent = ' ' + selectionLabel;
        selectAll.after(caption);
        selectionCount = document.createElement('p');
        selectionCount.className = 'list-count';
        selectionCount.setAttribute('role', 'status');
        toolbar.append(selectionCount);
    }
    table.classList.add('responsive-list');
    table.closest('form')?.classList.add('record-list-form');
    const hint = table.closest('.table-wrap')?.previousElementSibling;
    if (hint?.matches('.table-hint')) hint.classList.add('enhanced-hint');
    if (toolbar.previousElementSibling?.matches('.table-hint')) toolbar.previousElementSibling.classList.add('enhanced-hint');
    const headings = [...table.tHead.rows[0].cells];
    headings.forEach((cell) => {
        if (cell.querySelector('.select-all')) cell.classList.add('selection-heading');
    });
    rows.forEach((row) => {
        [...row.cells].forEach((cell, index) => {
            cell.dataset.label = headings[index].textContent.trim();
            if (cell.querySelector('input[name="ids[]"]')) {
                cell.dataset.label = 'Select record';
                cell.classList.add('selection-cell');
            }
        });
    });
    const syncSelection = () => {
        if (!selectAll) return;
        const boxes = [...body.querySelectorAll('input[name="ids[]"]')].filter((box) => !box.disabled);
        const selected = boxes.filter((box) => box.checked).length;
        if (batchUpdateButton) batchUpdateButton.disabled = selected === 0;
        selectAll.disabled = !boxes.length;
        selectAll.checked = boxes.length > 0 && selected === boxes.length;
        selectAll.indeterminate = selected > 0 && selected < boxes.length;
        selectionCount.textContent = serverList ? `${selected} selected on this page. Selection resets when navigating or applying filters.` : `${selected} selected across all pages. Select all includes every filtered record (up to 500 per action).`;
    };
    const editLinks = rows.flatMap((row) => {
        const link = row.querySelector('a[href*="edit="]');
        return link ? [{row, link}] : [];
    });
    let editSelect;
    let editButton;
    const apply = () => {
        const query = search.value.trim().toLocaleLowerCase();
        const matching = new Set(rows.filter((row) => {
            if (serverList) return true;
            const text = columns.map(({index}) => row.cells[index].textContent).join(' ').toLocaleLowerCase();
            return text.includes(query) && !filters.some(({index, select}) => select.value && row.cells[index].textContent.trim() !== select.value);
        }));
        rows.forEach((row) => {
            row.querySelectorAll('input[name="ids[]"]').forEach((box) => {
                box.disabled = !matching.has(row);
                if (box.disabled) box.checked = false;
            });
        });
        const sorted = [...rows];
        if (!serverList && order.value) {
            const [column, direction] = order.value.split(':');
            sorted.sort((a, b) => a.cells[column].textContent.trim().localeCompare(b.cells[column].textContent.trim(), undefined, {numeric: true, sensitivity: 'base'}) * (direction === 'asc' ? 1 : -1));
        }
        sorted.forEach((row) => body.append(row));
        const filtered = sorted.filter((row) => matching.has(row));
        const pages = Math.max(1, Math.ceil(filtered.length / Number(pageSize.value)));
        currentPage = Math.min(currentPage, pages);
        const start = (currentPage - 1) * Number(pageSize.value);
        const pageRows = new Set(serverList ? filtered : filtered.slice(start, start + Number(pageSize.value)));
        rows.forEach((row) => { row.hidden = !pageRows.has(row); });
        if (!serverList) count.textContent = `${filtered.length} of ${rows.length} records`;
        pageStatus.textContent = `Page ${currentPage} of ${pages} · Showing ${filtered.length ? start + 1 : 0}–${start + pageRows.size} of ${filtered.length}`;
        previous.disabled = currentPage === 1;
        next.disabled = currentPage === pages;
        let empty = body.querySelector('[data-empty]');
        if (!empty) {
            empty = body.insertRow();
            empty.dataset.empty = '';
            const cell = empty.insertCell();
            cell.colSpan = table.tHead.rows[0].cells.length;
        }
        empty.cells[0].textContent = 'No matching records.';
        empty.hidden = filtered.length > 0;
        // The server-rendered empty placeholder is replaced by the filtered status.
        [...body.rows].filter((row) => !rows.includes(row) && row !== empty).forEach((row) => { row.hidden = true; });
        if (editSelect) {
            editSelect.replaceChildren(new Option('Choose a record to edit', ''));
            sorted.forEach((row) => {
                const item = editLinks.find((entry) => entry.row === row);
                if (item && matching.has(row)) {
                    const label = columns.slice(0, 3).map(({index}) => row.cells[index].textContent.trim()).join(' · ');
                    editSelect.add(new Option(label, item.link.href));
                }
            });
            editButton.disabled = true;
        }
        syncSelection();
    };
    const firstPage = () => {
        currentPage = 1;
        apply();
    };
    if (!serverList) {
        previous.addEventListener('click', () => { currentPage--; apply(); });
        next.addEventListener('click', () => { currentPage++; apply(); });
        pageSize.addEventListener('change', firstPage);
        search.addEventListener('input', firstPage);
        filters.forEach(({select}) => select.addEventListener('change', firstPage));
        order.addEventListener('change', firstPage);
        reset.addEventListener('click', () => {
            search.value = '';
            filters.forEach(({select, defaultValue}) => { select.value = defaultValue; });
            order.value = defaultOrder;
            firstPage();
        });
    }
    table.addEventListener('change', (event) => {
        if (event.target === selectAll) {
            body.querySelectorAll('input[name="ids[]"]:not(:disabled)').forEach((box) => { box.checked = selectAll.checked; });
        }
        syncSelection();
    });
    const buttons = document.createElement('div');
    buttons.className = 'list-actions';
    toolbar.prepend(buttons);
    const button = (text, callback) => {
        const element = document.createElement('button');
        element.type = 'button';
        element.textContent = text;
        element.addEventListener('click', callback);
        buttons.append(element);
        return element;
    };
    const dialog = document.createElement('dialog');
    dialog.className = 'record-dialog';
    dialog.setAttribute('aria-labelledby', 'record-dialog-title');
    document.querySelector('main').append(dialog);
    let opener;
    dialog.addEventListener('close', () => {
        dialog.replaceChildren();
        if (opener?.isConnected) opener.focus();
    });
    const showForm = (form, title) => {
        const heading = document.createElement('h2');
        heading.id = 'record-dialog-title';
        heading.textContent = title;
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'dialog-close';
        close.append(icon('close'), ' Close');
        close.addEventListener('click', () => dialog.close());
        dialog.replaceChildren(close, heading, form);
        dialog.showModal();
    };
    const localForm = document.querySelector('form[data-record-form]');
    const localTitle = localForm?.previousElementSibling?.textContent;
    localForm?.previousElementSibling?.remove();
    localForm?.remove();
    const batchForm = document.querySelector('form[data-batch-form]');
    batchForm?.previousElementSibling?.remove();
    batchForm?.remove();
    const batchUpdate = document.querySelector('[data-batch-update]');
    const batchUpdateListForm = batchUpdate?.closest('form');
    batchUpdate?.remove();
    let openingForm = false;
    const openRemote = async (url, source) => {
        if (openingForm) return;
        openingForm = true;
        opener = source;
        source.disabled = true;
        try {
            const requestUrl = new URL(url, location.href);
            if (serverList) requestUrl.searchParams.set('form_only', '1');
            const response = await fetch(requestUrl);
            if (!response.ok) throw requestError(response, 'Unable to open this form. Refresh the page and check your permissions.');
            const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
            const form = doc.querySelector('form[data-record-form]');
            if (!response.ok || !form) throw new Error('Unable to open this form. Refresh the page and check your permissions.');
            form.setAttribute('action', url);
            showForm(form, form.previousElementSibling.textContent);
        } catch (error) {
            count.textContent = error.message;
        } finally {
            openingForm = false;
            source.disabled = false;
        }
    };
    const baseUrl = new URL(location.href);
    baseUrl.searchParams.delete('edit');
    if (localForm && localForm.elements.namedItem('action').value !== 'redact') {
        button('Add', (event) => openRemote(baseUrl.href, event.currentTarget)).prepend(icon('add'), ' ');
    }
    if (batchForm) button('Add multiple days', (event) => {
        opener = event.currentTarget;
        showForm(batchForm, 'Add multiple days');
    }).prepend(icon('add'), ' ');
    if (batchUpdate && batchUpdateListForm) {
        batchUpdateButton = button('Update selected days', (event) => {
            opener = event.currentTarget;
            const form = document.createElement('form');
            form.method = 'post';
            const selected = [...batchUpdateListForm.querySelectorAll('input[name="ids[]"]:checked:not(:disabled)')];
            const notice = document.createElement('p');
            notice.textContent = `${selected.length} selected days.`;
            form.append(batchUpdateListForm.querySelector('input[name="csrf"]').cloneNode(true), notice);
            selected.forEach((box) => {
                const id = document.createElement('input');
                id.type = 'hidden';
                id.name = 'ids[]';
                id.value = box.value;
                form.append(id);
            });
            form.append(batchUpdate);
            showForm(form, 'Update selected days');
        });
    }
    if (editLinks.length) {
        editSelect = document.createElement('select');
        editSelect.setAttribute('aria-label', 'Record to edit');
        buttons.append(editSelect);
        editButton = button('', (event) => openRemote(editSelect.value, event.currentTarget));
        editButton.classList.add('icon-button');
        editButton.setAttribute('aria-label', 'Edit selected record');
        editButton.title = 'Edit selected record';
        editButton.append(icon('edit'));
        editSelect.addEventListener('change', () => { editButton.disabled = !editSelect.value; });
        editLinks.forEach(({link}) => link.addEventListener('click', (event) => {
            event.preventDefault();
            openRemote(link.href, link);
        }));
    }
    dialog.addEventListener('submit', async (event) => {
        event.preventDefault();
        const form = event.target;
        if (form.dataset.submitting) return;
        form.dataset.submitting = 'true';
        const submit = event.submitter;
        const data = new FormData(form);
        if (submit?.name) data.append(submit.name, submit.value);
        if (submit) submit.disabled = true;
        dialog.querySelector('.error')?.remove();
        try {
            const response = await fetch(form.getAttribute('action') || location.href, {method: 'POST', body: data, headers: serverList ? {Accept: 'application/json'} : {}});
            if (response.status === 429) throw requestError(response);
            if (serverList && response.ok && response.headers.get('Content-Type')?.includes('application/json')) {
                const result = await response.json();
                location.assign(result.redirect);
                return;
            }
            if (response.redirected) {
                location.assign(response.url);
                return;
            }
            const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
            throw new Error(doc.querySelector('.error')?.textContent || 'Unable to save. Refresh the page and try again.');
        } catch (error) {
            const notice = document.createElement('p');
            notice.className = 'error';
            notice.setAttribute('role', 'alert');
            notice.textContent = error.message;
            form.before(notice);
        } finally {
            delete form.dataset.submitting;
            if (submit) submit.disabled = false;
        }
    });
    apply();
    if (baseUrl.href !== location.href && localForm) showForm(localForm, localTitle);
});

document.addEventListener('click', (event) => {
    const button = event.target.closest('button');
    const singleMessage = button?.name === 'delete_message';
    const action = singleMessage ? 'delete' : button?.value || button?.form?.querySelector('input[name="action"]')?.value;
    if (['delete', 'delete_user', 'delete_role'].includes(action)) {
        if (!window.confirm(singleMessage ? 'Are you sure you want to delete this message?' : 'Are you sure you want to delete the selected records?')) event.preventDefault();
    }
});
