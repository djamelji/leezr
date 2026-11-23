<?php

namespace App\Modules\Integrations\Universal;

/**
 * ADR-871 — integration providers (Platform catalogue, code registry). Only the universal connector and the generic
 * payroll provider (file-based, no vendor API) are AVAILABLE. Named vendors are listed with their real state: a
 * dedicated module needs a partner agreement and API access that Leezr does not have — never presented as connected.
 */
final class ProviderCatalog
{
    public const PROVIDERS = [
        'universal' => ['name' => 'Connecteur universel', 'status' => 'available', 'modes' => ['csv_import', 'csv_export', 'webhooks_in', 'webhooks_out'], 'note' => null],
        'generic_payroll' => ['name' => 'Prestataire de paie (fichier)', 'status' => 'available', 'modes' => ['payroll_variables_export', 'payslip_return_via_import'], 'note' => 'Fichier de variables + retour des bulletins par l\'import existant (M5).'],
        'adp' => ['name' => 'ADP', 'status' => 'partner_access_required', 'modes' => [], 'note' => 'Accès partenaire et API non obtenus : utiliser le prestataire de paie (fichier).'],
        'silae' => ['name' => 'Silae', 'status' => 'partner_access_required', 'modes' => [], 'note' => 'Accès partenaire et API non obtenus : utiliser le prestataire de paie (fichier).'],
        'payfit' => ['name' => 'PayFit', 'status' => 'partner_access_required', 'modes' => [], 'note' => 'Accès partenaire et API non obtenus : utiliser le prestataire de paie (fichier).'],
        'sftp' => ['name' => 'Dépôt SFTP', 'status' => 'not_delivered', 'modes' => [], 'note' => 'Transport SFTP non livré (clé SSH par connexion et empreinte d\'hôte à concevoir).'],
    ];

    public static function available(string $key): bool
    {
        return (self::PROVIDERS[$key]['status'] ?? null) === 'available';
    }
}
