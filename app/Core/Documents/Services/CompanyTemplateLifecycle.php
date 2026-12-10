<?php

namespace App\Core\Documents\Services;

use App\Core\Documents\DocumentTemplate;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-962.85 (D7) — the company customisation of a document template, generic (no business notion) : a draft copy of the
 * reference or of an earlier version, edited (sanitised HTML, closed list of variables given by the owning family),
 * previewed, published (immutable ; the previous company version archived), restored to the reference (company
 * versions archived : the resolver falls back on the platform template). The platform template is never modified ;
 * generated documents keep their version. Each family (its codes, variables, permission) is declared by its module.
 */
class CompanyTemplateLifecycle
{
    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    public const ARCHIVED = 'archived';

    /**
     * What the rich-text editor cannot keep : a table layout (editing is refused, preview only) ; inline styles or classes
     * (alignments…) — said explicitly before editing, never lost silently.
     *
     * @return list<string>
     */
    public static function lossyFeatures(?string $html): array
    {
        $html = (string) $html;

        return array_values(array_filter([
            preg_match('/<table/i', $html) ? 'table' : null,
            preg_match('/\s(style|class)\s*=/i', $html) ? 'inline_style' : null,
        ]));
    }

    public static function status(DocumentTemplate $t): string
    {
        return ($t->metadata ?? [])['status'] ?? ($t->is_active ? self::PUBLISHED : self::DRAFT);
    }

    /** @param list<string> $codes @return list<array> per code : the reference and the company versions (latest first) */
    public function overview(Company $company, array $codes): array
    {
        return array_map(function (string $code) use ($company) {
            $ref = DocumentTemplate::platform()->byCode($code)->active()->orderByDesc('version')->first();
            $own = DocumentTemplate::forCompany($company->id)->byCode($code)->orderByDesc('version')->get();

            return ['code' => $code, 'name' => $ref?->name ?? $own->first()?->name ?? $code,
                'reference' => $ref ? ['id' => $ref->id, 'version' => (int) $ref->version, 'legal_status' => ($ref->metadata ?? [])['legal_status'] ?? 'example_unvalidated'] : null,
                'in_use' => $own->firstWhere('is_active', true) ? 'company' : ($ref ? 'reference' : null),
                // a layout in a table is not edited in a rich-text editor (it would be lost) : previewed only
                'editable' => ! in_array('table', self::lossyFeatures($own->first()?->body_html ?? $ref?->body_html), true),
                'versions' => $own->map(fn (DocumentTemplate $t) => ['id' => $t->id, 'version' => (int) $t->version, 'status' => self::status($t),
                    'updated_at' => $t->updated_at?->toIso8601String()])->values()->all()];
        }, $codes);
    }

    /** A draft copy of the reference (from null) or of one of the company's versions. */
    public function customize(Company $company, string $code, ?int $fromId, int $actorId): DocumentTemplate
    {
        return DB::transaction(function () use ($company, $code, $fromId, $actorId) {
            $src = $fromId
                ? DocumentTemplate::query()->where('code', $code)->where(fn ($q) => $q->whereNull('company_id')->orWhere('company_id', $company->id))->findOrFail($fromId)
                : DocumentTemplate::platform()->byCode($code)->active()->orderByDesc('version')->firstOrFail();
            if (in_array('table', self::lossyFeatures($src->header_html.$src->body_html.$src->footer_html), true)) { // the original is kept whole
                throw ValidationException::withMessages(['code' => __('documents.template_lifecycle.unsupported_layout')]);
            }
            // one draft at a time per code : a second request reuses it
            if ($draft = DocumentTemplate::forCompany($company->id)->byCode($code)->lockForUpdate()->get()->first(fn ($t) => self::status($t) === self::DRAFT)) {
                return $draft;
            }
            $next = (int) DocumentTemplate::forCompany($company->id)->byCode($code)->max('version') + 1;

            return DocumentTemplate::create(['company_id' => $company->id, 'platform_template_id' => $src->company_id ? $src->platform_template_id : $src->id,
                'code' => $code, 'name' => $src->name, 'description' => $src->description, 'subject_type' => $src->subject_type,
                'body_html' => $src->body_html, 'header_html' => $src->header_html, 'footer_html' => $src->footer_html, 'variables_schema' => $src->variables_schema ?? [],
                'version' => $next, 'is_system' => false, 'is_active' => false, 'paper_size' => $src->paper_size, 'paper_orientation' => $src->paper_orientation,
                'metadata' => ['status' => self::DRAFT, 'from_template_id' => $src->id, 'from_version' => (int) $src->version, 'from' => $src->company_id ? 'company' : 'reference',
                    'legal_status' => 'company_customised', 'created_by' => $actorId]]);
        });
    }

