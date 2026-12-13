<?php

namespace App\Console\Commands;

use App\Core\Workforce\Dsn\DsnAlreadySupersededException;
use App\Core\Workforce\DsnDeclaration;
use App\Modules\Workforce\UseCases\RetryRejectedDsnUseCase;
use Illuminate\Console\Command;

/**
 * Retry a rejected DSN declaration with the same content : a NEW declaration linked to the rejected one, ready to be
 * submitted through the normal flow (pre-flight checks included). The rejected declaration is kept whole.
 *
 * Sprint 7.5 — ADR-533 ; ADR-981 (lot E) : no longer resets the rejected row (which erased its gateway answer, receipts
 * and reference) — RetryRejectedDsnUseCase. A replay is harmless : an already retried declaration names its successor
 * and nothing is created. Corrected payroll data : dsn:regenerate (also a new linked declaration).
 */
class DsnRetryRejectedCommand extends Command
{
    protected $signature = 'dsn:retry-rejected
        {declaration : The DSN declaration ID}
        {--force : Skip confirmation prompt}';

    protected $description = 'Retry a rejected DSN declaration as a new linked declaration (the rejected one is kept)';

    public function handle(RetryRejectedDsnUseCase $useCase): int
    {
        $id = (int) $this->argument('declaration');

        $declaration = DsnDeclaration::withoutGlobalScopes()->find($id);

        if (! $declaration) {
            $this->error("Declaration #{$id} not found.");

            return self::FAILURE;
        }

        if ($declaration->isSuperseded()) {
            $successor = (int) DsnDeclaration::withoutGlobalScopes()->where('supersedes_id', $declaration->id)->value('id');
            $this->info("Declaration #{$id} was already replaced by #{$successor} : nothing to do.");

            return self::SUCCESS;
        }

        if ($declaration->status !== DsnDeclaration::STATUS_REJECTED) {
            $this->error(sprintf(
                'Declaration #%d is not rejected (current status: %s). Only rejected declarations can be retried.',
                $id,
                $declaration->status,
            ));

            return self::FAILURE;
        }

        $this->line('<fg=cyan>Declaration to retry</>');
        $this->table(
            ['Field', 'Value'],
            [
                ['ID', $declaration->id],
                ['Company', $declaration->company_id],
                ['Period', $declaration->period_month],
                ['Status', $declaration->status],
                ['Gateway Status', $declaration->gateway_status ?? 'n/a'],
                ['Error Code', $declaration->gateway_error_code ?? 'n/a'],
                ['Submitted At', $declaration->submitted_at?->format('Y-m-d H:i') ?? 'n/a'],
                ['Attempt Count', $declaration->attempt_count],
            ],
        );

        if (! $this->option('force') && ! $this->confirm('Create a new declaration with the same content, linked to this one?')) {
            $this->info('Cancelled.');

            return self::SUCCESS;
        }

        try {
            $successor = $useCase->execute($declaration, null); // system / CLI
        } catch (DsnAlreadySupersededException $e) {
            $this->info("Declaration #{$id} was already replaced by #{$e->successorId} : nothing to do.");

            return self::SUCCESS;
        } catch (\DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Declaration #%d kept as rejected ; new declaration #%d (exported, same content) ready to be submitted.',
            $id,
            $successor->id,
        ));

        return self::SUCCESS;
    }
}
