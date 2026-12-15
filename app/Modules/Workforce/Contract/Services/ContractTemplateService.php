<?php

namespace App\Modules\Workforce\Contract\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Documents\DocumentTemplate;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * W-CONTRACT-1 (ADR-647) — gestion des MODÈLES de contrat (réutilise DocumentTemplate subject_type
 * 'contract'). Les attributs contractuels (type, market, jobdomain, statut de validation juridique,
 * état, défaut) vivent dans `metadata` — AUCUNE modification du schéma Core partagé.
 *
 * Invariants : les modèles Platform restent inchangés quand une Company personnalise (travail sur
 * COPIE) ; un modèle PUBLIÉ est IMMUABLE (toute modification = nouvelle version) ; les documents déjà
 * générés ne sont jamais altérés. Les contraintes juridiques impératives sont portées par le Market
 * (champ `legal_status`), non effacées par une personnalisation Company. Jamais de `FR`/`CDI` en dur.
 */
class ContractTemplateService
{
    public const SUBJECT = 'contract';
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_ARCHIVED = 'archived';

    /** État contractuel stocké dans metadata, avec valeurs par défaut sûres. */
    public static function attrs(DocumentTemplate $t): array
    {
        $m = $t->metadata ?? [];

        return [
            'contract_type' => $m['contract_type'] ?? null,
            'market_key' => $m['market_key'] ?? null,
            'jobdomain_key' => $m['jobdomain_key'] ?? null,
            'legal_status' => $m['legal_status'] ?? 'example_unvalidated',
            'status' => $m['status'] ?? ($t->is_active ? self::STATUS_PUBLISHED : self::STATUS_DRAFT),
            'is_default' => (bool) ($m['is_default'] ?? false),
            'effective_date' => $m['effective_date'] ?? null,
            'jurisdiction' => $m['jurisdiction'] ?? null,
            // ADR-934 — the smart contract of a job function : the functions it serves, the contract types its conditional
            // clauses cover, and what each type requires before the document is final
            'function_keys' => array_values((array) ($m['function_keys'] ?? [])),
            // MF-5 — a COMMON template (no trade) explicitly associated with trade roles : « trade:function » entries
            'serves' => array_values((array) ($m['serves'] ?? [])),
            'contract_types' => array_values((array) ($m['contract_types'] ?? (isset($m['contract_type']) ? [$m['contract_type']] : []))),
            'requires' => (array) ($m['requires'] ?? []),
        ];
    }

    /**
     * Modèles de contrat DISPONIBLES pour la Company : catalogue Platform applicable (market/jobdomain
     * compatibles) + modèles propres de la Company. Les incompatibles ne sont jamais proposés.
     *
     * @param array<string,mixed> $filters contract_type
     */
    public static function available(Company $company, array $filters = []): array
    {
        $templates = DocumentTemplate::query()
            ->where('subject_type', self::SUBJECT)
            ->where(function ($q) use ($company) {
                $q->whereNull('company_id')->orWhere('company_id', $company->id);
            })
            ->orderBy('name')->get();

        $market = $company->market_key;
        $jobdomain = $company->jobdomain_key;

        return $templates->filter(function (DocumentTemplate $t) use ($company, $market, $jobdomain, $filters) {
            $a = self::attrs($t);
            // Company : tous ses modèles (y compris brouillons, pour l'édition).
            if ($t->company_id === $company->id) {
                return empty($filters['contract_type']) || $a['contract_type'] === $filters['contract_type'];
            }
            // Platform : uniquement applicables au Market (ou générique) + jobdomain (ou générique) + publiés.
            if ($a['market_key'] !== null && $a['market_key'] !== $market) {
                return false;
            }
            if ($a['jobdomain_key'] !== null && $a['jobdomain_key'] !== $jobdomain) {
                return false;
            }
            if (! $t->is_active) {
                return false;
            }

            return empty($filters['contract_type']) || $a['contract_type'] === $filters['contract_type'];
        })->map(fn (DocumentTemplate $t) => self::present($t))->values()->all();
    }

