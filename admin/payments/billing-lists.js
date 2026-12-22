(function () {
    'use strict';
    const results = document.getElementById('billingResults');
    if (!results) return;
    const filters = document.querySelector('.billing-filters');
    const fields = filters.elements;
    const sorting = document.querySelector('.billing-sort');
    const sortFields = sorting.elements;
    const tabs = Array.from(document.querySelectorAll('.billing-tabs a'));
    const csrf = document.querySelector('.billing').dataset.noteCsrf;
    const pending = new Set();
    const saved = new Map();
    const keyFor = input => input.dataset.followUp + ':' + input.dataset.recordId;

    function report(input, text, failed = false) {
        const status = input.nextElementSibling;
        status.classList.toggle('error', failed);
        status.textContent = text;
        status.nextElementSibling.hidden = !failed;
    }

    // Serialize changes per row so an earlier response cannot replace newer typing.
    function save(input) {
        clearTimeout(input.saveTimer);
        if (input.saving) return input.saving;
        const value = input.value;
        if (value === input.defaultValue && !input.uncertain) {
            pending.delete(input);
            report(input, '');
            return Promise.resolve(true);
        }
        const body = new URLSearchParams({
            csrf_token: csrf, note_scope: input.dataset.followUp,
            record_id: input.dataset.recordId, revision: input.dataset.revision, note: value
        });
        report(input, 'Saving…');
        input.saving = fetch('invoice-list.php', {
            method: 'POST', body, keepalive: true, headers: {Accept: 'application/json'}
        }).then(async response => {
            const data = await response.json();
            if (!response.ok || !data.success) throw new Error(data.message || 'Save failed.');
            input.dataset.revision = data.revision;
            input.defaultValue = value;
            input.uncertain = false;
            saved.set(keyFor(input), {value, revision: data.revision});
            input.saving = null;
            if (input.value !== value) return save(input);
            pending.delete(input);
            report(input, 'Saved');
            return true;
        }).catch(error => {
            input.saving = null;
            input.uncertain = true;
            report(input, 'Not saved. ' + error.message, true);
            return false;
        });
        return input.saving;
    }

    document.addEventListener('input', event => {
        const input = event.target;
        if (!input.matches('textarea[data-follow-up]')) return;
        pending.add(input);
        report(input, 'Saving…');
        clearTimeout(input.saveTimer);
        input.saveTimer = setTimeout(() => save(input), 300);
    });
    document.addEventListener('focusout', event => {
        if (pending.has(event.target)) save(event.target);
    });
    document.addEventListener('click', event => {
        const retry = event.target.closest('[data-note-retry]');
        if (retry) save(retry.parentElement.querySelector('textarea'));
    });
    window.addEventListener('beforeunload', event => {
        if (!pending.size) return;
        pending.forEach(save);
        event.preventDefault();
        event.returnValue = '';
    });
    async function flushNotes() {
        const ok = (await Promise.all(Array.from(pending, save))).every(Boolean);
        if (pending.size) pending.values().next().value.focus();
        return ok && !pending.size;
    }
    window.billingFlushNotes = flushNotes;
    filters.addEventListener('submit', async event => {
        if (!pending.size) return;
        event.preventDefault();
        if (await flushNotes()) filters.submit();
    });

    function orderHint() {
        const descending = sortFields.direction.value === 'desc';
        const hints = {
            invoice_date: descending ? 'Latest invoice first.' : 'Oldest invoice first.',
            added: descending ? 'Most recently added first.' : 'Earliest added first.',
            pending: descending ? 'Longest pending first.' : 'Shortest pending first.',
            balance: descending ? 'Largest balance first.' : 'Smallest balance first.'
        };
        document.getElementById('billingSortHint').textContent = hints[sortFields.sort.value];
    }
    sorting.addEventListener('change', async () => {
        if (pending.size && !await flushNotes()) {
            sorting.reset();
            orderHint();
            return;
        }
        orderHint();
        sorting.submit();
    });
    orderHint();

    // Only cache pages for this document's filters and permitted tabs. A normal
    // link request still works while a batch is loading, on expiry or on failure.
    const cache = new Map();
    const firstUrl = new URL(results.dataset.url, location.href);
    const urls = new Set([firstUrl.href, ...tabs.map(tab => tab.href)]);
    const deadline = Date.now() + 90000;
    const abort = new AbortController();
    function invalidate() {
        abort.abort();
        cache.clear();
    }
    document.addEventListener('billing-mobile-updated', invalidate);
    window.addEventListener('pageshow', event => {
        if (event.persisted) invalidate();
    });
    function pageKey(url, page) {
        const key = new URL(url, location.href);
        key.searchParams.set('page', String(page));
        return key.href;
    }
    const totals = {};
    document.querySelectorAll('[data-total]').forEach(el => totals[el.dataset.total] = el.textContent);
    cache.set(pageKey(firstUrl, results.dataset.page), {
        html: results.innerHTML, totals, view: fields.view.value, status: fields.status.value,
        sort: sortFields.sort.value, direction: sortFields.direction.value
    });
    async function preload() {
        // Alternate tabs between batches so the other list is ready early.
        const queue = Array.from(urls, url => ({
            url, page: url === firstUrl.href && results.dataset.page === '1' ? 2 : 1
        }));
        while (queue.length && !abort.signal.aborted && Date.now() < deadline) {
            const {url, page} = queue.shift();
            if (url === firstUrl.href && Number(results.dataset.pages) === 1) continue;
            const request = new URL(pageKey(url, page));
            request.searchParams.set('preload', '1');
            try {
                const response = await fetch(request, {
                    signal: abort.signal, cache: 'no-store', priority: 'low', headers: {Accept: 'application/json'}
                });
                if (!response.ok) continue;
                const {pages, next, ...info} = await response.json();
                if (abort.signal.aborted) return;
                for (const [number, html] of Object.entries(pages)) {
                    cache.set(pageKey(url, number), {...info, html});
                }
                if (next && next > page) queue.push({url, page: next});
            } catch {
                // Leave any uncached pages to normal server navigation.
            }
        }
    }
    if ('requestIdleCallback' in window) requestIdleCallback(preload, {timeout: 1000});
    else setTimeout(preload, 100);
    setTimeout(invalidate, 90000);

    function showPage(data) {
        filters.reset();
        const dues = data.view === 'dues';
        for (const key of ['view', 'status']) fields[key].value = data[key];
        for (const key of ['sort', 'direction']) sortFields[key].value = data[key];
        fields.search.placeholder = dues ? 'Name, mobile or address' : 'Invoice, customer, mobile or item';
        fields.status.querySelector('[value="paid"]').textContent = dues ? 'No dues' : 'Paid';
        filters.querySelector('.billing-clear').href = 'invoice-list.php?view=' + data.view;
        orderHint();
        tabs.forEach(tab => {
            if (new URL(tab.href).searchParams.get('view') === data.view) tab.setAttribute('aria-current', 'page');
            else tab.removeAttribute('aria-current');
        });
        const bulk = document.querySelector('[data-billing-action="remind-all"]');
        if (bulk) bulk.hidden = !dues;
        document.querySelectorAll('[data-total]').forEach(el => el.textContent = data.totals[el.dataset.total]);
        results.innerHTML = data.html;
        results.querySelectorAll('[data-follow-up]').forEach(input => {
            const note = saved.get(keyFor(input));
            if (note && note.revision > Number(input.dataset.revision)) {
                input.dataset.revision = note.revision;
                input.defaultValue = input.value = note.value;
            }
        });
        results.tabIndex = -1;
        results.focus({preventScroll: true});
        if (results.getBoundingClientRect().top < 0) results.scrollIntoView({block: 'start'});
    }
    function lookup(url) {
        const requested = new URL(url);
        if (requested.href === initialAddress) return cache.get(pageKey(firstUrl, results.dataset.page));
        return Date.now() < deadline && cache.get(pageKey(requested, requested.searchParams.get('page') || 1));
    }
    const initialAddress = location.href;
    document.addEventListener('click', async event => {
        const link = event.target.closest('.billing-tabs a, #billingResults .billing-pagination a:not([data-invoice-page]), .billing-clear');
        if (!link || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (pending.size && !await flushNotes()) return;
        const data = lookup(link.href);
        if (!data) return location.assign(link.href);
        history.pushState(null, '', link.href);
        showPage(data);
    });
    window.addEventListener('popstate', async () => {
        if (pending.size && !await flushNotes()) return;
        const data = lookup(location.href);
        if (data) showPage(data);
        else location.reload();
    });
}());
