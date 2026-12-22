<?php if (!isset($billingRows)) { http_response_code(404); exit; } ?>
<?php if (!$billingRows): ?>
    <p class="billing-empty"><?= $isDues ? 'No customers match these filters.' : 'No invoices match these filters.' ?></p>
<?php else: ?>
    <div class="billing-table-wrap">
        <table class="billing-table">
            <thead><tr>
                <th scope="col"><?= $isDues ? 'Customer' : 'Invoice' ?></th>
                <th scope="col"><?= $isDues ? 'Invoices' : 'Customer' ?></th>
                <th scope="col" class="number">Billed</th><th scope="col" class="number">Paid</th><th scope="col" class="number">Balance</th>
                <th scope="col">Pending days</th><th scope="col">Staff note</th><th scope="col">Actions</th>
            </tr></thead>
            <tbody>
            <?php foreach ($billingRows as $bill): ?>
                <?php
                $billCustomerId = (int) $bill['customer_id'];
                $canEditRowMobile = $billCustomerId > 0 && $canEditCustomerMobile;
                $billName = $bill['customer_name'] ?: 'Customer #' . $billCustomerId;
                $billId = $isDues ? 0 : (int) $bill['id'];
                $recordId = $isDues ? $billCustomerId : $billId;
                $followUp = $followUps[$recordId] ?? ['note' => '', 'revision' => 0];
                $days = $bill['pending_days'];
                $balance = (float) $bill['balance'];
                $mobile = trim((string) $bill['mobile']);
                $showCustomerInvoices = $isDues && $canViewInvoices && (int) $bill['invoice_count'] > 0;
                $invoicePanelId = 'billingInvoices-' . $billCustomerId;
                ?>
                <tr data-mobile-customer-id="<?= $billCustomerId ?>">
                    <?php if ($isDues): ?>
                        <td data-label="Customer"><strong><?= $esc($billName) ?></strong><small data-mobile-display><?= $esc($mobile) ?></small><small><?= $esc($bill['address']) ?></small></td>
                        <td data-label="Invoices">
                            <?php if ($showCustomerInvoices): ?>
                                <button type="button" class="billing-button small" aria-expanded="false" aria-controls="<?= $invoicePanelId ?>" data-invoice-toggle><?= (int) $bill['invoice_count'] ?> <?= (int) $bill['invoice_count'] === 1 ? 'invoice' : 'invoices' ?></button>
                            <?php else: ?>
                                <?= (int) $bill['invoice_count'] ?>
                            <?php endif; ?>
                            <?php if (in_array($sort, ['invoice_date', 'added'], true) && $bill[$sort]): ?>
                                <small><?= $sort === 'added' ? 'Added ' : '' ?><?= $esc(substr($bill[$sort], 0, 10)) ?></small>
                            <?php endif; ?>
                        </td>
                    <?php else: ?>
                        <td data-label="Invoice"><a href="view-invoice.php?id=<?= $billId ?>"><strong>INV-<?= $billId ?></strong></a><small><?= $esc($bill['invoice_date']) ?> · <?= (int) $bill['total_qty'] ?> qty</small>
                            <?php if ($sort === 'added'): ?><small>Added <?= $esc(substr((string) $bill['added'], 0, 16)) ?></small><?php endif; ?>
                            <?php if ($bill['items']): ?><small class="billing-item-name"><?= $esc($bill['items']) ?></small><?php endif; ?>
                            <?php if ($bill['notes']): ?><small class="billing-item-name"><?= $esc($bill['notes']) ?></small><?php endif; ?>
                        </td>
                        <td data-label="Customer"><strong><?= $esc($billName) ?></strong><small data-mobile-display><?= $esc($mobile) ?></small></td>
                    <?php endif; ?>
                    <td data-label="Billed" class="number"><?= $money($bill['billed']) ?></td>
                    <td data-label="Paid" class="number"><?= $money($bill['paid']) ?></td>
                    <td data-label="Balance" class="number"><span class="billing-balance <?= $balance > 0 ? 'has-due' : '' ?>"><?= $money($balance) ?></span></td>
                    <td data-label="Pending days" class="billing-age">
                        <?php if ($balance <= 0): ?>—<?php elseif ($days === null): ?>Unknown<?php else: ?>
                            <strong><?= (int) $days ?> <?= (int) $days === 1 ? 'day' : 'days' ?></strong>
                            <small>Since <?= $esc($bill['pending_since']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td data-label="Staff note" class="billing-note">
                        <?php if ($canWriteNote): ?>
                            <textarea rows="2" maxlength="2000" data-follow-up="<?= $view ?>" data-record-id="<?= $recordId ?>" data-revision="<?= (int) $followUp['revision'] ?>"
                                aria-label="Staff note for <?= $isDues ? $esc($billName) : 'INV-' . $billId ?>" placeholder="Add note…"><?= $esc($followUp['note']) ?></textarea>
                            <small role="status"></small><button type="button" class="billing-button small" data-note-retry hidden>Retry save</button>
                        <?php else: ?>
                            <span><?= $followUp['note'] !== '' ? $esc($followUp['note']) : '—' ?></span>
                        <?php endif; ?>
                    </td>
                    <td data-label="Actions">
                        <div class="billing-row-actions" data-customer-id="<?= $billCustomerId ?>" data-customer-name="<?= $esc($billName) ?>" data-invoice-id="<?= $billId ?>" data-balance="<?= number_format($balance, 2, '.', '') ?>">
                            <?php if ($canCollect && $balance > 0 && $billCustomerId > 0): ?><button type="button" class="billing-button primary small" data-billing-action="collect">Collect</button><?php endif; ?>
                            <?php if (!$isDues): ?><a class="billing-button small" href="view-invoice.php?id=<?= $billId ?>">View</a><?php endif; ?>
                            <?php if ($canRemind && $balance > 0 && $billCustomerId > 0): ?><button type="button" class="billing-button small" data-billing-action="remind" data-mobile-required <?= $mobile === '' ? 'hidden' : '' ?>><?= $isDues ? 'Send dues reminder' : 'Send invoice reminder' ?></button><?php endif; ?>
                            <?php if ($canMessage && $billCustomerId > 0): ?><button type="button" class="billing-button small" data-billing-action="message" data-mobile-required <?= $mobile === '' ? 'hidden' : '' ?>>Custom WhatsApp message</button><?php endif; ?>
                            <?php if ($canEditRowMobile || ($billCustomerId > 0 && $canViewPayments) || (!$isDues && $canViewInvoices)): ?>
                                <details class="billing-more">
                                    <summary class="billing-button small">More</summary>
                                    <div class="billing-more-actions">
                                        <?php if ($canEditRowMobile): ?><button type="button" data-edit-customer-mobile data-customer-name="<?= $esc($billName) ?>">Edit mobile</button><?php endif; ?>
                                        <?php if (!$isDues && $canViewInvoices && $billCustomerId > 0): ?><a href="view-customer-invoices.php?id=<?= $billCustomerId ?>">Invoice history</a><?php endif; ?>
                                        <?php if ($billCustomerId > 0 && $canViewPayments): ?><a href="view-customer-payments.php?id=<?= $billCustomerId ?>">Payment history</a><?php endif; ?>
                                        <?php if ($billId > 0 && $canEditInvoices): ?><a href="edit-invoice.php?id=<?= $billId ?>">Edit invoice</a><?php endif; ?>
                                        <?php if ($billId > 0 && $canDeleteInvoices): ?><a class="danger" href="delete-invoice.php?id=<?= $billId ?>" data-billing-action="delete">Delete invoice</a><?php endif; ?>
                                    </div>
                                </details>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php if ($showCustomerInvoices): ?>
                    <tr class="billing-invoice-row" id="<?= $invoicePanelId ?>" data-invoice-url="<?= $esc($billingUrl(['view' => 'invoices', 'customer_id' => $billCustomerId, 'search' => '', 'status' => 'all', 'inline' => 1])) ?>" hidden>
                        <td colspan="8"><div class="billing-invoice-panel"></div></td>
                    </tr>
                <?php endif; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <nav class="billing-pagination" aria-label="Page navigation">
        <span><?= $offset + 1 ?>–<?= $offset + count($billingRows) ?> of <?= (int) $billingTotals['row_count'] ?> · Page <?= $page ?> of <?= $totalPages ?></span>
        <div class="billing-actions">
            <?php if ($page > 1): ?><a class="billing-button small" href="<?= $esc($billingUrl(['page' => $page - 1])) ?>" <?= $inlineInvoices ? 'data-invoice-page' : '' ?>>Previous</a><?php endif; ?>
            <?php
            $numbers = array_unique(array_merge([1], range(max(1, $page - 2), min($totalPages, $page + 2)), [$totalPages]));
            $lastNumber = 0;
            foreach ($numbers as $number): ?>
                <?php if ($number > $lastNumber + 1): ?><span>…</span><?php endif; ?>
                <?php if ($page === $number): ?>
                    <span class="billing-button small primary" aria-current="page"><?= $number ?></span>
                <?php else: ?>
                    <a class="billing-button small" aria-label="Page <?= $number ?>" href="<?= $esc($billingUrl(['page' => $number])) ?>" <?= $inlineInvoices ? 'data-invoice-page' : '' ?>><?= $number ?></a>
                <?php endif; ?>
            <?php $lastNumber = $number; endforeach; ?>
            <?php if ($page < $totalPages): ?><a class="billing-button small" href="<?= $esc($billingUrl(['page' => $page + 1])) ?>" <?= $inlineInvoices ? 'data-invoice-page' : '' ?>>Next</a><?php endif; ?>
        </div>
    </nav>
<?php endif; ?>