    public static function present(DocumentTemplate $t): array
    {
        $a = self::attrs($t);

        return [
            'id' => $t->id,
            'code' => $t->code,
            'name' => $t->name,
            'version' => $t->version,
            'source' => $t->company_id ? 'company' : 'platform',
            'subject_type' => $t->subject_type,
            'contract_type' => $a['contract_type'],
            'market_key' => $a['market_key'],
            'jobdomain_key' => $a['jobdomain_key'],
            'legal_status' => $a['legal_status'],
            'status' => $a['status'],
            'is_default' => $a['is_default'],
            'is_active' => (bool) $t->is_active,
            'platform_template_id' => $t->platform_template_id,
            'effective_date' => $a['effective_date'],
            'jurisdiction' => $a['jurisdiction'],
            'function_keys' => $a['function_keys'], 'serves' => $a['serves'], 'contract_types' => $a['contract_types'], 'requires' => $a['requires'], // ADR-934 ; MF-5 serves
            'legal_review' => ($t->metadata ?? [])['legal_review'] ?? null, // ADR-934.2
            'updated_at' => $t->updated_at?->toIso8601String(),
        ];
    }

    /** Copie un modèle Platform vers la Company (brouillon, version 1). Le Platform reste intact. */
    public static function duplicateFromPlatform(Company $company, int $platformTemplateId, int $actorId): DocumentTemplate
    {
        $platform = DocumentTemplate::whereNull('company_id')->where('subject_type', self::SUBJECT)->findOrFail($platformTemplateId);
        $attrs = self::attrs($platform);

        $copy = DocumentTemplate::create([
            'company_id' => $company->id,
            'platform_template_id' => $platform->id,
            'code' => $platform->code,
            'name' => $platform->name.' (copie)',
            'description' => $platform->description,
            'subject_type' => self::SUBJECT,
            'body_html' => $platform->body_html,
            'header_html' => $platform->header_html,
            'footer_html' => $platform->footer_html,
            'variables_schema' => $platform->variables_schema ?? [],
            'version' => self::nextVersion($company->id, $platform->code),
            'is_system' => false,
            'is_active' => false, // brouillon → non résolvable tant que non publié
            'metadata' => array_merge($attrs, ['status' => self::STATUS_DRAFT, 'is_default' => false, 'origin_platform_id' => $platform->id]),
        ]);

        self::audit($company->id, $actorId, 'contract_template.duplicated', $copy->id, "Modèle « {$platform->name} » dupliqué");

        return $copy;
    }

    /** Nouvelle version éditable (brouillon) d'un modèle Company publié — l'original reste immuable. */
    public static function createVersion(Company $company, int $templateId, int $actorId): DocumentTemplate
    {
        $src = self::ownTemplate($company, $templateId);
        $attrs = self::attrs($src);

        $copy = DocumentTemplate::create([
            'company_id' => $company->id,
            'platform_template_id' => $src->platform_template_id,
            'code' => $src->code,
            'name' => $src->name,
            'description' => $src->description,
            'subject_type' => self::SUBJECT,
            'body_html' => $src->body_html,
            'header_html' => $src->header_html,
            'footer_html' => $src->footer_html,
            'variables_schema' => $src->variables_schema ?? [],
            'version' => self::nextVersion($company->id, $src->code),
            'is_system' => false,
            'is_active' => false,
            'metadata' => array_merge($attrs, ['status' => self::STATUS_DRAFT, 'is_default' => false]),
        ]);

        self::audit($company->id, $actorId, 'contract_template.versioned', $copy->id, "Nouvelle version du modèle « {$src->name} »");

        return $copy;
    }

