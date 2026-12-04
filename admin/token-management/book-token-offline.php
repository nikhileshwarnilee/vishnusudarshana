<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
admin_enforce_mapped_permission('auto');
require_once __DIR__ . '/../../config/db.php';
if (session_status() === PHP_SESSION_NONE) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Book Token (Offline)</title>
</head>
<body>
<?php include '../includes/top-menu.php'; ?>
<style>
.book-token-main .form-input,
.book-token-main .form-select {
    border: 1.5px solid #f0d27a;
    border-radius: 14px;
    padding: 12px 14px;
    font-size: 1.03em;
    background: #fff;
    box-shadow: 0 2px 10px rgba(212,175,55,0.08);
    transition: border-color 0.15s ease, box-shadow 0.15s ease, transform 0.12s ease;
}
.book-token-main .form-input:focus,
.book-token-main .form-select:focus {
    border-color: #d3a12c;
    box-shadow: 0 4px 16px rgba(212,175,55,0.18);
    outline: none;
}
.book-token-main .form-input::placeholder {
    color: #b08b2b;
}
.book-token-main .form-label {
    color: #6b0000;
}
@media (max-width: 600px) {
    .book-token-main {
        max-width: 100% !important;
        padding: 22px 12px !important;
    }
    .book-token-main h1 {
        font-size: 1.35rem;
    }
}
</style>
<main class="book-token-main" style="max-width:520px;margin:0 auto;padding:36px 10px;">
    <div id="loader" style="display:none;position:fixed;top:0;left:0;width:100vw;height:100vh;background:rgba(255,255,255,0.7);z-index:9999;align-items:center;justify-content:center;"><div style="background:#fff7d6;border:2px solid #f2d98c;border-radius:50%;padding:30px 40px;font-size:1.3em;color:#800000;font-weight:bold;box-shadow:0 2px 12px #e7c25d;">Processing...</div></div>
    <h1 style="color:#800000;margin-bottom:10px;text-align:center;letter-spacing:0.3px;">Book Your Token</h1>
    <p style="text-align:center;color:#6b0000;margin-bottom:18px;font-weight:600;">Fast, simple booking for in-person services.</p>
    <form id="bookTokenForm" autocomplete="off" style="background:linear-gradient(180deg,#fff7d6 0%,#fffef6 100%);border:1px solid #f2d98c;border-radius:20px;padding:26px 18px 20px 18px;box-shadow:0 6px 22px rgba(212,175,55,0.16);">
        <label class="form-label" style="font-weight:700;margin-bottom:14px;display:block;">Select Appointment Token Date
            <input type="date" name="token_date" class="form-input" required style="margin-top:6px;width:95%;">
        </label>
        <label class="form-label" style="font-weight:700;margin-bottom:14px;display:block;">Location
            <select name="location" class="form-select" required style="margin-top:6px;width:100%;">
                <option value="solapur" selected>Solapur</option>
                <option value="hyderabad">Hyderabad</option>
            </select>
        </label>
        <div id="tokenInfo" style="margin:-4px 0 14px 0;font-weight:700;color:#800000;background:#fff2b8;border:1px dashed #e7c25d;border-radius:12px;padding:8px 10px;">Select a date to see token availability.</div>
        <label class="form-label" style="font-weight:700;margin-bottom:14px;display:block;">Name
            <input type="text" name="name" class="form-input" required style="margin-top:6px;width:95%;">
        </label>
        <label class="form-label" style="font-weight:700;margin-bottom:14px;display:block;">WhatsApp Number <span style="color:#c00">*</span>
            <input type="tel" name="mobile" class="form-input" pattern="[0-9]{10}" maxlength="10" required style="margin-top:6px;width:95%;">
            <span style="font-size:0.98em;color:#800000;display:block;margin-top:6px;">Please enter your WhatsApp number to get updates on your token queue.</span>
        </label>
        <label class="form-label" style="font-weight:700;margin-bottom:16px;display:none;">Service Time
            <input type="text" name="service_time" class="form-input" readonly style="margin-top:6px;width:95%;background:#fff;display:none;">
        </label>
        <button type="submit" class="redesigned-cta-btn" style="width:100%;margin-top:6px;font-size:1.13em;">Book Token</button>
    </form>
</main>
<script>
const dateInput = document.querySelector('input[name="token_date"]');
const locationSelect = document.querySelector('select[name="location"]');
const tokenInfo = document.getElementById('tokenInfo');
const serviceTimeInput = document.querySelector('input[name="service_time"]');
const form = document.getElementById('bookTokenForm');
let bookingOpeningTimer;

// Prevent selecting past dates and set default to today
const today = new Date();
const yyyy = today.getFullYear();
const mm = String(today.getMonth() + 1).padStart(2, '0');
const dd = String(today.getDate()).padStart(2, '0');
const todayStr = `${yyyy}-${mm}-${dd}`;
dateInput.min = todayStr;
dateInput.value = todayStr;

// Show token availability for today on page load
window.addEventListener('DOMContentLoaded', function() {
    updateTokenInfo();
});

function formatTime12hr(timeStr) {
    if (!timeStr) return '';
    const [h, m] = timeStr.split(":");
    let hour = parseInt(h, 10);
    const min = m;
    const ampm = hour >= 12 ? 'PM' : 'AM';
    hour = hour % 12;
    if (hour === 0) hour = 12;
    return `${hour}:${min} ${ampm}`;
}

