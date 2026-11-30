(function () {
    var feedback = document.getElementById('billingFeedback');
    var dialog = document.getElementById('billingDialog');
    var form = document.getElementById('billingActionForm');
    var amount = document.getElementById('billingAmount');
    var submit = document.getElementById('billingActionSubmit');
    var state = null;
    var busy = false;

    function showFeedback(element, message, error) {
        element.textContent = message;
        element.hidden = !message;
        element.classList.toggle('error', Boolean(error));
    }

    function jsonRequest(url, options) {
        return fetch(url, Object.assign({
            headers: {'Accept': 'application/json'},
            credentials: 'same-origin'
        }, options)).then(function (response) {
            return response.json().then(function (data) {
                if (!response.ok || data.success === false || data.error) {
                    throw new Error(data.error || data.message || 'The request could not be completed.');
                }
                return data;
            });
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

    function sendReminder(button, row) {
        var customer = row && row.dataset.customerName;
        var question = customer
            ? 'Send a WhatsApp reminder for the current balance to ' + customer + '?'
            : 'Send WhatsApp reminders to all customers with dues, including customers outside the current filters?';
        if (!window.confirm(question)) return;
        button.disabled = true;
        var fields = new URLSearchParams({action: row ? 'send_due_reminder' : 'send_to_all'});
        if (row) fields.set('customer_id', row.dataset.customerId);
        post('send_due_reminder.php', fields)
            .then(function (data) {
                showFeedback(feedback, data.message || ('Reminder sent to ' + customer + '.'));
            })
            .catch(function (error) { showFeedback(feedback, error.message, true); })
            .finally(function () { button.disabled = false; });
    }

    document.addEventListener('click', function (event) {
        document.querySelectorAll('.billing-more[open]').forEach(function (menu) {
            if (!menu.contains(event.target)) menu.open = false;
        });
        var control = event.target.closest('[data-billing-action]');
        if (!control) return;
        var action = control.dataset.billingAction;
        var row = control.closest('.billing-row-actions');
        if (action === 'collect' || action === 'message') openDialog(action, row);
        if (action === 'remind' || action === 'remind-all') sendReminder(control, row);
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
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (!state || busy || submit.disabled) return;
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
