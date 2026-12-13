<?php

namespace App\Core\DataExtract;

use App\Core\Models\Company;
use App\Core\Models\User;
use WeakMap;

/**
 * P1c-1 (ADR-966.19) — the provenance of every stored document, and whether this archive's recipient may receive it.
 * The Core knows no domain : each module's dataset declares, through `DatasetDefinition::$documents`, the documents its
 * domain produces (DocumentClaim). This gate only gathers the declarations, resolves copies, and applies to each document
 * the restrictions of EVERY dataset that claims it (ExposurePolicy::refusal, and the dataset's « never about the
 * recipient » rule) :
 *  - a document nobody claims, or a copy whose original nobody claims, is of UNKNOWN origin : withheld (fail closed — a
 *    module that forgot to declare its documents never leaks them, even if no development check saw the omission) ;
 *  - several claims : all their restrictions apply, cumulatively (never the widest) ;
 *  - the datasets whose restrictions a delivered document relied on are re-checked at download, like any guarded dataset.
 * The verdict is computed for each archive, from the CURRENT rights : a provenance never freezes an authorisation.
 */
final class DocumentGate
{
    public const UNKNOWN = 'origin_unknown';

    private static ?WeakMap $gates = null;

    /** @var array<string, list<array{0: string, 1: ?int}>> ref → [dataset key, person] */
    private array $claims = [];

    /** @var array<string, list<string>> ref → refs of the originals it copies */
    private array $copies = [];

    /** @var array<string, ?string> dataset key → refusal for this holder */
    private array $refusals = [];

    /** @var array<string, list<int>> dataset key → people the holder never receives documents about */
    private array $self = [];

    /** @var array<string, DatasetDefinition> */
    private array $datasets = [];

    private ?User $holder;

    /** @var array<string, true> documents a domain declared unprovable (ADR-966.22) */
    private array $unprovable = [];

    private function __construct(private readonly Company $company, private readonly ExtractSink $sink)
    {
        $this->holder = $sink->holderId ? User::find($sink->holderId) : null;
        foreach (DataExtractRegistry::datasets() as $dataset) {
            if ($dataset->documents === null) {
                continue;
            }
            $this->datasets[$dataset->key] = $dataset;
            foreach (($dataset->documents)($company) as $claim) {
                if (! $claim instanceof DocumentClaim) {
                    throw new \UnexpectedValueException("Dataset {$dataset->key} : a document claim must be a DocumentClaim");
                }
                if ($claim->unprovable) {
                    $this->unprovable[$claim->ref()] = true;
                } elseif ($claim->copyOfSource !== null) {
                    $this->copies[$claim->ref()][] = $claim->copyOfSource.'#'.$claim->copyOfId;
                } else {
                    $this->claims[$claim->ref()][] = [$dataset->key, $claim->employeeId];
                }
            }
        }
    }

    /** one gate per archive being built (the providers of one archive share it) */
    public static function for(Company $company, ExtractSink $sink): self
    {
        self::$gates ??= new WeakMap;

        return self::$gates[$sink] ??= new self($company, $sink);
    }

    /** null : the document may be delivered to this archive's recipient ; otherwise why it is withheld */
    public function refusal(string $source, int $id): ?string
    {
        $claims = $this->resolve($source.'#'.$id, []);
        if ($claims === null || $claims === []) {
            return self::UNKNOWN;
        }
        foreach ($claims as [$key, $employeeId]) {
            if (($refusal = $this->datasetRefusal($key)) !== null) {
                return $refusal;
            }
            if ($employeeId !== null && in_array($employeeId, $this->selfIds($key), true)) {
                return ExposurePolicy::DENIED; // never about the recipient — said as a permission, never as « it is about you »
            }
        }
        foreach ($claims as [$key]) {
            $this->sink->inherited[$key] = true; // re-checked at download (CompanyDataExportBuilder → guarded datasets)
        }
        $this->sink->delivered[$source.'#'.$id] = true;

        return null;
    }

    /** the datasets that claim this document (for tests and diagnostics) */
    public function claimants(string $source, int $id): ?array
    {
        $claims = $this->resolve($source.'#'.$id, []);

        return $claims === null ? null : array_values(array_unique(array_column($claims, 0)));
    }

    /** null : unknown origin somewhere in the chain of copies */
    private function resolve(string $ref, array $seen): ?array
    {
        if (isset($seen[$ref])) {
            return null; // a cycle of copies proves nothing
        }
        $seen[$ref] = true;
        if (isset($this->unprovable[$ref])) {
            return null; // ADR-966.22 : a domain says its content cannot be proven
        }
        $claims = $this->claims[$ref] ?? [];
        foreach ($this->copies[$ref] ?? [] as $original) {
            $inherited = $this->resolve($original, $seen);
            if ($inherited === null || $inherited === []) {
                return null; // the copy of a document of unknown origin is of unknown origin
            }
            $claims = [...$claims, ...$inherited];
        }

        return $claims;
    }

    private function datasetRefusal(string $key): ?string
    {
        return array_key_exists($key, $this->refusals)
            ? $this->refusals[$key]
            : $this->refusals[$key] = ExposurePolicy::refusal($this->datasets[$key], $this->company, $this->holder, $this->sink->origin);
    }

    private function selfIds(string $key): array
    {
        $dataset = $this->datasets[$key];
        if ($dataset->selfScope === null || $this->holder === null) {
            return [];
        }

        return $this->self[$key] ??= array_map('intval', ($dataset->selfScope)($this->company, $this->holder->id));
    }
}
