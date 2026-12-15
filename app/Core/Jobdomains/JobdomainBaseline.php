<?php

namespace App\Core\Jobdomains;

/**
 * MF-4 (R-023, U-29) — the universal start of a trade created in Platform : proposal-free but complete, so its first
 * company is usable at once. Defined ONCE here, with no sector value :
 *   - default_fields : the legal identity and billing fields (CORE_BILLING_FIELDS — injected by Core, never by the
 *     trade), the company's address and phone, the universal person fields (identity, contact, HR) ; personal and
 *     payroll identifiers are offered (`recommended`), never activated d'office ;
 *   - default_documents : the identity document, offered (ADR-820 : a trade's document is a library item, never an
 *     obligation at creation) — no sector qualification ;
 *   - default_roles : the owner and a manager access profile, universal permission bundles only (no sector module).
 * Sector proposals (functions, documents, populations, act presets) come later from Platform, never from here.
 */
final class JobdomainBaseline
{
    private const PERSON_FIELDS = [
        ['code' => 'job_title', 'required' => true, 'visible' => true, 'order' => 0, 'group' => 'identity', 'scope' => 'company_user'],
        ['code' => 'birth_date', 'visible' => true, 'order' => 1, 'group' => 'identity', 'scope' => 'company_user'],
        ['code' => 'nationality', 'visible' => true, 'order' => 2, 'group' => 'identity', 'scope' => 'company_user'],
        ['code' => 'phone', 'required' => true, 'visible' => true, 'order' => 10, 'group' => 'contact', 'scope' => 'company_user'],
        ['code' => 'address', 'visible' => true, 'order' => 11, 'group' => 'contact', 'scope' => 'company_user'],
        ['code' => 'emergency_contact_name', 'visible' => true, 'order' => 12, 'group' => 'contact', 'scope' => 'company_user'],
        ['code' => 'emergency_contact_phone', 'visible' => true, 'order' => 13, 'group' => 'contact', 'scope' => 'company_user'],
        ['code' => 'hire_date', 'visible' => true, 'order' => 20, 'group' => 'hr', 'scope' => 'company_user'],
        ['code' => 'contract_type', 'visible' => true, 'order' => 21, 'group' => 'hr', 'scope' => 'company_user'],
        ['code' => 'employee_status', 'visible' => true, 'order' => 22, 'group' => 'hr', 'scope' => 'company_user'],
        ['code' => 'social_security_number', 'visible' => true, 'order' => 23, 'group' => 'hr', 'scope' => 'company_user'],
        ['code' => 'iban', 'visible' => true, 'order' => 24, 'group' => 'hr', 'scope' => 'company_user'],
    ];

    private const UNIVERSAL_BUNDLES = [
        'theme.full',
        'members.team_access', 'members.team_management', 'members.sensitive_data',
        'settings.company_info', 'settings.company_management',
        'documents.access', 'documents.management',
        'roles.governance',
        'jobdomain.info', 'jobdomain.management',
        'billing.management',
        'support.access',
    ];

    /** @return array{default_fields: list<array>, default_documents: list<array>, default_roles: array<string, array>} */
    public static function definition(): array
    {
        $docConfig = [['code' => 'id_card', 'visible' => true, 'order' => 0]];

        return [
            'default_fields' => array_merge(JobdomainRegistry::CORE_BILLING_FIELDS, [
                ['code' => 'company_address', 'order' => 100],
                ['code' => 'company_complement', 'order' => 101],
                ['code' => 'company_city', 'order' => 102],
                ['code' => 'company_postal_code', 'order' => 103],
                ['code' => 'company_region', 'order' => 104],
                ['code' => 'company_phone', 'order' => 110],
                ['code' => 'job_title', 'order' => 10],
                ['code' => 'birth_date', 'order' => 20],
                ['code' => 'nationality', 'order' => 30, 'recommended' => true],
                ['code' => 'phone', 'order' => 40],
                ['code' => 'address', 'order' => 50],
                ['code' => 'emergency_contact_name', 'order' => 60],
                ['code' => 'emergency_contact_phone', 'order' => 70],
                ['code' => 'hire_date', 'order' => 80],
                ['code' => 'contract_type', 'order' => 90],
                ['code' => 'employee_status', 'order' => 100, 'recommended' => true],
                ['code' => 'social_security_number', 'order' => 110, 'recommended' => true],
                ['code' => 'iban', 'order' => 120, 'recommended' => true],
            ]),
            'default_documents' => [['code' => 'id_card', 'order' => 0, 'required' => false]],
            'default_roles' => [
                'owner' => ['name' => 'Propriétaire', 'archetype' => 'management', 'is_administrative' => true,
                    'bundles' => array_merge(self::UNIVERSAL_BUNDLES, ['audit.viewer', 'modules.management', 'documentation.access']),
                    'fields' => self::PERSON_FIELDS, 'doc_config' => $docConfig],
                'manager' => ['name' => 'Responsable', 'archetype' => 'management', 'is_administrative' => true,
                    'bundles' => self::UNIVERSAL_BUNDLES, 'fields' => self::PERSON_FIELDS, 'doc_config' => $docConfig],
            ],
        ];
    }
}
