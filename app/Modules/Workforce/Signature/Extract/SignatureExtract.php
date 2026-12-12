<?php

namespace App\Modules\Workforce\Signature\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\JsonProjection;
use App\Core\Models\Company;
use App\Core\Storage\StoredFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * P1b-4 (ADR-966) — electronic signatures : requests, signers (never a token, challenge or signing session), events, the
 * signed documents themselves (shared size budget with the documents ; integrity = the recorded SHA-256, verified on copy),
 * certificates and enrolments (identity, serial, fingerprint, validity — the raw cryptographic material stays in the signed
 * PDF, which carries it). IP addresses of enrolments are technical connection data of individuals, as in the audit.
 */
final class SignatureExtract implements DataExtractProvider
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    private const SECRET = 'secret : authentication / signing session material (never exported)';

    private const PROOF = 'raw cryptographic material : embedded in the signed PDF (signature/files) — identity, serial and fingerprint exported';

    private const FILES = [
        'requests' => ['request_id', 'document_id', 'subject', 'document_sha256', 'document_version', 'initiator', 'provider', 'signature_level', 'signing_order', 'status', 'provider_reference',
            'sent_at', 'completed_at', 'expires_at', 'cancelled_at', 'cancelled_reason', 'signed_file', 'signed_document_sha256', 'signed_file_status', 'metadata', 'created_at', 'updated_at'],
        'signers' => ['signer_id', 'request_id', 'order', 'role', 'party', 'name', 'email', 'required_auth_method', 'auth_method', 'status', 'invited_at', 'acted_at', 'evidence_reference',
            'decline_reason', 'identity_assurance', 'certificate_serial', 'certificate_fingerprint', 'certificate_issuer', 'certificate_not_before', 'certificate_not_after', 'certificate_revoked_at',
            'reenrollment_count', 'created_at', 'updated_at'],
        'events' => ['request_id', 'signer_id', 'type', 'actor_type', 'actor', 'document_sha256', 'provider_reference', 'verification_result', 'payload', 'occurred_at', 'created_at'],
        'certificates' => ['request_id', 'signer_id', 'serial', 'fingerprint_sha256', 'subject_cn', 'issuer_dn', 'not_before', 'not_after', 'status', 'revoked_at', 'revoked_reason', 'auth_method',
            'identity_verification', 'metadata', 'created_at', 'updated_at'],
        'enrollments' => ['signer_id', 'assurance', 'reason', 'revoked_at', 'created_at', 'updated_at'],
        'settings' => ['provider', 'default_level', 'default_format', 'validity_days', 'reminder_days', 'default_order', 'notify_enabled', 'send_signed_copy_to_employee', 'metadata', 'created_at', 'updated_at'],
    ];

    private const REQUEST_META = ['pades_external', 'required_auth_method', 'required_format', 'revisions', 'signature_format', 'signature_mode', 'crypto_seal'];

    private const EVENT_PAYLOAD = ['auth_method', 'ca_trusted', 'cert_fingerprint', 'cert_serial', 'certified', 'fingerprint_sha256', 'format', 'identity_verification', 'invited', 'issuer',
        'level', 'order', 'private_key_transmitted', 'reason', 'role', 'self_service', 'serial', 'signature_count', 'signature_format', 'signed_sha256', 'signer_controlled_key', 'signer_count',
        'verified_by', 'required_auth_method', 'required_format'];

    /** PAdES revisions : one per signer, all embedded incrementally in the final signed PDF ; their storage path stays internal */
    private const REVISION_KEYS = ['order', 'sha256', 'signed_at', 'signer_cn', 'signer_id', 'signature_count', 'cert_fingerprint'];

    private const CERT_META = ['assurance', 'ca', 'eidas', 'recognized_trust_chain'];

    public function datasets(): array
    {
        return [new DatasetDefinition(key: 'workforce_signature:signatures', order: 210, format: 'files',
            paths: [...array_map(fn ($f) => "signature/$f.csv", array_keys(self::FILES)), 'signature/files/*'],
            columns: array_values(array_unique(array_merge(...array_values(self::FILES)))), sensitivity: 'personal', permission: 'workforce_signature.view', withFiles: true,
            tables: ['workforce_signature_requests', 'workforce_signature_signers', 'workforce_signature_events', 'workforce_signature_certificates', 'workforce_signature_enrollments', 'workforce_signature_settings'],
            sourceColumns: [
                'workforce_signature_requests' => ['id', 'generated_document_id', 'subject_type', 'subject_id', 'document_sha256', 'document_version', 'initiator_id', 'provider', 'signature_level',
                    'signing_order', 'status', 'provider_reference', 'sent_at', 'completed_at', 'expires_at', 'cancelled_at', 'cancelled_reason', 'signed_document_path', 'signed_document_sha256',
                    'metadata', 'created_at', 'updated_at'],
                'workforce_signature_signers' => ['id', 'signature_request_id', 'order', 'role', 'party_type', 'party_id', 'name', 'email', 'required_auth_method', 'auth_method', 'status', 'invited_at',
                    'acted_at', 'evidence_reference', 'decline_reason', 'identity_assurance', 'signer_cert_serial', 'signer_cert_fingerprint', 'signer_cert_issuer', 'signer_cert_not_before',
                    'signer_cert_not_after', 'signer_cert_revoked_at', 'reenrollment_count', 'created_at', 'updated_at'],
                'workforce_signature_events' => ['signature_request_id', 'signature_signer_id', 'type', 'actor_type', 'actor_id', 'document_sha256', 'provider_reference', 'verification_result', 'payload',
                    'occurred_at', 'created_at'],
                'workforce_signature_certificates' => ['signature_request_id', 'signature_signer_id', 'serial', 'fingerprint_sha256', 'subject_cn', 'issuer_dn', 'not_before', 'not_after', 'status',
                    'revoked_at', 'revoked_reason', 'auth_method', 'identity_verification', 'metadata', 'created_at', 'updated_at'],
                'workforce_signature_enrollments' => ['signature_signer_id', 'assurance', 'reason', 'revoked_at', 'created_at', 'updated_at'],
                'workforce_signature_settings' => ['provider', 'default_level', 'default_format', 'validity_days', 'reminder_days', 'default_order', 'notify_enabled', 'send_signed_copy_to_employee',
                    'metadata', 'created_at', 'updated_at'],
            ],
            excludedColumns: [
                'workforce_signature_requests' => self::TENANT,
                'workforce_signature_signers' => self::TENANT + array_fill_keys(['token_hash', 'token_expires_at', 'token_revoked_at', 'challenge', 'challenge_expires_at', 'challenge_used_at',
                    'signing_prep', 'signing_base_sha256', 'signing_prep_expires_at'], self::SECRET) + array_fill_keys(['public_key_spki', 'public_key_id', 'personal_signature_alg', 'personal_signature',
                        'personal_signed_sha256', 'signer_certificate_pem'], self::PROOF) + ['authenticated_user_id' => 'technical link (the signer is identified by name and e-mail)',
                            'metadata' => 'empty in practice ; signing parameters are on the request'],
                'workforce_signature_events' => self::TENANT + ['id' => 'technical id', 'updated_at' => 'technical timestamp'],
                'workforce_signature_certificates' => self::TENANT + ['id' => 'technical id', 'public_key_id' => self::PROOF, 'certificate_pem' => self::PROOF],
                'workforce_signature_enrollments' => self::TENANT + ['id' => 'technical id', 'public_key_id' => self::PROOF, 'authenticated_user_id' => 'technical link',
                    'ip' => 'technical connection data of an individual (as for the audit log)'],
                'workforce_signature_settings' => self::TENANT + ['id' => 'technical id'],
            ],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function withoutRevisionPaths(?string $metadata): ?string
    {
        $data = json_decode((string) $metadata, true);
        if (! is_array($data) || ! is_array($data['revisions'] ?? null)) {
            return $metadata;
        }
        $data['revisions'] = array_map(fn ($r) => is_array($r) ? array_intersect_key($r, array_flip(self::REVISION_KEYS)) : null, $data['revisions']);

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $json = new JsonProjection;
        $employees = DB::table('workforce_employees')->where('company_id', $id)->pluck('employee_number', 'id');
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        $party = fn (?string $type, $pid) => match ($type) {
            null, '' => '',
            'employee' => $employees[$pid] ?? '',
            default => "$type#$pid",
        };
        $yes = fn ($v) => $v === null ? '' : ($v ? 'yes' : 'no');
        $diskName = config('documents.generated_disk', 'local');
        $disk = Storage::disk($diskName);
        $budget = (int) config('company_lifecycle.export.max_document_bytes');
        [$skipped, $absent, $altered, $foreign] = [0, 0, 0, 0];
        $rows = [
            'requests' => function () use ($id, $party, $names, $json, $sink, $disk, $diskName, $budget, &$skipped, &$absent, &$altered, &$foreign) {
                foreach (DB::table('workforce_signature_requests')->where('company_id', $id)->orderBy('created_at')->orderBy('id')->cursor() as $r) {
                    [$file, $state] = ['', ''];
                    if ($r->signed_document_path) {
                        $owner = DB::table('stored_files')->where('path_hash', StoredFile::hashOf($diskName, $r->signed_document_path))->value('company_id');
                        if ($owner !== null && (int) $owner !== $id) {
                            $state = 'foreign_reference'; // registered to another company : never shipped
                            $foreign++;
                        } elseif (in_array('..', explode('/', $r->signed_document_path), true) || ! $disk->exists($r->signed_document_path)) {
                            $state = 'missing_file';
                            $absent++;
                        } elseif ($r->signed_document_sha256 && hash_file('sha256', $disk->path($r->signed_document_path)) !== $r->signed_document_sha256) {
                            $state = 'integrity_mismatch'; // never ship a file that is not the recorded one
                            $altered++;
                        } elseif ($sink->fileBytes + ($size = $disk->size($r->signed_document_path)) > $budget) {
                            $state = 'over_size_budget';
                            $skipped++;
                        } else {
                            $file = "signature/files/{$r->id}_signed.pdf";
                            $sink->file($disk->path($r->signed_document_path), $file);
                            $sink->fileBytes += $size;
                            $state = 'included';
                        }
                    }
                    yield ['request_id' => $r->id, 'document_id' => $r->generated_document_id, 'subject' => $party($r->subject_type, $r->subject_id), 'document_sha256' => $r->document_sha256,
                        'document_version' => $r->document_version, 'initiator' => $names[$r->initiator_id] ?? '', 'provider' => $r->provider, 'signature_level' => $r->signature_level,
                        'signing_order' => $r->signing_order, 'status' => $r->status, 'provider_reference' => $r->provider_reference, 'sent_at' => $r->sent_at, 'completed_at' => $r->completed_at,
                        'expires_at' => $r->expires_at, 'cancelled_at' => $r->cancelled_at, 'cancelled_reason' => $r->cancelled_reason, 'signed_file' => $file,
                        'signed_document_sha256' => $r->signed_document_sha256, 'signed_file_status' => $state,
                        'metadata' => $json->keep(self::withoutRevisionPaths($r->metadata), self::REQUEST_META, 'workforce_signature_requests.metadata'), 'created_at' => $r->created_at, 'updated_at' => $r->updated_at];
                }
            },
            'signers' => function () use ($id, $party) {
                foreach (DB::table('workforce_signature_signers')->where('company_id', $id)->orderBy('signature_request_id')->orderBy('order')->orderBy('id')->cursor() as $s) {
                    yield ['signer_id' => $s->id, 'request_id' => $s->signature_request_id, 'order' => $s->order, 'role' => $s->role, 'party' => $party($s->party_type, $s->party_id), 'name' => $s->name,
                        'email' => $s->email, 'required_auth_method' => $s->required_auth_method, 'auth_method' => $s->auth_method, 'status' => $s->status, 'invited_at' => $s->invited_at,
                        'acted_at' => $s->acted_at, 'evidence_reference' => $s->evidence_reference, 'decline_reason' => $s->decline_reason, 'identity_assurance' => $s->identity_assurance,
                        'certificate_serial' => $s->signer_cert_serial, 'certificate_fingerprint' => $s->signer_cert_fingerprint, 'certificate_issuer' => $s->signer_cert_issuer,
                        'certificate_not_before' => $s->signer_cert_not_before, 'certificate_not_after' => $s->signer_cert_not_after, 'certificate_revoked_at' => $s->signer_cert_revoked_at,
                        'reenrollment_count' => $s->reenrollment_count, 'created_at' => $s->created_at, 'updated_at' => $s->updated_at];
                }
            },
            'events' => function () use ($id, $names, $json) {
                foreach (DB::table('workforce_signature_events')->where('company_id', $id)->orderBy('occurred_at')->orderBy('id')->cursor() as $e) {
                    yield ['request_id' => $e->signature_request_id, 'signer_id' => $e->signature_signer_id, 'type' => $e->type, 'actor_type' => $e->actor_type,
                        'actor' => $e->actor_type === 'user' ? ($names[$e->actor_id] ?? '') : '', 'document_sha256' => $e->document_sha256, 'provider_reference' => $e->provider_reference,
                        'verification_result' => $e->verification_result, 'payload' => $json->keep($e->payload, self::EVENT_PAYLOAD, 'workforce_signature_events.payload', ['public_key_id']),
                        'occurred_at' => $e->occurred_at, 'created_at' => $e->created_at];
                }
            },
            'certificates' => function () use ($id, $json) {
                foreach (DB::table('workforce_signature_certificates')->where('company_id', $id)->orderBy('created_at')->orderBy('id')->cursor() as $c) {
                    yield ['request_id' => $c->signature_request_id, 'signer_id' => $c->signature_signer_id, 'serial' => $c->serial, 'fingerprint_sha256' => $c->fingerprint_sha256,
                        'subject_cn' => $c->subject_cn, 'issuer_dn' => $c->issuer_dn, 'not_before' => $c->not_before, 'not_after' => $c->not_after, 'status' => $c->status, 'revoked_at' => $c->revoked_at,
                        'revoked_reason' => $c->revoked_reason, 'auth_method' => $c->auth_method, 'identity_verification' => $c->identity_verification,
                        'metadata' => $json->keep($c->metadata, self::CERT_META, 'workforce_signature_certificates.metadata'), 'created_at' => $c->created_at, 'updated_at' => $c->updated_at];
                }
            },
            'enrollments' => function () use ($id) {
                foreach (DB::table('workforce_signature_enrollments')->where('company_id', $id)->orderBy('created_at')->orderBy('id')->cursor() as $e) {
                    yield ['signer_id' => $e->signature_signer_id, 'assurance' => $e->assurance, 'reason' => $e->reason, 'revoked_at' => $e->revoked_at, 'created_at' => $e->created_at, 'updated_at' => $e->updated_at];
                }
            },
            'settings' => function () use ($id, $yes) {
                foreach (DB::table('workforce_signature_settings')->where('company_id', $id)->cursor() as $s) {
                    yield ['provider' => $s->provider, 'default_level' => $s->default_level, 'default_format' => $s->default_format, 'validity_days' => $s->validity_days, 'reminder_days' => $s->reminder_days,
                        'default_order' => $s->default_order, 'notify_enabled' => $yes($s->notify_enabled), 'send_signed_copy_to_employee' => $yes($s->send_signed_copy_to_employee),
                        'metadata' => $s->metadata, 'created_at' => $s->created_at, 'updated_at' => $s->updated_at];
                }
            },
        ];
        foreach (self::FILES as $file => $columns) {
            $sink->csv("signature/$file.csv", "signature_$file", $columns, $rows[$file]());
        }
        if ($skipped) {
            $sink->exclude("$skipped signed document(s)", 'beyond the size budget of one archive — listed in signature/requests.csv, ask support for a complement');
            $sink->missing('signatures', 'over_size_budget', $skipped);
        }
        if ($absent) {
            $sink->missing('signatures', 'missing_file', $absent);
        }
        if ($foreign) {
            $sink->missing('signatures', 'foreign_reference', $foreign);
        }
        if ($altered) {
            $sink->missing('signatures', 'integrity_mismatch', $altered);
        }
        $json->declareDropped($sink);
    }
}
