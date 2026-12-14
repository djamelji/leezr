<?php

return [
    'workforce_planning_published' => [
        'title' => 'Schedule published',
        'body' => 'Your schedule (:period) is available — :count shift(s).',
    ],
    'workforce_shift_swap_request' => [
        'title' => 'Shift swap request',
        'body' => ':name offers you their shift on :day.',
    ],
    'workforce_shift_swap_to_approve' => [
        'title' => 'Shift swap to approve',
        'body' => ':name and :with agreed on the shift of :day.',
    ],
    'workforce_request_decided' => [
        'title' => 'Your request: :outcome',
        'body' => ':what — :outcome.:reason',
    ],
    'workforce_shift_swap_decided' => [
        'title' => 'Shift swap: :outcome',
        'body' => 'Shift on :day — :outcome.',
    ],
    'workforce_announcement' => [
        'title' => 'New announcement',
        'body' => ':title',
    ],
    'workforce_request_reminded' => [
        'title' => 'Request waiting for 48 h',
        'body' => 'A request waits for your decision.',
    ],
    'workforce_request_escalated' => [
        'title' => 'Request escalated (no answer for 96 h)',
        'body' => 'A request without answer is escalated to you.',
    ],
    'workforce_planning_changed' => [
        'title' => 'Schedule changed',
        'body' => 'Your schedule (:period) has changed.',
    ],
    'billing_payment_failed' => [
        'title' => 'Payment Failed',
        'body' => 'A payment attempt for invoice #:invoice_id has failed.',
    ],
    'billing_invoice_created' => [
        'title' => 'New Invoice',
        'body' => 'Invoice #:invoice_id for :amount has been created.',
    ],
    'billing_payment_received' => [
        'title' => 'Payment made',
        'body' => 'Your invoice of :amount is paid.',
    ],
    // ADR-781 — Platform side : money collected from a customer company.
    'platform_payment_collected' => [
        'title' => 'Payment collected',
        'body' => ':company_name paid :amount (invoice :invoice_number).',
    ],
    'billing_plan_changed' => [
        'title' => 'Plan Changed',
        'body' => 'Your plan has been changed to :plan_name.',
    ],
    'billing_plan_change_payment_required' => [ // ADR-964.1 (D)
        'title' => "Plan change: action required",
        'body' => "Your request to switch to :plan_name needs your attention: see the Billing page.",
    ],
    'billing_price_change_scheduled' => [ // ADR-962.88
        'title' => "Change of your price",
        'body' => "Your :plan_name price changes from :current_price to :new_price from :date.",
    ],
    'billing_invoice_due_soon' => [ // ADR-964.4
        'title' => 'Invoice due soon',
        'body' => 'Your invoice :number of :amount is due on :date.',
    ],
    'billing_identity_incomplete' => [ // ADR-964.4
        'title' => 'Billing identity to complete',
        'body' => 'Complete your billing address and e-mail before your trial ends on :date.',
    ],
    'billing_trial_expiring' => [
        'title' => 'Trial Expiring',
        'body' => 'Your trial expires in :days days.',
    ],
    'billing_trial_started' => [
        'title' => 'Trial Started',
        'body' => 'Your trial has started. Welcome!',
    ],
    'billing_trial_converted' => [
        'title' => 'Trial Converted',
        'body' => 'Your trial has been converted to an active subscription.',
    ],
    'billing_payment_method_expiring' => [
        'title' => 'Payment Method Expiring',
        'body' => 'Your payment method ending in :last4 expires soon.',
    ],
    'billing_contract_ending' => [
        'title' => 'Contract ends on :date',
        'body' => 'Your contract ends on :date (in :days day(s)). You can still undo the cancellation.',
    ],
    'billing_contract_ended' => [
        'title' => 'Contract ended',
        'body' => 'Your contract has ended. Retrieve your data before :date: a final extraction is offered to you.',
    ],
    'billing_recovery_ending' => [
        'title' => 'Data recovery',
        'body' => 'Only :days day(s) left to retrieve your data (until :date).',
    ],
    'billing_account_suspended' => [
        'title' => 'Account Suspended',
        'body' => 'Your account has been suspended due to unpaid invoices.',
    ],
    'billing_addon_activated' => [
        'title' => 'Add-on Activated',
        'body' => 'The module :module_name has been activated.',
    ],
    'members_invited' => [
        'title' => 'Member Invited',
        'body' => ':member_name has been invited to join.',
    ],
    'members_joined' => [
        'title' => 'Member Joined',
        'body' => ':member_name has joined the team.',
    ],
    'members_removed' => [
        'title' => 'Member Removed',
        'body' => ':member_name has been removed from the team.',
    ],
    'members_role_changed' => [
        'title' => 'Role Changed',
        'body' => ':member_name\'s role has been changed to :role_name.',
    ],
    'modules_activated' => [
        'title' => 'Module Activated',
        'body' => 'The module :module_name has been activated.',
    ],
    'modules_deactivated' => [
        'title' => 'Module Deactivated',
        'body' => 'The module :module_name has been deactivated.',
    ],
    'documents_expiring_soon' => [
        'title' => 'Document Expiring Soon',
        'body' => ':member_name\'s :document_type expires on :expires_at.',
    ],
    'documents_expired' => [
        'title' => 'Document Expired',
        'body' => ':member_name\'s :document_type expired on :expires_at.',
    ],
    'documents_submitted' => [
        'title' => 'Document Submitted',
        'body' => ':member_name submitted :document_type for review.',
    ],
    'documents_request_new' => [
        'title' => 'Document Requested',
        'body' => 'A :document_type document has been requested from you.',
    ],
    'documents_reviewed' => [
        'title' => 'Document Reviewed',
        'body' => 'Your :document_type has been :status.',
    ],

    'security_alert' => [
        'title' => 'Security Alert',
        'body' => 'A security event has been detected.',
    ],

    // Platform-scoped topics
    'platform_new_subscription' => [
        'title' => 'New Subscription',
        'body' => 'Company :company_name subscribed to :plan_name plan.',
    ],
    'platform_plan_changed' => [
        'title' => 'Plan Changed',
        'body' => 'Company :company_name changed from :old_plan to :new_plan.',
    ],
    'platform_cancellation_requested' => [
        'title' => 'Cancellation Requested',
        'body' => 'Company :company_name requested subscription cancellation.',
    ],
    'platform_payment_failed_alert' => [
        'title' => 'Payment Failed',
        'body' => 'Payment failed for company :company_name (invoice #:invoice_id).',
    ],
    'platform_new_company_registered' => [
        'title' => 'New Company Registered',
        'body' => 'Company :company_name just registered on the platform.',
    ],
    'platform_trial_expired' => [
        'title' => 'Trial Expired',
        'body' => 'Trial for company :company_name expired without conversion.',
    ],
    'platform_account_suspended' => [
        'title' => 'Account Suspended',
        'body' => 'Account for company :company_name has been suspended.',
    ],

    // Support topics
    'support_ticket_created' => [
        'title' => 'New Support Ticket',
        'body' => ':company_name opened a ticket: :subject',
    ],
    'support_ticket_replied' => [
        'title' => 'Reply on Your Ticket',
        'body' => 'New reply on ticket ":subject".',
    ],
    'support_ticket_resolved' => [
        'title' => 'Ticket Resolved',
        'body' => 'Your ticket ":subject" has been resolved.',
    ],
    'support_ticket_assigned' => [
        'title' => 'Ticket Assigned',
        'body' => 'Ticket ":subject" has been assigned to you.',
    ],
    // ADR-896 — was missing (label fallback, English for everyone)
    'workforce_referral_received' => [
        'title' => 'Referral application received',
        'body' => 'An application was submitted for the position “:position”. It is waiting for your review.',
    ],
    'workforce_absence_justification_expected' => [
        'title' => 'Supporting document expected',
        'body' => 'A supporting document is expected for your absence of :date (before :due). Upload it from My activity › My absences.',
    ],
    'workforce_absence_justification_reminder' => [
        'title' => 'Reminder: supporting document expected',
        'body' => 'The supporting document of your absence of :date is expected before :due.',
    ],
    'workforce_absence_justification_late' => [
        'title' => 'Supporting document late: :name',
        'body' => 'The supporting document of the absence of :date was not received before :due. Nothing is decided automatically.',
    ],
    'workforce_absence_justification_received' => [
        'title' => 'Supporting document received: :name',
        'body' => 'A supporting document was sent for the absence of :date: a review is expected.',
    ],
    'workforce_leave_accrual_to_regularise' => [
        'title' => 'Leave accrual to regularise',
        'body' => 'Leave accrual has not been recorded since :from (module interrupted). Employees keep their rights: review, then regularise these months. Nothing is credited automatically.',
    ],
    'workforce_absence_justification_decided' => [
        'title' => 'Supporting document reviewed',
        'body' => 'Your supporting document for the absence of :date was reviewed. See My absences.',
    ],
    'workforce_presence_reminder' => [
        'title' => 'You were expected at :start',
        'body' => 'No punch for your shift of :date (:start). Clock in now or report a forgotten punch / an absence.',
    ],
    'workforce_presence_incident' => [
        'title' => ':name: :what',
        'body' => ':what — shift of :date at :start. To handle in Requests & approvals.',
    ],
    'workforce_presence_escalated' => [
        'title' => 'Incident not handled: :name',
        'body' => ':what of :date (:start) with no action after the escalation delay.',
    ],
    'workforce_presence_justified' => [
        'title' => 'Justification received: :name',
        'body' => ':what of :date — a decision is expected.',
    ],
    // ADR-910 R3
    'workforce_work_incident_declared' => [
        'title' => 'Professional incident concerning you',
        'body' => 'An incident of :date was declared. You may send your observations from My space.',
    ],
    'workforce_work_incident_qualified' => [
        'title' => 'Professional incident examined',
        'body' => 'The incident of :date was examined. See the decision in My space.',
    ],
    'workforce_work_incident_to_review' => [
        'title' => 'Incident to examine: :name',
        'body' => 'An incident of :date was declared and waits for examination.',
    ],
    'workforce_work_incident_observation' => [
        'title' => 'Observations received: :name',
        'body' => 'Observations were sent on the incident of :date.',
    ],
    'workforce_absence_recorded' => [
        'title' => 'Absence recorded',
        'body' => 'An absence was recorded for you from :from to :to. Details in My work › My absences.',
    ],
    'workforce_discipline_convocation' => [
        'title' => "Convocation to a prior interview",
        'body' => "A convocation was recorded for you. The details are in My space › Today.",
    ],
    'workforce_discipline_sanction_notified' => [
        'title' => "Sanction notified",
        'body' => "A disciplinary sanction was notified to you. The letter is in My space › Today.",
    ],
    'workforce_discipline_sanction_cancelled' => [
        'title' => "Sanction cancelled",
        'body' => "A disciplinary sanction notified to you was cancelled. The details are in My space › Today.",
    ],
    'workforce_discipline_case_auto_opened' => [
        'title' => "Disciplinary case to examine",
        'body' => "Repeated facts opened a preparatory case. Nothing is decided: examine it in Discipline › Cases.",
    ],
    'modules_lifecycle_failed' => [
        'title' => 'Scheduled change not applied',
        'body' => 'The scheduled action on “:module” (:action, on :date) did not take place: :reason Nothing was changed or billed.',
    ],
];