function showBookingOpening(opening) {
    tokenInfo.textContent = 'Token booking opens on ' + opening.display + '.';
    serviceTimeInput.value = '';
    form.querySelector('button[type="submit"]').disabled = true;
    clearTimeout(bookingOpeningTimer);
    const wait = Math.max(1000, (opening.opens_at - opening.server_time) * 1000);
    bookingOpeningTimer = setTimeout(updateTokenInfo, Math.min(wait, 30000));
}

function updateTokenInfo() {
    clearTimeout(bookingOpeningTimer);
    const date = dateInput.value;
    const location = locationSelect.value;
    if (!date) {
        tokenInfo.textContent = 'Select a date to see token availability.';
        serviceTimeInput.value = '';
        return;
    }
    fetch(`book-token-availability.php?date=${encodeURIComponent(date)}&location=${encodeURIComponent(location)}`)
        .then(res => res.json())
        .then(data => {
            if (dateInput.value !== date || locationSelect.value !== location) return;
            if (data.success && data.data) {
                if (data.opening?.not_open) {
                    showBookingOpening(data.opening);
                    return;
                }
                const t = data.data;
                const remaining = parseInt(t.unbooked_tokens, 10);
                const from12 = formatTime12hr(t.from_time);
                const to12 = formatTime12hr(t.to_time);
                // Check if selected date is today and current time is past to_time
                const now = new Date();
                const selected = new Date(date);
                let timePassed = false;
                if (now.toISOString().slice(0,10) === date) {
                    // Compare current time with to_time
                    const [toHour, toMin] = t.to_time.split(":");
                    const toTime = new Date(now.getFullYear(), now.getMonth(), now.getDate(), parseInt(toHour,10), parseInt(toMin,10), 0);
                    if (now > toTime) timePassed = true;
                }
                if (timePassed) {
                    tokenInfo.textContent = `Booking closed: Service time for (${from12} to ${to12}) has already passed for today. Pls select another date.`;
                    serviceTimeInput.value = '';
                    form.querySelector('button[type="submit"]').disabled = true;
                } else {
                    tokenInfo.textContent = `Tokens remaining: ${remaining} | Service time: ${from12} to ${to12}`;
                    serviceTimeInput.value = from12 + ' to ' + to12;
                    form.querySelector('button[type="submit"]').disabled = false;
                }
            } else {
                tokenInfo.textContent = 'No tokens Available/Released for this date/location.';
                serviceTimeInput.value = '';
                form.querySelector('button[type="submit"]').disabled = true;
            }
        })
        .catch(() => {
            tokenInfo.textContent = 'Unable to fetch token availability right now.';
            serviceTimeInput.value = '';
            form.querySelector('button[type="submit"]').disabled = true;
        });
}

dateInput.addEventListener('change', updateTokenInfo);
locationSelect.addEventListener('change', updateTokenInfo);

form.addEventListener('submit', function(e) {
    e.preventDefault();
    const loader = document.getElementById('loader');
    loader.style.display = 'flex';
    // Double check on submit for current date/time
    const date = dateInput.value;
    fetch(`book-token-availability.php?date=${encodeURIComponent(date)}&location=${encodeURIComponent(locationSelect.value)}`)
        .then(res => res.json())
        .then(data => {
            if (data.success && data.data) {
                if (data.opening?.not_open) {
                    loader.style.display = 'none';
                    showBookingOpening(data.opening);
                    return;
                }
                const t = data.data;
                const now = new Date();
                if (now.toISOString().slice(0,10) === date) {
                    const [toHour, toMin] = t.to_time.split(":");
                    const toTime = new Date(now.getFullYear(), now.getMonth(), now.getDate(), parseInt(toHour,10), parseInt(toMin,10), 0);
                    if (now > toTime) {
                        loader.style.display = 'none';
                        tokenInfo.textContent = `Booking closed: Service time has already passed for today.`;
                        form.querySelector('button[type="submit"]').disabled = true;
                        return;
                    }
                }
                // Proceed with booking
                const formData = new FormData(form);
                fetch('save-book-token.php', {
                    method: 'POST',
                    body: formData
                })
                .then(res => res.json())
                .then(data => {
                    loader.style.display = 'none';
                    if (data.success) {
                        tokenInfo.textContent = 'Your token has been booked successfully! Your Token Number is: ' + data.token_no;
                        form.reset();
                        // Set date to today after reset
                        dateInput.value = todayStr;
                        updateTokenInfo();
                        serviceTimeInput.value = '';
                    } else if (data.opening?.not_open) {
                        showBookingOpening(data.opening);
                    } else {
                        tokenInfo.textContent = data.error || 'Failed to book token.';
                    }
                })
                .catch(() => {
                    loader.style.display = 'none';
                    tokenInfo.textContent = 'Error saving your booking.';
                });
            } else {
                loader.style.display = 'none';
                tokenInfo.textContent = 'No tokens available for this date/location.';
                form.querySelector('button[type="submit"]').disabled = true;
            }
        })
        .catch(() => {
            loader.style.display = 'none';
            tokenInfo.textContent = 'Error processing your request.';
        });
});
</script>
</body>
</html>




