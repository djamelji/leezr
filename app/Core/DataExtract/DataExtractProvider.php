<?php

namespace App\Core\DataExtract;

/**
 * P1a (Data Extract Engine) — a module that OWNS company data declares it here (manifest key `dataExtract`). The Core only
 * orchestrates : no business rule, no knowledge of a module's tables, outside of what its provider declares.
 */
interface DataExtractProvider
{
    /** @return list<DatasetDefinition> */
    public function datasets(): array;
}