    /** Édite un BROUILLON Company (nom, contenu, type). Un modèle publié est immuable → 422. */
    public static function update(Company $company, int $templateId, array $data, int $actorId): DocumentTemplate
    {
        $t = self::ownTemplate($company, $templateId);
        if (self::attrs($t)['status'] === self::STATUS_PUBLISHED) {
            throw new \DomainException('Un modèle publié est immuable. Créez une nouvelle version pour le modifier.');
        }

        $clean = collect($data)->only(['name', 'description', 'body_html', 'header_html', 'footer_html'])->toArray();
        // W-CONTRACT-2 : sanitation SERVEUR du contenu WYSIWYG (défense en profondeur).
        foreach (['body_html', 'header_html', 'footer_html'] as $f) {
            if (isset($clean[$f])) {
                $clean[$f] = \App\Core\Documents\Services\HtmlSanitizer::sanitize($clean[$f]);
            }
        }
        $t->fill($clean);
        if (isset($data['contract_type']) || isset($data['legal_status'])) {
            $t->metadata = array_merge($t->metadata ?? [], array_filter([
                'contract_type' => $data['contract_type'] ?? null,
                'legal_status' => $data['legal_status'] ?? null,
            ], fn ($v) => $v !== null));
        }
        $t->save();

        self::audit($company->id, $actorId, 'contract_template.updated', $t->id, "Modèle « {$t->name} » modifié (brouillon)");

        return $t;
    }

    /** Publie un brouillon (immuable ensuite) + archive les versions publiées antérieures du même code. */
    public static function publish(Company $company, int $templateId, int $actorId): DocumentTemplate
    {
        $t = self::ownTemplate($company, $templateId);

        return DB::transaction(function () use ($company, $t, $actorId) {
            DocumentTemplate::where('company_id', $company->id)->where('subject_type', self::SUBJECT)
                ->where('code', $t->code)->where('id', '!=', $t->id)->where('is_active', true)
                ->get()->each(function ($old) {
                    $old->metadata = array_merge($old->metadata ?? [], ['status' => self::STATUS_ARCHIVED]);
                    $old->is_active = false;
                    $old->save();
                });

            $t->is_active = true;
            $t->metadata = array_merge($t->metadata ?? [], ['status' => self::STATUS_PUBLISHED]);
            $t->save();

            self::audit($company->id, $actorId, 'contract_template.published', $t->id, "Modèle « {$t->name} » v{$t->version} publié");

            return $t;
        });
    }

    /** Définit un modèle Company PUBLIÉ comme défaut pour son type de contrat (un seul par type). */
    public static function setDefault(Company $company, int $templateId, int $actorId): DocumentTemplate
    {
        $t = self::ownTemplate($company, $templateId);
        if (self::attrs($t)['status'] !== self::STATUS_PUBLISHED) {
            throw new \DomainException('Seul un modèle publié peut être défini par défaut.');
        }
        $contractType = self::attrs($t)['contract_type'];

        return DB::transaction(function () use ($company, $t, $contractType, $actorId) {
            // Retire le défaut des autres modèles Company du même type de contrat.
            DocumentTemplate::where('company_id', $company->id)->where('subject_type', self::SUBJECT)
                ->where('id', '!=', $t->id)->get()
                ->each(function ($other) use ($contractType) {
                    if ((self::attrs($other)['contract_type'] ?? null) === $contractType && self::attrs($other)['is_default']) {
                        $other->metadata = array_merge($other->metadata ?? [], ['is_default' => false]);
                        $other->save();
                    }
                });

            $t->metadata = array_merge($t->metadata ?? [], ['is_default' => true]);
            $t->save();
            self::audit($company->id, $actorId, 'contract_template.set_default', $t->id, "Modèle « {$t->name} » défini par défaut ({$contractType})");

            return $t;
        });
    }

    public static function archive(Company $company, int $templateId, int $actorId): DocumentTemplate
    {
        $t = self::ownTemplate($company, $templateId);
        $t->is_active = false;
        $t->metadata = array_merge($t->metadata ?? [], ['status' => self::STATUS_ARCHIVED]);
        $t->save();
        self::audit($company->id, $actorId, 'contract_template.archived', $t->id, "Modèle « {$t->name} » archivé");

        return $t;
    }

