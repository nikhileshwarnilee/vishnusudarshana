<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
admin_enforce_mapped_permission('auto');
$tokenAdminId = (int) $_SESSION['user_id'];
$canCreateSchedule = vs_admin_can_access_route($tokenAdminId, 'token-management/save-token.php');
$canEditSchedule = vs_admin_can_access_route($tokenAdminId, 'token-management/edit-token.php');
$canDeleteSchedule = vs_admin_can_access_route($tokenAdminId, 'token-management/delete-token.php');
$canDeleteSchedules = vs_admin_can_access_route($tokenAdminId, 'token-management/delete-old-tokens.php');
$canChangeTokenSetting = static fn (string $setting): bool => vs_admin_can_access_operation($tokenAdminId, 'api/save-settings.php', $setting);

include '../includes/top-menu.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Token Management</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="../includes/responsive-tables.css">
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: #f7f7fa; margin: 0; }
        .token-mgmt-responsive { max-width: 1400px; margin: 0 auto; padding: 24px 12px; }
        h1 { color: #800000; margin-bottom: 18px; }
        .token-form-card { background: #fffbe6; border: 1px solid #f2d98c; border-radius: 18px; padding: 22px 12px; max-width: 680px; margin: 0 auto 18px auto; box-shadow: 0 4px 18px rgba(212,175,55,0.13); }
        .token-form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px 16px; }
        .form-label { display: block; margin-bottom: 0; font-weight: 600; color: #6b0000; }
        .form-actions { grid-column: 1 / -1; }
        .form-input, .form-select { width: 100%; margin-top: 6px; padding: 10px 12px; border-radius: 10px; border: 1px solid #f0d27a; font-size: 1em; background: #fff; }
        .form-btn { width: 100%; margin-top: 8px; font-size: 1.1em; border-radius: 10px; background: #800000; color: #fff; border: none; padding: 10px 12px; cursor: pointer; }
        .form-btn:hover { background: #600000; }
        .settings-card { background: #fffef8; border: 1px solid #edd9a2; border-radius: 14px; padding: 16px 14px; max-width: 680px; margin: 0 auto 12px auto; box-shadow: 0 4px 14px rgba(128, 0, 0, 0.08); }
        .settings-title { margin: 0 0 10px; color: #6b0000; font-size: 1.06em; font-weight: 700; }
        .language-options { display: flex; flex-wrap: wrap; gap: 12px 22px; margin-bottom: 12px; }
        .language-option { display: inline-flex; align-items: center; gap: 8px; font-weight: 600; color: #5d2500; cursor: pointer; }
        .language-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .language-save-btn { padding: 8px 14px; border-radius: 9px; border: 0; background: #800000; color: #fff; font-weight: 700; cursor: pointer; }
        .language-save-btn:hover { background: #640000; }
        .language-msg { min-height: 1.3em; font-weight: 700; color: #6b0000; }
        .settings-desc { margin: 0 0 10px; color: #5c3b00; font-size: 0.95em; }
        table { width: 100%; border-collapse: collapse; background: #fff; box-shadow: 0 2px 12px #e0bebe22; border-radius: 12px; table-layout: auto; font-size: 0.85em; }
        table th, table td { padding: 8px 6px; text-align: left; border-bottom: 1px solid #f3caca; white-space: nowrap; }
        table thead { background: #f9eaea; color: #800000; font-size: 0.9em; font-weight: 600; }
        table tbody tr:hover { background: #f3f7fa; }
        .table-responsive-wrapper { display: block; width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; border-radius: 8px; }
        @media (max-width: 700px) {
            .token-mgmt-responsive { padding: 12px 8px; }
            .token-form-card { padding: 16px 10px; }
            .token-form-grid { grid-template-columns: 1fr; }
            table { font-size: 0.82em; }
            table th, table td { padding: 6px 4px; }
        }
        @media (max-width: 480px) {
            h1 { font-size: 1.2em; }
            table { font-size: 0.8em; }
            table th, table td { padding: 5px 4px; }
        }
    </style>
</head>
<body>
<div class="admin-container token-mgmt-responsive">
    <h1 style="text-align:center;">Token Management</h1>
    <form id="tokenForm" method="post" class="token-form-card token-form-grid">
        <label class="form-label">Date:
            <input type="date" name="token_date" class="form-input" required>
        </label>
        <label class="form-label">From Time:
            <input type="time" name="from_time" class="form-input" required>
        </label>
        <label class="form-label">To Time:
            <input type="time" name="to_time" class="form-input" required>
        </label>
        <label class="form-label">Booking starts at (IST)
            <input type="time" name="booking_start_time" class="form-input" aria-describedby="bookingStartHelp">
            <small id="bookingStartHelp">Leave blank to allow booking as soon as tokens are released.</small>
        </label>
        <label class="form-label">Total Number of Tokens:
            <input type="number" name="total_tokens" class="form-input" min="0" required>
        </label>
        <label class="form-label">Location:
            <select name="location" class="form-select" required>
                <option value="solapur" selected>Solapur</option>
                <option value="hyderabad">Hyderabad</option>
            </select>
        </label>
        <label class="form-label">Note:
            <textarea name="note" class="form-input" placeholder="Enter note (optional)" rows="3" style="resize:vertical;"></textarea>
        </label>
        <button type="submit" class="form-btn form-actions" <?= $canCreateSchedule ? '' : 'disabled' ?>>Save</button>
    </form>
    <div id="saveMsg" style="margin-top:16px;font-weight:600;text-align:center;"></div>
    <section class="settings-card" aria-label="Live Token Announcement Settings">
        <h2 class="settings-title">Live Token Announcements</h2>
        <p class="settings-desc">Voice announcements on the public Live Token status page.</p>
        <div class="language-options">
            <label class="language-option">
                <input type="radio" name="liveTokenAnnouncementEnabled" value="1" checked>
                ON
            </label>
            <label class="language-option">
                <input type="radio" name="liveTokenAnnouncementEnabled" value="0">
                OFF
            </label>
        </div>
        <div class="language-actions">
            <button type="button" id="saveLiveTokenAnnouncementBtn" class="language-save-btn" <?= $canChangeTokenSetting('live_announcements') ? '' : 'disabled' ?>>Save Announcement Setting</button>
            <span id="liveTokenAnnouncementSaveMsg" class="language-msg"></span>
        </div>
    </section>
    <section class="settings-card" aria-label="Announcement Settings">
        <h2 class="settings-title">Announcement Language</h2>
        <div class="language-options">
            <label class="language-option">
                <input type="radio" name="announcementLanguage" value="marathi" checked>
                Marathi
            </label>
            <label class="language-option">
                <input type="radio" name="announcementLanguage" value="english">
                English
            </label>
        </div>
        <div class="language-actions">
            <button type="button" id="saveLanguageBtn" class="language-save-btn" <?= $canChangeTokenSetting('announcement_language') ? '' : 'disabled' ?>>Save Language</button>
            <span id="languageSaveMsg" class="language-msg"></span>
        </div>
    </section>
    <section class="settings-card" aria-label="Tablet WhatsApp Settings">
        <h2 class="settings-title">Tablet Token WhatsApp</h2>
        <div class="language-options">
            <label class="language-option">
                <input type="radio" name="tabletTokenWhatsapp" value="1" checked>
                ON
            </label>
            <label class="language-option">
                <input type="radio" name="tabletTokenWhatsapp" value="0">
                OFF
            </label>
        </div>
        <div class="language-actions">
            <button type="button" id="saveTabletWhatsAppBtn" class="language-save-btn" <?= $canChangeTokenSetting('tablet_whatsapp') ? '' : 'disabled' ?>>Save Tablet WhatsApp Setting</button>
            <span id="tabletWhatsAppSaveMsg" class="language-msg"></span>
        </div>
    </section>
    <section class="settings-card" aria-label="Online Token Booking Settings">
        <h2 class="settings-title">Online Token Booking</h2>
        <p class="settings-desc">Controls public booking on <code>book-token.php</code>. When OFF, visitors see no tokens available.</p>
        <div class="language-options">
            <label class="language-option">
                <input type="radio" name="onlineTokenBookingEnabled" value="1" checked>
                ON
            </label>
            <label class="language-option">
                <input type="radio" name="onlineTokenBookingEnabled" value="0">
                OFF
            </label>
        </div>
        <div class="language-actions">
            <button type="button" id="saveOnlineTokenBookingBtn" class="language-save-btn" <?= $canChangeTokenSetting('online_booking') ? '' : 'disabled' ?>>Save Online Booking Setting</button>
            <span id="onlineTokenBookingSaveMsg" class="language-msg"></span>
        </div>
    </section>
    <section class="settings-card" aria-label="Same-Day Online Booking Cutoff">
        <h2 class="settings-title">Same-Day Online Booking Stop Time</h2>
        <p class="settings-desc">Public website same-day booking will stop after this time (India time: Asia/Kolkata).</p>
        <div class="language-actions">
            <label for="sameDayCutoffTime" class="form-label" style="margin:0;">
                Cutoff Time
                <input type="time" id="sameDayCutoffTime" class="form-input" style="max-width:180px;">
            </label>
            <button type="button" id="saveSameDayCutoffBtn" class="language-save-btn" <?= $canChangeTokenSetting('online_cutoff') ? '' : 'disabled' ?>>Save Stop Time</button>
            <span id="sameDayCutoffSaveMsg" class="language-msg"></span>
        </div>
    </section>
    <section class="settings-card" aria-label="Book Token Common Note">
        <h2 class="settings-title">Book Token Common Note</h2>
        <p class="settings-desc">This note appears on public <code>book-token.php</code> for all dates.</p>
        <div class="language-options" style="margin-bottom:8px;">
            <label class="language-option">
                <input type="radio" name="tokenBookingCommonNoteEnabled" value="1" checked>
                Show
            </label>
            <label class="language-option">
                <input type="radio" name="tokenBookingCommonNoteEnabled" value="0">
                Hide
            </label>
        </div>
        <label for="tokenBookingCommonNoteText" class="form-label" style="margin-bottom:6px;">Common Note Content</label>
        <textarea id="tokenBookingCommonNoteText" class="form-input" rows="4" maxlength="3000" placeholder="Enter common notification text for book-token page..." style="resize:vertical;"></textarea>
        <div class="language-actions" style="margin-top:10px;">
            <button type="button" id="saveTokenBookingCommonNoteBtn" class="language-save-btn" <?= $canChangeTokenSetting('booking_note') ? '' : 'disabled' ?>>Save Common Note</button>
            <span id="tokenBookingCommonNoteSaveMsg" class="language-msg"></span>
        </div>
    </section>
    <section class="settings-card" aria-label="Tablet Token Receipt Print Settings">
        <h2 class="settings-title">Tablet Receipt Print Text</h2>
        <p class="settings-desc">This content prints at the bottom of the tablet token receipt.</p>
        <label for="tabletTokenReceiptNoteText" class="form-label" style="margin-bottom:6px;">Receipt Content</label>
        <textarea id="tabletTokenReceiptNoteText" class="form-input" rows="5" maxlength="3000" placeholder="Enter receipt print text..." style="resize:vertical;"></textarea>
        <h3 class="settings-title" style="margin-top:14px;">Estimated Service Time On Receipt</h3>
        <div class="language-options" style="margin-bottom:8px;">
            <label class="language-option">
                <input type="radio" name="receiptEstimatedServiceTimeEnabled" value="1" checked>
                Show
            </label>
            <label class="language-option">
                <input type="radio" name="receiptEstimatedServiceTimeEnabled" value="0">
                Hide
            </label>
        </div>
        <div class="language-actions" style="margin-top:10px;">
            <button type="button" id="saveTabletTokenReceiptBtn" class="language-save-btn" <?= $canChangeTokenSetting('receipt') ? '' : 'disabled' ?>>Save Receipt Print Settings</button>
            <span id="tabletTokenReceiptSaveMsg" class="language-msg"></span>
        </div>
    </section>
    <div style="max-width:900px;margin:18px auto 0 auto;display:flex;gap:12px;align-items:center;flex-wrap:wrap;">
        <label for="cityTableFilter" style="font-weight:600;color:#6b0000;">Filter by City:</label>
        <select id="cityTableFilter" class="form-select" style="min-width:180px;">
            <option value="">All Cities</option>
            <option value="solapur">Solapur</option>
            <option value="hyderabad">Hyderabad</option>
        </select>
    </div>
    <div id="tokensTableContainer" style="margin-top:18px;max-width:900px;margin-left:auto;margin-right:auto;"></div>
    <script>
    function getSelectedAnnouncementLanguage() {
        const selected = document.querySelector('input[name="announcementLanguage"]:checked');
        return selected ? selected.value : 'marathi';
    }

    function setSelectedAnnouncementLanguage(language) {
        const safeLanguage = language === 'english' ? 'english' : 'marathi';
        const radio = document.querySelector('input[name="announcementLanguage"][value="' + safeLanguage + '"]');
        if (radio) {
            radio.checked = true;
        }
    }

    function getSelectedLiveTokenAnnouncementEnabled() {
        const selected = document.querySelector('input[name="liveTokenAnnouncementEnabled"]:checked');
        return selected ? selected.value : '1';
    }

    function setSelectedLiveTokenAnnouncementEnabled(enabled) {
        const safeValue = String(enabled) === '0' ? '0' : '1';
        const radio = document.querySelector('input[name="liveTokenAnnouncementEnabled"][value="' + safeValue + '"]');
        if (radio) {
            radio.checked = true;
        }
    }

    function getSelectedTabletTokenWhatsappEnabled() {
        const selected = document.querySelector('input[name="tabletTokenWhatsapp"]:checked');
        return selected ? selected.value : '1';
    }

    function setSelectedTabletTokenWhatsappEnabled(enabled) {
        const safeValue = String(enabled) === '0' ? '0' : '1';
        const radio = document.querySelector('input[name="tabletTokenWhatsapp"][value="' + safeValue + '"]');
        if (radio) {
            radio.checked = true;
        }
    }

    function getSelectedOnlineTokenBookingEnabled() {
        const selected = document.querySelector('input[name="onlineTokenBookingEnabled"]:checked');
        return selected ? selected.value : '1';
    }

    function setSelectedOnlineTokenBookingEnabled(enabled) {
        const safeValue = String(enabled) === '0' ? '0' : '1';
        const radio = document.querySelector('input[name="onlineTokenBookingEnabled"][value="' + safeValue + '"]');
        if (radio) {
            radio.checked = true;
        }
    }

    function setLanguageMessage(message, isError) {
        const msg = document.getElementById('languageSaveMsg');
        if (!msg) return;
        msg.textContent = message || '';
        msg.style.color = isError ? '#a0001b' : '#176b1a';
    }

    function setLiveTokenAnnouncementMessage(message, isError) {
        const msg = document.getElementById('liveTokenAnnouncementSaveMsg');
        if (!msg) return;
        msg.textContent = message || '';
        msg.style.color = isError ? '#a0001b' : '#176b1a';
    }

    function setTabletWhatsAppMessage(message, isError) {
        const msg = document.getElementById('tabletWhatsAppSaveMsg');
        if (!msg) return;
        msg.textContent = message || '';
        msg.style.color = isError ? '#a0001b' : '#176b1a';
    }

    function setOnlineTokenBookingMessage(message, isError) {
        const msg = document.getElementById('onlineTokenBookingSaveMsg');
        if (!msg) return;
        msg.textContent = message || '';
        msg.style.color = isError ? '#a0001b' : '#176b1a';
    }

    function normalizeCutoffTime(value) {
        const raw = String(value || '').trim();
        if (/^([01]\d|2[0-3]):([0-5]\d)$/.test(raw)) {
            return raw;
        }
        if (/^([01]\d|2[0-3]):([0-5]\d):([0-5]\d)$/.test(raw)) {
            return raw.slice(0, 5);
        }
        return '09:00';
    }

    function getSameDayCutoffTimeValue() {
        const input = document.getElementById('sameDayCutoffTime');
        if (!input) return '09:00';
        return normalizeCutoffTime(input.value);
    }

    function setSameDayCutoffTimeValue(value) {
        const input = document.getElementById('sameDayCutoffTime');
        if (!input) return;
        input.value = normalizeCutoffTime(value);
    }

    function setSameDayCutoffMessage(message, isError) {
        const msg = document.getElementById('sameDayCutoffSaveMsg');
        if (!msg) return;
        msg.textContent = message || '';
        msg.style.color = isError ? '#a0001b' : '#176b1a';
    }

    function getTokenBookingCommonNoteEnabledValue() {
        const selected = document.querySelector('input[name="tokenBookingCommonNoteEnabled"]:checked');
        return selected ? selected.value : '1';
    }

    function setTokenBookingCommonNoteEnabledValue(enabled) {
        const safeValue = String(enabled) === '0' ? '0' : '1';
        const radio = document.querySelector('input[name="tokenBookingCommonNoteEnabled"][value="' + safeValue + '"]');
        if (radio) {
            radio.checked = true;
        }
    }

    function getTokenBookingCommonNoteTextValue() {
        const input = document.getElementById('tokenBookingCommonNoteText');
        if (!input) return '';
        return String(input.value || '').trim();
    }

    function setTokenBookingCommonNoteTextValue(value) {
        const input = document.getElementById('tokenBookingCommonNoteText');
        if (!input) return;
        input.value = String(value || '');
    }

    function setTokenBookingCommonNoteMessage(message, isError) {
        const msg = document.getElementById('tokenBookingCommonNoteSaveMsg');
        if (!msg) return;
        msg.textContent = message || '';
        msg.style.color = isError ? '#a0001b' : '#176b1a';
    }

    function getTabletTokenReceiptNoteTextValue() {
        const input = document.getElementById('tabletTokenReceiptNoteText');
        if (!input) return '';
        return String(input.value || '').trim();
    }

    function setTabletTokenReceiptNoteTextValue(value) {
        const input = document.getElementById('tabletTokenReceiptNoteText');
        if (!input) return;
        input.value = String(value || '');
    }

    function getReceiptEstimatedServiceTimeEnabledValue() {
        const selected = document.querySelector('input[name="receiptEstimatedServiceTimeEnabled"]:checked');
        return selected ? selected.value : '1';
    }

    function setReceiptEstimatedServiceTimeEnabledValue(enabled) {
        const safeValue = String(enabled) === '0' ? '0' : '1';
        const radio = document.querySelector('input[name="receiptEstimatedServiceTimeEnabled"][value="' + safeValue + '"]');
        if (radio) {
            radio.checked = true;
        }
    }

    function setTabletTokenReceiptMessage(message, isError) {
        const msg = document.getElementById('tabletTokenReceiptSaveMsg');
        if (!msg) return;
        msg.textContent = message || '';
        msg.style.color = isError ? '#a0001b' : '#176b1a';
    }

    function loadAnnouncementLanguage() {
        fetch('../../api/get-settings.php', { cache: 'no-store' })
            .then(res => res.json())
            .then(data => {
                if (data && data.success) {
                    setSelectedAnnouncementLanguage(data.announcement_language || 'marathi');
                    setSelectedLiveTokenAnnouncementEnabled(data.live_token_announcement_enabled ? '1' : '0');
                    setSelectedTabletTokenWhatsappEnabled(data.tablet_token_whatsapp_enabled ? '1' : '0');
                    setSelectedOnlineTokenBookingEnabled(data.online_token_booking_enabled ? '1' : '0');
                    setSameDayCutoffTimeValue(data.same_day_online_booking_cutoff_time || '09:00');
                    setTokenBookingCommonNoteTextValue(data.token_booking_common_note || '');
                    setTokenBookingCommonNoteEnabledValue(data.token_booking_common_note_enabled ? '1' : '0');
                    setTabletTokenReceiptNoteTextValue(data.tablet_token_receipt_note || '');
                    setReceiptEstimatedServiceTimeEnabledValue(data.receipt_estimated_service_time_enabled ? '1' : '0');
                } else {
                    setSelectedAnnouncementLanguage('marathi');
                    setSelectedLiveTokenAnnouncementEnabled('1');
                    setSelectedTabletTokenWhatsappEnabled('1');
                    setSelectedOnlineTokenBookingEnabled('1');
                    setSameDayCutoffTimeValue('09:00');
                    setTokenBookingCommonNoteTextValue('');
                    setTokenBookingCommonNoteEnabledValue('1');
                    setTabletTokenReceiptNoteTextValue('');
                    setReceiptEstimatedServiceTimeEnabledValue('1');
                }
            })
            .catch(() => {
                setSelectedAnnouncementLanguage('marathi');
                setSelectedLiveTokenAnnouncementEnabled('1');
                setSelectedTabletTokenWhatsappEnabled('1');
                setSelectedOnlineTokenBookingEnabled('1');
                setSameDayCutoffTimeValue('09:00');
                setTokenBookingCommonNoteTextValue('');
                setTokenBookingCommonNoteEnabledValue('1');
                setTabletTokenReceiptNoteTextValue('');
                setReceiptEstimatedServiceTimeEnabledValue('1');
            });
    }

    function saveAnnouncementLanguage() {
        const language = getSelectedAnnouncementLanguage();
        const body = new URLSearchParams();
        body.set('announcement_language', language);

        setLanguageMessage('Saving...', false);
        fetch('../../api/save-settings.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
            },
            body: body.toString()
        })
        .then(res => res.json())
        .then(data => {
            if (data && data.success) {
                setLanguageMessage('Announcement language saved.', false);
            } else {
                setLanguageMessage('Failed to save language.', true);
            }
        })
        .catch(() => {
            setLanguageMessage('Error while saving language.', true);
        });
    }

    function saveLiveTokenAnnouncementSetting() {
        const enabledValue = getSelectedLiveTokenAnnouncementEnabled();
        const body = new URLSearchParams();
        body.set('live_token_announcement_enabled', enabledValue);

        setLiveTokenAnnouncementMessage('Saving...', false);
        fetch('../../api/save-settings.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
            },
            body: body.toString()
        })
        .then(res => res.json())
        .then(data => {
            if (data && data.success) {
                setSelectedLiveTokenAnnouncementEnabled(data.live_token_announcement_enabled ? '1' : '0');
                setLiveTokenAnnouncementMessage('Live token announcement setting saved.', false);
            } else {
                setLiveTokenAnnouncementMessage('Failed to save live token announcement setting.', true);
            }
        })
        .catch(() => {
            setLiveTokenAnnouncementMessage('Error while saving live token announcement setting.', true);
        });
    }

    function saveTabletTokenWhatsAppSetting() {
        const enabledValue = getSelectedTabletTokenWhatsappEnabled();
        const body = new URLSearchParams();
        body.set('tablet_token_whatsapp_enabled', enabledValue);

        setTabletWhatsAppMessage('Saving...', false);
        fetch('../../api/save-settings.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
            },
            body: body.toString()
        })
        .then(res => res.json())
        .then(data => {
            if (data && data.success) {
                setSelectedTabletTokenWhatsappEnabled(data.tablet_token_whatsapp_enabled ? '1' : '0');
                setTabletWhatsAppMessage('Tablet token WhatsApp setting saved.', false);
            } else {
                setTabletWhatsAppMessage('Failed to save tablet WhatsApp setting.', true);
            }
        })
        .catch(() => {
            setTabletWhatsAppMessage('Error while saving tablet WhatsApp setting.', true);
        });
    }

    function saveOnlineTokenBookingSetting() {
        const enabledValue = getSelectedOnlineTokenBookingEnabled();
        const body = new URLSearchParams();
        body.set('online_token_booking_enabled', enabledValue);

        setOnlineTokenBookingMessage('Saving...', false);
        fetch('../../api/save-settings.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
            },
            body: body.toString()
        })
        .then(res => res.json())
        .then(data => {
            if (data && data.success) {
                setSelectedOnlineTokenBookingEnabled(data.online_token_booking_enabled ? '1' : '0');
                setOnlineTokenBookingMessage('Online token booking setting saved.', false);
            } else {
                setOnlineTokenBookingMessage('Failed to save online token booking setting.', true);
            }
        })
        .catch(() => {
            setOnlineTokenBookingMessage('Error while saving online token booking setting.', true);
        });
    }

    function saveSameDayCutoffSetting() {
        const cutoffTime = getSameDayCutoffTimeValue();
        const body = new URLSearchParams();
        body.set('same_day_online_booking_cutoff_time', cutoffTime);

        setSameDayCutoffMessage('Saving...', false);
        fetch('../../api/save-settings.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
            },
            body: body.toString()
        })
        .then(res => res.json())
        .then(data => {
            if (data && data.success) {
                setSameDayCutoffTimeValue(data.same_day_online_booking_cutoff_time || cutoffTime);
                setSameDayCutoffMessage('Same-day cutoff time saved.', false);
            } else {
                setSameDayCutoffMessage('Failed to save same-day cutoff time.', true);
            }
        })
        .catch(() => {
            setSameDayCutoffMessage('Error while saving same-day cutoff time.', true);
        });
    }

    function saveTokenBookingCommonNoteSetting() {
        const noteText = getTokenBookingCommonNoteTextValue();
        const enabledValue = getTokenBookingCommonNoteEnabledValue();
        const body = new URLSearchParams();
        body.set('token_booking_common_note', noteText);
        body.set('token_booking_common_note_enabled', enabledValue);

        setTokenBookingCommonNoteMessage('Saving...', false);
        fetch('../../api/save-settings.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
            },
            body: body.toString()
        })
        .then(res => res.json())
        .then(data => {
            if (data && data.success) {
                setTokenBookingCommonNoteTextValue(data.token_booking_common_note || noteText);
                setTokenBookingCommonNoteEnabledValue(data.token_booking_common_note_enabled ? '1' : '0');
                setTokenBookingCommonNoteMessage('Common note setting saved.', false);
            } else {
                setTokenBookingCommonNoteMessage('Failed to save common note setting.', true);
            }
        })
        .catch(() => {
            setTokenBookingCommonNoteMessage('Error while saving common note setting.', true);
        });
    }

    function saveTabletTokenReceiptSetting() {
        const noteText = getTabletTokenReceiptNoteTextValue();
        const estimatedEnabledValue = getReceiptEstimatedServiceTimeEnabledValue();
        const body = new URLSearchParams();
        body.set('tablet_token_receipt_note', noteText);
        body.set('receipt_estimated_service_time_enabled', estimatedEnabledValue);

        setTabletTokenReceiptMessage('Saving...', false);
        fetch('../../api/save-settings.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
            },
            body: body.toString()
        })
        .then(res => res.json())
        .then(data => {
            if (data && data.success) {
                setTabletTokenReceiptNoteTextValue(data.tablet_token_receipt_note || noteText);
                setReceiptEstimatedServiceTimeEnabledValue(data.receipt_estimated_service_time_enabled ? '1' : '0');
                setTabletTokenReceiptMessage('Receipt print settings saved.', false);
            } else {
                setTabletTokenReceiptMessage('Failed to save receipt print settings.', true);
            }
        })
        .catch(() => {
            setTabletTokenReceiptMessage('Error while saving receipt print settings.', true);
        });
    }

    function fetchTokens() {
        fetch('fetch-tokens.php')
        .then(res => res.json())
        .then(data => {
            const tokens = data.tokens || [];
            const selectedCity = (document.getElementById('cityTableFilter')?.value || '').toLowerCase();
            const filteredTokens = selectedCity ? tokens.filter(t => String(t.location || '').toLowerCase() === selectedCity) : tokens;
            let html = '<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">';
            html += '<h2 style="margin-bottom:0;">Saved Token Details</h2>';
            if (<?= json_encode($canDeleteSchedules) ?>) html += '<button id="deleteOldTokensBtn" style="padding:8px 18px;background:#c00;color:#fff;border:none;border-radius:8px;font-weight:600;cursor:pointer;font-size:1em;">Delete Old Tokens</button>';
            html += '</div>';
            if (filteredTokens.length === 0) {
                html += '<div style="color:#c00;">No token details found.</div>';
            } else {
                html += '<div class="table-responsive-wrapper">';
                html += '<table>';
                html += '<thead><tr>';
                html += '<th>Date</th>';
                html += '<th>From Time</th>';
                html += '<th>To Time</th>';
                html += '<th>Booking Opens (IST)</th>';
                html += '<th>Tokens</th>';
                html += '<th>Remaining Tokens</th>';
                html += '<th>Appointment Time</th>';
                html += '<th>Location</th>';
                html += '<th>Note</th>';
                html += '<th>Created At</th>';
                html += '<th>Actions</th>';
                html += '</tr></thead><tbody>';
                filteredTokens.forEach(function(t) {
                    html += '<tr>';
                    html += '<td>'+t.token_date+'</td>';
                    html += '<td>'+t.from_time+'</td>';
                    html += '<td>'+t.to_time+'</td>';
                    const bookingStart = /^\d{2}:\d{2}(?::\d{2})?$/.test(t.booking_start_time || '') ? t.booking_start_time.slice(0, 5) : '';
                    html += '<td>' + (bookingStart || 'On release') + '</td>';
                    html += '<td>'+t.total_tokens+'</td>';
                    html += '<td>'+t.unbooked_tokens+'</td>';
                    // Appointment Time column (calculated per token)
                    // Parse times as HH:MM:SS or HH:MM
                    function parseTimeToMinutes(str) {
                        if (!str) return null;
                        var parts = str.split(":");
                        if (parts.length < 2) return null;
                        var h = parseInt(parts[0], 10), m = parseInt(parts[1], 10);
                        if (isNaN(h) || isNaN(m)) return null;
                        return h * 60 + m;
                    }
                    var fromMins = parseTimeToMinutes(t.from_time);
                    var toMins = parseTimeToMinutes(t.to_time);
                    if (fromMins !== null && toMins !== null && t.total_tokens > 0 && toMins > fromMins) {
                        var diffMins = toMins - fromMins;
                        var perMins = Math.floor(diffMins / t.total_tokens);
                        var perHrs = Math.floor(perMins / 60);
                        var perRemMins = perMins % 60;
                        var perStr = (perHrs ? perHrs + 'h ' : '') + perRemMins + 'm';
                        html += '<td>' + perStr + '</td>';
                    } else {
                        html += '<td>-</td>';
                    }
                    html += '<td>'+t.location+'</td>';
                    html += '<td>'+(t.notes ? t.notes : '-')+'</td>';
                    html += '<td>'+t.created_at+'</td>';
                    html += '<td>';
                    if (<?= json_encode($canEditSchedule) ?>) html += '<button class="edit-btn" data-id="'+t.id+'" style="margin-right:6px;padding:6px 12px;background:#1a8917;color:#fff;border:none;border-radius:6px;cursor:pointer;">Edit</button>';
                    if (<?= json_encode($canDeleteSchedule) ?>) html += '<button class="delete-btn" data-id="'+t.id+'" style="padding:6px 12px;background:#c00;color:#fff;border:none;border-radius:6px;cursor:pointer;">Delete</button>';
                    html += '</td>';
                    html += '</tr>';
                });
                html += '</tbody></table></div>';
            }
            document.getElementById('tokensTableContainer').innerHTML = html;
            // Delete old tokens handler
            const deleteBtn = document.getElementById('deleteOldTokensBtn');
            if (deleteBtn) {
                deleteBtn.onclick = function() {
                    if (!confirm('Delete all tokens older than today? This cannot be undone.')) return;
                    fetch('delete-old-tokens.php', { method: 'POST' })
                        .then(res => res.json())
                        .then(data => {
                            if (data.success) {
                                fetchTokens();
                                document.getElementById('saveMsg').textContent = 'Old tokens deleted.';
                            } else {
                                document.getElementById('saveMsg').textContent = 'Failed to delete old tokens.';
                            }
                        })
                        .catch(() => {
                            document.getElementById('saveMsg').textContent = 'Error deleting old tokens.';
                        });
                };
            }
            // Disable already used dates in the date picker
            const dateInput = document.querySelector('input[name="token_date"]');
            const locationSelect = document.querySelector('select[name="location"]');
            function validateDateLocation(editId = null) {
                if (!dateInput || !locationSelect) return;
                const selectedDate = dateInput.value;
                const selectedLocation = locationSelect.value;
                const exists = tokens.some(t => t.token_date === selectedDate && t.location === selectedLocation && (!editId || t.id != editId));
                if (exists) {
                    dateInput.setCustomValidity('This date already has tokens for this location. Please select another date or location.');
                } else {
                    dateInput.setCustomValidity('');
                }
            }
            if (dateInput && locationSelect) {
                dateInput.addEventListener('input', function() { validateDateLocation(window.editTokenId || null); });
                locationSelect.addEventListener('change', function() { validateDateLocation(window.editTokenId || null); });
            }
            // Edit functionality
            document.querySelectorAll('.edit-btn').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    const token = tokens.find(t => t.id == id);
                    if (!token) return;
                    window.editTokenId = id;
                    dateInput.value = token.token_date;
                    document.querySelector('input[name="from_time"]').value = token.from_time;
                    document.querySelector('input[name="to_time"]').value = token.to_time;
                    document.querySelector('input[name="booking_start_time"]').value = (token.booking_start_time || '').slice(0, 5);
                    document.querySelector('input[name="total_tokens"]').value = token.total_tokens;
                    locationSelect.value = token.location;
                    // Prefill notes field and make editable
                    document.querySelector('textarea[name="note"]').value = token.notes || '';
                    document.querySelector('textarea[name="note"]').readOnly = false;
                    // Only in edit mode: make date/location readonly/disabled
                    dateInput.readOnly = true;
                    locationSelect.disabled = true;
                    validateDateLocation(id);
                    const save = document.querySelector('#tokenForm button[type="submit"]');
                    save.textContent = 'Update';
                    save.disabled = false;
                });
            });
            // Restore date/location to editable on new entry
            document.getElementById('tokenForm').addEventListener('reset', function() {
                dateInput.readOnly = false;
                locationSelect.disabled = false;
                document.querySelector('textarea[name="note"]').readOnly = false;
                document.querySelector('textarea[name="note"]').value = '';
                document.querySelector('button[type="submit"]').textContent = 'Save';
            });
            // Delete functionality
            document.querySelectorAll('.delete-btn').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    if (!confirm('Are you sure you want to delete this token entry?')) return;
                    fetch('delete-token.php', {
                        method: 'POST',
                        body: new URLSearchParams({id})
                    })
                    .then(res => res.json())
                    .then(data => {
                        if (data.success) {
                            fetchTokens();
                            document.getElementById('saveMsg').textContent = 'Token entry deleted.';
                        } else {
                            document.getElementById('saveMsg').textContent = 'Failed to delete token entry.';
                        }
                    });
                });
            });
        });
    }
    document.getElementById('tokenForm').addEventListener('submit', function(e) {
        e.preventDefault();
        var form = e.target;
        var formData = new FormData(form);
        var isEdit = !!window.editTokenId;
        if (isEdit) {
            formData.append('id', window.editTokenId);
            fetch('edit-token.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    document.getElementById('saveMsg').textContent = 'Token details updated successfully!';
                    form.reset();
                    window.editTokenId = null;
                    const save = form.querySelector('button[type="submit"]');
                    save.textContent = 'Save';
                    save.disabled = !<?= json_encode($canCreateSchedule) ?>;
                    fetchTokens();
                } else {
                    document.getElementById('saveMsg').textContent = 'Failed to update token details.';
                }
            })
            .catch(() => {
                document.getElementById('saveMsg').textContent = 'Error updating token details.';
            });
        } else {
            fetch('save-token.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    document.getElementById('saveMsg').textContent = 'Token details saved successfully!';
                    form.reset();
                    fetchTokens();
                } else {
                    if (data.error) {
                        document.getElementById('saveMsg').textContent = data.error;
                    } else {
                        document.getElementById('saveMsg').textContent = 'Failed to save token details.';
                    }
                }
            })
            .catch(() => {
                document.getElementById('saveMsg').textContent = 'Error saving token details.';
            });
        }
    });
    // Booked Tokens field is not shown in add or edit mode
    window.addEventListener('DOMContentLoaded', function() {
        loadAnnouncementLanguage();
        const saveLanguageBtn = document.getElementById('saveLanguageBtn');
        if (saveLanguageBtn) {
            saveLanguageBtn.addEventListener('click', saveAnnouncementLanguage);
        }
        const saveLiveTokenAnnouncementBtn = document.getElementById('saveLiveTokenAnnouncementBtn');
        if (saveLiveTokenAnnouncementBtn) {
            saveLiveTokenAnnouncementBtn.addEventListener('click', saveLiveTokenAnnouncementSetting);
        }
        const saveTabletWhatsAppBtn = document.getElementById('saveTabletWhatsAppBtn');
        if (saveTabletWhatsAppBtn) {
            saveTabletWhatsAppBtn.addEventListener('click', saveTabletTokenWhatsAppSetting);
        }
        const saveOnlineTokenBookingBtn = document.getElementById('saveOnlineTokenBookingBtn');
        if (saveOnlineTokenBookingBtn) {
            saveOnlineTokenBookingBtn.addEventListener('click', saveOnlineTokenBookingSetting);
        }
        const saveSameDayCutoffBtn = document.getElementById('saveSameDayCutoffBtn');
        if (saveSameDayCutoffBtn) {
            saveSameDayCutoffBtn.addEventListener('click', saveSameDayCutoffSetting);
        }
        const saveTokenBookingCommonNoteBtn = document.getElementById('saveTokenBookingCommonNoteBtn');
        if (saveTokenBookingCommonNoteBtn) {
            saveTokenBookingCommonNoteBtn.addEventListener('click', saveTokenBookingCommonNoteSetting);
        }
        const saveTabletTokenReceiptBtn = document.getElementById('saveTabletTokenReceiptBtn');
        if (saveTabletTokenReceiptBtn) {
            saveTabletTokenReceiptBtn.addEventListener('click', saveTabletTokenReceiptSetting);
        }
        fetchTokens();
        const cityFilter = document.getElementById('cityTableFilter');
        if (cityFilter) {
            cityFilter.addEventListener('change', fetchTokens);
        }
    });
    </script>
</div>
</body>
</html>

