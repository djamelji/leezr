<?php

/*
 * P3-b — the business ACTIVITY of each module : the records that prove it was really used by a company (a period, a
 * request, a shift, a case… — never a setting, a type or a template, which can be initialised automatically). A deactivated
 * module with such records retained is « archived » (its history kept, consultable where its routes declare
 * module.history, extractable through Data Extract) ; without any, « never used ». Not declared = never archived : closed by
 * default. Every table here is a tenant table that Data Extract exports (P3bModuleHistoryTest keeps it so).
 */
return [
    'activity' => [
        'workforce_payroll' => ['workforce_payroll_runs', 'workforce_dsn_declarations'],
        'workforce_leave' => ['workforce_leave_requests', 'workforce_leave_ledger_entries'],
        'workforce_planning' => ['workforce_shifts', 'workforce_scheduled_activities', 'workforce_shift_swaps'],
        'workforce_contract' => ['workforce_contract_amendments'],
        'workforce_signature' => ['workforce_signature_requests'],
        'workforce_documents' => ['generated_documents', 'document_requests'],
        'workforce_discipline' => ['workforce_discipline_facts', 'workforce_discipline_cases'],
        'workforce_incidents' => ['workforce_work_incidents'],
        'workforce_referral' => ['workforce_referrals'],
        'logistics_shipments' => ['shipments'],
    ],
];
