<?php

namespace App\Core\DataExtract;

/**
 * P1c-1 (ADR-966.19) — a stored document claimed by a dataset's domain : the document then inherits EVERY restriction of
 * that dataset (classification lock, business permission, perimeter, « never about the recipient »). Declared by the
 * module that produces the document, from relations it owns (subject, template, inverse link, producer metadata set by
 * the server) — never from a file name, never from the client.
 *
 * A claim may instead say that a document is a COPY of another one (vault copy of a generated document, version) : the
 * copy then carries every claim of its original, and an original nobody claims leaves the copy of unknown origin.
 */
final class DocumentClaim
{
    /**
     * the stored documents of a company (tables of the document domain). ADR-974.7 : a historical version
     * (document_versions) is its own document — distinct from its parent's current file — declared a COPY of its parent.
     */
    public const SOURCES = ['member_documents', 'company_documents', 'generated_documents', 'published_payslips', 'document_versions'];

    private function __construct(
        public readonly string $source,
        public readonly int $id,
        public readonly ?int $employeeId = null,
        public readonly ?string $copyOfSource = null,
        public readonly ?int $copyOfId = null,
        public readonly bool $unprovable = false,
    ) {
        if (! in_array($source, self::SOURCES, true) || ($copyOfSource !== null && ! in_array($copyOfSource, self::SOURCES, true))) {
            throw new \InvalidArgumentException("Unknown document source « $source »");
        }
    }

    /** this document belongs to the declaring dataset's domain ; $employeeId : the person it is about, when there is one */
    public static function of(string $source, int $id, ?int $employeeId = null): self
    {
        return new self($source, $id, $employeeId);
    }

    /** this document is a copy of another stored document : it carries all of the original's claims */
    public static function copy(string $source, int $id, string $ofSource, int $ofId): self
    {
        return new self($source, $id, null, $ofSource, $ofId);
    }

    /**
     * ADR-966.22 — the declaring domain cannot prove what this document contains (e.g. rendered from a template version whose
     * content is no longer known) : the document is of unknown origin, whatever other claims say — never delivered.
     */
    public static function unprovable(string $source, int $id): self
    {
        return new self($source, $id, null, null, null, true);
    }

    public function ref(): string
    {
        return $this->source.'#'.$this->id;
    }
}