    // ══ Administration PLATFORM (catalogue) — W-CONTRACT-3B ══════════════════════════════════════
    public const LEGAL_STATUSES = ['example_unvalidated', 'in_review', 'validated', 'obsolete'];

    /** @param array<string,mixed> $filters market_key/jobdomain_key/contract_type/status */
    public static function platformList(array $filters = []): array
    {
        return DocumentTemplate::whereNull('company_id')->where('subject_type', self::SUBJECT)
            ->orderBy('name')->get()
            ->filter(function (DocumentTemplate $t) use ($filters) {
                $a = self::attrs($t);
                foreach (['market_key', 'jobdomain_key', 'contract_type'] as $f) {
                    if (! empty($filters[$f]) && $a[$f] !== $filters[$f]) {
                        return false;
                    }
                }

                return empty($filters['status']) || $a['status'] === $filters['status'];
            })->map(fn ($t) => self::present($t))->values()->all();
    }

    public static function platformCreate(array $data, int $actorId): DocumentTemplate
    {
        $t = DocumentTemplate::create([
            'company_id' => null, 'platform_template_id' => null,
            'code' => $data['code'] ?? ('contract_'.\Illuminate\Support\Str::slug($data['name'] ?? 'tpl', '_').'_'.substr(uniqid(), -4)),
            'name' => $data['name'] ?? 'Nouveau modèle', 'description' => $data['description'] ?? null,
            'subject_type' => self::SUBJECT,
            'body_html' => \App\Core\Documents\Services\HtmlSanitizer::sanitize($data['body_html'] ?? '<h1>Contrat</h1>'),
            'header_html' => \App\Core\Documents\Services\HtmlSanitizer::sanitize($data['header_html'] ?? ''),
            'footer_html' => \App\Core\Documents\Services\HtmlSanitizer::sanitize($data['footer_html'] ?? ''),
            'variables_schema' => [], 'version' => 1, 'is_system' => true, 'is_active' => false,
            'metadata' => [
                'contract_type' => $data['contract_type'] ?? null,
                'market_key' => $data['market_key'] ?? null,
                'jobdomain_key' => $data['jobdomain_key'] ?? null,
                'legal_status' => 'example_unvalidated', // JAMAIS « validé » automatiquement
                'status' => self::STATUS_DRAFT, 'is_default' => false,
                'effective_date' => $data['effective_date'] ?? null, 'jurisdiction' => $data['jurisdiction'] ?? null,
                'function_keys' => array_values((array) ($data['function_keys'] ?? [])), 'contract_types' => array_values((array) ($data['contract_types'] ?? [])), // ADR-934
                'requires' => (array) ($data['requires'] ?? []),
            ],
        ]);
        self::auditPlatform($actorId, 'platform_contract_template.created', $t->id, "Modèle Platform « {$t->name} » créé");

        return $t;
    }

    public static function platformUpdate(int $id, array $data, int $actorId): DocumentTemplate
    {
        $t = self::platformTemplate($id);
        if (self::attrs($t)['status'] === self::STATUS_PUBLISHED) {
            throw new \DomainException('Un modèle Platform publié est immuable. Créez une nouvelle version.');
        }
        $clean = collect($data)->only(['name', 'description'])->toArray();
        foreach (['body_html', 'header_html', 'footer_html'] as $f) {
            if (isset($data[$f])) {
                $t->$f = \App\Core\Documents\Services\HtmlSanitizer::sanitize($data[$f]);
            }
        }
        $t->fill($clean);
        $meta = $t->metadata ?? [];
        // ADR-934.2 — a validation is bound to the reviewed content : a changed text needs a new review
        if (($t->isDirty(['body_html', 'header_html', 'footer_html'])) && in_array($meta['legal_status'] ?? null, ['in_review', 'validated'], true)) {
            $meta['legal_status'] = 'example_unvalidated';
        }
        foreach (['contract_type', 'market_key', 'jobdomain_key', 'effective_date', 'jurisdiction', 'function_keys', 'contract_types', 'requires'] as $m) { // ADR-934
            if (array_key_exists($m, $data)) {
                $meta[$m] = $data[$m];
            }
        }
        $t->metadata = $meta;
        $t->save();
        self::auditPlatform($actorId, 'platform_contract_template.updated', $t->id, "Modèle Platform « {$t->name} » modifié");

        return $t;
    }

