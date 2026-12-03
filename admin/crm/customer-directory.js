(function () {
    const searchForm = document.getElementById('directorySearchForm');
    const search = document.getElementById('directorySearch');
    const results = document.getElementById('directoryResults');
    const feedback = document.getElementById('directoryFeedback');
    const addForm = document.querySelector('.directory-fields');
    let searchTimer;
    let searchRequest;

    function showFeedback(element, message) {
        element.textContent = message;
        element.hidden = message === '';
    }

    async function loadResults(url) {
        if (searchRequest) searchRequest.abort();
        const request = new AbortController();
        searchRequest = request;
        results.setAttribute('aria-busy', 'true');
        const fragment = new URL(url);
        fragment.searchParams.set('fragment', '1');
        try {
            const response = await fetch(fragment, {signal: request.signal});
            if (!response.ok || response.redirected) throw new Error('Could not load customers. Try searching again.');
            const html = await response.text();
            if (request.signal.aborted) return;
            results.innerHTML = html;
            history.replaceState(null, '', url);
            if (addForm) addForm.action = url;
        } catch (error) {
            if (!request.signal.aborted) showFeedback(feedback, error.message);
        } finally {
            if (searchRequest === request) results.removeAttribute('aria-busy');
        }
    }

    function searchUrl() {
        const url = new URL(searchForm.action);
        url.search = new URLSearchParams(new FormData(searchForm));
        return url;
    }

    search.addEventListener('input', function () {
        clearTimeout(searchTimer);
        if (searchRequest) searchRequest.abort();
        searchTimer = setTimeout(() => loadResults(searchUrl()), 250);
    });
    searchForm.addEventListener('submit', function (event) {
        event.preventDefault();
        clearTimeout(searchTimer);
        loadResults(searchUrl());
    });
    results.addEventListener('click', function (event) {
        const link = event.target.closest('[data-directory-page]');
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        clearTimeout(searchTimer);
        loadResults(new URL(link.href));
    });
    results.addEventListener('submit', function (event) {
        if (event.target.matches('[data-directory-delete]') && !window.confirm('Delete this manually added customer?')) {
            event.preventDefault();
        }
    });

    const nameSuggestions = document.getElementById('directoryExistingNames');
    if (nameSuggestions) {
        const nameInput = addForm.elements.namedItem('name');
        let nameTimer;
        nameInput.addEventListener('input', function () {
            clearTimeout(nameTimer);
            nameSuggestions.replaceChildren();
            const query = nameInput.value.trim();
            if (query.length < 2) return;
            nameTimer = setTimeout(async function () {
                const url = new URL(searchForm.action);
                url.search = new URLSearchParams({lookup: '1', search: query});
                try {
                    const response = await fetch(url, {headers: {'Accept': 'application/json'}});
                    if (!response.ok) return;
                    const matches = await response.json();
                    if (nameInput.value.trim() !== query) return;
                    nameSuggestions.replaceChildren(...matches.map(function (match) {
                        const option = document.createElement('option');
                        option.value = match.name;
                        option.label = match.mobile;
                        return option;
                    }));
                } catch {
                    nameSuggestions.replaceChildren();
                }
            }, 300);
        });
    }

    const dialog = document.getElementById('directoryMessageDialog');
    if (!dialog) return;
    const messageForm = document.getElementById('directoryMessageForm');
    const recipient = document.getElementById('directoryMessageRecipient');
    const messageFeedback = document.getElementById('directoryMessageFeedback');
    const send = messageForm.querySelector('button[type="submit"]');
    const cancel = document.getElementById('directoryMessageCancel');
    const message = messageForm.elements.namedItem('message');

    document.addEventListener('click', function (event) {
        const button = event.target.closest('[data-directory-message]');
        if (!button) return;
        const bulk = button.dataset.directoryMessage === 'all';
        messageForm.reset();
        messageForm.elements.namedItem('action').value = bulk ? 'bulk_send' : 'custom_msg';
        messageForm.elements.namedItem('profile_key').value = button.dataset.profileKey || '';
        messageForm.elements.namedItem('recipient_phone').value = button.dataset.customerPhone || '';
        recipient.textContent = bulk
            ? 'All customers with a valid mobile number across all pages and filters. Keep this page open until sending finishes.'
            : button.dataset.customerName + ' (' + button.dataset.customerPhone + ')';
        showFeedback(messageFeedback, '');
        dialog.showModal();
        message.focus();
    });
    cancel.addEventListener('click', () => dialog.close());
    dialog.addEventListener('cancel', function (event) {
        if (send.disabled) event.preventDefault();
    });

    async function sendRequest(data) {
        const response = await fetch(searchForm.action, {method: 'POST', headers: {'Accept': 'application/json'}, body: data});
        const result = await response.json().catch(() => null);
        if (!response.ok || !result || !result.success) {
            throw new Error(result?.message || 'Could not complete the WhatsApp request.');
        }
        return result;
    }

    messageForm.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (send.disabled) return;
        const data = new FormData(messageForm);
        const bulk = data.get('action') === 'bulk_send';
        if (bulk && !window.confirm('Send this WhatsApp message to all customers with a valid number?')) return;
        send.disabled = cancel.disabled = true;
        showFeedback(messageFeedback, 'Sending WhatsApp message…');
        let sent = 0;
        let failed = 0;
        try {
            const result = await sendRequest(data);
            let summary = result.message;
            if (bulk) {
                const next = new URLSearchParams({action: 'bulk_next', job: result.job, csrf_token: data.get('csrf_token')});
                for (let i = 0; i < result.total; i++) {
                    showFeedback(messageFeedback, 'Sending WhatsApp messages (' + (i + 1) + ' of ' + result.total + ')…');
                    const delivery = await sendRequest(next);
                    if (delivery.sent) sent++;
                    else failed++;
                }
                summary = 'WhatsApp messages sent: ' + sent + '. Failed: ' + failed + '.';
            }
            dialog.close();
            showFeedback(feedback, summary);
            feedback.scrollIntoView({block: 'nearest'});
        } catch (error) {
            showFeedback(messageFeedback, bulk ? 'Sending stopped. Confirmed sent: ' + sent + '. Failed: ' + failed + '. ' + error.message : error.message);
        } finally {
            send.disabled = cancel.disabled = false;
        }
    });
}());
