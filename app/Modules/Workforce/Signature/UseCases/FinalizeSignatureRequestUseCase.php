<?php

namespace App\Modules\Workforce\Signature\UseCases;

use App\Core\Documents\GeneratedDocument;
use App\Core\Models\Company;
use App\Modules\Workforce\Signature\Models\SignatureEvent;
use App\Modules\Workforce\Signature\Models\SignatureRequest;
use App\Modules\Workforce\Signature\Models\SignatureSigner;
use App\Modules\Workforce\Signature\Providers\Contracts\SealsDocumentRemotely;
use App\Modules\Workforce\Signature\Providers\Contracts\SignatureProviderAdapter;
use App\Modules\Workforce\Signature\Providers\SignatureProviderManager;
use App\Modules\Workforce\Signature\Services\SignatureDocumentService;
use App\Modules\Workforce\Signature\Services\SignatureEventRecorder;
use App\Modules\Workforce\Signature\Services\SignatureNotifier;
use App\Modules\Workforce\Signature\Services\SignatureSettingsService;
use App\Notifications\Signature\SignedCopyNotification;

/**
 * W-SIGNATURE-1 (ADR-651) — finalisation d'une demande entièrement signée.
 *
 * GARDE-FOU CENTRAL : une demande n'est marquée « completed » (et le document « signed ») QUE si
 * (1) l'empreinte du document source est inchangée, et (2) les preuves prestataire sont vérifiées.
 * Sinon → failed (pas de faux succès). Jamais sur la seule foi d'un clic frontend.
 */
class FinalizeSignatureRequestUseCase
{
    public function __construct(
        private readonly SignatureDocumentService $documents,
        private readonly SignatureEventRecorder $events,
        private readonly SignatureNotifier $notifier,
        private readonly SignatureSettingsService $settings,
    ) {}

    public function execute(SignatureRequest $request): SignatureRequest
    {
        $result = $this->finalize($request);
        // ADR-894 — a completed request moves its SUBJECT forward : an amendment waiting for this signature is recorded as
        // signed by its own service (same checks : version, situation unchanged, no conflicting amendment) and applies at
        // its effective date. Before, the amendment stayed « waiting for the employee » until HR clicked again.
        if ($result->status === SignatureRequest::STATUS_COMPLETED) {
            $this->propagateToAmendment($result);
        }

        return $result;
    }

    private function propagateToAmendment(SignatureRequest $request): void
    {
        $amendment = \App\Core\Workforce\EmploymentContractAmendment::withoutGlobalScopes()
            ->where('company_id', $request->company_id)->where('signature_request_id', $request->id)
            ->where('status', \App\Core\Workforce\EmploymentContractAmendment::STATUS_TO_SIGN)->first();
        if (! $amendment) {
            return;
        }
        try {
            app(\App\Modules\Workforce\Contract\Amendments\AmendmentService::class)->recordSignature($amendment, (int) $amendment->lock_version, null);
        } catch (\Throwable $e) {
            // the signature itself is final ; the amendment stays « to sign » and HR records it (the reason is logged)
            \Illuminate\Support\Facades\Log::warning('amendment.signature_propagation_refused', ['amendment' => $amendment->id, 'request' => $request->id, 'reason' => $e->getMessage()]);
        }
    }

