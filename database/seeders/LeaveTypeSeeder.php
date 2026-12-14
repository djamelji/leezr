<?php

namespace Database\Seeders;

use App\Core\Workforce\LeaveType;
use Illuminate\Database\Seeder;

class LeaveTypeSeeder extends Seeder
{
    public function run(): void
    {
        // Default: seed for all companies that don't have system leave types yet.
        // For targeted seeding, use seedForCompany() directly.
    }

    /**
     * Seed system leave types for a specific company.
     * Called during registration or manually via artisan tinker.
     */
    public static function seedForCompany(int $companyId, string $marketKey): void
    {
        $types = self::typesForMarket($marketKey);

        foreach ($types as $type) {
            $basis = $type['legal_basis'] ?? null;
            unset($type['legal_basis']);
            // ADR-962.69 (C1) — provisioning creates the MISSING reference types only : an existing type (customised,
            // archived, with an adopted entitlement or a confirmed policy) is never rewritten nor re-enabled, its balances
            // and ledger untouched. Adopting a newer reference is another, explicit operation.
            $created = LeaveType::withoutCompanyScope()->firstOrCreate(
                [
                    'company_id' => $companyId,
                    'code' => $type['code'],
                ],
                array_merge($type, [
                    'company_id' => $companyId,
                    'is_system' => true,
                    'market_key' => $marketKey,
                    'enabled' => true,
                ]),
            );
            // ADR-959.6 — the legal basis of the right, set at creation only (a re-activation never rewrites a decision) :
            // a monthly type that is NOT statutory (agreement, company policy) acquires nothing until the Company
            // configures it — never a right invented by a reference list
            if ($created->wasRecentlyCreated) { // ADR-962.70 : the exact origin, recorded at creation
                $created->forceFill(['metadata' => (array) ($created->metadata ?? []) + ['origin' => 'legacy_seed']])->save();
            }
            if ($created->wasRecentlyCreated && $basis) {
                $meta = (array) ($created->metadata ?? []) + ['legal_basis' => $basis];
                if ($basis !== 'statutory' && ($type['accrual_mode'] ?? null) === LeaveType::ACCRUAL_MONTHLY) {
                    $meta['acquisition'] = ['status' => 'to_configure'];
                }
                $created->forceFill(['metadata' => $meta])->save();
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    /** RC — whether the Market has its OWN reference list (FR today) ; a Market without one is not Workforce-ready. */
    public static function hasOwnTypes(string $marketKey): bool
    {
        return self::typesForMarket($marketKey) !== [];
    }

    public static function typesForMarket(string $marketKey): array // ADR-897 : read by Platform › Référentiels Workforce
    {
        return match ($marketKey) {
            'FR' => self::frenchTypes(),
            default => [], // CU (ADR-907) — no reference list for this Market : none (was : the French list, silently)
        };
    }

    /**
     * French market system leave types.
     *
     * All day amounts are in hundredths (1 day = 100).
     * Code du travail references:
     *   - Congés payés: L3141-3 (25 jours ouvrés / an)
     *   - RTT: no statutory figure — set by the applicable agreement / working-time organisation (M-D.1 : the Company's)
     *   - Congé maladie: L1226-1
     *   - Congé maternité: L1225-17 (16 semaines minimum)
     *   - Congé paternité: L1225-35 (25 jours calendaires)
     *   - Congé sans solde: jurisprudence / convention collective
     *
     * @return array<int, array<string, mixed>>
     */
    private static function frenchTypes(): array
    {
        return [
            [
                'code' => 'annual_leave',
                'legal_basis' => 'statutory',
                'name' => 'Congés payés',
                'description' => '25 jours ouvrés par an (Code du travail L3141-3)',
                'accrual_mode' => LeaveType::ACCRUAL_MONTHLY,
                'annual_entitlement_hundredths' => 2500,
                'max_balance_hundredths' => 3000,
                'carry_over_hundredths' => 500,
                'carry_over_deadline_month' => 3,
                'requires_approval' => true,
                'is_paid' => true,
                'sort_order' => 10,
            ],
            [
                'code' => 'rtt',
                'legal_basis' => 'collective_agreement',
                'name' => 'RTT',
                'description' => 'Réduction du temps de travail — selon l’accord ou l’organisation du temps de travail applicable : le nombre de jours est celui de votre accord, à renseigner',
                'accrual_mode' => LeaveType::ACCRUAL_MONTHLY,
                'annual_entitlement_hundredths' => 0, // M-D.1 : no figure proposed — the Company states its agreement's
                'max_balance_hundredths' => null,
                'carry_over_hundredths' => 0,
                'carry_over_deadline_month' => null,
                'requires_approval' => true,
                'is_paid' => true,
                'sort_order' => 20,
            ],
            [
                'code' => 'sick_leave',
                'legal_basis' => 'statutory',
                'name' => 'Congé maladie',
                'description' => 'Arrêt maladie avec justificatif médical',
                'accrual_mode' => LeaveType::ACCRUAL_NONE,
                'annual_entitlement_hundredths' => 0,
                'max_balance_hundredths' => null,
                'carry_over_hundredths' => 0,
                'carry_over_deadline_month' => null,
                'requires_approval' => true,
                'is_paid' => true,
                'sort_order' => 30,
            ],
            [
                'code' => 'maternity',
                'legal_basis' => 'statutory',
                'name' => 'Congé maternité',
                'description' => 'Congé maternité légal (16 semaines minimum)',
                'accrual_mode' => LeaveType::ACCRUAL_NONE,
                'annual_entitlement_hundredths' => 0,
                'max_balance_hundredths' => null,
                'carry_over_hundredths' => 0,
                'carry_over_deadline_month' => null,
                'requires_approval' => true,
                'is_paid' => true,
                'sort_order' => 40,
            ],
            [
                'code' => 'paternity',
                'legal_basis' => 'statutory',
                'name' => 'Congé paternité',
                'description' => 'Congé paternité (25 jours calendaires)',
                'accrual_mode' => LeaveType::ACCRUAL_NONE,
                'annual_entitlement_hundredths' => 0,
                'max_balance_hundredths' => null,
                'carry_over_hundredths' => 0,
                'carry_over_deadline_month' => null,
                'requires_approval' => true,
                'is_paid' => true,
                'sort_order' => 50,
            ],
            [
                'code' => 'unpaid',
                'legal_basis' => 'company_policy',
                'name' => 'Congé sans solde',
                'description' => 'Congé non rémunéré, soumis à approbation',
                'accrual_mode' => LeaveType::ACCRUAL_NONE,
                'annual_entitlement_hundredths' => 0,
                'max_balance_hundredths' => null,
                'carry_over_hundredths' => 0,
                'carry_over_deadline_month' => null,
                'requires_approval' => true,
                'is_paid' => false,
                'sort_order' => 60,
            ],
        ];
    }
}
