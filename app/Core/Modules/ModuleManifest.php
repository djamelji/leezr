<?php

namespace App\Core\Modules;

/**
 * Immutable value object representing a module's full definition.
 *
 * Replaces the raw associative arrays previously returned by ModuleRegistry.
 * All consumers access typed properties instead of fragile array keys.
 *
 * scope: 'admin' (platform admin portal) | 'company' (tenant portal).
 * surface: 'structure' (governance UI) | 'operations' (business UI).
 *
 * commercialStatus (ADR-732, P0-A) — DÉCLARATION maintenable de l'état produit, source de vérité
 * de la commercialisation (indépendante du prix en base). Valeurs :
 *   'available'    — fonctionnalité livrée, commercialisable ;
 *   'beta'         — livrée en bêta ; NON vendue sans politique explicite (jamais achetable par défaut) ;
 *   'preview'      — « En préparation », déclarée mais non livrée → JAMAIS proposable à l'achat ;
 *   'internal'     — outillage interne, hors commerce ;
 *   'demo'         — démonstration ;
 *   'deprecated'   — obsolète/legacy.
 * COM-FIX-01 (CF2) — FAIL-SAFE : un module Company de type addon SANS déclaration (null) n'est PAS commercialisable
 * (`ModuleCommercialPolicy::statusFor` le lit 'unqualified'). Seule une déclaration explicite 'available' ouvre la vente ;
 * les modules core / platform ne sont jamais un objet de vente (le statut ne s'y applique pas).
 * Un prix (`addon_pricing`) ne rend JAMAIS un module achetable : seule l'autorité serveur
 * `ModuleCommercialPolicy` (statut 'available' + règles) l'autorise.
 */
final class ModuleManifest
{
    /** R2.4 — closed list of functional domains (i18n `modules.domain.<key>`). */
    public const DOMAINS = ['hr', 'time', 'compliance', 'logistics', 'recruitment', 'finance'];

    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $description,
        public readonly string $surface,
        public readonly int $sortOrder,
        public readonly Capabilities $capabilities,
        public readonly array $permissions,
        public readonly array $bundles,
        public readonly string $scope,
        public readonly string $type = 'core',
        public readonly string $visibility = 'visible',
        public readonly array $requires = [],
        public readonly ?string $minPlan = null,
        public readonly ?array $compatibleJobdomains = null,
        public readonly string $iconType = 'tabler',
        public readonly string $iconRef = 'tabler-puzzle',
        public readonly ?string $settingsRoute = null,
        public readonly bool $hidden = false,
        public readonly array $marketplace = [],
        public readonly ?string $commercialStatus = null,
        // ADR-794 (L4) — contributions déclarées (champs, documents, exigences PROPOSÉES), validées par
        // ModuleContributionSchema. Une contribution n'impose jamais rien : elle est proposée puis adoptée.
        public readonly array $contributions = [],
        // ADR-803 — contrat OPTIONNEL de configuration guidée : ['steps' => ['access', ...], 'readiness' => Class].
        // Les capacités affichées sont les `bundles` du module (source unique des permissions) ; un bundle peut
        // préciser 'scope' => 'own' (ses propres données) et 'sensitive' => true. Sans contrat : parcours historique.
        public readonly array $setup = [],
        // ADR-820 — BESOINS DE DONNÉES fonctionnels du module (jamais un nom de champ imposé) : la société les
        // associe à SES champs (assistant), par identifiant stable. Forme validée par ModuleDataNeeds::NEED_KEYS :
        // ['key', 'label', 'hint', 'type' (string|number|date|boolean|select), 'population' => ['permission' => …],
        //  'unique' => bool, 'blocks' => opération qui en dépend (seule elle est bloquée si la valeur manque)].
        public readonly array $dataNeeds = [],
        // P1a (Data Extract Engine) — the module's data providers : class names implementing
        // App\Core\DataExtract\DataExtractProvider. A module that owns company data declares how it is recovered.
        public readonly array $dataExtract = [],
        // R2.4 (LEEZR ONE catalogue) — the FUNCTIONAL domain of an offer, one of self::DOMAINS (presentation only : facets and
        // identity colour ; never read by entitlements, billing or activation). Null for core / platform modules.
        public readonly ?string $domain = null,
    ) {}
}
