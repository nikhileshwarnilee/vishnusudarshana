<?php $_SESSION['billing_mobile_csrf'] ??= bin2hex(random_bytes(32)); ?>
<style>
    #customerMobileDialog { box-sizing:border-box; width:min(420px,calc(100% - 24px)); padding:18px; border:1px solid #cadbce; border-radius:12px; color:#1e2d25; background:#fff; }
    #customerMobileDialog::backdrop { background:#152b2280; }
    #customerMobileDialog h2 { margin:0 0 8px; font-size:1.2rem; }
    #customerMobileDialog label { display:block; }
    #customerMobileDialog input { box-sizing:border-box; width:100%; min-height:42px; padding:8px; border:1px solid #becec3; border-radius:7px; font:inherit; font-size:16px; }
    #customerMobileDialog p { margin:8px 0; }
    #customerMobileError { color:#931e1e; }
    .customer-mobile-actions { display:flex; justify-content:flex-end; gap:8px; margin-top:16px; }
    .customer-mobile-actions button { min-height:40px; padding:7px 12px; border:1px solid #b8cbbe; border-radius:7px; color:#114c2e; background:#fff; font:inherit; cursor:pointer; }
    .customer-mobile-actions button[type="submit"] { color:#fff; background:#17643c; border-color:#17643c; }
</style>
<dialog id="customerMobileDialog" aria-labelledby="customerMobileTitle">
    <form id="customerMobileForm">
        <h2 id="customerMobileTitle">Edit mobile number</h2>
        <p id="customerMobileName"></p>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['billing_mobile_csrf'], ENT_QUOTES, 'UTF-8') ?>">
        <label for="customerMobileValue">Mobile number</label>
        <input id="customerMobileValue" name="mobile" type="tel" autocomplete="tel" aria-describedby="customerMobileHint" required>
        <p id="customerMobileHint">Use +91 for India or enter a different country code.</p>
        <p id="customerMobileError" role="status"></p>
        <div class="customer-mobile-actions">
            <button type="button" id="cancelCustomerMobile">Cancel</button>
            <button type="submit">Save mobile number</button>
        </div>
    </form>
</dialog>
<script>
(function () {
    var dialog = document.getElementById('customerMobileDialog');
    var form = document.getElementById('customerMobileForm');
    var mobile = document.getElementById('customerMobileValue');
    var error = document.getElementById('customerMobileError');
    var submit = form.querySelector('button[type="submit"]');
    var cancel = document.getElementById('cancelCustomerMobile');
    var customerId;

    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-edit-customer-mobile]');
        if (!button) return;
        var customer = button.closest('[data-mobile-customer-id]');
        customerId = customer.dataset.mobileCustomerId;
        document.getElementById('customerMobileName').textContent = button.dataset.customerName;
        mobile.value = customer.querySelector('[data-mobile-display]').textContent.trim() || '+91';
        error.textContent = '';
        dialog.showModal();
        mobile.focus();
    });
    cancel.addEventListener('click', function () { dialog.close(); });
    dialog.addEventListener('cancel', function (event) {
        if (submit.disabled) event.preventDefault();
    });

    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (submit.disabled) return;
        var data = new FormData(form);
        data.set('customer_id', customerId);
        submit.disabled = cancel.disabled = true;
        error.textContent = '';
        try {
            var response = await fetch('update_customer_mobile.php', {
                method: 'POST', headers: {'Accept': 'application/json'}, body: data
            });
            var result = await response.json().catch(function () { return null; });
            if (!response.ok || !result || !result.success) {
                throw new Error((result && (result.error || result.message)) || 'Could not update the mobile number.');
            }
            document.querySelectorAll('[data-mobile-customer-id]').forEach(function (customer) {
                if (customer.dataset.mobileCustomerId !== customerId) return;
                customer.querySelector('[data-mobile-display]').textContent = result.mobile;
                customer.querySelectorAll('[data-mobile-required]').forEach(function (button) { button.hidden = false; });
            });
            document.dispatchEvent(new CustomEvent('billing-mobile-updated'));
            dialog.close();
        } catch (failure) {
            error.textContent = failure.message;
        } finally {
            submit.disabled = cancel.disabled = false;
        }
    });
}());
</script>