    public static function platformVersion(int $id, int $actorId): DocumentTemplate
    {
        $src = self::platformTemplate($id);
        $copy = $src->replicate();
        $copy->is_active = false;
        $copy->version = (int) DocumentTemplate::whereNull('company_id')->where('code', $src->code)->max('version') + 1;
        $copy->metadata = array_merge($src->metadata ?? [], self::attrs($src), ['status' => self::STATUS_DRAFT, 'is_default' => false, 'legal_status' => 'example_unvalidated', 'legal_review' => null]); // ADR-934.2 : a new version is reviewed again
        $copy->save();
        self::auditPlatform($actorId, 'platform_contract_template.versioned', $copy->id, "Nouvelle version Platform de « {$src->name} »");

        return $copy;
    }

    /**
     * MF-5 — a Platform template DUPLICATED into a new model (new code, version 1, draft, legal review again) : the text,
     * header, footer, contract types and requirements are kept ; the associations are NOT (the copy serves nothing until
     * it is associated). `$jobdomainKey` makes the copy that trade's own model ; null keeps the source's scope.
     */
    public static function platformDuplicate(int $id, ?string $jobdomainKey, int $actorId): DocumentTemplate
    {
        $src = self::platformTemplate($id);
        $a = self::attrs($src);
        $copy = $src->replicate();
        $copy->name = __('Copy of :name', ['name' => $src->name]);
        $copy->code = 'contract_'.\Illuminate\Support\Str::slug($src->name, '_').'_'.substr(uniqid(), -4);
        $copy->version = 1;
        $copy->is_active = false;
        $copy->metadata = array_merge($src->metadata ?? [], $a, [
            'status' => self::STATUS_DRAFT, 'is_default' => false, 'legal_status' => 'example_unvalidated', 'legal_review' => null,
            'jobdomain_key' => $jobdomainKey ?? $a['jobdomain_key'], 'function_keys' => [], 'serves' => [],
            'duplicated_from' => $src->code ?? $src->id,
        ]);
        $copy->save();
        self::auditPlatform($actorId, 'platform_contract_template.duplicated', $copy->id, "Modèle Platform « {$src->name} » dupliqué");

        return $copy;
    }

    public static function platformPublish(int $id, int $actorId): DocumentTemplate
    {
        $t = self::platformTemplate($id);
        // ADR-934.2 — the smart contract of a job function is published only once legally VALIDATED by a reviewer
        if (self::attrs($t)['function_keys'] !== [] && self::attrs($t)['legal_status'] !== 'validated') {
            throw new \DomainException('Ce contrat type doit être validé juridiquement avant sa publication.');
        }

        return DB::transaction(function () use ($t, $actorId) {
            DocumentTemplate::whereNull('company_id')->where('subject_type', self::SUBJECT)
                ->where('code', $t->code)->where('id', '!=', $t->id)->where('is_active', true)
                ->get()->each(fn ($o) => tap($o, fn ($x) => $x->update(['is_active' => false, 'metadata' => array_merge($x->metadata ?? [], ['status' => self::STATUS_ARCHIVED])])));
            // Publication TECHNIQUE : ne touche PAS legal_status (publication ≠ validation juridique).
            $t->update(['is_active' => true, 'metadata' => array_merge($t->metadata ?? [], ['status' => self::STATUS_PUBLISHED])]);
            self::auditPlatform($actorId, 'platform_contract_template.published', $t->id, "Modèle Platform « {$t->name} » publié (publication technique ≠ validation juridique)");

            return $t;
        });
    }

