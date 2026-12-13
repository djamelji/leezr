<?php

namespace App\Core\Audit;

/**
 * ADR-130: Closed registry of audit action identifiers.
 *
 * Every audit log entry MUST use one of these constants.
 * Adding new actions requires updating this file.
 */
final class AuditAction
{
    // ─── Auth ─────────────────────────────────────────────
    public const LOGIN = 'auth.login';
    public const LOGIN_FAILED = 'auth.login_failed';
    public const LOGOUT = 'auth.logout';
    public const REGISTER = 'auth.register';
    public const PLATFORM_LOGIN = 'platform_auth.login';
    public const PLATFORM_LOGIN_FAILED = 'platform_auth.login_failed';
    public const PLATFORM_LOGOUT = 'platform_auth.logout';

    // ─── Roles ──────────────────────────────────────────
    public const ROLE_CREATED = 'role.created';
    public const ROLE_UPDATED = 'role.updated';
    public const ROLE_DELETED = 'role.deleted';

    // ─── Modules ────────────────────────────────────────
    public const MODULE_ENABLED = 'module.enabled';
    public const MODULE_DISABLED = 'module.disabled';
    public const MODULE_SETTINGS_UPDATED = 'module.settings_updated';
    public const MODULE_SYNCED = 'module.synced';

    // P3-a — the module lifecycle : a scheduled activation / deactivation, its cancellation, its execution at the due date
    public const MODULE_LIFECYCLE_SCHEDULED = 'module.lifecycle_scheduled';

    public const MODULE_LIFECYCLE_CANCELLED = 'module.lifecycle_cancelled';

    public const MODULE_LIFECYCLE_EXECUTED = 'module.lifecycle_executed';

    public const MODULE_LIFECYCLE_FAILED = 'module.lifecycle_failed';

    // ─── Members ────────────────────────────────────────
    public const MEMBER_ADDED = 'member.added';
    public const MEMBER_PROFILE_UPDATED = 'member.profile_updated';
    public const MEMBER_ROLE_CHANGED = 'member.role_changed';
    public const MEMBER_REMOVED = 'member.removed';
    // PRODUCT-SECURITY-1 (ADR-688): access lifecycle.
    public const MEMBER_SUSPENDED = 'member.suspended';
    public const MEMBER_REACTIVATED = 'member.reactivated';
    public const MEMBER_ACCESS_REVOKED = 'member.access_revoked';
    // M7 LOT 2: explicit acceptance of an invitation by a pre-existing account.
    public const MEMBER_INVITATION_SENT = 'member.invitation_sent';
    public const MEMBER_INVITATION_ACCEPTED = 'member.invitation_accepted';
    public const MEMBER_INVITATION_DECLINED = 'member.invitation_declined';
    public const MEMBER_INVITATION_DELIVERED = 'member.invitation_delivered';
    public const MEMBER_INVITATION_DELIVERY_FAILED = 'member.invitation_delivery_failed';
    public const MEMBER_INVITATION_EXPIRED = 'member.invitation_expired';
    public const MEMBER_INVITATION_RENEWED = 'member.invitation_renewed';

    // ─── User profile (self-service) ─────────────────────
    public const USER_PROFILE_UPDATED = 'user.profile_updated';
    public const USER_PASSWORD_CHANGED = 'user.password_changed';

    // ADR-838 (Leezr 4.2 M2) — account security (never a secret in the metadata)
    public const TWO_FACTOR_ENABLED = 'two_factor.enabled';
    public const TWO_FACTOR_DISABLED = 'two_factor.disabled';
    public const TWO_FACTOR_DISABLE_REFUSED = 'two_factor.disable_refused';
    public const TWO_FACTOR_BACKUP_CODES_REGENERATED = 'two_factor.backup_codes_regenerated';
    public const TWO_FACTOR_BACKUP_CODES_REFUSED = 'two_factor.backup_codes_refused';
    public const MEMBER_PASSWORD_SET = 'member.password_set';
    public const MEMBER_PASSWORD_RESET_SENT = 'member.password_reset_sent';
    public const PLATFORM_USER_PASSWORD_RESET_SENT = 'platform_user.password_reset_sent';
    public const PLATFORM_USER_PASSWORD_CHANGED = 'platform_user.password_changed';

    // ADR-844 (M7) — personal workforce data exported (filters and volume only)
    public const WORKFORCE_TIME_EXPORTED = 'workforce.time_exported';

