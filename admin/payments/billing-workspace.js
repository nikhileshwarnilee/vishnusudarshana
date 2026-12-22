(function () {
    var feedback = document.getElementById('billingFeedback');
    var dialog = document.getElementById('billingDialog');
    var form = document.getElementById('billingActionForm');
    var amount = document.getElementById('billingAmount');
    var submit = document.getElementById('billingActionSubmit');
    var state = null;
    var busy = false;
    var sendingReminders = false;

    function showFeedback(element, message, error) {
        element.textContent = message;
        element.hidden = !message;
        element.classList.toggle('error', Boolean(error));
    }

    function jsonRequest(url, options) {
        return fetch(url, Object.assign({
            headers: {'Accept': 'application/json'},
            credentials: 'same-origin'
        }, options)).then(async function (response) {
            var data = await response.json().catch(function () { return null; });
            if (!response.ok || !data || data.success === false || data.error) {
                var error = new Error((data && (data.error || data.message)) || 'The request could not be completed.');
                error.status = response.status;
                throw error;
            }
            return data;
        });
    }

    function post(url, fields) {
        return jsonRequest(url, {method: 'POST', body: fields});
    }

    function showBalance(balance) {
        state.balance = Number(balance);
        var pending = document.getElementById('billingPendingAmount');
        pending.textContent = state.balance > 0
            ? '₹' + state.balance.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2})
            : '₹0.00';
        amount.max = state.balance.toFixed(2);
        submit.disabled = state.balance <= 0;
        if (submit.disabled) {
            showFeedback(document.getElementById('billingDialogFeedback'), 'There is no outstanding balance for this customer.', true);
        }
    }

    function openDialog(kind, row) {
        var isCollection = kind === 'collect';
        var current = {
            kind: kind,
            customerId: row.dataset.customerId,
            invoiceId: Number(row.dataset.invoiceId),
            balance: 0
        };
        state = current;
        form.reset();
        var collect = document.getElementById('billingCollectFields');
        var message = document.getElementById('billingMessageFields');
        collect.hidden = collect.disabled = !isCollection;
        message.hidden = message.disabled = isCollection;
        var dialogFeedback = document.getElementById('billingDialogFeedback');
        showFeedback(dialogFeedback, '');
        document.getElementById('billingDialogTitle').textContent = isCollection ? 'Collect payment' : 'Send WhatsApp message';
        document.getElementById('billingDialogCustomer').textContent = row.dataset.customerName;
        submit.textContent = isCollection ? 'Save payment' : 'Send message';
        submit.disabled = isCollection;
        document.getElementById('billingAllocation').textContent = current.invoiceId
            ? 'Pending on INV-' + current.invoiceId : 'Oldest pending invoices first';
        document.getElementById('billingPendingAmount').textContent = 'Checking balance…';
        dialog.showModal();
        if (!isCollection) {
            document.getElementById('billingMessage').focus();
        } else if (current.invoiceId > 0) {
            showBalance(row.dataset.balance);
            amount.focus();
        } else {
            jsonRequest('get_customer_dues.php?id=' + encodeURIComponent(current.customerId))
                .then(function (data) {
                    if (state !== current || !dialog.open) return;
                    showBalance(data.collectible_due);
                    if (!submit.disabled) amount.focus();
                })
                .catch(function (error) {
                    if (state === current && dialog.open) showFeedback(dialogFeedback, error.message, true);
                });
        }
    }

    async function loadInvoices(panel, url, moveFocus) {
        if (panel.getAttribute('aria-busy') === 'true') return;
        var target = panel.querySelector('.billing-invoice-panel') || panel;
        var status = target.querySelector(':scope > [role="status"]') || document.createElement('p');
        status.setAttribute('role', 'status');
        status.textContent = 'Loading invoices…';
        target.prepend(status);
        panel.setAttribute('aria-busy', 'true');
        try {
            var response = await fetch(url, {credentials: 'same-origin'});
            if (!response.ok) throw new Error();
            var page = new DOMParser().parseFromString(await response.text(), 'text/html');
            var results = page.querySelector('[data-invoice-results]');
            if (!results) throw new Error();
            target.replaceChildren(results);
            panel.dataset.loaded = 'true';
            if (moveFocus && !panel.hidden) {
                results.tabIndex = -1;
                results.focus();
            }
        } catch {
            status.textContent = 'Could not load invoices. Try again.';
            delete panel.dataset.loaded;
        } finally {
            panel.removeAttribute('aria-busy');
        }
    }

    function sendCustomerReminder(customerId, invoiceId, job) {
        var fields = new URLSearchParams({action: job ? 'send_bulk_due_reminder' : 'send_due_reminder', customer_id: customerId});
        if (invoiceId > 0) fields.set('invoice_id', invoiceId);
        if (job) fields.set('job', job);
        return post('send_due_reminder.php', fields);
    }

    async function sendReminder(button, row) {
        var customer = row.dataset.customerName;
        var invoiceId = Number(row.dataset.invoiceId);
        var reminderScope = invoiceId > 0 ? 'the balance on INV-' + invoiceId : 'their total outstanding balance';
        if (sendingReminders || !window.confirm('Send a WhatsApp reminder to ' + customer + ' for ' + reminderScope + '?')) return;
        sendingReminders = true;
        button.disabled = true;
        showFeedback(feedback, 'Sending reminder to ' + customer + '…');
        feedback.scrollIntoView({block: 'nearest'});
        try {
            await sendCustomerReminder(row.dataset.customerId, invoiceId);
            showFeedback(feedback, 'Reminder sent to ' + customer + (invoiceId > 0 ? ' for INV-' + invoiceId : '') + '.');
        } catch (error) {
            showFeedback(feedback, error.message, true);
        } finally {
            sendingReminders = false;
            button.disabled = false;
        }
    }

    async function sendBulkReminders(button) {
        if (sendingReminders || !window.confirm('Send a WhatsApp reminder to all customers with outstanding balances, including customers outside these filters? Keep this page open until sending finishes.')) return;
        sendingReminders = true;
        button.disabled = true;
        showFeedback(feedback, 'Checking which customers have dues…');
        feedback.scrollIntoView({block: 'nearest'});
        var sent = 0;
        var failed = 0;
        try {
            var recipients = await post('send_due_reminder.php', new URLSearchParams({action: 'due_reminder_recipients'}));
            var ids = recipients.customer_ids;
            for (var i = 0; i < ids.length; i++) {
                showFeedback(feedback, 'Sending WhatsApp reminders (' + (i + 1) + ' of ' + ids.length + ')…');
                try {
                    await sendCustomerReminder(ids[i], 0, recipients.job);
                    sent++;
                } catch (error) {
                    if (error.status === 401 || error.status === 403) {
                        throw new Error('Your billing access changed. ' + (ids.length - i) + ' reminders were not sent.');
                    }
                    failed++;
                }
            }
            var result = 'Reminders sent: ' + sent + '.';
            if (failed) result += ' Failed: ' + failed + '.';
            if (recipients.skipped) result += ' Skipped without a name or valid mobile number: ' + recipients.skipped + '.';
            showFeedback(feedback, result, failed > 0);
        } catch (error) {
            showFeedback(feedback, 'Reminders sent: ' + sent + '. ' + error.message, true);
        } finally {
            sendingReminders = false;
            button.disabled = false;
        }
    }

    document.addEventListener('click', async function (event) {
        document.querySelectorAll('.billing-more[open]').forEach(function (menu) {
            if (!menu.contains(event.target)) menu.open = false;
        });
        var toggle = event.target.closest('[data-invoice-toggle]');
        if (toggle) {
            var panel = document.getElementById(toggle.getAttribute('aria-controls'));
            panel.hidden = !panel.hidden;
            toggle.setAttribute('aria-expanded', String(!panel.hidden));
            if (!panel.hidden && !panel.dataset.loaded) loadInvoices(panel, panel.dataset.invoiceUrl, false);
            return;
        }
        var invoicePage = event.target.closest('[data-invoice-page]');
        if (invoicePage && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
            event.preventDefault();
            if (window.billingFlushNotes && !await window.billingFlushNotes()) return;
            var url = new URL(invoicePage.href);
            url.searchParams.set('inline', '1');
            loadInvoices(invoicePage.closest('[data-invoice-url]'), url, true);
            return;
        }
        var control = event.target.closest('[data-billing-action]');
        if (!control) return;
        var action = control.dataset.billingAction;
        var row = control.closest('.billing-row-actions');
        if (action === 'collect' || action === 'message') openDialog(action, row);
        if (action === 'remind') sendReminder(control, row);
        if (action === 'remind-all') sendBulkReminders(control);
        if (action === 'full' && state.balance > 0) {
            amount.value = state.balance.toFixed(2);
            amount.focus();
        }
        if (action === 'close' && !busy) dialog.close();
        if (action === 'delete' && !window.confirm('Delete this invoice?')) event.preventDefault();
    });

    if (!form) return;
    dialog.addEventListener('cancel', function (event) {
        if (busy) event.preventDefault();
    });
    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (!state || busy || submit.disabled) return;
        if (state.kind === 'collect' && window.billingFlushNotes && !await window.billingFlushNotes()) {
            showFeedback(document.getElementById('billingDialogFeedback'), 'Save or resolve the staff note before collecting payment.', true);
            return;
        }
        if (busy || !dialog.open) return;
        var current = state;
        var dialogFeedback = document.getElementById('billingDialogFeedback');
        var fields = new FormData(form);
        fields.set('customer_id', current.customerId);
        var url;
        if (current.kind === 'collect') {
            fields.set('invoice_id', current.invoiceId);
            fields.set('require_exact_amount', '1');
            url = 'collect-payment.php';
        } else {
            fields.set('action', 'custom_msg');
            url = 'send_due_reminder.php';
        }
        busy = true;
        submit.disabled = true;
        showFeedback(dialogFeedback, '');
        post(url, fields).then(function () {
            if (current.kind === 'collect') {
                var page = new URL(window.location.href);
                page.searchParams.set('msg', 'collected');
                window.location.replace(page);
                return;
            }
            busy = false;
            dialog.close();
            showFeedback(feedback, 'WhatsApp message sent to ' + document.getElementById('billingDialogCustomer').textContent + '.');
        }).catch(function (error) {
            busy = false;
            submit.disabled = false;
            showFeedback(dialogFeedback, error.message, true);
        });
    });
}());