    private function finalize(SignatureRequest $request): SignatureRequest
    {
        // ADR-771 : IDEMPOTENCE — une finalisation rejouée (webhook répété, relance) sur une demande déjà
        // complétée et scellée ne refait rien : même fichier, même état, aucun événement de plus.
        if ($request->status === SignatureRequest::STATUS_COMPLETED && $request->signed_document_path !== null) {
            return $request;
        }

        $document = GeneratedDocument::withoutGlobalScopes()->with('template')->findOrFail($request->generated_document_id);

        // 1. Intégrité : l'empreinte du source doit correspondre à celle figée à la demande.
        if (! $this->documents->sourceMatchesFingerprint($document, $request->document_sha256)) {
            return $this->fail($request, 'document_fingerprint_mismatch');
        }

        // 2. Preuves prestataire.
        $adapter = SignatureProviderManager::adapterFor($request->provider);

        // ADR-767 — prestataire qui SCELLE le document de son côté : l'artefact doit d'abord être
        // récupéré chez lui, validé et archivé ; les preuves sont ensuite vérifiées SUR cet artefact.
        // (Avant : verifyEvidence() était appelé avant que l'artefact existe → jamais de complétion.)
        if ($adapter instanceof SealsDocumentRemotely) {
            return $this->finalizeProviderSealed($request, $document, $adapter);
        }

        if ($adapter === null || ! $adapter->verifyEvidence($request)) {
            return $this->fail($request, 'provider_evidence_unverified');
        }

        $this->events->record($request, SignatureEvent::TYPE_VERIFICATION_PASSED, [
            'actorType' => SignatureEvent::ACTOR_SYSTEM,
            'verification' => 'passed',
            'payload' => ['certified' => $adapter->isCertified()],
        ]);

        // W-SIGNATURE-7 — PAdES EXTERNE : le document final est DÉJÀ assemblé incrémentalement (une
        // signature PERSONNELLE par signataire, chacune signée par la clé navigateur du signataire). On
        // NE re-cachette PAS avec une clé serveur : on vérifie INDÉPENDAMMENT (pdfsig) que toutes les
        // signatures requises sont présentes et valides, puis on finalise. §8 respecté.
        if (($request->metadata['required_format'] ?? null) === 'pades_external') {
            return $this->finalizeExternalPades($request, $document, $adapter->isCertified());
        }

        // 3. Octets du document final (fourni par le prestataire, sinon copie du source interne).
        $sourceFinalBytes = $adapter->fetchFinalDocument($request) ?? $this->documents->sourceBytes($document);
        if ($sourceFinalBytes === null) {
            return $this->fail($request, 'final_document_unavailable');
        }

        // 3bis. ARTEFACT CRYPTOGRAPHIQUE — P0 (ADR-655/656) : PAS de « completed » sans artefact produit,
        // VÉRIFIÉ et archivé, DANS LE FORMAT REQUIS. Le format requis par défaut est `pades_embedded`
        // (cachet PAdES organisationnel embarqué, vérifié par pdfsig). §8 : PAS de repli CMS SILENCIEUX —
        // si le format requis est PAdES et qu'il échoue, on NE finalise PAS en CMS (échec contrôlé).
        // `cms_detached` n'est utilisé que pour les demandes EXPLICITEMENT marquées compatibles (historique).
        $requiredFormat = $request->metadata['required_format'] ?? 'pades_embedded';
        $pades = app(\App\Core\Crypto\NativePadesSignatureService::class);
        $sealSvc = app(\App\Core\Crypto\CryptographicSealService::class);
        $cryptoFormat = null;
        $padesReport = null;
        $seal = null;
        $artifactBytes = $sourceFinalBytes;

        if ($requiredFormat === 'pades_embedded') {
            try {
                if ($pades->isAvailable() && $pades->pdfsigAvailable()) {
                    $signedPdf = $pades->signPdf($sourceFinalBytes);
                    $report = $pades->verifyPdf($signedPdf);
                    if (! empty($report['all_signatures_valid'])) {
                        $artifactBytes = $signedPdf;
                        $cryptoFormat = 'pades_embedded';
                        $padesReport = $report;
                    }
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('PAdES signing failed: '.$e->getMessage());
            }
            // §8 : format PAdES requis mais non obtenu/vérifié → échec contrôlé, PAS de repli CMS.
            if ($cryptoFormat === null) {
                return $this->fail($request, 'pades_signature_required_but_failed');
            }
        } else {
            // Workflow explicitement compatible CMS détaché.
            try {
                $seal = $sealSvc->seal($artifactBytes);
                $v = $sealSvc->verify($artifactBytes, $seal['cms_b64']);
                if (! empty($v['valid'])) {
                    $cryptoFormat = 'cms_detached';
                } else {
                    $seal = null;
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('CMS seal failed: '.$e->getMessage());
            }
            if ($cryptoFormat === null) {
                return $this->fail($request, 'cms_seal_required_but_failed');
            }
        }

        // Archive l'artefact RÉELLEMENT produit (PDF signé PAdES, ou copie source pour le cachet CMS).
        $archive = $this->documents->archiveSignedArtifact($request, $artifactBytes);

        // 4. Transition completed + artefact + format cryptographique réellement utilisé.
        $request->transitionTo(SignatureRequest::STATUS_COMPLETED);
        $request->completed_at = now();
        $request->signed_document_path = $archive['path'];
        $request->signed_document_sha256 = $archive['sha256'];
        $meta = ['signature_format' => $cryptoFormat];
        if ($cryptoFormat === 'pades_embedded') {
            $meta['pades'] = [
                'type' => $padesReport['signatures'][0]['type'] ?? null,
                'hash_algorithm' => $padesReport['signatures'][0]['hash_algorithm'] ?? null,
                'signer_cn' => $padesReport['signatures'][0]['signer_cn'] ?? null,
                'verified_by' => 'pdfsig',
                'trusted_chain' => $padesReport['any_trusted_chain'] ?? false,
                'seal_type' => 'organizational_server_seal',
                'certified' => false,
            ];
        }
        if ($seal) {
            $meta['crypto_seal'] = [
                'cms_b64' => $seal['cms_b64'],
                'document_sha256' => $seal['document_sha256'],
                'algorithm' => $seal['algorithm'],
                'cert_fingerprint' => $seal['cert_fingerprint'],
                'sealed_at' => $seal['sealed_at'],
                'seal_type' => 'organizational_server_seal',
                'certified' => false,
            ];
        }
        $request->metadata = array_merge($request->metadata ?? [], $meta);
        $request->save();

        // 5. Projection document source → signed.
        if ($document->canTransitionSignatureTo(GeneratedDocument::SIGNATURE_SIGNED)) {
            $document->transitionSignatureTo(GeneratedDocument::SIGNATURE_SIGNED);
            $document->signed_at = now();
            $document->signature_provider = $request->provider;
            $document->signature_metadata = [
                'signature_request_id' => $request->id,
                'signed_document_sha256' => $archive['sha256'],
                'signature_format' => $cryptoFormat,
                'certified' => false,
                'provider' => $request->provider,
            ];
            $document->save();
        }

        $this->events->record($request, SignatureEvent::TYPE_VERIFICATION_PASSED, [
            'actorType' => SignatureEvent::ACTOR_SYSTEM,
            'verification' => 'passed',
            'documentSha256' => $archive['sha256'],
            'payload' => ['signature_format' => $cryptoFormat, 'verified_by' => $cryptoFormat === 'pades_embedded' ? 'pdfsig' : 'openssl', 'seal_type' => 'organizational_server_seal', 'certified' => false],
        ]);

        $this->events->record($request, SignatureEvent::TYPE_COMPLETED, [
            'actorType' => SignatureEvent::ACTOR_SYSTEM,
            'payload' => ['signed_sha256' => $archive['sha256'], 'signature_format' => $cryptoFormat, 'certified' => false],
        ]);

        app(\App\Core\Audit\AuditLogger::class)->logCompany(
            $request->company_id, \App\Core\Audit\AuditAction::SIGNATURE_COMPLETED,
            'signature_request', (string) $request->id,
            ['actorType' => 'system', 'metadata' => ['certified' => $adapter->isCertified()]],
        );

        $this->maybeSendSignedCopy($request);

        return $request->fresh('signers');
    }

    /**
     * W-SIGNATURE-7 — finalisation du PAdES externe : vérifie que l'artefact incrémental porte autant de
     * signatures personnelles valides que de signataires requis, sans re-cacheter côté serveur.
     */
    private function finalizeExternalPades(SignatureRequest $request, GeneratedDocument $document, bool $certified): SignatureRequest
    {
        $disk = config('documents.generated_disk', 'local');
        if (! $request->signed_document_path || ! \Illuminate\Support\Facades\Storage::disk($disk)->exists($request->signed_document_path)) {
            return $this->fail($request, 'pades_external_artifact_missing');
        }
        $bytes = \Illuminate\Support\Facades\Storage::disk($disk)->get($request->signed_document_path);

        $pades = app(\App\Core\Crypto\NativePadesSignatureService::class);
        if (! $pades->pdfsigAvailable()) {
            return $this->fail($request, 'pdfsig_unavailable');
        }
        $report = $pades->verifyPdf($bytes);
        $count = (int) ($report['signature_count'] ?? 0);
        $requiredSigners = (int) $request->signers()->count();
        if (empty($report['all_signatures_valid']) || $count < $requiredSigners) {
            return $this->fail($request, 'pades_external_incomplete_or_invalid');
        }

        $sha = hash('sha256', $bytes);
        $request->transitionTo(SignatureRequest::STATUS_COMPLETED);
        $request->completed_at = now();
        $request->signed_document_sha256 = $sha;
        $request->metadata = array_merge($request->metadata ?? [], [
            'signature_format' => 'pades_external',
            'pades_external' => [
                'signature_count' => $count,
                'all_signatures_valid' => true,
                'verified_by' => 'pdfsig',
                'seal_type' => 'signer_controlled_personal_signatures',
                'ca' => 'leezr-dev-internal',
                'recognized_trust_chain' => $report['any_trusted_chain'] ?? false,
                'eidas' => 'not_demonstrated',
                'certified' => false,
                'signers' => array_map(fn ($s) => [
                    'signer_cn' => $s['signer_cn'] ?? null,
                    'valid' => $s['valid'] ?? null,
                ], $report['signatures'] ?? []),
            ],
        ]);
        $request->save();

        if ($document->canTransitionSignatureTo(GeneratedDocument::SIGNATURE_SIGNED)) {
            $document->transitionSignatureTo(GeneratedDocument::SIGNATURE_SIGNED);
            $document->signed_at = now();
            $document->signature_provider = $request->provider;
            $document->signature_metadata = [
                'signature_request_id' => $request->id,
                'signed_document_sha256' => $sha,
                'signature_format' => 'pades_external',
                'signature_count' => $count,
                'certified' => false,
            ];
            $document->save();
        }

        $this->events->record($request, SignatureEvent::TYPE_VERIFICATION_PASSED, [
            'actorType' => SignatureEvent::ACTOR_SYSTEM,
            'verification' => 'passed',
            'documentSha256' => $sha,
            'payload' => ['signature_format' => 'pades_external', 'signature_count' => $count, 'verified_by' => 'pdfsig', 'certified' => false],
        ]);
        $this->events->record($request, SignatureEvent::TYPE_COMPLETED, [
            'actorType' => SignatureEvent::ACTOR_SYSTEM,
            'payload' => ['signed_sha256' => $sha, 'signature_format' => 'pades_external', 'signature_count' => $count, 'certified' => false],
        ]);
        app(\App\Core\Audit\AuditLogger::class)->logCompany(
            $request->company_id, \App\Core\Audit\AuditAction::SIGNATURE_COMPLETED,
            'signature_request', (string) $request->id,
            ['actorType' => 'system', 'metadata' => ['certified' => $certified, 'signature_format' => 'pades_external']],
        );

        $this->maybeSendSignedCopy($request);

        return $request->fresh('signers');
    }

    /**
     * ADR-767 — true when every signer has signed but the provider has not delivered the sealed document
     * yet: the request stays active and is finalised by the provider's completion event.
     */
    public function awaitsProviderDocument(SignatureRequest $request): bool
    {
        $adapter = SignatureProviderManager::adapterFor($request->provider);

        return $adapter instanceof SealsDocumentRemotely && $adapter->awaitsSealedDocument($request);
    }

    /** ADR-767 — failure REPORTED by the provider (authenticated webhook). No-op on a terminal request. */
    public function failFromProvider(SignatureRequest $request, ?string $reason): SignatureRequest
    {
        if (! $request->isActive()) {
            return $request->fresh('signers');
        }

        return $this->fail($request, 'provider_reported_failure'.($reason ? ': '.mb_substr($reason, 0, 180) : ''));
    }

    /**
     * ADR-767 — finalisation with a document SEALED BY THE PROVIDER. No control is relaxed:
     *  (a) the sealed document must really come from the provider (authenticated fetch, real PDF) ;
     *  (b) if the provider attested a hash, the fetched bytes must match it ;
     *  (c) the artefact is archived, then `verifyEvidence()` re-reads it FROM STORAGE and checks its hash ;
     *  (d) only then `completed`. Any miss → `failed`, the document is never marked signed.
     * The provider's document is archived AS IS (never re-sealed with a server key).
     */
    private function finalizeProviderSealed(SignatureRequest $request, GeneratedDocument $document, SignatureProviderAdapter $adapter): SignatureRequest
    {
        // (a) Sandbox / unreachable provider / non-PDF answer → no sealed document → no evidence.
        $bytes = $adapter->fetchFinalDocument($request);
        if ($bytes === null) {
            return $this->fail($request, 'provider_evidence_unverified');
        }

        // (b) Hash attested by the provider (when provided) must match what was actually received.
        $attested = $request->metadata['final_document_sha256'] ?? null;
        if (is_string($attested) && $attested !== '' && ! hash_equals(strtolower($attested), hash('sha256', $bytes))) {
            return $this->fail($request, 'provider_document_hash_mismatch');
        }

        // (c) Archive, then verify the evidence against the STORED artefact.
        $archive = $this->documents->archiveSignedArtifact($request, $bytes);
        $request->signed_document_path = $archive['path'];
        $request->signed_document_sha256 = $archive['sha256'];
        if (! $adapter->verifyEvidence($request)) {
            $request->signed_document_path = null;
            $request->signed_document_sha256 = null;
            app(\App\Core\Storage\TenantStorage::class)->release(config('documents.generated_disk', 'local'), $archive['path']); // never recorded

            return $this->fail($request, 'provider_evidence_unverified');
        }
        $certified = $adapter->isCertified();

        // (d) completed.
        $request->transitionTo(SignatureRequest::STATUS_COMPLETED);
        $request->completed_at = now();
        $request->metadata = array_merge($request->metadata ?? [], [
            'signature_format' => 'provider_sealed',
            'seal_type' => 'external_provider',
            'certified' => $certified,
        ]);
        $request->save();

        if ($document->canTransitionSignatureTo(GeneratedDocument::SIGNATURE_SIGNED)) {
            $document->transitionSignatureTo(GeneratedDocument::SIGNATURE_SIGNED);
            $document->signed_at = now();
            $document->signature_provider = $request->provider;
            $document->signature_metadata = [
                'signature_request_id' => $request->id,
                'signed_document_sha256' => $archive['sha256'],
                'signature_format' => 'provider_sealed',
                'certified' => $certified,
                'provider' => $request->provider,
            ];
            $document->save();
        }

        $this->events->record($request, SignatureEvent::TYPE_VERIFICATION_PASSED, [
            'actorType' => SignatureEvent::ACTOR_SYSTEM,
            'verification' => 'passed',
            'documentSha256' => $archive['sha256'],
            'payload' => ['signature_format' => 'provider_sealed', 'verified_by' => 'provider_document_integrity', 'hash_attested' => (bool) $attested, 'certified' => $certified],
        ]);
        $this->events->record($request, SignatureEvent::TYPE_COMPLETED, [
            'actorType' => SignatureEvent::ACTOR_SYSTEM,
            'payload' => ['signed_sha256' => $archive['sha256'], 'signature_format' => 'provider_sealed', 'certified' => $certified],
        ]);
        app(\App\Core\Audit\AuditLogger::class)->logCompany(
            $request->company_id, \App\Core\Audit\AuditAction::SIGNATURE_COMPLETED,
            'signature_request', (string) $request->id,
            ['actorType' => 'system', 'metadata' => ['certified' => $certified, 'signature_format' => 'provider_sealed']],
        );

        $this->maybeSendSignedCopy($request);

        return $request->fresh('signers');
    }

    private function fail(SignatureRequest $request, string $reason): SignatureRequest
    {
        $this->events->record($request, SignatureEvent::TYPE_VERIFICATION_FAILED, [
            'actorType' => SignatureEvent::ACTOR_SYSTEM,
            'verification' => 'failed',
            'payload' => ['reason' => $reason],
        ]);
        if ($request->canTransitionTo(SignatureRequest::STATUS_FAILED)) {
            $request->transitionTo(SignatureRequest::STATUS_FAILED);
            $request->save();
        }
        $this->events->record($request, SignatureEvent::TYPE_FAILED, [
            'actorType' => SignatureEvent::ACTOR_SYSTEM,
            'payload' => ['reason' => $reason],
        ]);
        app(\App\Core\Audit\AuditLogger::class)->logCompany(
            $request->company_id, \App\Core\Audit\AuditAction::SIGNATURE_FAILED,
            'signature_request', (string) $request->id,
            ['actorType' => 'system', 'severity' => 'warning', 'metadata' => ['reason' => $reason]],
        );

        return $request->fresh('signers');
    }

    private function maybeSendSignedCopy(SignatureRequest $request): void
    {
        $cfg = $this->settings->resolve($request->company_id);
        if (! $cfg['send_signed_copy_to_employee'] || ! $cfg['notify_enabled']) {
            return;
        }
        $employeeSigner = $request->signers()->where('role', SignatureSigner::ROLE_EMPLOYEE)->first();
        if (! $employeeSigner || ! $employeeSigner->email) {
            return;
        }
        $company = Company::withoutGlobalScopes()->find($request->company_id);
        $this->notifier->sendSignedCopy($employeeSigner->email, new SignedCopyNotification(
            recipientName: $employeeSigner->name,
            documentLabel: $request->document?->template?->name ?? 'Document RH',
            downloadUrl: rtrim(config('app.url'), '/') . '/company/documents/signatures', // ADR-962 (H1) : canonical address (the former one only redirected)
            companyName: $company?->name,
        ));
    }
}