    // ADR-845 (M8) — company end of relationship
    public const COMPANY_DATA_EXPORT_REQUESTED = 'company_export.requested';
    public const COMPANY_DATA_EXPORT_READY = 'company_export.ready';
    public const COMPANY_DATA_EXPORT_FAILED = 'company_export.failed';
    public const COMPANY_DATA_EXPORT_DOWNLOADED = 'company_export.downloaded';
    public const COMPANY_DATA_EXPORT_REVOKED = 'company_export.revoked';
    // ADR-846 (M8.1) — exceptional export (owner unavailable), Platform-initiated, double approval
    public const COMPANY_DATA_EXPORT_EXCEPTIONAL_REQUESTED = 'company_export.exceptional_requested';
    public const COMPANY_DATA_EXPORT_EXCEPTIONAL_APPROVED = 'company_export.exceptional_approved';
    public const COMPANY_DATA_EXPORT_EXCEPTIONAL_REJECTED = 'company_export.exceptional_rejected';
    public const COMPANY_DATA_EXPORT_EXCEPTIONAL_BLOCKED = 'company_export.exceptional_blocked';
    public const CANCEL_UNDONE = 'subscription.cancel_undone';
    public const USER_AVATAR_UPDATED = 'user.avatar_updated';

    // ─── Platform users ──────────────────────────────────
    public const PLATFORM_USER_CREATED = 'platform_user.created';
    public const PLATFORM_USER_UPDATED = 'platform_user.updated';
    public const PLATFORM_USER_PASSWORD_SET = 'platform_user.password_set';
    public const PLATFORM_USER_DELETED = 'platform_user.deleted';

    // ─── Plan / Jobdomain ───────────────────────────────
    public const PLAN_CHANGED = 'plan.changed';
    public const JOBDOMAIN_CHANGED = 'jobdomain.changed';
    public const JOBDOMAIN_COMPANY_FIELD_UPDATED = 'jobdomain.company_field_updated'; // ADR-835
    public const JOBDOMAIN_COMPANY_FIELD_RESET = 'jobdomain.company_field_reset';

    // ─── Company lifecycle ──────────────────────────────
    public const COMPANY_SUSPENDED = 'company.suspended';
    public const COMPANY_REACTIVATED = 'company.reactivated';
    public const COMPANY_SETTINGS_UPDATED = 'company.settings_updated';

    // ─── Platform settings ───────────────────────────────
    public const FIELD_CREATED = 'field.created';
    public const FIELD_UPDATED = 'field.updated';
    public const FIELD_DELETED = 'field.deleted';

    // ─── Document types (platform, ADR-182) ─────────────
    public const DOCUMENT_TYPE_CREATED = 'document_type.created';
    public const DOCUMENT_TYPE_UPDATED = 'document_type.updated';
    public const DOCUMENT_TYPE_ARCHIVED = 'document_type.archived';
    public const DOCUMENT_TYPE_RESTORED = 'document_type.restored';

    // ─── Realtime governance ────────────────────────────
    public const KILL_SWITCH_ACTIVATED = 'realtime.kill_switch_activated';
    public const KILL_SWITCH_DEACTIVATED = 'realtime.kill_switch_deactivated';
    public const KILL_SWITCH_AUTO_ACTIVATED = 'realtime.kill_switch_auto_activated';
    public const CHANNELS_FLUSHED = 'realtime.channels_flushed';

    // ─── Security ───────────────────────────────────────
    public const SECURITY_ALERT_ACKNOWLEDGED = 'security.alert_acknowledged';
    public const SECURITY_ALERT_RESOLVED = 'security.alert_resolved';

    // ─── Document requests (ADR-192) ─────────────────
    public const DOCUMENT_REQUESTED = 'document.requested';
    public const DOCUMENT_BATCH_REQUESTED = 'document.batch_requested';
    public const DOCUMENT_REQUEST_CANCELLED = 'document.request_cancelled';

    // ─── Theme ────────────────────────────────────────
    public const THEME_VISIBILITY_UPDATED = 'theme.visibility_updated';

    // ─── Billing (ADR-135 LOT4) ──────────────────────
    public const BILLING_POLICY_UPDATED = 'billing.policy_updated';
    public const INVOICE_MARKED_PAID = 'billing.invoice_marked_paid';
    public const INVOICE_VOIDED = 'billing.invoice_voided';
    public const INVOICE_NOTES_UPDATED = 'billing.invoice_notes_updated';
    public const CREDIT_NOTE_ISSUED = 'billing.credit_note_issued';
    public const DUNNING_FORCE_RETRY = 'billing.dunning_force_retry';
    public const BILLING_REFUND = 'billing.refund';
    public const BILLING_REFUND_CONTRADICTION = 'billing.refund_contradiction'; // ADR-962.97 — provider and Leezr disagree on a refund

    public const INVOICE_DUNNING_FORCED = 'billing.invoice_dunning_forced';
    public const CREDIT_NOTE_MANUAL = 'billing.credit_note_manual';
    public const INVOICE_WRITTEN_OFF = 'billing.invoice_written_off';
    public const WALLET_ADMIN_CREDIT = 'billing.wallet_admin_credit';

    // ─── Provider collection (ADR-139 D3c) ───────────────
    public const PROVIDER_COLLECTION_ATTEMPTED = 'billing.provider_collection_attempted';

    // ─── Reconciliation (ADR-140 D3d) ──────────────────
    public const BILLING_DRIFT_DETECTED = 'billing.drift_detected';

