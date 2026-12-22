<?php

/**
 * Each operation has a label, its legacy access level, and optional request fields.
 * Conditions on the same operation must all match. G/P/R use GET/POST/REQUEST.
 */
function vs_admin_permission_catalog(): array
{
    static $catalog;
    if ($catalog !== null) {
        return $catalog;
    }

    $titles = [
        'staff-dashboard.php' => 'Staff dashboard',
        'ajax_dashboard_activity.php' => 'Dashboard activity',
        'token-management/index.php' => 'Token schedules and settings',
        'token-management/fetch-tokens.php' => 'Load saved token schedules',
        'token-management/floating-token-bookings.php' => 'Load the floating token queue',
        'token-management/call-booking.php' => 'Call a token, including Silent Call',
        'token-management/revert-booking.php' => 'Revert a completed token',
        'token-management/completed-tokens.php' => 'Completed tokens',
        'token-management/book-token-availability.php' => 'Check reception token availability',
        'token-management/save-book-token.php' => 'Book a token at reception',
        'token-management/save-token.php' => 'Create token schedule',
        'token-management/edit-token.php' => 'Edit token schedule',
        'token-management/delete-old-tokens.php' => 'Delete previous token schedules',
        'token-management/complete-booking.php' => 'Mark token holder present',
        'token-management/delete-old-bookings.php' => 'Delete previous bookings',
        'token-management/send-token-start-reminder.php' => 'Send token WhatsApp reminders',
        'api/save-settings.php' => 'Token system settings',
        'reception/ajax_visitors_log.php' => 'Visitor log actions',
        'reception/ajax_add_note.php' => 'Add a visitor note',
        'reception/ajax_get_notes.php' => 'Read visitor notes',
        'services/ajax_list.php' => 'Load service request list',
        'services/ajax_service_pagination.php' => 'Search and paginate service requests',
        'services/ajax_get_products.php' => 'Load service products for a request',
        'services/ajax_update_payment_status.php' => 'Update a service payment status',
        'services/collect-service-payment.php' => 'Collect a service payment',
        'services/view.php' => 'Service and appointment details',
        'services/ajax_add_note.php' => 'Add a service note',
        'services/ajax_get_notes.php' => 'Read service notes',
        'services/auto_rollback_appointments.php' => 'Return overdue appointments to pending',
        'products/index_new.php' => 'Alternate product list',
        'products/ajax_list.php' => 'Load and search the product list',
        'products/update_mandatory.php' => 'Change mandatory product status',
        'products/update_sequence.php' => 'Reorder products',
        'products/upload-editor-image.php' => 'Upload product editor images',
        'services/saved-msgs.php' => 'Saved messages',
        'events/checkin-history.php' => 'Check-in history',
        'events/payment-collections.php' => 'Event payment collections',
        'payments/products.php' => 'Billing products and services',
        'events/export-registrations.php' => 'Export event registrations to Excel',
        'events/export-pdf.php' => 'Export event report to PDF',
        'events/update-package-order.php' => 'Reorder event packages',
        'payments/create-invoice.php' => 'Create Invoice workspace',
        'payments/quick-collection.php' => 'Quick Collection workspace',
        'payments/fetch_customer_invoices.php' => 'Load customer invoice history',
        'payments/fetch_customer_payments.php' => 'Load customer payment history',
        'payments/fetch_customers.php' => 'Load the billing customer picker',
        'payments/save_invoice.php' => 'Create invoice',
        'payments/add_customer.php' => 'Create billing customer',
        'payments/update_customer_mobile.php' => 'Change billing customer mobile',
        'payments/collect-payment.php' => 'Collect invoice and dues payments',
        'payments/get_customer_dues.php' => 'Read customer due balances',
        'payments/send_due_reminder.php' => 'Billing WhatsApp messages',
        'payments/capture-payments.php' => 'Online payment records',
        'cif/clients.php' => 'Birth details in Customer Database',
        'cif/ajax_search_clients.php' => 'Look up CIF client profiles',
        'cif/index.php' => 'CIF enquiries',
        'cif/remedy.php' => 'CIF remedies and perform entries',
        'crm/customerdatabase.php' => 'Customer Database',
        'internal_clipboard_handler.php' => 'Internal clipboard',
        'popup_titles_handler.php' => 'Letterpad title manager',
        'popup-floating.php' => 'Letterpad and popup editor',
        'website/marquee-editor-frame.php' => 'Marquee editor',
        'website/upload-blog-image.php' => 'Upload a blog cover image',
        'website/upload-editor-image.php' => 'Upload an image in the rich-text editor',
        'website/delete-blog-image.php' => 'Delete a blog image',
    ];

    $writes = [
        'products/add.php' => 'Create a product with its pricing and media',
        'products/edit.php' => 'Update a product, pricing, media and service options',
        'services/offlineservicerequest.php' => 'Create an offline service request',
        'schedule/send-schedule.php' => 'Send schedules by WhatsApp',
        'website/blog-edit.php' => 'Save changes to a blog draft',
        'settings/password.php' => 'Change own password',
    ];

    $openAndAct = [
        'events/create-registration.php', 'events/add-event.php', 'events/event-packages.php',
        'events/all-events.php', 'events/registrations.php', 'events/registration-view.php',
        'events/checkin.php', 'events/waitlist.php', 'events/cancellations.php',
        'events/payment-verification.php', 'events/verifications.php', 'events/pending-payments.php',
        'events/event-reports.php', 'events/broadcast.php',
        'reception/view-visitor.php', 'reception/vastu-visits.php', 'reception/closed-vastu-visits.php',
        'reception/vastu-visit-areas.php', 'token-management/booked-tokens.php', 'token-management/completed-tokens.php',
        'services/appointments.php', 'services/accepted-appointments.php', 'services/failed-appointments.php',
        'services/booking-slots.php', 'services/category.php', 'services/view.php',
        'services/service-request-list.php', 'services/failed-service-requests.php', 'services/saved-msgs.php',
        'products/variants.php', 'payments/payments.php', 'payments/products.php',
        'cif/index.php', 'cif/category.php', 'cif/remedy.php', 'schedule/setup-schedule.php',
        'website/blogs-management.php', 'website/blog-create.php', 'website/blog-edit.php', 'website/update-site-data.php',
    ];

    $operations = [
        'token-management/booked-tokens.php' => [
            'settings' => ['Edit reminder settings and audience', 'edit', ['P:reminders_enabled']],
            'silent_call' => ['Turn automatic Silent Call on or off', 'edit', ['P:silent_call_enabled']],
            'office_waiting' => ['Tick or untick people waiting in the office', 'edit', ['P:office_waiting']],
        ],
        'token-management/completed-tokens.php' => [
            'delete_all' => ['Delete all completed bookings', 'delete', ['P:action=delete_all']],
        ],
        'token-management/skip-booking.php' => [
            'skip' => ['Skip a token holder', 'edit', ['!P:unskip']],
            'unskip' => ['Return a skipped token holder to the queue', 'edit', ['P:unskip']],
        ],
        'token-management/manage-booking.php' => [
            'delete' => ['Delete a booking through the legacy action', 'delete', ['P:action=delete|complete']],
        ],
        'api/save-settings.php' => [
            'live_announcements' => ['Turn live announcements on or off', 'edit', ['P:live_token_announcement_enabled']],
            'announcement_language' => ['Set announcement language', 'edit', ['P:announcement_language']],
            'tablet_whatsapp' => ['Control tablet booking WhatsApp messages', 'edit', ['P:tablet_token_whatsapp_enabled']],
            'online_booking' => ['Turn online token booking on or off', 'edit', ['P:online_token_booking_enabled']],
            'online_cutoff' => ['Set the same-day online booking cutoff', 'edit', ['P:same_day_online_booking_cutoff_time']],
            'booking_note' => ['Edit the public booking note and its visibility', 'edit', ['P:token_booking_common_note|token_booking_common_note_enabled']],
            'receipt' => ['Edit the tablet receipt note and time display', 'edit', ['P:tablet_token_receipt_note|receipt_estimated_service_time_enabled']],
        ],
        'reception/ajax_visitors_log.php' => [
            'view' => ['List and search open visitor records', 'view', ['P:action=list', '!P:status=closed'], [['Reception', 'Visitors Log']]],
            'view_closed' => ['List and search closed visitor records', 'view', ['P:action=list', 'P:status=closed'], [['Reception', 'Closed Visitors Log']]],
            'add_visit' => ['Add an open visitor entry', 'edit', ['P:action=add']],
            'add_customer' => ['Add a closed customer entry', 'edit', ['P:action=add_customer']],
            'close' => ['Close a visitor entry', 'edit', ['P:action=close']],
            'reopen' => ['Reopen a visitor entry', 'edit', ['P:action=update_status', 'P:status=open']],
            'close_by_status' => ['Close a visitor entry from status control', 'edit', ['P:action=update_status', 'P:status=closed']],
        ],
        'reception/view-visitor.php' => [
            'delete_visitor' => ['Delete visitor record', 'delete', ['P:delete_visitor']],
        ],
        'reception/vastu-visits.php' => [
            'add_visit' => ['Add Vastu visit', 'edit', ['P:action=save_visit', '!P:visit_id>0']],
            'edit_visit' => ['Edit Vastu visit', 'edit', ['P:action=save_visit', 'P:visit_id>0']],
            'add_note' => ['Add a visit note', 'edit', ['P:action=add_note']],
            'edit_note' => ['Edit a visit note', 'edit', ['P:action=edit_note']],
            'delete_note' => ['Delete a visit note', 'delete', ['P:action=delete_note']],
            'close_visit' => ['Close a Vastu visit', 'edit', ['P:action=close_visit']],
            'delete_visit' => ['Delete a Vastu visit', 'delete', ['P:action=delete_visit']],
        ],
        'reception/closed-vastu-visits.php' => [
            'add_note' => ['Add a note to a closed visit', 'edit', ['P:action=add_note']],
            'edit_note' => ['Edit a closed visit note', 'edit', ['P:action=edit_note']],
            'delete_note' => ['Delete a closed visit note', 'delete', ['P:action=delete_note']],
            'reopen_visit' => ['Reopen a closed visit', 'edit', ['P:action=reopen_visit']],
            'delete_visit' => ['Delete a closed visit', 'delete', ['P:action=delete_visit']],
        ],
        'reception/vastu-visit-areas.php' => [
            'add_area' => ['Add Vastu area', 'edit', ['P:action=save_area', '!P:area_id>0']],
            'edit_area' => ['Edit Vastu area', 'edit', ['P:action=save_area', 'P:area_id>0']],
            'delete_area' => ['Delete Vastu area', 'delete', ['P:action=delete_area']],
        ],
        'services/appointments.php' => [
            'schedule_defaults' => ['Change scheduling defaults', 'edit', ['P:action=save_schedule_defaults']],
            'accept' => ['Accept and assign appointment time', 'edit', ['P:action=accept']],
            'complete' => ['Mark pending appointment complete', 'edit', ['P:action=mark_completed']],
            'restore' => ['Restore a failed appointment', 'edit', ['P:action=restore_failed_appointment']],
        ],
        'services/accepted-appointments.php' => [
            'complete' => ['Complete an accepted appointment', 'edit', ['P:action=complete']],
            'cancel' => ['Cancel or return an accepted appointment', 'edit', ['P:action=cancel']],
            'message' => ['Send a custom appointment WhatsApp message', 'edit', ['P:action=send_message']],
        ],
        'services/booking-slots.php' => [
            'settings' => ['Change online appointment booking settings', 'edit', ['P:action=save_appointment_booking_settings']],
            'add_block' => ['Add a blocked booking slot', 'edit', ['P:start_date', '!P:edit_id', '!P:delete_id']],
            'edit_block' => ['Edit a blocked booking slot', 'edit', ['P:edit_id']],
            'delete_block' => ['Delete a blocked booking slot', 'delete', ['P:delete_id']],
        ],
        'services/service-request-list.php' => [
            'restore' => ['Restore a failed service request from the list', 'edit', ['P:action=restore_failed_service_request']],
        ],
        'services/view.php' => [
            'send_note' => ['Send a service note on WhatsApp', 'edit', ['P:action=send_note_notification']],
            'change_status' => ['Change service status', 'edit', ['P:update_status']],
            'upload' => ['Upload service files', 'edit', ['P:upload_files']],
            'remove' => ['Remove service files', 'delete', ['P:remove_file']],
        ],
        'services/saved-msgs.php' => [
            'view_edit_form' => ['Open saved-message editor', 'edit', ['P:start_edit_id']],
            'add_message' => ['Add a saved message', 'edit', ['P:msg', '!P:edit_id>0', '!P:delete_id']],
            'edit_message' => ['Edit a saved message', 'edit', ['P:msg', 'P:edit_id>0']],
            'delete_message' => ['Delete a saved message', 'delete', ['P:delete_id']],
        ],
        'services/category.php' => [
            'reorder' => ['Reorder service categories', 'edit', ['P:reorder']],
            'add' => ['Create service category', 'edit', ['P:ajax', '!P:id>0']],
            'update' => ['Edit service category', 'edit', ['P:ajax', 'P:id>0']],
            'delete_category' => ['Delete service category', 'delete', ['P:delete_id']],
        ],
        'products/variants.php' => [
            'add_variant' => ['Create product variant', 'edit', ['P:action=add_variant']],
            'delete_variant' => ['Delete product variant', 'delete', ['P:action=delete_variant']],
            'add_value' => ['Add a product variant value', 'edit', ['P:action=add_variant_value']],
            'delete_value' => ['Delete a product variant value', 'delete', ['P:action=delete_variant_value']],
        ],
        'events/add-event.php' => [
            'create' => ['Create an event and registration form', 'edit', ['!P:event_id>0']],
            'update' => ['Edit event, dates and registration fields', 'edit', ['P:event_id>0']],
        ],
        'events/all-events.php' => [
            'reorder' => ['Change event display order', 'edit', ['P:update_display_order_event_id']],
            'delete_event' => ['Delete event', 'delete', ['P:delete_event_id']],
        ],
        'events/event-packages.php' => [
            'create' => ['Create event package', 'edit', ['P:save_package', '!P:package_id>0']],
            'update' => ['Edit package, pricing and payment settings', 'edit', ['P:save_package', 'P:package_id>0']],
            'delete_package' => ['Delete event package', 'delete', ['P:delete_package_id']],
        ],
        'events/create-registration.php' => [
            'create' => ['Create a registration', 'edit', ['P:create_registration']],
            'collect_cash' => ['Record a cash payment during registration', 'edit', ['P:create_registration', 'P:payment_collection_mode=cash']],
            'collect_online' => ['Record an online payment during registration', 'edit', ['P:create_registration', 'P:payment_collection_mode=online']],
        ],
        'events/registrations.php' => [
            'collect' => ['Collect payment from registration list', 'edit', ['P:quick_collect_payment']],
            'mark_paid' => ['Mark registration fully paid', 'edit', ['P:quick_mark_paid']],
            'approve_payment' => ['Approve payment from registration list', 'edit', ['P:quick_verify_payment', 'P:verify_action=approve']],
            'reject_payment' => ['Reject payment from registration list', 'edit', ['P:quick_verify_payment', 'P:verify_action=reject']],
            'approve_refund' => ['Approve refund from registration list', 'edit', ['P:quick_refund_action', 'P:refund_action=approve']],
            'reject_refund' => ['Reject refund from registration list', 'edit', ['P:quick_refund_action', 'P:refund_action=reject']],
            'delete_registration' => ['Delete registration from list', 'delete', ['P:delete_registration']],
            'confirm_waitlist' => ['Confirm a waitlisted registration', 'edit', ['P:confirm_waitlisted_registration']],
        ],
        'events/registration-view.php' => [
            'approve_cancel' => ['Approve cancellation request', 'edit', ['P:review_cancel_request', 'P:request_action=approve']],
            'reject_cancel' => ['Reject cancellation request', 'edit', ['P:review_cancel_request', 'P:request_action=reject']],
            'cancel' => ['Cancel a booking or reduce participants', 'edit', ['P:admin_cancel_booking']],
            'delete_registration' => ['Delete registration from details', 'delete', ['P:delete_registration']],
            'collect' => ['Collect remaining registration payment', 'edit', ['P:collect_remaining_payment']],
        ],
        'events/cancellations.php' => [
            'approve_refund' => ['Approve refund', 'edit', ['P:refund_action=approve']],
            'reject_refund' => ['Reject refund', 'edit', ['P:refund_action=reject']],
            'approve_cancel' => ['Approve cancellation request', 'edit', ['P:request_action=approve']],
            'reject_cancel' => ['Reject cancellation request', 'edit', ['P:request_action=reject']],
        ],
        'events/checkin.php' => [
            'approve_payment' => ['Approve payment at check-in', 'edit', ['P:verify_action=approve']],
            'reject_payment' => ['Reject payment at check-in', 'edit', ['P:verify_action=reject']],
            'checkin' => ['Check in participant', 'edit', ['P:checkin_action=mark']],
            'settle_and_checkin' => ['Record partial settlement and check in', 'edit', ['P:checkin_action=mark_partial_settlement']],
            'undo_checkin' => ['Undo check-in', 'edit', ['P:checkin_action=undo']],
        ],
        'events/waitlist.php' => [
            'delete_waitlist' => ['Delete waitlist entry', 'delete', ['P:delete_waitlist_id']],
            'convert' => ['Convert waitlist entry to registration', 'edit', ['P:convert_waitlist_id']],
            'confirm' => ['Confirm waitlisted registration', 'edit', ['P:confirm_waitlisted_registration']],
        ],
        'events/pending-payments.php' => [
            'collect' => ['Collect outstanding event payment', 'edit', ['P:collect_payment']],
        ],
        'events/event-reports.php' => [
            'reminder' => ['Send event WhatsApp reminders', 'edit', ['P:send_reminder_event_id']],
            'force_reminder' => ['Force resend event reminders already sent (requires Send event reminders)', 'edit', ['P:send_reminder_event_id', 'P:force_send=1']],
        ],
        'events/broadcast.php' => [
            'send' => ['Send event WhatsApp broadcast', 'edit', ['P:send_broadcast']],
        ],
        'payments/invoice-list.php' => [
            'invoices' => ['View invoices list and inline invoices', 'view', [], [['Billing', 'Invoices List']]],
            'dues' => ['View outstanding customer dues', 'view', [], [['Billing', 'Customer Dues']]],
            'invoice_note' => ['Edit internal invoice follow-up notes', 'edit', ['P:note_scope=invoices'], [['Billing', 'Invoices List']]],
            'dues_note' => ['Edit internal customer dues follow-up notes', 'edit', ['P:note_scope=dues'], [['Billing', 'Customer Dues']]],
        ],
        'payments/create-invoice.php' => [
            'view' => ['Open Create Invoice', 'view', []],
            'find_customer' => ['Search customers in invoice and quick collection forms', 'view', []],
            'find_service' => ['Search products and services in invoice forms', 'view', []],
            'initial_payment' => ['Record a payment while creating a bill', 'edit', []],
        ],
        'payments/send_due_reminder.php' => [
            'invoice_reminder' => ['Send invoice reminder via WhatsApp', 'edit', ['P:action=send_due_reminder', 'P:invoice_id']],
            'customer_reminder' => ['Send a customer dues reminder via WhatsApp', 'edit', ['P:action=send_due_reminder', '!P:invoice_id']],
            'message' => ['Send custom WhatsApp messages for invoices and customer dues', 'edit', ['P:action=custom_msg']],
            'bulk' => ['Send bulk WhatsApp reminders to all customers with dues', 'edit', ['P:action=due_reminder_recipients|send_bulk_due_reminder|send_to_all']],
        ],
        'payments/payments.php' => [
            'delete_payment' => ['Delete an invoice payment', 'delete', ['P:delete_payment_id']],
            'delete_service_payment' => ['Delete a service payment record', 'delete', ['P:delete_sr_id']],
        ],
        'payments/products.php' => [
            'create' => ['Add a billing product or service name', 'edit', ['P:action=add']],
            'update' => ['Edit a billing product or service name', 'edit', ['P:action=edit']],
            'remove' => ['Delete a billing product or service name', 'delete', ['P:action=delete']],
        ],
        'cif/index.php' => [
            'add_client' => ['Create CIF client and enquiry', 'edit', ['P:add_client_and_enquiry']],
            'edit_client' => ['Edit CIF client details', 'edit', ['P:edit_id']],
            'add_enquiry' => ['Add enquiry to CIF client', 'edit', ['P:add_enquiry']],
            'edit_enquiry' => ['Edit enquiry category and notes', 'edit', ['P:update_enquiry_notes']],
            'delete_enquiry' => ['Delete CIF enquiry', 'delete', ['G:delete_enquiry']],
        ],
        'cif/category.php' => [
            'create' => ['Add CIF category', 'edit', ['P:category_name', '!P:edit_id>0']],
            'update' => ['Edit CIF category', 'edit', ['P:category_name', 'P:edit_id>0']],
            'delete_category' => ['Delete CIF category', 'delete', ['G:delete']],
        ],
        'cif/remedy.php' => [
            'add_remedy' => ['Add remedy schedule', 'edit', ['P:action=add_remedy']],
            'update_remedy' => ['Edit remedy instructions and details', 'edit', ['P:action=update_remedy']],
            'add_entry' => ['Add a remedy perform entry', 'edit', ['P:action=add_row']],
            'update_entry' => ['Update remedy entry and completion status', 'edit', ['P:action=save_row']],
            'delete_entry' => ['Delete a remedy perform entry', 'delete', ['P:action=delete_row']],
            'delete_remedy' => ['Delete a remedy and its entries', 'delete', ['P:action=delete_remedy']],
        ],
        'crm/customerdatabase.php' => [
            'view' => ['View, search and browse the merged directory', 'view', []],
            'add' => ['Add a customer by mobile number', 'edit', [], [['Reception', 'Clients'], ['CIF', 'Clients']]],
            'edit' => ['Edit CIF customer details', 'edit', [], [['Reception', 'Clients'], ['CIF', 'Clients']]],
            'delete' => ['Delete a standalone manually added customer', 'delete', [], [['Reception', 'Clients'], ['CIF', 'Clients']]],
            'message' => ['Send WhatsApp message to one customer', 'edit', [], [['Reception', 'Customer Database'], ['CRM', 'Customer Database']]],
            'bulk_message' => ['Send bulk WhatsApp messages', 'edit', [], [['Reception', 'Customer Database'], ['CRM', 'Customer Database']]],
        ],
        'schedule/ajax_schedule.php' => [
            'view' => ['Load calendar entries', 'view', ['P:action=fetch']],
            'create' => ['Create calendar entry', 'edit', ['P:action=create']],
            'update' => ['Update calendar entry', 'edit', ['P:action=update']],
            'delete' => ['Delete calendar entry', 'delete', ['P:action=delete']],
        ],
        'schedule/setup-schedule.php' => [
            'create' => ['Add an assigned schedule', 'edit', ['!P:delete_id', '!P:fix_id', '!P:edit_id>0']],
            'update' => ['Edit an assigned schedule', 'edit', ['!P:delete_id', '!P:fix_id', 'P:edit_id>0']],
            'fix' => ['Confirm a tentative schedule', 'edit', ['P:fix_id']],
            'delete_schedule' => ['Delete an assigned schedule', 'delete', ['P:delete_id']],
        ],
        'popup_titles_handler.php' => [
            'view' => ['List letterpad titles', 'view', ['R:action=list']],
            'create' => ['Add letterpad title', 'edit', ['R:action=add']],
            'update' => ['Edit letterpad title', 'edit', ['R:action=edit']],
            'delete' => ['Delete letterpad title', 'delete', ['R:action=delete']],
        ],
        'internal_clipboard_handler.php' => [
            'view' => ['Read shared clipboard', 'signed_in', ['R:action=list']],
            'add' => ['Add clipboard entry', 'signed_in', ['R:action=add']],
            'edit' => ['Edit clipboard entry', 'signed_in', ['R:action=edit']],
            'delete' => ['Delete clipboard entry', 'signed_in', ['R:action=delete']],
        ],
        'website/blogs-management.php' => [
            'update_status' => ['Change blog publication status', 'edit', ['P:update_status']],
            'delete_blog' => ['Delete blog post', 'delete', ['G:delete']],
        ],
        'website/blog-create.php' => [
            'edit' => ['Save a blog draft', 'edit', ['P:title', '!P:status=published']],
            'publish' => ['Create and publish blog post', 'edit', ['P:status=published']],
            'upload_cover' => ['Upload cover image in blog form', 'edit', ['P:upload_image']],
        ],
        'website/blog-edit.php' => [
            'publish' => ['Edit and publish blog post', 'edit', ['P:status=published']],
        ],
        'website/update-site-data.php' => [
            'marquees' => ['Edit home and services marquees', 'edit', ['P:action=save-marquees']],
            'festivals' => ['Refresh festival data', 'edit', ['P:action=refresh-festivals']],
            'horoscope' => ['Refresh horoscope data', 'edit', ['P:action=refresh-horoscope']],
            'panchang' => ['Refresh Panchang data', 'edit', ['P:action=refresh-panchang']],
            'clear_cache' => ['Clear website data caches', 'edit', ['P:action=clear-cache']],
        ],
    ];

    $operations['events/payment-verification.php'] = $operations['events/verifications.php'] = [
        'approve_payment' => ['Approve event payment', 'edit', ['P:verify_action=approve']],
        'reject_payment' => ['Reject event payment', 'edit', ['P:verify_action=reject']],
    ];
    $operations['events/verifications.php'] += [
        'approve_refund' => ['Approve event refund', 'edit', ['P:refund_action=approve']],
        'reject_refund' => ['Reject event refund', 'edit', ['P:refund_action=reject']],
    ];
    foreach (['services/failed-appointments.php', 'services/failed-service-requests.php'] as $route) {
        $operations[$route] = [
            'restore' => ['Restore a failed record to its queue', 'edit', ['P:restore_failed_id']],
            'delete_record' => ['Delete a failed record', 'delete', ['P:delete_id']],
        ];
    }

    $catalog = [];
    foreach (vs_admin_permission_map() as $route => $rule) {
        if (in_array($route, ['index.php', 'users.php', 'assign-permissions.php'], true)) {
            continue;
        }
        [$module, $page] = $rule['pairs'][0];
        $title = $titles[$route] ?? ucwords(str_replace(['-', '_'], ' ', pathinfo($route, PATHINFO_FILENAME)));
        if (!isset($titles[$route]) && in_array(basename($route), ['index.php', 'dashboard.php'], true)) {
            $title = $page;
        }
        $actions = $operations[$route] ?? [];
        $legacy = $rule['action'] ?? 'view';
        if (in_array($route, $openAndAct, true)) {
            $actions = ['view' => ['View ' . $title, $legacy, []]] + $actions;
        } elseif (!$actions) {
            $prefix = $legacy === 'view' && !preg_match('/^(View|Load|Read|Open|Export) /', $title) ? 'View ' : '';
            $actions[$legacy] = [$prefix . $title, $legacy, []];
        }
        if (isset($writes[$route])) {
            $actions['edit'] = [$writes[$route], 'edit', []];
        }
        $catalog[$route] = ['module' => $module, 'page' => $page, 'title' => $title, 'actions' => $actions];
    }
    return $catalog;
}