    public static function platformArchive(int $id, int $actorId): DocumentTemplate
    {
        $t = self::platformTemplate($id);
        $t->update(['is_active' => false, 'metadata' => array_merge($t->metadata ?? [], ['status' => self::STATUS_ARCHIVED])]);
        self::auditPlatform($actorId, 'platform_contract_template.archived', $t->id, "Modèle Platform archivé");

        return $t;
    }

    /** Validation JURIDIQUE — décision distincte de la publication technique. */
    public static function platformSetLegalStatus(int $id, string $legalStatus, int $actorId): DocumentTemplate
    {
        if (! in_array($legalStatus, self::LEGAL_STATUSES, true)) {
            throw new \DomainException("Statut juridique invalide : {$legalStatus}");
        }
        if ($legalStatus === 'validated') { // ADR-934.2 : only a designated legal reviewer validates (legal review)
            throw new \DomainException('La validation juridique est une décision du relecteur habilité (relecture juridique).');
        }
        $t = self::platformTemplate($id);
        $t->update(['metadata' => array_merge($t->metadata ?? [], ['legal_status' => $legalStatus])]);
        self::auditPlatform($actorId, 'platform_contract_template.legal_status', $t->id, "Statut juridique du modèle « {$t->name} » → {$legalStatus}");

        return $t;
    }

    /**
     * ADR-934.2 — the legal review of a Platform contract template submitted for review : a designated reviewer validates
     * (note + attestation that the text was read) or asks for changes ; recorded on the template and in the audit trail.
     */
    public static function platformLegalReview(int $id, \App\Platform\Models\PlatformUser $user, array $data): DocumentTemplate
    {
        abort_unless(\App\Modules\Platform\Markets\Rules\RuleLegalReviewService::canReview($user), 403, __('market_rules.legal_reviewer_required'));
        $t = self::platformTemplate($id);
        if (self::attrs($t)['legal_status'] !== 'in_review') {
            throw new \DomainException('Ce modèle n\'est pas soumis en relecture.');
        }
        $validated = $data['decision'] === 'validated';
        $t->update(['metadata' => array_merge($t->metadata ?? [], ['legal_status' => $validated ? 'validated' : 'example_unvalidated',
            'legal_review' => ['decision' => $data['decision'], 'note' => $data['note'], 'by' => $user->id, 'by_name' => trim($user->first_name.' '.$user->last_name),
                'at' => now()->toIso8601String(), 'source_checked' => (bool) ($data['source_checked'] ?? false), 'version' => $t->version]])]);
        self::auditPlatform($user->id, 'platform_contract_template.legal_review', $t->id, "Relecture juridique du modèle « {$t->name} » : {$data['decision']}");

        return $t;
    }

    private static function platformTemplate(int $id): DocumentTemplate
    {
        return DocumentTemplate::whereNull('company_id')->where('subject_type', self::SUBJECT)->findOrFail($id);
    }

    private static function auditPlatform(int $actorId, string $action, int $id, string $desc): void
    {
        app(AuditLogger::class)->logPlatform(
            action: $action, targetType: 'contract_template', targetId: (string) $id,
            options: ['metadata' => ['category' => 'platform.contract', 'actor_id' => $actorId, 'description' => $desc]],
        );
    }

    private static function ownTemplate(Company $company, int $templateId): DocumentTemplate
    {
        return DocumentTemplate::where('company_id', $company->id)->where('subject_type', self::SUBJECT)->findOrFail($templateId);
    }

    private static function nextVersion(int $companyId, string $code): int
    {
        return (int) DocumentTemplate::where('company_id', $companyId)->where('code', $code)->max('version') + 1;
    }

    private static function audit(int $companyId, int $actorId, string $action, int $id, string $desc): void
    {
        app(AuditLogger::class)->logCompany(
            companyId: $companyId, action: $action, targetType: 'contract_template', targetId: (string) $id,
            options: ['metadata' => ['category' => 'workforce.contract', 'actor_id' => $actorId, 'description' => $desc]],
        );
    }
}