    // ─── Auto-Repair (ADR-141 D3e) ──────────────────────
    public const BILLING_AUTO_REPAIR_APPLIED = 'billing.auto_repair_applied';

    // ─── Webhook sync (ADR-138 D3b) ──────────────────────
    public const WEBHOOK_PAYMENT_SYNCED = 'webhook.payment_synced';
    public const WEBHOOK_PAYMENT_FAILED = 'webhook.payment_failed';
    public const WEBHOOK_REFUND_SYNCED = 'webhook.refund_synced';
    public const WEBHOOK_SETUP_INTENT_SYNCED = 'webhook.setup_intent_synced';
    public const WEBHOOK_DISPUTE_CREATED = 'webhook.dispute_created';

    public const WEBHOOK_DISPUTE_CLOSED = 'webhook.dispute_closed'; // ADR-971

    public const DISPUTE_CLAIM_WRITTEN_OFF = 'billing.dispute_claim_written_off'; // ADR-971 — a human decision

    // ─── Period Closing & Financial Controls (ADR-143 D3g) ──
    public const BILLING_PERIOD_CLOSED = 'billing.period_closed';
    public const BILLING_FINANCIAL_FREEZE_ENABLED = 'billing.financial_freeze_enabled';
    public const BILLING_FINANCIAL_FREEZE_DISABLED = 'billing.financial_freeze_disabled';

    // ─── Subscription mutations (ADR-135 D1) ────────────
    public const PLAN_CHANGE_REQUESTED = 'subscription.plan_change_requested';
    public const PLAN_CHANGE_EXECUTED = 'subscription.plan_change_executed';
    public const PLAN_CHANGE_CANCELLED = 'subscription.plan_change_cancelled';
    public const CANCEL_REQUESTED = 'subscription.cancel_requested';
    public const CANCEL_EXECUTED = 'subscription.cancel_executed';
    public const PAID_NOW = 'subscription.paid_now';

    // ─── Automations cockpit ─────────────────────────────
    public const AUTOMATION_RUN_MANUAL = 'automation.run_manual';
    public const AUTOMATION_TASK_ENABLED = 'automation.task_enabled';
    public const AUTOMATION_TASK_DISABLED = 'automation.task_disabled';

    // ─── Workforce Signature (W-SIGNATURE-1, ADR-651) ─────
    public const SIGNATURE_REQUESTED = 'signature.requested';
    public const SIGNATURE_SENT = 'signature.sent';
    public const SIGNATURE_SIGNED = 'signature.signed';
    public const SIGNATURE_DECLINED = 'signature.declined';
    public const SIGNATURE_CANCELLED = 'signature.cancelled';
    public const SIGNATURE_EXPIRED = 'signature.expired';
    public const SIGNATURE_COMPLETED = 'signature.completed';
    public const SIGNATURE_FAILED = 'signature.failed';
    public const WEBHOOK_SIGNATURE_SYNCED = 'webhook.signature_synced';

    // ─── Device Manager (ADR-967) ───────────────────────
    public const DEVICE_SUSPENDED = 'device.suspended';
    public const DEVICE_REVOKED = 'device.revoked';
    public const DEVICE_PAIRING_APPROVED = 'device.pairing_approved';
    public const DEVICE_PAIRING_DENIED = 'device.pairing_denied';
    public const DEVICE_REPAIR_APPROVED = 'device.repair_approved';           // re-pairing = the only way back from a suspension
    public const DEVICE_RESPONSIBILITY_TRANSFERRED = 'device.responsibility_transferred';
    public const DEVICE_CAPABILITIES_CHANGED = 'device.capabilities_changed';    // ADR-967.8 : what a screen shows, changed without re-pairing
    public const DEVICE_APPLICATION_CHANGED = 'device.application_changed';     // LC-1.3 : application changed without re-pairing
    public const DEVICE_DISPLAY_CHANGED = 'device.display_changed';             // LC-2/LC-3 : order / hidden indicators, within the grant
    public const DEVICE_CONFIG_RESTORED = 'device.config_restored';             // ADR-967.11 (DM-4) : a previous presentation re-applied
    public const DEVICE_PRESENTATION_CHANGED = 'device.presentation_changed';   // ADR-967.12 (LC-4) : profile / per-screen overrides
    public const COCKPIT_PROFILE_CREATED = 'live_cockpit.profile_created';      // ADR-967.12 (LC-4) : shared display profiles
    public const COCKPIT_PROFILE_UPDATED = 'live_cockpit.profile_updated';
    public const COCKPIT_PROFILE_DELETED = 'live_cockpit.profile_deleted';
    public const DEVICE_COVERAGE_LOST = 'device.coverage_lost';               // system : responsible operator lost a right
    public const DEVICE_CAPABILITIES_WITHDRAWN = 'device.capabilities_withdrawn'; // system (ADR-967.15) : only the uncovered capabilities removed
    public const DEVICE_REFRESH_REUSE_DETECTED = 'device.refresh_reuse_detected'; // system : compromised refresh chain
}
