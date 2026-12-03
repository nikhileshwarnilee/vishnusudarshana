<?php
if (!isset($customers, $directoryUrl)) {
    http_response_code(404);
    return;
}
?>
<div class="directory-table-wrap">
    <table class="directory-table">
        <thead>
            <tr>
                <th scope="col">Customer</th>
                <th scope="col">Mobile</th>
                <th scope="col">Address / City</th>
                <th scope="col">Sources</th>
                <?php if ($canViewBirth): ?>
                    <th scope="col">Birth details</th>
                    <th scope="col">Birthday WhatsApp</th>
                <?php endif; ?>
                <th scope="col">Actions</th>
            </tr>
        </thead>
        <tbody>
        <?php if (!$customers): ?>
            <tr><td colspan="<?= $canViewBirth ? 7 : 5 ?>" class="directory-empty"><?= $birthdaysOnly && $search === '' ? 'No birthdays today.' : 'No customers found.' ?></td></tr>
        <?php endif; ?>
        <?php foreach ($customers as $customer): ?>
            <?php
            $phone = $customer['whatsapp_number'];
            $name = $customer['name'] ?: 'Customer';
            $cifUrl = '../cif/index.php?' . http_build_query($customer['cif_id'] > 0
                ? ['client_id' => $customer['cif_id']] : ['prefill_name' => $customer['name']]);
            ?>
            <tr>
                <td data-label="Customer">
                    <?php if ($canOpenCif): ?><a href="<?= $esc($cifUrl) ?>"><?= $esc($name) ?></a>
                    <?php else: ?><?= $esc($name) ?><?php endif; ?>
                </td>
                <td data-label="Mobile"><?= $esc($phone ?: $customer['mobile']) ?></td>
                <td data-label="Address / City"><?= $esc($customer['address']) ?></td>
                <td data-label="Sources"><?= $esc(implode(', ', array_keys($customer['sources']))) ?></td>
                <?php if ($canViewBirth): ?>
                    <td data-label="Birth details">
                        <?php if ($customer['dob'] !== null): ?>
                            <span data-no-date-format="1"><?= $esc((new DateTimeImmutable($customer['dob']))->format('d F Y')) ?></span>
                        <?php endif; ?>
                        <?php if ($customer['birth_time'] !== ''): ?><small><?= $esc($customer['birth_time']) ?></small><?php endif; ?>
                        <?php if ($customer['birth_place'] !== ''): ?><small><?= $esc($customer['birth_place']) ?></small><?php endif; ?>
                    </td>
                    <td data-label="Birthday WhatsApp">
                        <?php if ($phone !== ''): ?>
                            <?php $optedIn = isset($optIns[$phone]); ?>
                            <span><?= $optedIn ? 'Opted in' : 'No opt-in recorded' ?></span>
                            <?php if ($canEdit): ?>
                                <form method="post" action="<?= $esc($returnUrl) ?>" class="directory-inline">
                                    <input type="hidden" name="csrf_token" value="<?= $esc($csrf) ?>">
                                    <input type="hidden" name="action" value="birthday_opt_in">
                                    <input type="hidden" name="profile_key" value="<?= $esc($customer['key']) ?>">
                                    <input type="hidden" name="birthday_phone" value="<?= $esc($phone) ?>">
                                    <button type="submit" name="birthday_opt_in" value="<?= $optedIn ? '0' : '1' ?>" class="directory-button small"><?= $optedIn ? 'Remove opt-in' : 'Record opt-in' ?></button>
                                </form>
                            <?php endif; ?>
                        <?php else: ?>
                            No valid mobile
                        <?php endif; ?>
                    </td>
                <?php endif; ?>
                <td data-label="Actions">
                    <div class="directory-actions">
                        <?php if ($canMessage && $phone !== ''): ?>
                            <button type="button" class="directory-button small" data-directory-message="one" data-profile-key="<?= $esc($customer['key']) ?>" data-customer-name="<?= $esc($name) ?>" data-customer-phone="<?= $esc($phone) ?>">Send Message</button>
                        <?php endif; ?>
                        <?php if ($canEdit && $customer['cif_id'] > 0): ?>
                            <a class="directory-button small" href="<?= $esc($directoryUrl(['page' => $page, 'edit' => $customer['cif_id']])) ?>">Edit</a>
                        <?php endif; ?>
                        <?php if ($canDelete && $customer['deletable']): ?>
                            <form method="post" action="<?= $esc($returnUrl) ?>" class="directory-inline" data-directory-delete>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="csrf_token" value="<?= $esc($csrf) ?>">
                                <input type="hidden" name="client_id" value="<?= $customer['cif_id'] ?>">
                                <button type="submit" class="directory-button small danger">Delete</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php if ($totalPages > 1): ?>
    <nav class="directory-pagination" aria-label="Customer pages">
        <?php
        $pageLinks = array_unique(array_merge([1], range(max(1, $page - 2), min($totalPages, $page + 2)), [$totalPages]));
        $previous = 0;
        ?>
        <?php foreach ($pageLinks as $link): ?>
            <?php if ($link > $previous + 1): ?><span aria-hidden="true">&hellip;</span><?php endif; ?>
            <a class="directory-button small" href="<?= $esc($directoryUrl(['page' => $link])) ?>" data-directory-page <?= $link === $page ? 'aria-current="page"' : '' ?>><?= $link ?></a>
            <?php $previous = $link; ?>
        <?php endforeach; ?>
    </nav>
<?php endif; ?>