    /** @param list<string> $allowed closed list of variables (a trailing `.*` allows a family of keys) */
    public function update(Company $company, int $id, array $data, array $allowed): DocumentTemplate
    {
        return DB::transaction(function () use ($company, $id, $data, $allowed) {
            $t = DocumentTemplate::forCompany($company->id)->lockForUpdate()->findOrFail($id);
            if (self::status($t) !== self::DRAFT) {
                throw new \DomainException(__('documents.template_lifecycle.immutable'));
            }
            if (in_array('table', self::lossyFeatures($t->header_html.$t->body_html.$t->footer_html), true)) {
                throw new \DomainException(__('documents.template_lifecycle.unsupported_layout'));
            }
            $clean = [];
            foreach (['body_html', 'header_html', 'footer_html'] as $f) {
                if (array_key_exists($f, $data)) {
                    $clean[$f] = HtmlSanitizer::sanitize($data[$f]);
                }
            }
            $unknown = self::unknownVariables(implode(' ', $clean), $allowed);
            if ($unknown) {
                throw ValidationException::withMessages(['body_html' => __('documents.template_lifecycle.unknown_variables', ['list' => implode(', ', $unknown)])]);
            }
            $t->forceFill($clean + (isset($data['name']) ? ['name' => mb_substr(trim($data['name']), 0, 150)] : []))->save();

            return $t;
        });
    }

    public function publish(Company $company, int $id, array $allowed, int $actorId): DocumentTemplate
    {
        return DB::transaction(function () use ($company, $id, $allowed, $actorId) {
            $t = DocumentTemplate::forCompany($company->id)->lockForUpdate()->findOrFail($id);
            if (self::status($t) !== self::DRAFT) {
                throw new \DomainException(__('documents.template_lifecycle.not_draft'));
            }
            if ($unknown = self::unknownVariables($t->header_html.' '.$t->body_html.' '.$t->footer_html, $allowed)) {
                throw ValidationException::withMessages(['body_html' => __('documents.template_lifecycle.unknown_variables', ['list' => implode(', ', $unknown)])]);
            }
            $this->archiveActive($company, $t->code, $t->id);
            $t->forceFill(['is_active' => true, 'metadata' => array_merge($t->metadata ?? [], ['status' => self::PUBLISHED, 'published_by' => $actorId, 'published_at' => now()->toIso8601String()])])->save();

            return $t;
        });
    }

    /** Back to the reference : the company's versions are archived (never deleted) ; the resolver falls back on the platform. */
    public function restoreReference(Company $company, string $code): void
    {
        DB::transaction(fn () => $this->archiveActive($company, $code, null));
    }

    /** A sample rendering : each variable shown as its label, nothing real ; for a sandboxed preview. */
    public function preview(DocumentTemplate $t, array $labels): string
    {
        $sample = [];
        foreach ($labels as $key => $label) {
            $sample[$key] = '['.$label.']';
        }
        preg_match_all('/\{\{\s*([\w.]+)\s*\}\}/', $t->header_html.' '.$t->body_html.' '.$t->footer_html, $m);
        foreach ($m[1] as $key) {
            $sample[$key] ??= '['.$key.']';
        }

        return app(DocumentPdfGenerator::class)->renderHtml($t, $sample);
    }

    /** @return list<string> unknown variables, and any malformed `{{ … }}` (a token broken while editing) */
    public static function unknownVariables(string $html, array $allowed): array
    {
        $rest = preg_replace(['/\{\{\s*[\w.]+\s*\}\}/', '/\{\{#if\s+[^}]+\}\}/', '/\{\{else\}\}/', '/\{\{\/if\}\}/'], '', $html);
        $broken = preg_match_all('/\{\{[^}]{0,40}|[^{]{0,40}\}\}/', (string) $rest, $b) ? array_map(fn ($x) => trim(strip_tags($x)), $b[0]) : [];
        preg_match_all('/\{\{\s*([\w.]+)\s*\}\}/', $html, $m);
        if ($broken) {
            return array_values(array_unique($broken));
        }

        return array_values(array_unique(array_filter(array_diff($m[1], ['else']), function ($key) use ($allowed) { // {{else}} : the conditional clause syntax
            foreach ($allowed as $a) {
                if ($a === $key || (str_ends_with($a, '.*') && str_starts_with($key, substr($a, 0, -1)))) {
                    return false;
                }
            }

            return true;
        })));
    }

    private function archiveActive(Company $company, string $code, ?int $exceptId): void
    {
        DocumentTemplate::forCompany($company->id)->byCode($code)->where('is_active', true)->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->lockForUpdate()->get()->each(fn (DocumentTemplate $o) => $o->forceFill(['is_active' => false, 'metadata' => array_merge($o->metadata ?? [], ['status' => self::ARCHIVED])])->save());
    }
}
