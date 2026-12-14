<?php

return [
    'employee_not_active' => 'This employee is not active: no absence can be recorded.',
    'no_active_contract' => 'This employee has no current contract: record the contract first.',
    'type_unavailable' => 'This absence type is not enabled in your company.',
    'overlap' => 'These dates overlap another absence already requested or approved.',
    'insufficient_balance' => 'Insufficient balance: :available day(s) available for :requested day(s) requested.',
    'insufficient_balance_approval' => 'Insufficient balance to approve: :available day(s) available for :requested day(s) requested.',
    'not_pending' => 'This request has already been handled.',
    'closing_blocked' => 'Closing refused: applicable rules unknown or not validated (:reasons). Nothing changed; only the preview of consequences is available.',
    'closing_reason' => ['reference_period_unknown' => 'reference period not validated', 'reference_period_not_calendar_year' => 'reference period differs from the calendar year', 'carry_over_rule_unknown' => 'carry-over / expiry rule not validated', 'expiry_requires_employer_information' => 'expiry requires a prior employer information that is not tracked'],
    'accrual_not_over' => 'Accrual refused for :period: a running or future month is not acquired yet (last month that can be acquired: :last). It is shown as « being acquired ».',
    'accrual_gap' => 'Accrual refused for :period: months are acquired in order, the next one is :next.',
    'not_salaried' => 'This absence type (leave acquired monthly) is for employees only; status: :status.',
    // ADR-922
    'above_convention' => "This leave exceeds your agreement's entitlement: :days day(s) (:reference). Use another absence type for the rest.",
    'convention_seniority' => "The seniority your agreement requires for this leave is not reached (:reference).",
    'paid_leave_only' => 'Only a paid-leave type has a legal counting basis.',
    'paid_leave_rule_not_validated' => 'The legal paid-leave rule is pending validation: following it would accrue no day. Keep your current right, or set your own yearly right.',
    'paid_leave_own_below_rule' => 'Your yearly right is below the applicable rule: follow the rule, or set a right at least equal.',
    'paid_leave_conversion_required' => 'Changing the basis converts your employees\' balances: confirm the conversion so that no right is lost.',
    'paid_leave_current_more_favourable' => 'Your current right (:current days a year) is more favourable than the rule (:legal): keep it as your own right (« Our yearly right »).',
    'rounding_blocked' => 'Legal rounding refused: :reasons.',
    'regularisation' => [
        'preview_changed' => 'The preview is no longer up to date (contracts, rules or accruals changed since): nothing was credited, review the new preview.',
        'handed_to_hr' => 'Month :period is handed to the HR regularisation (Leave › Balances): the monthly accrual does not credit it.',
        'unknown' => 'This month is not to be regularised.',
        'period_closed' => 'This leave period is already closed: the month can no longer be credited, only acknowledged.',
    ],
    'self_no_active_contract' => 'You have no current contract: an absence request is not possible for now. Contact your HR department.',
    'takeover' => [
        'nothing_pending' => 'No rights take-over is pending for this employee.',
        'unknown_type' => 'This leave type is not acquired monthly: it is not part of a take-over.',
    ],
];
