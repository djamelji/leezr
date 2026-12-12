<?php

// ADR-845 (Leezr 4.2 M8) — full company data export .
return [
    'owner_only' => 'Only the company owner can request or download the full data export.',
    'password_invalid' => 'Incorrect password.',
    'already_running' => 'An export is already being prepared for this company.',
    'cooldown' => 'An export was just requested: you can request a new one in :minutes minutes.',
    'expired' => 'This download link expired or was revoked: request a new export.',
    'no_scheduled_cancellation' => 'No scheduled cancellation to undo.',
    'exceptional' => [
        'recipient_invalid' => 'The recipient must be an active member of the company.',
        'not_awaiting' => 'This request is no longer awaiting approval.',
        'same_operator' => 'The request must be approved by another operator than the one who created it.',
        'disabled' => 'Exceptional exports cannot be executed until the representative authority check is validated.',
    ],
    'columns' => [
        'last_name' => 'Last name', 'first_name' => 'First name', 'email' => 'E-mail', 'membership' => 'Membership', 'role' => 'Role', 'access' => 'Access',
        'joined_at' => 'Since', 'employee_number' => 'Employee number', 'phone' => 'Phone', 'status' => 'Status', 'hire_date' => 'Hire date',
        'termination_date' => 'Termination date', 'department' => 'Department', 'job_role' => 'Job role', 'contract_type' => 'Contract type',
        'start_date' => 'Start', 'end_date' => 'End', 'weekly_hours' => 'Weekly hours', 'is_current' => 'Current', 'reference' => 'Reference',
        'origin_address' => 'Origin address', 'destination_address' => 'Destination address', 'scheduled_at' => 'Scheduled at', 'assigned_to' => 'Driver',
        'notes' => 'Notes', 'created_at' => 'Created at', 'number' => 'Number', 'issued_at' => 'Issued at', 'due_at' => 'Due at', 'paid_at' => 'Paid at',
        'period_start' => 'Period start', 'period_end' => 'Period end', 'subtotal' => 'Amount excl. tax', 'tax_amount' => 'VAT', 'amount' => 'Amount incl. tax',
        'amount_due' => 'Amount due', 'currency' => 'Currency', 'plan' => 'Plan', 'interval' => 'Interval', 'contracted_price' => 'Contracted price',
        'cancel_at_period_end' => 'Cancellation scheduled', 'date' => 'Date', 'action' => 'Action', 'actor_type' => 'Actor type', 'actor_id' => 'Actor (id)',
        'target_type' => 'Target', 'target_id' => 'Target (id)', 'severity' => 'Severity', 'kind' => 'Kind', 'id' => 'Id', 'file' => 'File in the archive',
        // P1b-1 — leave datasets (ADR-966)
        'code' => 'Code', 'name' => 'Name', 'category' => 'Category', 'description' => 'Description', 'counting_unit' => 'Counting unit', 'accrual_mode' => 'Accrual mode', 'annual_entitlement' => 'Annual entitlement', 'max_balance' => 'Maximum balance', 'carry_over' => 'Carry-over', 'carry_over_deadline_month' => 'Carry-over deadline month', 'requires_approval' => 'Approval required', 'is_paid' => 'Paid', 'is_system' => 'System type', 'enabled' => 'Enabled', 'archived_at' => 'Archived at', 'market_key' => 'Market', 'template_key' => 'Template', 'sort_order' => 'Order', 'durations' => 'Durations (JSON)', 'justification_policy' => 'Supporting document', 'justification_delay_hours' => 'Supporting document delay (hours)', 'min_notice_days' => 'Minimum notice (days)', 'extendable' => 'Extendable', 'declarable_by' => 'Declarable by', 'validated_by' => 'Validated by', 'payroll_effect' => 'Payroll effect', 'metadata' => 'Metadata (JSON)', 'updated_at' => 'Updated at', 'entry_id' => 'Entry', 'leave_type' => 'Absence type', 'entry_type' => 'Entry type', 'period_key' => 'Period', 'credit' => 'Credit', 'debit' => 'Debit', 'balance_after' => 'Balance after', 'reference_type' => 'Origin', 'reference_id' => 'Origin (id)', 'correlation_id' => 'Correlation', 'actor' => 'Author', 'recorded_at' => 'Recorded at', 'accrued' => 'Accrued', 'reserved' => 'Reserved', 'consumed' => 'Taken', 'adjusted' => 'Adjusted', 'available' => 'Available', 'reason' => 'Reason', 'employees_credited' => 'People credited', 'excluded_employees' => 'People excluded (employee numbers)', 'decided_by' => 'Decided by', 'decided_at' => 'Decided at', 'request_id' => 'Request', 'date_from' => 'From', 'date_to' => 'To', 'start_time' => 'Start time', 'end_time' => 'End time', 'days' => 'Days', 'hours' => 'Hours', 'authorization_status' => 'Authorisation', 'justification_status' => 'Supporting document (status)', 'justification_due_at' => 'Supporting document due at', 'justification_reminded_at' => 'Supporting document reminded at', 'justification_late_at' => 'Supporting document late at', 'extends_request_id' => 'Extends request', 'reviewer' => 'Reviewer', 'review_note' => 'Reviewer note', 'reviewed_at' => 'Reviewed at', 'consumed_at' => 'Taken at',
        // P1b-2 — billing detail (ADR-966)
        'invoice_number' => 'Invoice', 'type' => 'Type', 'module_key' => 'Module', 'quantity' => 'Quantity', 'unit_amount' => 'Unit price', 'billing_snapshot' => 'Billing details (JSON)', 'applied_at' => 'Applied at', 'provider' => 'Provider', 'credit_note_number' => 'Credit note', 'destination' => 'Destination', 'origin' => 'Origin', 'processed_at' => 'Processed at', 'source_type' => 'Source', 'activated_at' => 'Activated at', 'deactivated_at' => 'Deactivated at', 'deactivation_reason' => 'Deactivation reason', 'method' => 'Method', 'label' => 'Method label', 'brand' => 'Network', 'last4' => 'Last 4 digits', 'expires' => 'Expiry', 'is_default' => 'Default', 'preferred_debit_day' => 'Debit day',
    ],
    'files' => [
        'company' => 'Company identity, address, plan and active modules',
        'members' => 'Users attached and their access', 'employees' => 'Employees (HR record without pay or national identifier)',
        'contracts' => 'Employment contracts (metadata; signed documents are in documents/)', 'shipments' => 'Shipments and deliveries',
        'invoices' => 'Invoices issued by Leezr', 'subscriptions' => 'Subscription history', 'audit' => 'Company audit log',
        'documents' => 'Document index (included, missing or beyond the size budget)',
        'time_entries' => 'Clock-ins', 'time_breaks' => 'Breaks', 'time_daily' => 'Planned / worked (timesheets)', 'time_planning' => 'Planning', 'time_leaves' => 'Absences and leave',
        'leave_types' => 'Absence types and their rules', 'leave_ledger' => 'Leave ledger (source of every balance)', 'leave_balances' => 'Leave balances recomputed from the ledger', 'leave_regularisations' => 'Accrual regularisation decisions', 'leave_requests' => 'Absence request history (without reason or stoppage : sensitive data pending policy)',
        'billing_invoice_lines' => 'Invoice lines', 'billing_credit_notes' => 'Credit notes', 'billing_payments' => 'Payments', 'billing_refunds' => 'Refunds', 'billing_wallet' => 'Wallet movements (the balance is the last « Balance after »)', 'billing_addons' => 'Subscribed add-ons', 'billing_payment_methods' => 'Payment methods (display only, never a token)',
    ],
    'mail' => [
        'partial' => 'The data export of :company is ready but PARTIAL: some data could not be included. The list and reasons are shown before downloading.',
        'subject' => 'Data export of :company ready', 'greeting' => 'Hello,',
        'ready' => 'The full data export of :company is ready.',
        'expires' => 'It can be downloaded from Leezr until :date; it is then deleted.',
        'action' => 'Open the download page', 'notYou' => 'If you did not request this export, warn your administrator right away.',
    ],
];
