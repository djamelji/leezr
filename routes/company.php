<?php

use App\Modules\Core\Dashboard\Http\CompanyDashboardLayoutController;
use App\Modules\Core\Dashboard\Http\CompanyDashboardWidgetController;
use App\Modules\Core\Dashboard\Http\OnboardingStatusController;
use App\Modules\Infrastructure\Realtime\Http\RealtimeStreamController;
use App\Modules\Infrastructure\Navigation\Http\NavController;
use App\Modules\Core\Billing\Http\BillingCheckoutController;
use App\Modules\Core\Billing\Http\CheckoutStatusController;
use App\Modules\Core\Billing\Http\CompanyBillingController;
use App\Modules\Core\Billing\Http\CompanyBillingTimelineController;
use App\Modules\Core\Billing\Http\CompanyPaymentMethodController;
use App\Modules\Core\Billing\Http\CompanyPaymentSetupController;
use App\Modules\Core\Billing\Http\CompanyPlanController;
use App\Modules\Core\Billing\Http\InvoiceBatchPayController;
use App\Modules\Core\Billing\Http\SubscriptionMutationController;
use App\Modules\Core\Members\Http\MemberCredentialController;
use App\Modules\Core\Members\Http\MembershipController;
use App\Modules\Core\Members\Http\UserProfileController;
use App\Modules\Core\Audit\Http\CompanyAuditLogController;
use App\Modules\Core\Modules\Http\CompanyModuleController;
use App\Modules\Core\Modules\Http\ModuleDeactivationPreviewController;
use App\Modules\Core\Modules\Http\ModuleQuoteController;
use App\Modules\Core\Notifications\Http\NotificationController;
use App\Modules\Core\Notifications\Http\NotificationPreferenceController;
use App\Modules\Infrastructure\Auth\Http\TwoFactorController;
use App\Modules\Core\Settings\Http\CompanyController;
use App\Modules\Core\Theme\Http\ThemePreferenceController;
use App\Modules\Core\Theme\Http\ThemeRoleVisibilityController;
use App\Modules\Core\Documents\Http\CompanyDocumentActivationController;
use App\Modules\Core\Documents\Http\CompanyDocumentController;
use App\Modules\Core\Documents\Http\CustomDocumentTypeController;
use App\Modules\Core\Documents\Http\DocumentComplianceController;
use App\Modules\Core\Documents\Http\DocumentSettingController;
use App\Modules\Core\Documents\Http\DocumentCampaignController;
use App\Modules\Core\Documents\Http\DocumentRequestController;
use App\Modules\Core\Documents\Http\PayslipImportController;
use App\Modules\Core\Documents\Http\PublishedPayslipController;
use App\Modules\Core\Documents\Http\AiQuotaController;
use App\Modules\Core\Documents\Http\MemberDocumentAiSuggestionController;
use App\Modules\Core\Documents\Http\MemberDocumentController;
use App\Modules\Core\Documents\Http\PersonDocumentController;
use App\Modules\Core\Documents\Http\SelfDocumentController;
use App\Modules\Core\Settings\Http\CompanyLegalStructureController;
use App\Modules\Core\Settings\Http\CompanyFieldActivationController;
use App\Modules\Core\Settings\Http\CompanyFieldDefinitionController;
use App\Modules\Core\Jobdomain\Http\CompanyJobdomainController;
use App\Modules\Core\Roles\Http\CompanyRoleController;
use App\Modules\Core\Support\Http\SupportTicketController;
use App\Modules\Core\Support\Http\SupportMessageController;
use App\Modules\Logistics\Shipments\Http\MyDeliveryController;
use App\Modules\Logistics\Shipments\Http\ShipmentController;
use Illuminate\Support\Facades\Route;

// Company-scoped routes
// Middleware: auth:sanctum + company.context (applied in bootstrap/app.php)
// All routes here require X-Company-Id header
// Authorization: company.access:{ability},{key} (owner bypasses all)

// ─── Navigation (infrastructure-level, no module gate) ────
Route::get('/nav', [NavController::class, 'company']);

// ─── ADR-935 Global search (no module gate : entries and sources apply the menu's and the modules' own rules) ──
Route::get('/company/search/entries', [\App\Modules\Core\Search\Http\GlobalSearchController::class, 'entries'])->middleware('throttle:60,1,global-search-entries');
Route::get('/company/search', [\App\Modules\Core\Search\Http\GlobalSearchController::class, 'search'])->middleware('throttle:120,1,global-search');

// ─── Feature Flags (resolved for current company, no module gate) ──
Route::get('/feature-flags', \App\Modules\Core\FeatureFlag\Http\CompanyFeatureFlagController::class);

// ─── Theme preference (ADR-159, module-gated) ───────────
Route::middleware(['company.access:use-module,core.theme', 'company.access:use-permission,theme.manage'])->group(function () {
    Route::put('/theme-preference', [ThemePreferenceController::class, 'update']);
});

// ─── Theme role visibility (ADR-161, ADR-371: PUT requires roles.manage) ──────────────
Route::middleware(['company.access:use-module,core.theme', 'company.access:manage-structure'])->group(function () {
    Route::get('/theme/role-visibility', [ThemeRoleVisibilityController::class, 'index']);
    Route::put('/theme/role-visibility', [ThemeRoleVisibilityController::class, 'update'])
        ->middleware('company.access:use-permission,roles.manage');
});

// ─── Realtime SSE stream (ADR-125, no module gate) ────────
Route::get('/realtime/stream', RealtimeStreamController::class);

// ─── Company Dashboard (core, no module gate — ADR-149) ───
Route::get('/dashboard/widgets/catalog', [CompanyDashboardWidgetController::class, 'catalog']);
Route::post('/dashboard/widgets/data', [CompanyDashboardWidgetController::class, 'batchResolve']);
Route::get('/dashboard/layout', [CompanyDashboardLayoutController::class, 'show']);
// ADR-914 A (FA-23) — a PERSONAL layout (company_id + user_id), filtered by the user's permissioned widget catalogue : no
// « administrative » gate (it opened nothing more and closed the feature to non-administrative roles).
Route::put('/dashboard/layout', [CompanyDashboardLayoutController::class, 'update']);
Route::get('/dashboard/suggestions', [CompanyDashboardLayoutController::class, 'suggestions']);
// ADR-776 (UX1) — « À traiter » : contributions des modules actifs, filtrées par les droits réels.
Route::get('/dashboard/priorities', \App\Modules\Core\Dashboard\Http\HomePrioritiesController::class);
// ADR-912 (U1) — « À décider » : one read-model for the menu badge, the home and the inbox (DecisionInboxBuilder).
Route::get('/decisions', \App\Modules\Core\Dashboard\Http\DecisionInboxController::class);
Route::get('/dashboard/onboarding', [OnboardingStatusController::class, '__invoke']);
Route::post('/dashboard/onboarding/dismiss', [OnboardingStatusController::class, 'dismiss']);
Route::post('/dashboard/onboarding/reopen', [OnboardingStatusController::class, 'reopen']);

// ─── Notification inbox (core — always active) ────────────
Route::get('/notifications', [NotificationController::class, 'index']);
Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead']);
Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
Route::delete('/notifications/{id}', [NotificationController::class, 'destroy']);

// ─── Notification preferences ─────────────────────────────
Route::get('/notifications/preferences', [NotificationPreferenceController::class, 'index']);
Route::put('/notifications/preferences', [NotificationPreferenceController::class, 'update']);

// ─── Two-Factor Authentication (ADR-351) ──────────────────
Route::post('/2fa/enable', [TwoFactorController::class, 'enable']);
Route::post('/2fa/confirm', [TwoFactorController::class, 'confirm']);
Route::delete('/2fa', [TwoFactorController::class, 'disable']);
Route::post('/2fa/backup-codes', [TwoFactorController::class, 'regenerateBackupCodes']);
Route::get('/2fa/status', [TwoFactorController::class, 'status']);

// ─── Company plan & billing (ADR-100, ADR-371: billing.manage on ALL routes) ────
Route::middleware(['company.access:use-module,core.billing', 'company.access:use-permission,billing.manage', 'throttle:60,1'])->group(function () {
    // Plan change (manage-structure + billing.manage)
    Route::put('/company/plan', [CompanyPlanController::class, 'update'])
        ->middleware('company.access:manage-structure');

    // Checkout (manage-structure + billing.manage)
    Route::post('/billing/checkout', BillingCheckoutController::class)
        ->middleware('company.access:manage-structure');
    Route::get('/billing/checkout/status', CheckoutStatusController::class);

    // Billing Lot 6b — spend intents : the state and the synchronous return of ANY immediate settlement (module, first
    // period) are billing acts (billing.manage) ; reachable while the subscription waits for its payment
    Route::post('/billing/spend-intents/{id}/confirm', [\App\Modules\Core\Billing\Http\SpendIntentController::class, 'confirm'])->whereNumber('id');
    Route::get('/billing/spend-intents/{id}', [\App\Modules\Core\Billing\Http\SpendIntentController::class, 'show'])->whereNumber('id');
    Route::post('/billing/spend-intents/{id}/abandon', [\App\Modules\Core\Billing\Http\SpendIntentController::class, 'abandon'])->whereNumber('id'); // ADR-964.2
    // Lot 6b step 2 — the first period of the pending_payment subscription : quote + decision, then pay now by card
    Route::get('/billing/subscription/settlement', [\App\Modules\Core\Billing\Http\SpendIntentController::class, 'subscriptionSettlement']);
    Route::post('/billing/subscription/settle', [\App\Modules\Core\Billing\Http\SpendIntentController::class, 'acceptSubscription'])
        ->middleware(['company.access:manage-structure', 'throttle:20,1']);
    // Lot 6b step 3 — pay now the supplement of an immediate plan change (the current offer is kept until confirmed)
    // ADR-964.1 (D) — a scheduled upgrade held at renewal : its supplement, paid from Billing
    Route::get('/billing/plan-change/awaiting', [\App\Modules\Core\Billing\Http\SpendIntentController::class, 'awaitingPlanChange']);
    Route::post('/billing/plan-change/settle', [\App\Modules\Core\Billing\Http\SpendIntentController::class, 'acceptPlanChange'])
        ->middleware(['company.access:manage-structure', 'throttle:20,1']);

    // Billing details (ADR-124, ADR-135 LOT4 — billing.manage required for all reads)
    Route::get('/billing/overview', [CompanyBillingController::class, 'overview']);
    Route::get('/billing/invoices', [CompanyBillingController::class, 'invoices']);
    Route::get('/billing/consolidated-preview', [CompanyBillingController::class, 'consolidatedPreview']); // ADR-632 (aperçu read-only)
    Route::get('/billing/invoices/outstanding', [InvoiceBatchPayController::class, 'listOutstanding']);
    Route::get('/billing/invoices/{id}', [CompanyBillingController::class, 'invoiceDetail']);
    Route::get('/billing/subscription', [CompanyBillingController::class, 'subscription']);
    Route::delete('/billing/pending-subscription', [CompanyBillingController::class, 'dismissPendingSubscription'])
        ->middleware('company.access:manage-structure');
    Route::get('/billing/next-invoice-preview', [CompanyBillingController::class, 'nextInvoicePreview']);
    Route::get('/billing/plan-change-preview', [CompanyBillingController::class, 'planChangePreview']);
    Route::get('/billing/invoices/{id}/pdf', [CompanyBillingController::class, 'invoicePdf']);
    Route::get('/billing/timeline', CompanyBillingTimelineController::class);
    Route::get('/billing/history', [\App\Modules\Core\Billing\Http\CompanyFinancialHistoryController::class, 'index']); // ADR-962.95
    Route::get('/billing/history/{type}/{id}', [\App\Modules\Core\Billing\Http\CompanyFinancialHistoryController::class, 'show'])->whereNumber('id');

    // Payment methods & invoice retry (ADR-225, manage-structure + billing.manage)
    Route::post('/billing/setup-intent', [CompanyPaymentSetupController::class, 'createSetupIntent'])
        ->middleware('company.access:manage-structure');
    Route::post('/billing/confirm-setup-intent', [CompanyPaymentSetupController::class, 'confirmSetupIntent'])
        ->middleware('company.access:manage-structure');
    Route::post('/billing/settle-outstanding', [CompanyPaymentSetupController::class, 'settleOutstanding'])
        ->middleware(['company.access:manage-structure', 'throttle:6,1']); // ADR-962.52 — re-confirmation after a changed amount
    Route::get('/billing/saved-cards', [CompanyPaymentMethodController::class, 'savedCards']);
    Route::get('/billing/outstanding', [CompanyPaymentMethodController::class, 'outstanding']); // ADR-962.51 (F2e) — shown before consent
    Route::post('/billing/invoices/{id}/retry', [CompanyPaymentMethodController::class, 'retryInvoice'])
        ->middleware('company.access:manage-structure');
    Route::delete('/billing/saved-cards/{id}', [CompanyPaymentMethodController::class, 'deleteCard'])
        ->middleware('company.access:manage-structure');
    Route::put('/billing/saved-cards/{id}/default', [CompanyPaymentMethodController::class, 'setDefault'])
        ->middleware('company.access:manage-structure');
    Route::put('/billing/saved-cards/{id}/debit-day', [CompanyPaymentMethodController::class, 'setDebitDay'])
        ->middleware('company.access:manage-structure');

    // Batch invoice payment (ADR-257, manage-structure + billing.manage)
    Route::post('/billing/invoices/pay', [InvoiceBatchPayController::class, 'createPaymentIntent'])
        ->middleware('company.access:manage-structure');
    Route::post('/billing/invoices/pay/confirm', [InvoiceBatchPayController::class, 'confirmPayment'])
        ->middleware('company.access:manage-structure');

    // Subscription mutations (ADR-135 D1, manage-structure + billing.manage)
    Route::post('/billing/plan-change', [SubscriptionMutationController::class, 'planChange'])
        ->middleware('company.access:manage-structure');
    Route::delete('/billing/plan-change', [SubscriptionMutationController::class, 'cancelPlanChange'])
        ->middleware('company.access:manage-structure');
    Route::get('/billing/subscription/cancel-preview', [SubscriptionMutationController::class, 'cancelPreview'])
        ->middleware('company.access:manage-structure');
    Route::put('/billing/subscription/cancel', [SubscriptionMutationController::class, 'cancel'])
        ->middleware('company.access:manage-structure');
    // ADR-845 (Leezr 4.2 M8) — end of relationship : state, undo a scheduled cancellation, full data export (owner only)
    Route::get('/company/lifecycle', [\App\Modules\Core\DataExport\Http\CompanyLifecycleController::class, 'show']);
    Route::post('/billing/subscription/undo-cancel', [\App\Modules\Core\DataExport\Http\CompanyLifecycleController::class, 'undoCancel'])
        ->middleware('company.access:manage-structure');
    Route::post('/company/data-exports', [\App\Modules\Core\DataExport\Http\CompanyLifecycleController::class, 'requestExport'])->middleware('throttle:5,10,company-data-export');
    Route::post('/billing/pay-now', [SubscriptionMutationController::class, 'payNow'])
        ->middleware('company.access:manage-structure');
    Route::put('/billing/subscription/billing-day', [SubscriptionMutationController::class, 'setBillingDay'])
        ->middleware('company.access:manage-structure');
});

// ADR-966.23 — retrieving a delivered archive is not a billing right : the owner, or the designated recipient of an
// approved exceptional export (active membership), each archive's content re-checked domain by domain at download.
Route::middleware('throttle:60,1')->group(function () {
    Route::get('/company/data-exports', [\App\Modules\Core\DataExport\Http\CompanyLifecycleController::class, 'deliveries']);
    // ADR-974.8 (P1c-5.9) — recent strong authentication, one-time ticket, native download ; the same admission everywhere
    Route::get('/company/data-exports/{id}/download', [\App\Modules\Core\DataExport\Http\CompanyDataExportDownloadController::class, 'download'])->whereNumber('id')->middleware('throttle:60,1,company-data-export-download');
    Route::get('/company/data-exports/step-up', [\App\Modules\Core\DataExport\Http\CompanyDataExportDownloadController::class, 'stepUpStatus']);
    Route::post('/company/data-exports/step-up', [\App\Modules\Core\DataExport\Http\CompanyDataExportDownloadController::class, 'stepUp'])->middleware('throttle:10,1,company-data-export-step-up');
    Route::post('/company/data-exports/{id}/download-ticket', [\App\Modules\Core\DataExport\Http\CompanyDataExportDownloadController::class, 'ticket'])->whereNumber('id')->middleware('throttle:60,1,company-data-export-download');
    Route::post('/company/data-exports/download', [\App\Modules\Core\DataExport\Http\CompanyDataExportDownloadController::class, 'consume'])->middleware('throttle:60,1,company-data-export-download');
    // ADR-974.8 — P2 read contract (version 1)
    Route::get('/company/data-extracts', [\App\Modules\Core\DataExport\Http\DataExtractController::class, 'companyIndex']);
    Route::get('/company/data-extracts/options', [\App\Modules\Core\DataExport\Http\DataExtractController::class, 'companyOptions']); // ADR-982 (P2-c)
    Route::get('/company/data-extracts/{id}', [\App\Modules\Core\DataExport\Http\DataExtractController::class, 'companyShow'])->whereNumber('id');
    // P2 — a member's own extraction (data_extract.request, checked in the controller with the owner) ; withdrawal by the
    // owner or data_extract.supervise. Not a billing right.
    Route::post('/company/data-extracts', [\App\Modules\Core\DataExport\Http\DataExtractController::class, 'companyStore'])->middleware('throttle:5,10,company-data-extract-request');
    Route::post('/company/data-extracts/{id}/revoke', [\App\Modules\Core\DataExport\Http\DataExtractController::class, 'companyRevoke'])->whereNumber('id');
});

// ─── Company settings (module-gated) ─────────────────────
Route::middleware('company.access:use-module,core.settings')->group(function () {
    Route::get('/company', [CompanyController::class, 'show']);
    Route::put('/company', [CompanyController::class, 'update'])
        ->middleware('company.access:use-permission,settings.manage');

    // Legal structure (ADR-104)
    Route::get('/company/legal-structure', [CompanyLegalStructureController::class, 'show']);
    Route::put('/company/legal-structure', [CompanyLegalStructureController::class, 'updateLegalStatus'])
        ->middleware('company.access:use-permission,settings.manage');

    // Field activations
    Route::get('/company/field-activations', [CompanyFieldActivationController::class, 'index']);
    Route::post('/company/field-activations', [CompanyFieldActivationController::class, 'upsert'])
        ->middleware('company.access:use-permission,settings.manage');

    // ADR-819 — catalogues unifiés (champs + types de documents, origine, utilisation par poste)
    Route::get('/company/catalogs', [\App\Modules\Core\Settings\Http\CompanyCatalogController::class, 'index'])
        ->middleware('company.access:use-any-permission,settings.manage|documents.configure|workforce.manage');

    // Custom field definitions
    Route::get('/company/field-definitions', [CompanyFieldDefinitionController::class, 'index']);
    Route::post('/company/field-definitions', [CompanyFieldDefinitionController::class, 'store'])
        ->middleware('company.access:use-permission,settings.manage');
    Route::put('/company/field-definitions/{id}', [CompanyFieldDefinitionController::class, 'update'])
        ->middleware('company.access:use-permission,settings.manage');
    Route::delete('/company/field-definitions/{id}', [CompanyFieldDefinitionController::class, 'destroy'])
        ->middleware('company.access:use-permission,settings.manage');

});

// ─── Company roles (module-gated, permission-based) ───────
Route::middleware('company.access:use-module,core.roles')->group(function () {
    Route::get('/company/roles', [CompanyRoleController::class, 'index'])
        ->middleware('company.access:use-permission,roles.view');
    Route::get('/company/permissions', [CompanyRoleController::class, 'permissionCatalog'])
        ->middleware('company.access:use-permission,roles.view');
    // MF-5 — the ONE « Rôles » space (jobs with their main access + accesses held without a job)
    $space = \App\Modules\Workforce\Roles\Http\CompanyRoleSpaceController::class;
    Route::get('/company/role-space', [$space, 'index'])->middleware('company.access:use-any-permission,roles.view|workforce.view'); // access details need roles.view
    Route::get('/company/role-space/jobs/{id}', [$space, 'job'])->whereNumber('id')->middleware('company.access:use-permission,roles.view');
    Route::get('/company/role-space/accesses/{id}', [$space, 'access'])->whereNumber('id')->middleware('company.access:use-permission,roles.view');
    Route::put('/company/role-space/jobs/{id}/access', [$space, 'link'])->whereNumber('id')->middleware('company.access:use-permission,roles.manage');
    Route::post('/company/role-space/jobs/{id}/separate', [$space, 'separate'])->whereNumber('id')->middleware('company.access:use-permission,roles.manage');
    Route::get('/company/role-space/contract-options', [$space, 'contractOptions'])->middleware('company.access:use-permission,workforce_contract.manage_templates'); // MF-5
    Route::put('/company/role-space/jobs/{id}/contract', [$space, 'chooseContract'])->whereNumber('id')->middleware('company.access:use-permission,workforce_contract.manage_templates');
    Route::post('/company/roles', [CompanyRoleController::class, 'store'])
        ->middleware('company.access:use-permission,roles.manage');
    Route::put('/company/roles/{id}', [CompanyRoleController::class, 'update'])
        ->middleware('company.access:use-permission,roles.manage');
    Route::post('/company/roles/{id}/confirm-pending', [CompanyRoleController::class, 'confirmPending']) // ADR-808.1
        ->middleware('company.access:use-permission,roles.manage');
    // ADR-809 — grouped review / confirmation of pending access (one decision, delegation policy, audited)
    Route::get('/company/pending-access', [\App\Modules\Core\Roles\Http\PendingAccessController::class, 'index'])
        ->middleware('company.access:use-permission,roles.view');
    Route::post('/company/pending-access/confirm', [\App\Modules\Core\Roles\Http\PendingAccessController::class, 'confirm'])
        ->middleware('company.access:use-permission,roles.manage');
    Route::delete('/company/roles/{id}', [CompanyRoleController::class, 'destroy'])
        ->middleware('company.access:use-permission,roles.manage');

    // ADR-803.1 — Équipe → Rôles « par capacité » : même moteur et même politique que l'assistant de module.
    $rc = \App\Modules\Core\Roles\Http\CompanyRoleCapabilityController::class;
    Route::get('/company/role-capabilities', [$rc, 'modules'])->middleware('company.access:use-permission,roles.view');
    Route::get('/company/role-capabilities/{module}', [$rc, 'show'])->middleware('company.access:use-permission,roles.view');
    Route::post('/company/role-capabilities/{module}/preview', [$rc, 'preview'])->middleware('company.access:use-permission,roles.manage');
    Route::put('/company/role-capabilities/{module}', [$rc, 'apply'])->middleware('company.access:use-permission,roles.manage');
});

// ─── Company jobdomain (module-gated, permission-based) ──
Route::middleware('company.access:use-module,core.jobdomain')->group(function () {
    Route::get('/company/jobdomain', [CompanyJobdomainController::class, 'show'])
        ->middleware('company.access:use-permission,jobdomain.view');
    Route::put('/company/jobdomain', [CompanyJobdomainController::class, 'update'])
        ->middleware('company.access:use-permission,jobdomain.manage');
});

// ─── Members management (module-gated) ───────────────────
Route::middleware('company.access:use-module,core.members')->group(function () {
    // ADR-767 : les LECTURES sont gated par permission métier (plus seulement par le module).
    // Liste = annuaire des comptes : `members.view`, ou un module qui en a besoin comme sélecteur
    // (demandes documentaires `documents.manage`, affectation `shipments.assign`). Profil et champs
    // (données personnelles, champs dynamiques) = `members.view` uniquement.
    Route::get('/company/members', [MembershipController::class, 'index'])
        ->middleware('company.access:use-any-permission,members.view|documents.manage|shipments.assign');
    Route::get('/company/members/{id}', [MembershipController::class, 'show'])
        ->middleware('company.access:use-permission,members.view');
    Route::get('/company/members/{id}/fields', [MembershipController::class, 'fields'])
        ->middleware('company.access:use-permission,members.view');
    Route::post('/company/members', [MembershipController::class, 'store'])
        ->middleware('company.access:use-permission,members.invite');
    Route::put('/company/members/{id}', [MembershipController::class, 'update'])
        ->middleware('company.access:use-permission,members.manage');
    Route::delete('/company/members/{id}', [MembershipController::class, 'destroy'])
        ->middleware('company.access:use-permission,members.manage');
    // MF-5 — a member's effective access with provenance (read : members.manage) and individual exceptions
    // (write : members.manage + administrative actor + delegation limits, enforced by MemberAccessAdjustments)
    Route::get('/company/members/{id}/access', [\App\Modules\Core\Members\Http\MemberPermissionAdjustmentController::class, 'show'])
        ->middleware('company.access:use-permission,members.manage');
    Route::post('/company/members/{id}/access', [\App\Modules\Core\Members\Http\MemberPermissionAdjustmentController::class, 'adjust'])
        ->middleware('company.access:use-permission,members.manage');
    Route::delete('/company/members/{id}/access/{adjustmentId}', [\App\Modules\Core\Members\Http\MemberPermissionAdjustmentController::class, 'reset'])
        ->middleware('company.access:use-permission,members.manage');

    // ADR-753/754 (P1+P2) — Collaborateurs unifiés (Core, indépendant de Workforce). Entrée si AU
    // MOINS UNE facette autorisée (accès `members.view` OU RH `workforce.view`) ; chaque facette
    // (compte/rôle vs données RH) est ensuite gated séparément dans le read-model.
    Route::get('/company/people', [\App\Modules\Core\People\Http\PersonController::class, 'index'])
        ->middleware('company.access:use-any-permission,members.view|workforce.view');
    // ADR-768 : résolution SERVEUR d'un identifiant historique (membership / employee) → personRef,
    // pour rediriger les anciennes routes sans jamais confondre un id Membership et un id Employee.
    Route::get('/company/people/resolve', [\App\Modules\Core\People\Http\PersonController::class, 'resolve'])
        ->middleware('company.access:use-any-permission,members.view|workforce.view');
    Route::get('/company/people/{personRef}', [\App\Modules\Core\People\Http\PersonController::class, 'show'])
        ->middleware('company.access:use-any-permission,members.view|workforce.view')
        ->where('personRef', '(user|employee)-[0-9]+');
    Route::get('/company/people/{personRef}/history', [\App\Modules\Core\People\Http\PersonController::class, 'history'])
        ->middleware('company.access:use-any-permission,members.view|workforce.view')
        ->where('personRef', '(user|employee)-[0-9]+');

    // Member credentials
    Route::post('/company/members/{id}/reset-password', [MemberCredentialController::class, 'resetPassword'])
        ->middleware('company.access:use-permission,members.credentials');
    Route::put('/company/members/{id}/password', [MemberCredentialController::class, 'setPassword'])
        ->middleware('company.access:use-permission,members.credentials');

    // ADR-768 (M7 LOT 2) — cycle de vie de l'accès d'un COMPTE (avec ou sans fiche RH).
    Route::post('/company/members/{id}/suspend', [\App\Modules\Core\Members\Http\MemberAccessController::class, 'suspend'])
        ->whereNumber('id')->middleware('company.access:use-permission,members.manage');
    Route::post('/company/members/{id}/restore', [\App\Modules\Core\Members\Http\MemberAccessController::class, 'restore'])
        ->whereNumber('id')->middleware('company.access:use-permission,members.manage');
    Route::post('/company/members/{id}/resend-invitation', [\App\Modules\Core\Members\Http\MemberAccessController::class, 'resendInvitation'])
        ->whereNumber('id')->middleware('company.access:use-permission,members.invite');

    // User profile (personal data, no additional permission needed)
    // ADR-769 (M7 LOT 3) — « Mon espace » : capacités personnelles réelles (pilote la navigation self-service).
    Route::get('/profile/space', [\App\Modules\Core\Members\Http\PersonalSpaceController::class, 'show']);
    Route::get('/profile', [UserProfileController::class, 'show']);
    Route::put('/profile', [UserProfileController::class, 'update']);
    Route::post('/profile/disclosures', [UserProfileController::class, 'shareFields'])->middleware('throttle:20,1'); // ADR-796
    Route::post('/profile/disclosures/withdrawal', [UserProfileController::class, 'requestWithdrawal'])->middleware('throttle:10,1');
    Route::put('/profile/password', [UserProfileController::class, 'updatePassword']);
    Route::post('/profile/avatar', [UserProfileController::class, 'updateAvatar']);
});

// ─── Documents governance (module-gated, ADR-389) ─────────
Route::middleware('company.access:use-module,core.documents')->group(function () {
    // Company documents vault (ADR-174)
    Route::get('/company/documents', [CompanyDocumentController::class, 'index'])
        ->middleware('company.access:use-permission,documents.view');
    Route::post('/company/documents/{code}', [CompanyDocumentController::class, 'upload'])
        ->middleware('company.access:use-permission,documents.manage');
    Route::get('/company/documents/{code}/download', [CompanyDocumentController::class, 'download'])
        ->middleware('company.access:use-permission,documents.view');
    // ADR-758 (DMS M1.1): versions Company (liste + download archivé)
    Route::get('/company/documents/{code}/versions', [CompanyDocumentController::class, 'versions'])
        ->middleware('company.access:use-permission,documents.view');
    Route::get('/company/documents/{code}/versions/{versionId}/download', [CompanyDocumentController::class, 'downloadVersion'])
        ->middleware('company.access:use-permission,documents.view');
    // ADR-772 : validation / refus d'un document de l'ENTREPRISE (demande de renouvellement interne).
    Route::put('/company/documents/{code}/review', [CompanyDocumentController::class, 'review'])
        ->middleware('company.access:use-permission,documents.manage');
    Route::delete('/company/documents/{code}', [CompanyDocumentController::class, 'destroy'])
        ->middleware('company.access:use-permission,documents.manage');

    // ADR-778 (UX3) — recherche documentaire transversale : chaque source applique SES règles d'accès.
    Route::get('/company/documents/search', \App\Modules\Core\Documents\Http\DocumentSearchController::class)
        ->middleware('company.access:use-any-permission,documents.view|workforce_documents.view');
    // Document compliance dashboard (ADR-387)
    Route::get('/company/documents/compliance', [DocumentComplianceController::class, 'index'])
        ->middleware('company.access:use-permission,documents.view');
    Route::get('/company/documents/compliance/export', [DocumentComplianceController::class, 'exportCsv'])
        ->middleware('company.access:use-permission,documents.manage');

    // Document activity feed (ADR-396)
    Route::get('/company/documents/activity', [DocumentComplianceController::class, 'activity'])
        ->middleware('company.access:use-permission,documents.view');

    // Document activation catalog (ADR-175)
    Route::get('/company/document-activations', [CompanyDocumentActivationController::class, 'index'])
        ->middleware('company.access:use-permission,documents.view');
    Route::put('/company/document-activations/{code}', [CompanyDocumentActivationController::class, 'upsert'])
        ->middleware('company.access:use-permission,documents.configure');

    // Document automation settings (ADR-397)
    Route::get('/company/document-settings', [DocumentSettingController::class, 'show'])
        ->middleware('company.access:use-permission,documents.configure');
    Route::put('/company/document-settings', [DocumentSettingController::class, 'update'])
        ->middleware('company.access:use-permission,documents.configure');

    // AI quota (ADR-436)
    Route::get('/company/ai-quota/{moduleKey}', [AiQuotaController::class, 'show'])
        ->middleware('company.access:use-permission,documents.view');

    // Custom document types (ADR-180)
    Route::post('/company/document-types/custom', [CustomDocumentTypeController::class, 'store'])
        ->middleware('company.access:use-permission,documents.configure');
    Route::put('/company/document-types/custom/{code}', [CustomDocumentTypeController::class, 'update'])
        ->middleware('company.access:use-permission,documents.configure');
    Route::put('/company/document-types/custom/{code}/archive', [CustomDocumentTypeController::class, 'archive'])
        ->middleware('company.access:use-permission,documents.configure');
    Route::delete('/company/document-types/custom/{code}', [CustomDocumentTypeController::class, 'destroy'])
        ->middleware('company.access:use-permission,documents.configure');

    // Member documents (ADR-169)
    Route::get('/company/members/{id}/documents', [MemberDocumentController::class, 'index'])
        ->middleware('company.access:use-permission,documents.view');
    Route::post('/company/members/{id}/documents/{code}', [MemberDocumentController::class, 'upload'])
        ->middleware('company.access:use-permission,documents.manage');
    Route::get('/company/members/{id}/documents/{code}/download', [MemberDocumentController::class, 'download'])
        ->middleware('company.access:use-permission,documents.view');
    // ADR-757 (DMS M1): historique des versions + téléchargement d'une version archivée
    Route::get('/company/members/{id}/documents/{code}/versions', [MemberDocumentController::class, 'versions'])
        ->middleware('company.access:use-permission,documents.view');
    Route::get('/company/members/{id}/documents/{code}/versions/{versionId}/download', [MemberDocumentController::class, 'downloadVersion'])
        ->middleware('company.access:use-permission,documents.view');
    Route::delete('/company/members/{id}/documents/{code}', [MemberDocumentController::class, 'destroy'])
        ->middleware('company.access:use-permission,documents.manage');

    // ADR-758 (DMS M1.1): dossier documentaire par personRef (user-{id} | employee-{id}),
    // fonctionne pour un Employee SANS compte (sujet documentaire explicite).
    Route::get('/company/people/{personRef}/documents', [PersonDocumentController::class, 'index'])
        ->middleware('company.access:use-permission,documents.view');
    Route::post('/company/people/{personRef}/documents/request-missing', [PersonDocumentController::class, 'requestMissing'])
        ->middleware('company.access:use-permission,documents.manage'); // ADR-818
    Route::post('/company/people/{personRef}/documents/{code}', [PersonDocumentController::class, 'upload'])
        ->middleware('company.access:use-permission,documents.manage');
    Route::get('/company/people/{personRef}/documents/{code}/download', [PersonDocumentController::class, 'download'])
        ->middleware('company.access:use-permission,documents.view');
    Route::get('/company/people/{personRef}/documents/{code}/versions', [PersonDocumentController::class, 'versions'])
        ->middleware('company.access:use-permission,documents.view');
    Route::get('/company/people/{personRef}/documents/{code}/versions/{versionId}/download', [PersonDocumentController::class, 'downloadVersion'])
        ->middleware('company.access:use-permission,documents.view');

    // ADR-962.22 — delete / retry analysis / apply suggestions by personRef (they existed only on the member address)
    Route::delete('/company/people/{personRef}/documents/{code}', [\App\Modules\Core\Documents\Http\PersonDocumentActionController::class, 'destroy'])
        ->middleware('company.access:use-permission,documents.manage');
    Route::post('/company/people/{personRef}/documents/{code}/retry-ai', [\App\Modules\Core\Documents\Http\PersonDocumentActionController::class, 'retryAi'])
        ->middleware('company.access:use-permission,documents.manage');
    Route::post('/company/people/{personRef}/documents/{code}/apply-suggestions', [\App\Modules\Core\Documents\Http\PersonDocumentActionController::class, 'applySuggestions'])
        ->middleware('company.access:use-permission,documents.manage');

    // ADR-772 : validation / refus par personRef — membre OU salarié sans compte (même use case).
    Route::put('/company/people/{personRef}/documents/{code}/review', [\App\Modules\Core\Documents\Http\PersonDocumentReviewController::class, 'review'])
        ->middleware('company.access:use-permission,documents.manage');

    // Document review workflow (ADR-176)
    Route::put('/company/members/{id}/documents/{code}/review', [MemberDocumentController::class, 'review'])
        ->middleware('company.access:use-permission,documents.manage');

    // ADR-422: Retry AI analysis for failed documents
    Route::post('/company/members/{id}/documents/{code}/retry-ai', [MemberDocumentController::class, 'retryAi'])
        ->middleware('company.access:use-permission,documents.manage');

    // ADR-426: Apply AI suggestions to member profile
    Route::post('/company/members/{id}/documents/{code}/apply-suggestions', [MemberDocumentAiSuggestionController::class, 'apply'])
        ->middleware('company.access:use-permission,documents.manage');

    // Document requests (ADR-192)
    Route::post('/company/document-requests', [DocumentRequestController::class, 'store'])
        ->middleware('company.access:use-permission,documents.manage');
    Route::post('/company/document-requests/batch', [DocumentRequestController::class, 'batchByRole'])
        ->middleware('company.access:use-permission,documents.manage');
    Route::get('/company/document-requests/queue', [DocumentRequestController::class, 'queue'])
        ->middleware('company.access:use-permission,documents.manage');
    Route::get('/company/document-requests/roles', [DocumentRequestController::class, 'batchRoles'])
        ->middleware('company.access:use-permission,documents.manage');

    Route::put('/company/document-requests/{id}/cancel', [DocumentRequestController::class, 'cancel'])
        ->middleware('company.access:use-permission,documents.manage');

    Route::put('/company/document-requests/{id}/remind', [DocumentRequestController::class, 'remind'])
        ->middleware('company.access:use-permission,documents.manage');
    Route::post('/company/document-requests/bulk-action', [DocumentRequestController::class, 'bulkAction'])
        ->middleware('company.access:use-permission,documents.manage');

    // ADR-761 (DMS M4): campagnes documentaires collectives (pilotage = documents.manage)
    Route::get('/company/document-campaigns', [DocumentCampaignController::class, 'index'])
        ->middleware('company.access:use-permission,documents.manage');
    Route::post('/company/document-campaigns/preview', [DocumentCampaignController::class, 'preview'])
        ->middleware('company.access:use-permission,documents.manage');
    Route::post('/company/document-campaigns', [DocumentCampaignController::class, 'store'])
        ->middleware('company.access:use-permission,documents.manage');
    Route::get('/company/document-campaigns/{id}', [DocumentCampaignController::class, 'show'])
        ->middleware('company.access:use-permission,documents.manage');
    Route::get('/company/document-campaigns/{id}/recipients', [DocumentCampaignController::class, 'recipients'])
        ->middleware('company.access:use-permission,documents.manage');
    Route::post('/company/document-campaigns/{id}/launch', [DocumentCampaignController::class, 'launch'])
        ->middleware('company.access:use-permission,documents.manage');
    Route::put('/company/document-campaigns/{id}/cancel', [DocumentCampaignController::class, 'cancel'])
        ->middleware('company.access:use-permission,documents.manage');

    // ADR-762 (DMS M5): import de bulletins externes — permissions DISTINCTES par action.
    Route::post('/company/payslip-imports', [PayslipImportController::class, 'store'])
        ->middleware('company.access:use-permission,payslips.import');
    // ADR-767: an importer (`payslips.import` only) follows the STATUS of ITS OWN batches (scoped in the
    // controller) — batch detail, items, previews and every mutation stay `payslips.review`/`.publish`.
    Route::get('/company/payslip-imports', [PayslipImportController::class, 'index'])
        ->middleware('company.access:use-any-permission,payslips.import|payslips.review');
    Route::get('/company/payslip-imports/{id}', [PayslipImportController::class, 'show'])
        ->middleware('company.access:use-permission,payslips.review');
    Route::get('/company/payslip-imports/{id}/items', [PayslipImportController::class, 'items'])
        ->middleware('company.access:use-permission,payslips.review');
    Route::get('/company/payslip-imports/{id}/items/{itemId}/preview', [PayslipImportController::class, 'previewItem'])
        ->middleware('company.access:use-permission,payslips.review');
    Route::put('/company/payslip-imports/{id}/items/{itemId}/assign', [PayslipImportController::class, 'assign'])
        ->middleware('company.access:use-permission,payslips.review');
    Route::put('/company/payslip-imports/{id}/items/{itemId}/exclude', [PayslipImportController::class, 'exclude'])
        ->middleware('company.access:use-permission,payslips.review');
    Route::post('/company/payslip-imports/{id}/publish', [PayslipImportController::class, 'publish'])
        ->middleware('company.access:use-permission,payslips.publish');
    // ADR-763 (M5.1): éditeur de revue des frontières multipages
    Route::put('/company/payslip-imports/{id}/regroup', [PayslipImportController::class, 'regroup'])
        ->middleware('company.access:use-permission,payslips.review');
    Route::put('/company/payslip-imports/{id}/items/{itemId}/split', [PayslipImportController::class, 'split'])
        ->middleware('company.access:use-permission,payslips.review');
    Route::put('/company/payslip-imports/{id}/pages/{pageId}/exclude', [PayslipImportController::class, 'excludePage'])
        ->middleware('company.access:use-permission,payslips.review');
    Route::put('/company/payslip-imports/{id}/items/{itemId}/period', [PayslipImportController::class, 'correctPeriod'])
        ->middleware('company.access:use-permission,payslips.review');
    // ADR-763 (M5.1): révocation (retrait contrôlé) — droit de publication
    Route::put('/company/published-payslips/{payslipId}/revoke', [PayslipImportController::class, 'revoke'])
        ->middleware('company.access:use-permission,payslips.publish');

    // Bulletins PUBLIÉS — fiche Collaborateur (policy payroll à l'intérieur) + self-service.
    // ADR-768 : l'entrée accepte AUSSI un profil paie sans `documents.view` (plus de 403 parasite) ;
    // l'autorité reste DocumentAccessPolicy (catégorie PAYROLL) — `documents.view` seul n'obtient rien.
    Route::get('/company/people/{personRef}/payslips', [PublishedPayslipController::class, 'person'])
        ->middleware('company.access:use-any-permission,documents.view|payslips.download|workforce.compensation_read|workforce.payroll_validate|workforce.payroll_prepare');
    Route::get('/company/people/{personRef}/payslips/{id}/download', [PublishedPayslipController::class, 'downloadPerson'])
        ->middleware('company.access:use-any-permission,documents.view|payslips.download|workforce.compensation_read|workforce.payroll_validate|workforce.payroll_prepare');

    // Self-document upload (ADR-173, no additional permission — self scope)
    Route::get('/profile/documents', [SelfDocumentController::class, 'index']);
    Route::post('/profile/documents/{code}', [SelfDocumentController::class, 'upload']);
    Route::get('/profile/documents/{code}/download', [SelfDocumentController::class, 'download']);
    // ADR-760 (M3): historique des versions de ses propres documents
    Route::get('/profile/documents/{code}/versions', [SelfDocumentController::class, 'versions']);
    Route::get('/profile/documents/{code}/versions/{versionId}/download', [SelfDocumentController::class, 'downloadVersion']);
    // ADR-762 (M5): mes bulletins (self-service — chaque salarié ne voit QUE les siens)
    Route::get('/profile/payslips', [PublishedPayslipController::class, 'self']);
    Route::get('/profile/payslips/{id}/download', [PublishedPayslipController::class, 'downloadSelf']);
});

// ─── Modules management (module-gated) ───────────────────
Route::middleware('company.access:use-module,core.modules')->group(function () {
    Route::get('/modules', [CompanyModuleController::class, 'index']);
    Route::put('/modules/{key}/enable', [CompanyModuleController::class, 'enable'])
        ->middleware('company.access:use-permission,modules.manage');
    Route::put('/modules/{key}/disable', [CompanyModuleController::class, 'disable'])
        ->middleware('company.access:use-permission,modules.manage');
    // P3-a — scheduled activation (D-P3-3) and cancellation of a scheduled activation / deactivation
    Route::post('/modules/{key}/schedule-activation', [\App\Modules\Core\Modules\Http\ModuleLifecycleController::class, 'scheduleActivation'])
        ->middleware(['company.access:use-permission,modules.manage', 'throttle:20,1']);
    Route::post('/modules/{key}/lifecycle/cancel', [\App\Modules\Core\Modules\Http\ModuleLifecycleController::class, 'cancel'])
        ->middleware(['company.access:use-permission,modules.manage', 'throttle:20,1']);
    // Billing Lot 6b — immediate settlement of a paid activation (accepted quote → payment → activation)
    // paying is a billing act : modules.manage (the activation) AND billing.manage (the payment)
    Route::post('/modules/{key}/settle', [\App\Modules\Core\Billing\Http\SpendIntentController::class, 'acceptModule'])
        ->middleware(['company.access:use-permission,modules.manage', 'company.access:use-permission,billing.manage', 'throttle:20,1']);
    // ADR-816 : réglages d'un module = lecture d'administration (comme leur écriture).
    Route::get('/modules/{key}/settings', [CompanyModuleController::class, 'getSettings'])
        ->middleware('company.access:use-permission,modules.manage');
    // ADR-919 (D-2) : no write of module settings (config_json) — no screen, no engine read them

    // ADR-803 — configuration guidée d'un module (Accès → Réglages → Confirmation). modules.manage pour
    // l'assistant ; écrire les ACCÈS exige EN PLUS roles.manage (gestion des modules ≠ gestion du RBAC).
    $ms = \App\Modules\Core\Modules\Http\ModuleSetupController::class;
    Route::middleware('company.access:use-permission,modules.manage')->group(function () use ($ms) {
        Route::get('/modules/{key}/setup', [$ms, 'show']);
        Route::post('/modules/{key}/setup/access/preview', [$ms, 'preview']);
        Route::put('/modules/{key}/setup/access', [$ms, 'applyAccess'])->middleware('company.access:use-permission,roles.manage');
        Route::post('/modules/{key}/setup/steps', [$ms, 'step']);
        Route::post('/modules/{key}/setup/confirm', [$ms, 'confirm']);
        Route::get('/modules/{key}/deactivation-impact', [$ms, 'deactivationImpact']); // ADR-805
        // ADR-820 — besoins de données du module ↔ champs de la société (aucune copie, confirmation explicite)
        // ADR-821 — aperçu de ce qu'une activation / désactivation entraîne (dépendances, droits commerciaux)
        Route::get('/modules/{key}/activation-preview', [\App\Modules\Core\Modules\Http\ModuleDependencyController::class, 'activation']);
        $md = \App\Modules\Core\Modules\Http\ModuleDataNeedsController::class;
        Route::get('/modules/{key}/data-needs', [$md, 'show']);
        Route::put('/modules/{key}/data-needs/{need}', [$md, 'bind'])->where('need', '[a-z0-9_]+');
        Route::post('/modules/{key}/data-needs/{need}/field', [$md, 'createField'])->where('need', '[a-z0-9_]+');
    });
    // ADR-816 : devis et impact de désactivation = opérations d'administration ; le catalogue public
    // (GET /modules, états d'activation lus par toute l'application) reste ouvert.
    Route::get('/modules/quote', ModuleQuoteController::class)
        ->middleware('company.access:use-permission,modules.manage');
    Route::get('/modules/{key}/deactivation-preview', ModuleDeactivationPreviewController::class)
        ->middleware('company.access:use-permission,modules.manage');
});

// ─── Audit log (module-gated, admin permission) ─────────
Route::middleware('company.access:use-module,core.audit')->group(function () {
    Route::get('/audit', [CompanyAuditLogController::class, 'index'])
        ->middleware('company.access:use-permission,audit.view');
});

// ─── Shipments (module-gated) ─────────────────────────────
Route::middleware('company.access:use-module,logistics_shipments')->group(function () {
    // Management routes
    Route::get('/shipments', [ShipmentController::class, 'index'])
        ->middleware('company.access:use-permission,shipments.view')->middleware('module.history:logistics_shipments');
    Route::post('/shipments', [ShipmentController::class, 'store'])
        ->middleware('company.access:use-permission,shipments.create');
    Route::get('/shipments/assignees', [ShipmentController::class, 'assignees']) // ADR-822
        ->middleware(['company.access:use-permission,shipments.view', 'company.access:use-permission,shipments.assign']);
    Route::get('/shipments/{id}', [ShipmentController::class, 'show'])
        ->middleware('company.access:use-permission,shipments.view')->middleware('module.history:logistics_shipments');
    // ADR-806/807 — explicit server scopes. COLLECTIVE (any shipment of the company) = shipments.view + the
    // operation permission. OWN (« my deliveries ») = shipments.view_own + the operation, AND the resource
    // rule « assigned to me » checked on the locked row. A permission never replaces the assignment rule.
    // ADR-818 (chantier H) : planification (date, adresses, notes) tant que l'expédition n'est pas partie.
    Route::put('/shipments/{id}', [ShipmentController::class, 'update'])
        ->middleware(['company.access:use-permission,shipments.view', 'company.access:use-permission,shipments.create']);
    Route::put('/shipments/{id}/status', [ShipmentController::class, 'changeStatus'])
        ->middleware(['company.access:use-permission,shipments.view', 'company.access:use-permission,shipments.manage_status']);
    Route::post('/shipments/{id}/assign', [ShipmentController::class, 'assign'])
        ->middleware(['company.access:use-permission,shipments.view', 'company.access:use-permission,shipments.assign']);

    // Driver routes (strictly separated)
    Route::get('/my-deliveries', [MyDeliveryController::class, 'index'])
        ->middleware('company.access:use-permission,shipments.view_own')->middleware('module.history:logistics_shipments');
    Route::get('/my-deliveries/{id}', [MyDeliveryController::class, 'show'])
        ->middleware('company.access:use-permission,shipments.view_own')->middleware('module.history:logistics_shipments');
    Route::put('/my-deliveries/{id}/status', [MyDeliveryController::class, 'updateStatus'])
        ->middleware(['company.access:use-permission,shipments.view_own', 'company.access:use-permission,shipments.manage_status']);
    Route::post('/my-deliveries/{id}/undo-delivered', [MyDeliveryController::class, 'undoDelivered']) // ADR-962.4 (B5)
        ->middleware(['company.access:use-permission,shipments.view_own', 'company.access:use-permission,shipments.manage_status']);
});

// ── Support Tickets ─────────────────────────────────────────
Route::middleware('company.access:use-module,core.support')->group(function () {
    Route::get('/support/tickets', [SupportTicketController::class, 'index'])
        ->middleware('company.access:use-permission,support.view');
    Route::post('/support/tickets', [SupportTicketController::class, 'store'])
        ->middleware('company.access:use-permission,support.create');
    Route::get('/support/tickets/{id}', [SupportTicketController::class, 'show'])
        ->middleware('company.access:use-permission,support.view');
    Route::get('/support/tickets/{id}/messages', [SupportMessageController::class, 'index'])
        ->middleware('company.access:use-permission,support.view');
    Route::post('/support/tickets/{id}/messages', [SupportMessageController::class, 'store'])
        ->middleware('company.access:use-permission,support.create');
});

// ── ADR-868 — living core: transport config + resync (any active member; audience filtered per event) ──
Route::get('/live/config', [\App\Modules\Core\Live\Http\LiveController::class, 'config'])->middleware('throttle:30,1');
Route::get('/live/events', [\App\Modules\Core\Live\Http\LiveController::class, 'events'])->middleware('throttle:120,1');

// ── Workflow Rules (ADR-437) ─────────────────────────────────
Route::middleware('company.access:use-module,core.workflows')->group(function () {
    Route::middleware('company.access:use-permission,automations.view')->group(function () {
        Route::get('/workflows', [\App\Modules\Core\Automations\Http\WorkflowRuleController::class, 'index']);
        Route::get('/workflows/triggers', [\App\Modules\Core\Automations\Http\WorkflowRuleController::class, 'triggers']);
        Route::get('/workflows/{workflowRule}', [\App\Modules\Core\Automations\Http\WorkflowRuleController::class, 'show']);
        Route::get('/workflows/{workflowRule}/logs', [\App\Modules\Core\Automations\Http\WorkflowRuleController::class, 'logs']);
    });
    Route::middleware('company.access:use-permission,automations.manage')->group(function () {
        Route::post('/workflows', [\App\Modules\Core\Automations\Http\WorkflowRuleController::class, 'store']);
        Route::put('/workflows/{workflowRule}', [\App\Modules\Core\Automations\Http\WorkflowRuleController::class, 'update']);
        Route::delete('/workflows/{workflowRule}', [\App\Modules\Core\Automations\Http\WorkflowRuleController::class, 'destroy']);
    });
});

// ── ADR-819 : Workforce Parrainage (module workforce_referral) ──
Route::prefix('workforce/referrals')->middleware(['company.access:use-module,workforce_referral'])->group(function () {
    $c = \App\Modules\Workforce\Referral\Http\ReferralController::class;
    $perm = fn (string $p) => 'company.access:use-permission,'.$p;
    // Parrain (salarié)
    Route::get('mine', [$c, 'overview'])->middleware($perm('workforce_referral.refer'))->middleware('module.history:workforce_referral');
    Route::post('recommend', [$c, 'recommend'])->middleware([$perm('workforce_referral.refer'), 'throttle:20,1']);
    Route::post('share', [$c, 'share'])->middleware([$perm('workforce_referral.refer'), 'throttle:20,1']);
    Route::post('{id}/withdraw', [$c, 'withdraw'])->whereNumber('id')->middleware($perm('workforce_referral.refer'));
    // RH autorisés
    Route::get('/', [$c, 'index'])->middleware($perm('workforce_referral.review'))->middleware('module.history:workforce_referral');
    Route::get('{id}', [$c, 'show'])->whereNumber('id')->middleware($perm('workforce_referral.review'))->middleware('module.history:workforce_referral');
    Route::post('{id}/decision', [$c, 'decide'])->whereNumber('id')->middleware($perm('workforce_referral.review'));
    Route::post('{id}/convert', [$c, 'convert'])->whereNumber('id')->middleware([$perm('workforce_referral.review'), $perm('workforce.manage')]);
    // Réglages
    Route::get('settings', [$c, 'settings'])->middleware($perm('workforce_referral.manage'));
    Route::put('settings', [$c, 'saveSettings'])->middleware($perm('workforce_referral.manage'));
});

// ── ADR-792 (L2) : informations & documents demandés par poste — MODE PARALLÈLE (registre L1 uniquement) ──
Route::prefix('workforce/requirements')->middleware(['company.access:use-module,workforce', 'company.access:use-any-permission,settings.manage|documents.configure'])->group(function () {
    $c = \App\Modules\Workforce\Requirements\Http\RequirementConfigController::class;
    Route::get('/', [$c, 'index']);
    Route::get('/catalog', [$c, 'catalog']);
    Route::get('/legacy', [$c, 'legacy']);
    Route::get('/proposal', [$c, 'proposal']); // ADR-817 : reprise des règles des rôles, par poste (lecture seule)
    // ADR-818 : autorité des exigences de la société (rôle → poste), aperçu puis bascule explicite (settings.manage)
    Route::get('/authority', [\App\Modules\Workforce\Requirements\Http\RequirementAuthorityController::class, 'show']);
    Route::put('/authority', [\App\Modules\Workforce\Requirements\Http\RequirementAuthorityController::class, 'update'])->middleware('company.access:use-permission,settings.manage');
    Route::post('/preview', [$c, 'preview']);
    Route::post('/', [$c, 'save']);
    // ADR-794 (L4) : contributions des modules (aperçu + adoption explicite), même page, même mode parallèle
    $m = \App\Modules\Workforce\Requirements\Http\ModuleContributionController::class;
    Route::get('/modules', [$m, 'index']);
    Route::post('/modules/{module}/preview', [$m, 'preview'])->where('module', '[a-z0-9_]+');
    Route::post('/modules/{module}/decisions', [$m, 'decide'])->where('module', '[a-z0-9_]+');
    // ADR-955 (lot C) : pièces recommandées par le métier, par poste — aperçu puis adoption explicite (moteur des presets)
    Route::get('/recommended', [\App\Modules\Workforce\Requirements\Http\RecommendedRequirementsController::class, 'index']);
    Route::post('/recommended/adopt', [\App\Modules\Workforce\Requirements\Http\RecommendedRequirementsController::class, 'adopt']);
});

// ── Workforce Self-Service (P0 security: auto-resolve employee from auth) ──
// Module-gated but no specific permission — any company member with an active employee record can access
// ── ADR-869 — « Demandes & validations » : une seule boîte, visibilité par type = droit de décider + périmètre ──
Route::get('/workforce/requests', \App\Modules\Workforce\Requests\RequestsInboxController::class)->middleware('company.access:use-module,workforce');

Route::prefix('workforce/me')->middleware('company.access:use-module,workforce')->group(function () {
    Route::get('/', [\App\Modules\Workforce\Employees\Http\EmployeeSelfController::class, 'profile']);
    Route::get('/today', [\App\Modules\Workforce\Employees\Http\EmployeeSelfController::class, 'today']);
    Route::get('/shifts', [\App\Modules\Workforce\Employees\Http\EmployeeSelfController::class, 'shifts']);
    // ADR-904 — my presence incidents : why I am flagged, my justification (never a punch change)
    Route::get('/presence-incidents', [\App\Modules\Workforce\Presence\Http\MyPresenceIncidentController::class, 'index']);
    // C3 (ADR-907) — my canonical day (planned, worked, breaks, absences, missing time and its qualification)
    Route::get('/workday', [\App\Modules\Workforce\WorkDay\Http\WorkDayController::class, 'mine']);
    Route::post('/presence-incidents/{id}/justify', [\App\Modules\Workforce\Presence\Http\MyPresenceIncidentController::class, 'justify'])->whereNumber('id')->middleware('throttle:30,1');
    Route::get('/presence-incidents/{id}/document', [\App\Modules\Workforce\Presence\Http\MyPresenceIncidentController::class, 'document'])->whereNumber('id'); // ADR-962.76
    // ADR-962.79 (D4) — my professional incidents : told at once, I answer (observations, pieces), I may contest a fact
    Route::get('/work-incidents', [\App\Modules\Workforce\Discipline\Http\MyWorkIncidentController::class, 'index'])->middleware('company.access:use-module,workforce_incidents');
    Route::post('/work-incidents/{id}/observations', [\App\Modules\Workforce\Discipline\Http\MyWorkIncidentController::class, 'observe'])->whereNumber('id')->middleware(['company.access:use-module,workforce_incidents', 'throttle:30,1']);
    Route::get('/work-incidents/{id}/documents/{documentId}', [\App\Modules\Workforce\Discipline\Http\MyWorkIncidentController::class, 'document'])->whereNumber(['id', 'documentId'])->middleware('company.access:use-module,workforce_incidents');
    Route::get('/discipline-convocations/{caseId}/letter', [\App\Modules\Workforce\Discipline\Http\MyWorkIncidentController::class, 'convocationLetter'])->whereNumber('caseId')->middleware('company.access:use-module,workforce_discipline');
    Route::get('/discipline-sanctions/{sanctionId}/letter', [\App\Modules\Workforce\Discipline\Http\MyWorkIncidentController::class, 'sanctionLetter'])->whereNumber('sanctionId')->middleware('company.access:use-module,workforce_discipline');
    Route::post('/discipline-facts/{factId}/contest', [\App\Modules\Workforce\Discipline\Http\MyWorkIncidentController::class, 'contest'])->whereNumber('factId')->middleware(['company.access:use-module,workforce_discipline', 'throttle:30,1']);
    // ADR-870 — pointage soumis à la politique effective (mode, canal, géolocalisation proportionnée, QR du site)
    Route::post('/clock-in', [\App\Modules\Workforce\Time\Policies\SelfClockController::class, 'clockIn'])->middleware('throttle:30,1');
    Route::post('/clock-out', [\App\Modules\Workforce\Time\Policies\SelfClockController::class, 'clockOut'])->middleware('throttle:30,1');
    Route::get('/time-policy', [\App\Modules\Workforce\Time\Policies\TimePolicyController::class, 'mine']);
    Route::post('/day-declarations', [\App\Modules\Workforce\Time\Policies\TimePolicyController::class, 'declare'])->middleware('throttle:30,1');
    // C2.3 (ADR-907) — my tracking (mode, history, forfait counter) and my week of declarations
    Route::get('/tracking', [\App\Modules\Workforce\Time\Tracking\TrackingModeController::class, 'mine']);
    Route::post('/day-declarations/week', [\App\Modules\Workforce\Time\Tracking\TrackingModeController::class, 'myWeek'])->middleware('throttle:30,1');
    // Lot 1 (ADR-907) — my acts / services (declare, contest, cancel)
    Route::get('/acts', [\App\Modules\Workforce\Acts\ActController::class, 'mine']);
    Route::get('/absences', [\App\Modules\Workforce\Absences\AbsenceFileController::class, 'mine']); // Finalisation 2 : my absences and their files
    Route::post('/acts', [\App\Modules\Workforce\Acts\ActController::class, 'declareMine'])->middleware('throttle:60,1');
    Route::post('/acts/{id}/contest', [\App\Modules\Workforce\Acts\ActController::class, 'contest'])->whereNumber('id')->middleware('throttle:30,1');
    Route::post('/acts/{id}/cancel', [\App\Modules\Workforce\Acts\ActController::class, 'cancel'])->whereNumber('id')->middleware('throttle:30,1');
    // ADR-873 — mes notes de frais, annonces
    $ext = \App\Modules\Workforce\Extensions\ExtensionsController::class;
    Route::get('/expenses', [$ext, 'myExpenses']);
    Route::post('/expenses', [$ext, 'submitExpense'])->middleware('throttle:30,1');
    Route::post('/expenses/{id}/cancel', [$ext, 'cancelExpense'])->whereNumber('id');
    // ADR-898 — receipt : antivirus-analysed upload (refused without an engine), read back by the employee
    Route::post('/expenses/{id}/receipt', [\App\Modules\Workforce\Expenses\ExpenseReceiptController::class, 'attach'])->whereNumber('id')->middleware('throttle:20,1');
    Route::get('/expenses/{id}/receipt', [\App\Modules\Workforce\Expenses\ExpenseReceiptController::class, 'mine'])->whereNumber('id');
    Route::get('/announcements', [$ext, 'myAnnouncements']);
    Route::post('/announcements/{id}/ack', [$ext, 'acknowledge'])->whereNumber('id');
    Route::post('/break/start', [\App\Modules\Workforce\Employees\Http\EmployeeSelfController::class, 'startBreak']);
    Route::post('/break/end', [\App\Modules\Workforce\Employees\Http\EmployeeSelfController::class, 'endBreak']);
    Route::get('/leaves', [\App\Modules\Workforce\Employees\Http\EmployeeSelfController::class, 'leaves'])->middleware('company.access:use-module,workforce_leave'); // ADR-804
    Route::post('/leaves', [\App\Modules\Workforce\Employees\Http\EmployeeSelfController::class, 'createLeave'])->middleware('company.access:use-module,workforce_leave'); // ADR-804
    Route::post('/leaves/deduction-preview', [\App\Modules\Workforce\Employees\Http\EmployeeSelfController::class, 'leaveDeductionPreview'])->middleware('company.access:use-module,workforce_leave'); // ADR-779 // ADR-804
    Route::get('/leave-balances', [\App\Modules\Workforce\Employees\Http\EmployeeSelfController::class, 'leaveBalances'])->middleware('company.access:use-module,workforce_leave'); // ADR-804
    Route::get('/hours', \App\Modules\Workforce\Employees\Http\EmployeeSelfHoursController::class); // ADR-787 : mes heures
    Route::get('/hours/history', \App\Modules\Workforce\Employees\Http\EmployeeSelfTimeHistoryController::class)->middleware('throttle:60,1'); // MF-2 (J-09) : mes heures, jour par jour
    // ADR-869 — échanges / cessions de créneaux (self-service ; le collègue répond, un manager valide)
    $sw = \App\Modules\Workforce\Planning\Swaps\ShiftSwapController::class;
    Route::get('/shift-swaps', [$sw, 'mine'])->middleware('company.access:use-module,workforce_planning');
    Route::get('/shifts/{id}/swap-candidates', [$sw, 'candidates'])->whereNumber('id')->middleware('company.access:use-module,workforce_planning');
    Route::get('/shifts/{id}/swap-targets', [$sw, 'targets'])->whereNumber('id')->middleware('company.access:use-module,workforce_planning');
    Route::post('/shift-swaps', [$sw, 'propose'])->middleware(['company.access:use-module,workforce_planning', 'throttle:20,1']);
    Route::post('/shift-swaps/{id}/respond', [$sw, 'respond'])->whereNumber('id')->middleware('company.access:use-module,workforce_planning');
    Route::post('/shift-swaps/{id}/cancel', [$sw, 'cancel'])->whereNumber('id')->middleware('company.access:use-module,workforce_planning');
    Route::get('/documents', [\App\Modules\Workforce\Employees\Http\EmployeeSelfController::class, 'documents']);
    // ADR-771 : la personne télécharge SES documents générés (original ou version signée) — propriété.
    Route::get('/generated-documents/{id}/download', [\App\Modules\Workforce\Documents\Http\EmployeeGeneratedDocumentController::class, 'downloadOwn'])->whereNumber('id');
});

// ── Workforce Dashboard ──────────────────────────────────────
Route::prefix('workforce')->middleware('company.access:use-module,workforce')->group(function () {
    // ANO-017: company-wide workforce statistics are management data, not self-service.
    // Was module-only (any employee could read it); now requires workforce.view (owner bypasses).
    Route::get('dashboard/statistics', [\App\Modules\Workforce\Employees\Http\WorkforceDashboardController::class, 'statistics'])
        ->middleware('company.access:use-permission,workforce.view');
    // P2-A (ADR-682): action-oriented home priorities (authorized, manager-scoped, no salary).
    Route::get('dashboard/priorities', [\App\Modules\Workforce\Employees\Http\WorkforceDashboardController::class, 'priorities'])
        ->middleware('company.access:use-permission,workforce.view');
    // ADR-962.85 (D7) — document families customised from their module settings : module + permission of the family checked by the controller
    Route::get('template-families/{family}', [\App\Modules\Workforce\Documents\Http\TemplateFamilyController::class, 'index'])->where('family', 'discipline|exit');
    Route::post('template-families/{family}/customize', [\App\Modules\Workforce\Documents\Http\TemplateFamilyController::class, 'customize'])->where('family', 'discipline|exit');
    Route::post('template-families/{family}/restore', [\App\Modules\Workforce\Documents\Http\TemplateFamilyController::class, 'restore'])->where('family', 'discipline|exit');
    Route::get('template-families/{family}/{id}', [\App\Modules\Workforce\Documents\Http\TemplateFamilyController::class, 'show'])->where('family', 'discipline|exit')->whereNumber('id');
    Route::put('template-families/{family}/{id}', [\App\Modules\Workforce\Documents\Http\TemplateFamilyController::class, 'update'])->where('family', 'discipline|exit')->whereNumber('id');
    Route::post('template-families/{family}/{id}/publish', [\App\Modules\Workforce\Documents\Http\TemplateFamilyController::class, 'publish'])->where('family', 'discipline|exit')->whereNumber('id');
    Route::get('template-families/{family}/{id}/preview', [\App\Modules\Workforce\Documents\Http\TemplateFamilyController::class, 'preview'])->where('family', 'discipline|exit')->whereNumber('id');
});

// ── ADR-962.79 / 962.80 : Professional incidents (module workforce_incidents) and Discipline (workforce_discipline) ──
// the perimeter (declarer : his reports / reviewer : company ; never oneself) is applied by the controller (DisciplineAccess)
Route::prefix('workforce')->middleware('company.access:use-module,workforce_incidents')->group(function () {
    Route::get('work-incidents', [\App\Modules\Workforce\Discipline\Http\WorkIncidentController::class, 'index'])->middleware('company.access:use-any-permission,workforce_incidents.declare|workforce_incidents.review|workforce_incidents.view')->middleware('module.history:workforce_incidents');
    Route::post('work-incidents', [\App\Modules\Workforce\Discipline\Http\WorkIncidentController::class, 'store'])->middleware(['company.access:use-permission,workforce_incidents.declare', 'throttle:30,1']);
    Route::get('work-incidents/{id}', [\App\Modules\Workforce\Discipline\Http\WorkIncidentController::class, 'show'])->whereNumber('id')->middleware('company.access:use-any-permission,workforce_incidents.declare|workforce_incidents.review|workforce_incidents.view')->middleware('module.history:workforce_incidents');
    Route::get('work-incidents/{id}/documents/{documentId}', [\App\Modules\Workforce\Discipline\Http\WorkIncidentController::class, 'document'])->whereNumber(['id', 'documentId'])->middleware('company.access:use-any-permission,workforce_incidents.declare|workforce_incidents.review|workforce_incidents.view')->middleware('module.history:workforce_incidents');
    Route::post('work-incidents/{id}/qualify', [\App\Modules\Workforce\Discipline\Http\WorkIncidentController::class, 'qualify'])->whereNumber('id')->middleware('company.access:use-permission,workforce_incidents.review');
    Route::post('work-incidents/{id}/cancel', [\App\Modules\Workforce\Discipline\Http\WorkIncidentController::class, 'cancel'])->whereNumber('id')->middleware('company.access:use-permission,workforce_incidents.review');
});
Route::prefix('workforce')->middleware('company.access:use-module,workforce_discipline')->group(function () {
    Route::post('discipline-facts/{id}/known-on', [\App\Modules\Workforce\Discipline\Http\WorkIncidentController::class, 'factKnownOn'])->whereNumber('id')->middleware('company.access:use-permission,workforce_discipline.facts_review');
    Route::post('discipline-facts/{id}/confirm-known-on', [\App\Modules\Workforce\Discipline\Http\WorkIncidentController::class, 'factConfirmKnownOn'])->whereNumber('id')->middleware('company.access:use-permission,workforce_discipline.facts_review');
    // ADR-962.81 (D5a) — cases (preparation only) and the module settings
    Route::get('discipline/queue', [\App\Modules\Workforce\Discipline\Http\DisciplineCaseController::class, 'queue'])->middleware('company.access:use-any-permission,workforce_discipline.open|workforce_discipline.view|workforce_discipline.facts_review');
    Route::get('discipline-cases', [\App\Modules\Workforce\Discipline\Http\DisciplineCaseController::class, 'index'])->middleware('company.access:use-any-permission,workforce_discipline.open|workforce_discipline.view|workforce_discipline.facts_review')->middleware('module.history:workforce_discipline');
    Route::post('discipline-cases', [\App\Modules\Workforce\Discipline\Http\DisciplineCaseController::class, 'store'])->middleware(['company.access:use-permission,workforce_discipline.open', 'throttle:30,1']);
    Route::get('discipline-cases/{id}', [\App\Modules\Workforce\Discipline\Http\DisciplineCaseController::class, 'show'])->whereNumber('id')->middleware('company.access:use-any-permission,workforce_discipline.open|workforce_discipline.view|workforce_discipline.facts_review')->middleware('module.history:workforce_discipline');
    Route::post('discipline-cases/{id}/convoke', [\App\Modules\Workforce\Discipline\Http\DisciplineCaseController::class, 'convoke'])->whereNumber('id')->middleware('company.access:use-permission,workforce_discipline.open');
    Route::post('discipline-cases/{id}/interview', [\App\Modules\Workforce\Discipline\Http\DisciplineCaseController::class, 'interview'])->whereNumber('id')->middleware('company.access:use-permission,workforce_discipline.open');
    Route::post('discipline-cases/{id}/abandon', [\App\Modules\Workforce\Discipline\Http\DisciplineCaseController::class, 'abandon'])->whereNumber('id')->middleware('company.access:use-permission,workforce_discipline.open');
    Route::post('discipline-cases/{id}/close', [\App\Modules\Workforce\Discipline\Http\DisciplineCaseController::class, 'close'])->whereNumber('id')->middleware('company.access:use-permission,workforce_discipline.open');
    // ADR-962.82 (D5b1) — decision, approval, pronouncement (simplified path : with its notification), notification, receipt
    Route::post('discipline-cases/{id}/decide', [\App\Modules\Workforce\Discipline\Http\DisciplineSanctionController::class, 'decide'])->whereNumber('id')->middleware('company.access:use-permission,workforce_discipline.decide');
    Route::post('discipline-cases/{id}/approve', [\App\Modules\Workforce\Discipline\Http\DisciplineSanctionController::class, 'approve'])->whereNumber('id')->middleware('company.access:use-permission,workforce_discipline.decide');
    Route::post('discipline-cases/{id}/pronounce', [\App\Modules\Workforce\Discipline\Http\DisciplineSanctionController::class, 'pronounce'])->whereNumber('id')->middleware(['company.access:use-permission,workforce_discipline.decide', 'throttle:30,1']);
    Route::post('discipline-cases/{id}/notify', [\App\Modules\Workforce\Discipline\Http\DisciplineSanctionController::class, 'notify'])->whereNumber('id')->middleware(['company.access:use-permission,workforce_discipline.notify', 'throttle:30,1']);
    Route::post('discipline-cases/{id}/receipt', [\App\Modules\Workforce\Discipline\Http\DisciplineSanctionController::class, 'receipt'])->whereNumber('id')->middleware('company.access:use-permission,workforce_discipline.notify');
    Route::post('discipline-cases/{id}/letters/preview', [\App\Modules\Workforce\Discipline\Http\DisciplineSanctionController::class, 'letterPreview'])->whereNumber('id')->middleware(['company.access:use-any-permission,workforce_discipline.open|workforce_discipline.decide', 'throttle:60,1']);
    Route::post('discipline-cases/{id}/letters', [\App\Modules\Workforce\Discipline\Http\DisciplineSanctionController::class, 'letterPrepare'])->whereNumber('id')->middleware(['company.access:use-any-permission,workforce_discipline.open|workforce_discipline.decide', 'throttle:30,1']);
    Route::post('discipline-cases/{id}/remove-fact', [\App\Modules\Workforce\Discipline\Http\DisciplineCaseController::class, 'removeFact'])->whereNumber('id')->middleware(['company.access:use-permission,workforce_discipline.open', 'throttle:30,1']);
    Route::post('discipline-cases/{id}/cancel-sanction', [\App\Modules\Workforce\Discipline\Http\DisciplineSanctionController::class, 'cancel'])->whereNumber('id')->middleware(['company.access:use-permission,workforce_discipline.decide', 'throttle:30,1']);
    Route::get('discipline-cases/{id}/documents/{documentId}', [\App\Modules\Workforce\Discipline\Http\DisciplineSanctionController::class, 'document'])->whereNumber(['id', 'documentId'])->middleware('company.access:use-any-permission,workforce_discipline.open|workforce_discipline.view|workforce_discipline.facts_review')->middleware('module.history:workforce_discipline');
    Route::get('discipline/automation', [\App\Modules\Workforce\Discipline\Http\DisciplineAutomationController::class, 'show'])->middleware('company.access:use-permission,workforce_discipline.settings');
    Route::put('discipline/automation', [\App\Modules\Workforce\Discipline\Http\DisciplineAutomationController::class, 'switches'])->middleware('company.access:use-permission,workforce_discipline.settings');
    Route::post('discipline/automation/rules', [\App\Modules\Workforce\Discipline\Http\DisciplineAutomationController::class, 'saveRule'])->middleware('company.access:use-permission,workforce_discipline.settings');
    Route::put('discipline/automation/rules/{id}', [\App\Modules\Workforce\Discipline\Http\DisciplineAutomationController::class, 'saveRule'])->whereNumber('id')->middleware('company.access:use-permission,workforce_discipline.settings');
    Route::post('discipline/automation/preview', [\App\Modules\Workforce\Discipline\Http\DisciplineAutomationController::class, 'preview'])->middleware('company.access:use-permission,workforce_discipline.settings');
    Route::get('discipline/settings', [\App\Modules\Workforce\Discipline\Http\DisciplineCaseController::class, 'settings'])->middleware('company.access:use-permission,workforce_discipline.settings');
    Route::put('discipline/settings', [\App\Modules\Workforce\Discipline\Http\DisciplineCaseController::class, 'saveSettings'])->middleware('company.access:use-permission,workforce_discipline.settings');
    Route::post('discipline-facts/{id}/dismiss', [\App\Modules\Workforce\Discipline\Http\WorkIncidentController::class, 'factDismiss'])->whereNumber('id')->middleware('company.access:use-permission,workforce_discipline.facts_review');
    Route::post('discipline-facts/{id}/resolve-contest', [\App\Modules\Workforce\Discipline\Http\WorkIncidentController::class, 'factResolveContest'])->whereNumber('id')->middleware('company.access:use-permission,workforce_discipline.facts_review');
});

// ── Workforce ──────────────────────────────────────────────────
Route::prefix('workforce')->middleware('company.access:use-module,workforce')->group(function () {
    // ANO-014: these are MANAGEMENT endpoints. They were gated by module access only, so any
    // workforce-module member (e.g. a self-service employee) could create employees, generate
    // and approve timesheets, approve leave, etc. via the API — the frontend v-can merely hid
    // the buttons. Each route now also enforces the matching granular permission (mirrors v-can).
    // Owner bypasses all permission checks; self-service stays under the separate /workforce/me group.
    $perm = fn (string $key) => 'company.access:use-permission,'.$key;
    // ADR-767 : périmètre de DONNÉES d'une lecture directe d'un collaborateur (soi / rapports
    // directs / RH) — `workforce.view` donne l'action, pas la vue Company entière.
    $employeeScope = \App\Modules\Workforce\Security\EnsureEmployeeInScope::class;

    // Departments — view to read, manage to mutate
    Route::get('departments', [\App\Modules\Workforce\Employees\Http\DepartmentController::class, 'index'])->middleware($perm('workforce.view'));
    Route::post('departments', [\App\Modules\Workforce\Employees\Http\DepartmentController::class, 'store'])->middleware($perm('workforce.manage'));
    Route::put('departments/{id}', [\App\Modules\Workforce\Employees\Http\DepartmentController::class, 'update'])->middleware($perm('workforce.manage'));
    Route::delete('departments/{id}', [\App\Modules\Workforce\Employees\Http\DepartmentController::class, 'destroy'])->middleware($perm('workforce.manage'));

    // Paramètres RH — hub agrégateur (ADR-639 / W-B)
    Route::get('settings', [\App\Modules\Workforce\Settings\Http\WorkforceSettingsController::class, 'index'])->middleware(\App\Modules\Workforce\Settings\WorkforceSettingsAccess::middleware()); // ADR-914 A (DP-4)

    // Onboarding RH (ADR-637 / W-F) : état+contexte (view) ; démarrage/étapes/finalisation (manage)
    Route::get('onboarding', [\App\Modules\Workforce\Onboarding\Http\WorkforceOnboardingController::class, 'show'])->middleware($perm('workforce.view'));
    Route::post('onboarding/start', [\App\Modules\Workforce\Onboarding\Http\WorkforceOnboardingController::class, 'start'])->middleware($perm('workforce.manage'));
    Route::post('onboarding/step', [\App\Modules\Workforce\Onboarding\Http\WorkforceOnboardingController::class, 'completeStep'])->middleware($perm('workforce.manage'));
    Route::post('onboarding/defer', [\App\Modules\Workforce\Onboarding\Http\WorkforceOnboardingController::class, 'deferStep'])->middleware($perm('workforce.manage'));
    Route::post('onboarding/finish', [\App\Modules\Workforce\Onboarding\Http\WorkforceOnboardingController::class, 'finish'])->middleware($perm('workforce.manage'));

    // Organisation — presets (ADR-636 / W-E) : profil + aperçu read-only + application non destructive
    Route::get('organization/profile', [\App\Modules\Workforce\Organization\Http\OrganizationPresetController::class, 'profile'])->middleware($perm('workforce.view'));
    Route::put('organization/profile', [\App\Modules\Workforce\Organization\Http\OrganizationPresetController::class, 'setProfile'])->middleware($perm('workforce.manage'));
    Route::get('organization/preset/preview', [\App\Modules\Workforce\Organization\Http\OrganizationPresetController::class, 'preview'])->middleware($perm('workforce.view'));
    Route::post('organization/preset/apply', [\App\Modules\Workforce\Organization\Http\OrganizationPresetController::class, 'apply'])->middleware($perm('workforce.manage'));

    // Job Roles
    Route::get('job-roles', [\App\Modules\Workforce\Employees\Http\JobRoleController::class, 'index'])->middleware($perm('workforce.view'));
    // ADR-819 — personnes du poste, état de leur dossier, application explicite des exigences (aperçu puis confirmation)
    Route::get('job-roles/{id}/people-documents', [\App\Modules\Workforce\Requirements\Http\PositionApplicationController::class, 'show'])->whereNumber('id')->middleware([$perm('workforce.view'), $perm('documents.view')]);
    Route::post('job-roles/{id}/apply-requirements', [\App\Modules\Workforce\Requirements\Http\PositionApplicationController::class, 'apply'])->whereNumber('id')->middleware([$perm('workforce.view'), $perm('documents.manage')]);
    Route::post('job-roles', [\App\Modules\Workforce\Employees\Http\JobRoleController::class, 'store'])->middleware($perm('workforce.manage'));
    Route::put('job-roles/{id}', [\App\Modules\Workforce\Employees\Http\JobRoleController::class, 'update'])->middleware($perm('workforce.manage'));
    Route::delete('job-roles/{id}', [\App\Modules\Workforce\Employees\Http\JobRoleController::class, 'destroy'])->middleware($perm('workforce.manage'));

    // Employees — view to read, manage to mutate
    // Workforce configuration cockpit (§8) — read = view, write = manage (mandatory rules
    // additionally protected in the resolver). Isolated per Company via CompanyScope.
    Route::get('config/breaks', [\App\Modules\Workforce\Employees\Http\WorkforceConfigController::class, 'breaks'])->middleware(\App\Modules\Workforce\Settings\WorkforceSettingsAccess::middleware()); // ADR-914 A (DP-4)
    Route::put('config/breaks/{rule}', [\App\Modules\Workforce\Employees\Http\WorkforceConfigController::class, 'setBreak'])->middleware($perm('workforce.manage'));
    Route::get('config/work-time', [\App\Modules\Workforce\Employees\Http\WorkforceConfigController::class, 'workTime'])->middleware(\App\Modules\Workforce\Settings\WorkforceSettingsAccess::middleware()); // ADR-914 A (DP-4)
    Route::put('config/work-time/{rule}', [\App\Modules\Workforce\Employees\Http\WorkforceConfigController::class, 'setWorkTime'])->middleware($perm('workforce.manage'));
    // W-G4B : premier jour de semaine (préférence Company explicite).
    // ADR-874 — Vue RH (cockpit opérationnel, périmètre du lecteur)
    Route::get('cockpit', \App\Modules\Workforce\Cockpit\HrCockpitController::class)->middleware($perm('workforce.view'));
    // ADR-873 — décision des notes de frais, annonces, reporting RH (collectif = « voir tout », contrôlé au contrôleur)
    $ext = \App\Modules\Workforce\Extensions\ExtensionsController::class;
    Route::post('expenses/{id}/decide', [$ext, 'decideExpense'])->whereNumber('id')->middleware($perm('workforce.expenses_approve'));
    Route::get('expenses/{id}/receipt', [\App\Modules\Workforce\Expenses\ExpenseReceiptController::class, 'show'])->whereNumber('id')->middleware($perm('workforce.expenses_approve')); // ADR-898
    Route::get('announcements', [$ext, 'announcements'])->middleware($perm('workforce.view'))->middleware('company.access:use-any-permission,workforce.announcements_manage|workforce.view_all'); // ADR-914 A (FA-06)
    Route::post('announcements', [$ext, 'publish'])->middleware([$perm('workforce.announcements_manage'), 'throttle:20,1']);
    Route::get('reporting', [$ext, 'report'])->middleware($perm('workforce.view'));
    // ADR-870 — politiques de suivi du temps (lecture workforce.view, écriture workforce.manage), déclarations
    // journalières (mode B), positions de pointage (droit dédié, consultation journalisée), QR de site.
    $tp = \App\Modules\Workforce\Time\Policies\TimePolicyController::class;
    Route::get('time-policies', [$tp, 'index'])->middleware(\App\Modules\Workforce\Settings\WorkforceSettingsAccess::middleware()); // ADR-914 A (DP-4)
    Route::post('time-policies', [$tp, 'store'])->middleware($perm('workforce.manage'));
    Route::put('time-policies/{id}', [$tp, 'update'])->whereNumber('id')->middleware($perm('workforce.manage'));
    Route::post('time-policies/{id}/default', [$tp, 'makeDefault'])->whereNumber('id')->middleware($perm('workforce.manage'));
    Route::post('time-policies/assign', [$tp, 'assign'])->middleware($perm('workforce.manage'));
    Route::get('employees/{employeeId}/time-policy', [$tp, 'effective'])->whereNumber('employeeId')->middleware($perm('workforce.view'));
    // C2.3 (ADR-907) — tracking of one person (mode, origin, history, rights, counter, reviews) ; declare for a colleague
    $tm = \App\Modules\Workforce\Time\Tracking\TrackingModeController::class;
    Route::get('employees/{employeeId}/tracking', [$tm, 'show'])->whereNumber('employeeId')->middleware($perm('workforce.view'));
    Route::post('employees/{employeeId}/day-declarations', [$tm, 'declareFor'])->whereNumber('employeeId')->middleware([$perm('workforce.time_manage'), 'throttle:30,1']);
    Route::post('employees/{employeeId}/workload-reviews', [$tm, 'storeReview'])->whereNumber('employeeId')->middleware($perm('workforce.view'));
    Route::post('day-declarations/{id}/decide', [$tp, 'decideDay'])->whereNumber('id')->middleware($perm('workforce.view')); // + timesheet_approve(_team) checked in the controller
    // Lot 1 (ADR-907) — acts / services : catalogue + dated rates, acts of a person, decisions, exports, worker status
    $ac = \App\Modules\Workforce\Acts\ActController::class;
    Route::get('acts/catalogue', [$ac, 'catalogue'])->middleware(\App\Modules\Workforce\Settings\WorkforceSettingsAccess::middleware()); // ADR-914 A (DP-4)
    Route::post('acts/types', [$ac, 'storeType'])->middleware($perm('workforce.manage'));
    Route::put('acts/types/{id}', [$ac, 'storeType'])->whereNumber('id')->middleware($perm('workforce.manage'));
    Route::post('acts/rates', [$ac, 'storeRate'])->middleware([$perm('workforce.manage'), $perm('workforce.compensation_manage')]); // ADR-966.18 : a rate is pay
    Route::get('acts/export', [$ac, 'export'])->middleware($perm('workforce.view'));
    Route::get('employees/{employeeId}/acts', [$ac, 'forEmployee'])->whereNumber('employeeId')->middleware($perm('workforce.view'));
    Route::post('employees/{employeeId}/acts', [$ac, 'declareFor'])->whereNumber('employeeId')->middleware([$perm('workforce.time_manage'), 'throttle:60,1']);
    Route::put('employees/{employeeId}/worker-status', [$ac, 'setStatus'])->whereNumber('employeeId')->middleware($perm('workforce.manage'));
    Route::post('acts/{id}/decide', [$ac, 'decide'])->whereNumber('id')->middleware($perm('workforce.view')); // + approval perimeter checked in the controller
    Route::post('acts/{id}/cancel', [$ac, 'cancel'])->whereNumber('id')->middleware($perm('workforce.view'));
    Route::post('acts/{id}/rectify', [$ac, 'rectify'])->whereNumber('id')->middleware($perm('workforce.time_manage'));
    // Lot 2 (ADR-907) — complementary functions of a person (main position kept), dated, suspendable ; functions held on a day
    $fn = \App\Modules\Workforce\Functions\EmployeeFunctionController::class;
    Route::get('employees/{employeeId}/functions', [$fn, 'index'])->whereNumber('employeeId')->middleware($perm('workforce.view'));
    Route::post('employees/{employeeId}/functions', [$fn, 'store'])->whereNumber('employeeId')->middleware($perm('workforce.manage'));
    Route::post('functions/{id}/{action}', [$fn, 'transition'])->whereNumber('id')->middleware($perm('workforce.manage'));
    // Lot 3 (ADR-907) — the supporting document of an absence (fail-closed antivirus) ; the person or a leave reader in perimeter
    Route::post('absences/{leaveId}/justification', [\App\Modules\Workforce\Absences\AbsenceJustificationController::class, 'store'])->whereNumber('leaveId')->middleware('throttle:20,1');
    Route::get('absences/{leaveId}/justification', [\App\Modules\Workforce\Absences\AbsenceJustificationController::class, 'show'])->whereNumber('leaveId');
    // Finalisation 2 (ADR-908) — the absence file : dimensions, documents (versions, review), requests, extension, stoppage / AT-MP
    $af = \App\Modules\Workforce\Absences\AbsenceFileController::class;
    // ADR-910 R3 (GA-09) — the queue of absence files (documents to review, late, expected, refused, undecided)
    Route::get('absences', [\App\Modules\Workforce\Absences\AbsenceQueueController::class, 'index'])->middleware('company.access:use-any-permission,workforce.leave_approve|workforce.leave_manage');
    Route::get('absences/{leaveId}', [$af, 'show'])->whereNumber('leaveId');
    Route::post('absences/{leaveId}/documents', [$af, 'upload'])->whereNumber('leaveId')->middleware('throttle:20,1');
    Route::get('absences/{leaveId}/documents/{docId}', [$af, 'document'])->whereNumber(['leaveId', 'docId']);
    Route::post('absences/{leaveId}/documents/{docId}/review', [$af, 'review'])->whereNumber(['leaveId', 'docId']);
    Route::post('absences/{leaveId}/request-document', [$af, 'requestDocument'])->whereNumber('leaveId');
    Route::post('absences/{leaveId}/authorization', [$af, 'authorization'])->whereNumber('leaveId');
    Route::post('absences/{leaveId}/extend', [$af, 'extend'])->whereNumber('leaveId')->middleware('throttle:20,1');
    Route::put('absences/{leaveId}/stoppage', [$af, 'stoppage'])->whereNumber('leaveId');
    // Lot 5 (C4, ADR-908) — counting explained, comparative simulation, dated switch per Company
    $ct = \App\Modules\Workforce\Counting\CountingController::class;
    Route::get('employees/{employeeId}/counting', [$ct, 'forEmployee'])->whereNumber('employeeId')->middleware($perm('workforce.view'));
    Route::get('counting/state', [$ct, 'state'])->middleware('company.access:use-any-permission,workforce.view|workforce.payroll_prepare'); // ADR-910 R1 : the pre-payroll's counting panel (pay role)
    Route::post('counting/simulate', [$ct, 'simulate'])->middleware([$perm('workforce.payroll_prepare'), 'throttle:10,1']);
    Route::post('counting/switch', [$ct, 'switch'])->middleware($perm('workforce.manage'));
    Route::get('time-entries/{entryId}/position', [$tp, 'position'])->whereNumber('entryId')->middleware($perm('workforce.time_geo_view'));
    Route::post('locations/{locationId}/site-qr', [$tp, 'siteQr'])->whereNumber('locationId')->middleware($perm('workforce.manage'));
    Route::get('config/week-start', [\App\Modules\Workforce\Employees\Http\WorkforceConfigController::class, 'weekStart'])->middleware($perm('workforce.view'));
    // ADR-799 — assistant « Temps de travail » : cadre confirmé par la société, rythme, repos, horaires, comportement
    Route::get('working-time-setup', [\App\Modules\Workforce\Settings\Http\WorkingTimeSetupController::class, 'show'])->middleware(\App\Modules\Workforce\Settings\WorkforceSettingsAccess::middleware()); // ADR-914 A (DP-4)
    Route::put('working-time-setup', [\App\Modules\Workforce\Settings\Http\WorkingTimeSetupController::class, 'save'])->middleware($perm('workforce.manage'));
    Route::post('working-time-setup/convention', [\App\Modules\Workforce\Settings\Http\WorkingTimeSetupController::class, 'confirmConvention'])->middleware($perm('workforce.manage'));
    Route::get('working-time-setup/conventions/search', [\App\Modules\Workforce\Settings\Http\WorkingTimeSetupController::class, 'searchConventions'])->middleware($perm('workforce.manage'))->middleware('throttle:60,1,convention-search'); // ADR-938
    // ADR-916 — the convention changes of the company : seen by who reads the HR settings, decided by who manages them
    Route::get('convention-changes', [\App\Modules\Workforce\Conventions\Http\ConventionChangesController::class, 'index'])->middleware(\App\Modules\Workforce\Settings\WorkforceSettingsAccess::middleware());
    // ADR-918 — the company's convention situation (sub-sector, establishments, alignment proposals)
    Route::get('convention-setup', [\App\Modules\Workforce\Conventions\Http\ConventionSetupController::class, 'show'])->middleware(\App\Modules\Workforce\Settings\WorkforceSettingsAccess::middleware());
    Route::put('convention-setup', [\App\Modules\Workforce\Conventions\Http\ConventionSetupController::class, 'update'])->middleware($perm('workforce.manage'));
    Route::post('convention-setup/align', [\App\Modules\Workforce\Conventions\Http\ConventionSetupController::class, 'align'])->middleware($perm('workforce.manage'));
    Route::get('convention-setup/rules', [\App\Modules\Workforce\Conventions\Http\ConventionSetupController::class, 'rules'])->middleware(\App\Modules\Workforce\Settings\WorkforceSettingsAccess::middleware()); // ADR-921
    Route::get('convention-setup/compliance', [\App\Modules\Workforce\Conventions\Http\ConventionSetupController::class, 'compliance'])->middleware(\App\Modules\Workforce\Settings\WorkforceSettingsAccess::middleware()); // ADR-922
    Route::post('convention-setup/rules/{key}/revert', [\App\Modules\Workforce\Conventions\Http\ConventionSetupController::class, 'revert'])->where('key', '[a-z_]+')->middleware($perm('workforce.manage')); // ADR-921
    Route::post('convention-changes/{impact}/decision', [\App\Modules\Workforce\Conventions\Http\ConventionChangesController::class, 'decide'])->whereNumber('impact')->middleware($perm('workforce.manage'));
    Route::put('config/week-start', [\App\Modules\Workforce\Employees\Http\WorkforceConfigController::class, 'setWeekStart'])->middleware($perm('workforce.manage'));
    // C3 (ADR-907) — canonical day of an employee : read (time scope), absence declared by a manager (leave approval +
    // leave scope, leave module), regularisation after validation (time management + time scope)
    Route::get('employees/{employeeId}/workday', [\App\Modules\Workforce\WorkDay\Http\WorkDayController::class, 'show'])->whereNumber('employeeId')->middleware($perm('workforce.view'));
    Route::post('employees/{employeeId}/workday/absence', [\App\Modules\Workforce\WorkDay\Http\WorkDayController::class, 'declareAbsence'])->whereNumber('employeeId')
        ->middleware([$perm('workforce.leave_approve'), 'company.access:use-module,workforce_leave']);
    Route::post('employees/{employeeId}/workday/regularizations', [\App\Modules\Workforce\WorkDay\Http\WorkDayController::class, 'regularize'])->whereNumber('employeeId')
        ->middleware($perm('workforce.time_manage'));
    // C1 (ADR-907, D07 / D51–D54) — establishments of the company (legal entity, subdivision, time zone)
    Route::get('establishments', [\App\Modules\Workforce\Organization\Http\EstablishmentController::class, 'index'])->middleware($perm('workforce.view'));
    Route::post('establishments', [\App\Modules\Workforce\Organization\Http\EstablishmentController::class, 'store'])->middleware($perm('workforce.manage'));
    Route::post('establishments/from-head-office', [\App\Modules\Workforce\Organization\Http\EstablishmentController::class, 'fromHeadOffice'])->middleware($perm('workforce.manage')); // ADR-954.6
    Route::put('establishments/{id}', [\App\Modules\Workforce\Organization\Http\EstablishmentController::class, 'update'])->whereNumber('id')->middleware($perm('workforce.manage'));
    Route::post('establishments/{id}/archive', [\App\Modules\Workforce\Organization\Http\EstablishmentController::class, 'archive'])->whereNumber('id')->middleware($perm('workforce.manage'));

    Route::get('employees/summary', [\App\Modules\Workforce\Employees\Http\EmployeeController::class, 'summary'])->middleware($perm('workforce.view'));
    Route::get('employees', [\App\Modules\Workforce\Employees\Http\EmployeeController::class, 'index'])->middleware($perm('workforce.view'));
    Route::post('employees', [\App\Modules\Workforce\Employees\Http\EmployeeController::class, 'store'])->middleware($perm('workforce.manage'));
    // W-G2 (ADR-642) — export / import / actions groupées (segments statiques AVANT employees/{id}).
    Route::get('employees/export', [\App\Modules\Workforce\Employees\Http\EmployeeController::class, 'export'])->middleware($perm('workforce.export'));
    // ADR-844 (Leezr 4.2 M7, FUN-06) — time / planning / absence exports by period (same right as the employees export)
    Route::get('exports/time/preview', [\App\Modules\Workforce\Exports\Http\TimeExportController::class, 'preview'])->middleware([$perm('workforce.export'), 'throttle:60,1']);
    Route::get('exports/time/download', [\App\Modules\Workforce\Exports\Http\TimeExportController::class, 'download'])->middleware([$perm('workforce.export'), 'throttle:20,1']);
    Route::get('employees/import/template', [\App\Modules\Workforce\Employees\Http\EmployeeController::class, 'importTemplate'])->middleware($perm('workforce.import'));
    Route::post('employees/import/preview', [\App\Modules\Workforce\Employees\Http\EmployeeController::class, 'importPreview'])->middleware($perm('workforce.import'));
    Route::post('employees/import', [\App\Modules\Workforce\Employees\Http\EmployeeController::class, 'import'])->middleware($perm('workforce.import'));
    Route::post('employees/bulk/preview', [\App\Modules\Workforce\Employees\Http\EmployeeController::class, 'bulkPreview'])->middleware($perm('workforce.manage'));
    Route::post('employees/bulk', [\App\Modules\Workforce\Employees\Http\EmployeeController::class, 'bulk'])->middleware($perm('workforce.manage'));
    // ADR-768 (M7 LOT 2) — pont EXPLICITE compte ↔ fiche RH (jamais par nom/e-mail). Deux facettes
    // requises : RH (`workforce.manage`) ET comptes (`members.view` pour choisir, `members.manage` pour lier).
    Route::get('employees/link-candidates', [\App\Modules\Workforce\Employees\Http\EmployeeAccountLinkController::class, 'candidates'])->middleware([$perm('workforce.manage'), $perm('members.view')]);
    Route::post('employees/from-member', [\App\Modules\Workforce\Employees\Http\EmployeeAccountLinkController::class, 'createForMember'])->middleware([$perm('workforce.manage'), $perm('members.view')]);
    Route::post('employees/{id}/link-account', [\App\Modules\Workforce\Employees\Http\EmployeeAccountLinkController::class, 'linkAccount'])->whereNumber('id')->middleware([$perm('workforce.manage'), $perm('members.manage'), $employeeScope]); // ADR-962.13
    // ADR-640 (W-C) — fiche unifiée : autorisation de scope (soi/rapport/RH) dans le contrôleur
    Route::get('employees/{id}/file', [\App\Modules\Workforce\Employees\Http\EmployeeController::class, 'file']);
    Route::get('employees/{id}', [\App\Modules\Workforce\Employees\Http\EmployeeController::class, 'show'])->middleware([$perm('workforce.view'), $employeeScope]);
    Route::put('employees/{id}', [\App\Modules\Workforce\Employees\Http\EmployeeController::class, 'update'])->middleware([$perm('workforce.manage'), $employeeScope]); // ADR-962.12 : perimeter too
    // ADR-796 (L6) : dossiers d'intégration (RH) — workforce.manage ; préfixe distinct de l'assistant `onboarding` existant
    $onb = \App\Modules\Workforce\Onboarding\Http\OnboardingController::class;
    Route::get('onboarding-files', [$onb, 'index'])->middleware($perm('workforce.manage'));
    Route::get('onboarding-files/proposal', [$onb, 'proposal'])->middleware($perm('workforce.manage'));
    Route::post('onboarding-files', [$onb, 'store'])->middleware([$perm('workforce.manage'), 'throttle:30,1']);
    Route::get('onboarding-files/{id}', [$onb, 'show'])->whereNumber('id')->middleware($perm('workforce.manage'));
    Route::get('onboarding-files/{id}/file', [\App\Modules\Workforce\Onboarding\Http\HiringFileController::class, 'show'])->whereNumber('id')->middleware($perm('workforce.manage')); // ADR-819 dossier d'embauche
    Route::post('onboarding-files/{id}/dpae', [\App\Modules\Workforce\Onboarding\Http\HiringFileController::class, 'recordDpae'])->whereNumber('id')->middleware($perm('workforce.manage')); // M-D.2 DPAE (formalité manuelle)
    Route::get('onboarding-files/{id}/dpae/{record}/proof', [\App\Modules\Workforce\Onboarding\Http\HiringFileController::class, 'dpaeProof'])->whereNumber(['id', 'record'])->middleware($perm('workforce.manage'));
    Route::put('onboarding-files/{id}/items', [$onb, 'revise'])->whereNumber('id')->middleware([$perm('workforce.manage'), \App\Modules\Workforce\Onboarding\Http\EnsureHiringFileRevision::class]);
    Route::post('onboarding-files/{id}/link', [$onb, 'link'])->whereNumber('id')->middleware([$perm('workforce.manage'), 'throttle:20,1']);
    Route::post('onboarding-files/{id}/revoke', [$onb, 'revoke'])->whereNumber('id')->middleware([$perm('workforce.manage'), \App\Modules\Workforce\Onboarding\Http\EnsureHiringFileRevision::class]);
    Route::post('onboarding-files/{id}/request-changes', [$onb, 'requestChanges'])->whereNumber('id')->middleware([$perm('workforce.manage'), \App\Modules\Workforce\Onboarding\Http\EnsureHiringFileRevision::class]);
    Route::post('onboarding-files/{id}/validate', [$onb, 'validateFile'])->whereNumber('id')->middleware([$perm('workforce.manage'), \App\Modules\Workforce\Onboarding\Http\EnsureHiringFileRevision::class]);
    Route::post('onboarding-files/{id}/on-site', [$onb, 'onSite'])->whereNumber('id')->middleware([$perm('workforce.manage'), 'throttle:20,1']); // ADR-818
    Route::post('onboarding-files/{id}/finalize', [$onb, 'finalize'])->whereNumber('id')->middleware([$perm('workforce.manage'), \App\Modules\Workforce\Onboarding\Http\EnsureHiringFileRevision::class]); // ADR-818
    // ADR-796.1 — envoi par e-mail, changement d'adresse, prévisualisation de révision, nouvelle analyse
    Route::post('onboarding-files/{id}/send', [$onb, 'send'])->whereNumber('id')->middleware([$perm('workforce.manage'), 'throttle:10,1']);
    Route::put('onboarding-files/{id}/contact', [$onb, 'contact'])->whereNumber('id')->middleware([$perm('workforce.manage'), 'throttle:20,1']);
    Route::post('onboarding-files/{id}/items/preview', [$onb, 'previewRevision'])->whereNumber('id')->middleware($perm('workforce.manage'));
    Route::post('onboarding-files/{id}/uploads/{upload}/rescan', [$onb, 'rescan'])->whereNumber('id')->whereNumber('upload')->middleware([$perm('workforce.manage'), 'throttle:10,1']);

    // ADR-795 (L5) : champs dynamiques de la fiche salarié, avec ou sans compte (facette RH)
    Route::get('employees/{id}/fields', [\App\Modules\Workforce\Employees\Http\EmployeeFieldController::class, 'show'])->whereNumber('id')->middleware([$perm('workforce.view'), $employeeScope]);
    Route::put('employees/{id}/fields', [\App\Modules\Workforce\Employees\Http\EmployeeFieldController::class, 'update'])->whereNumber('id')->middleware([$perm('workforce.manage'), $employeeScope]); // ADR-962.13
    Route::post('employees/{id}/terminate', [\App\Modules\Workforce\Employees\Http\EmployeeController::class, 'terminate'])->middleware([$perm('workforce.manage'), $employeeScope]); // ADR-962.13
    // ADR-940 (ADR-937 P1-B) — dated departure (schedule / correct / cancel), its impacts, rehire on the same file
    $dc = \App\Modules\Workforce\Departures\Http\DepartureController::class;
    Route::post('employees/{id}/departure', [$dc, 'store'])->whereNumber('id')->middleware([$perm('workforce.manage'), $employeeScope]);
    Route::put('employees/{id}/departure', [$dc, 'update'])->whereNumber('id')->middleware([$perm('workforce.manage'), $employeeScope]);
    Route::delete('employees/{id}/departure', [$dc, 'destroy'])->whereNumber('id')->middleware([$perm('workforce.manage'), $employeeScope]);
    Route::get('employees/{id}/departure/preview', [$dc, 'preview'])->whereNumber('id')->middleware([$perm('workforce.manage'), $employeeScope]); // ADR-941
    Route::get('employees/{id}/departure/impacts', [$dc, 'impacts'])->whereNumber('id')->middleware([$perm('workforce.manage'), $employeeScope]);
    // ADR-942 — end-of-contract settlement (amounts : compensation permission ; validation : payroll validation right)
    $xs = \App\Modules\Workforce\Departures\Http\ExitSettlementController::class;
    Route::get('employees/{id}/exit-settlement', [$xs, 'show'])->whereNumber('id')->middleware([$perm('workforce.manage'), $employeeScope]);
    Route::post('employees/{id}/exit-settlement/compute', [$xs, 'compute'])->whereNumber('id')->middleware([$perm('workforce.manage'), $employeeScope]);
    Route::post('employees/{id}/exit-settlement/inputs', [$xs, 'input'])->whereNumber('id')->middleware([$perm('workforce.manage'), $employeeScope]);
    Route::post('employees/{id}/exit-settlement/items/{key}/validate', [$xs, 'validateItem'])->whereNumber('id')->middleware([$perm('workforce.manage'), $employeeScope]);
    Route::post('employees/{id}/exit-settlement/items/{key}/reopen', [$xs, 'reopen'])->whereNumber('id')->middleware([$perm('workforce.manage'), $employeeScope]);
    Route::post('employees/{id}/exit-settlement/transmit', [$xs, 'transmit'])->whereNumber('id')->middleware([$perm('workforce.manage'), $employeeScope]);
    // ADR-943 — exit documents (existing document engine ; pay-carrying documents : compensation permission)
    $xd = \App\Modules\Workforce\Departures\Http\ExitDocumentController::class;
    $kinds = 'work_certificate|settlement_receipt|unemployment_certificate';
    Route::get('employees/{id}/exit-documents', [$xd, 'index'])->whereNumber('id')->middleware([$perm('workforce.manage'), $employeeScope]);
    Route::get('employees/{id}/exit-documents/{kind}/preview', [$xd, 'preview'])->whereNumber('id')->where('kind', $kinds)->middleware([$perm('workforce.manage'), $employeeScope]);
    Route::post('employees/{id}/exit-documents/{kind}/generate', [$xd, 'generate'])->whereNumber('id')->where('kind', $kinds)->middleware([$perm('workforce.manage'), $employeeScope, 'throttle:20,1']);
    Route::post('employees/{id}/exit-documents/{kind}/corrections', [$xd, 'correct'])->whereNumber('id')->where('kind', $kinds)->middleware([$perm('workforce.manage'), $employeeScope]);
    Route::post('employees/{id}/exit-documents/{kind}/validate', [$xd, 'validateDocument'])->whereNumber('id')->where('kind', $kinds)->middleware([$perm('workforce.manage'), $employeeScope]);
    Route::post('employees/{id}/exit-documents/{kind}/hand-over', [$xd, 'handOver'])->whereNumber('id')->where('kind', $kinds)->middleware([$perm('workforce.manage'), $employeeScope]);
    Route::post('employees/{id}/exit-documents/settlement_receipt/payment-confirmation', [$xd, 'confirmPayment'])->whereNumber('id')->middleware([$perm('workforce.manage'), $employeeScope, 'throttle:20,1']); // ADR-944
    Route::post('employees/{id}/exit-documents/unemployment_certificate/official', [$xd, 'attachOfficial'])->whereNumber('id')->middleware([$perm('workforce.manage'), $employeeScope, 'throttle:10,1']);
    Route::get('employees/{id}/exit-documents/{kind}/versions/{documentId}/download', [$xd, 'download'])->whereNumber('id')->whereNumber('documentId')->where('kind', $kinds)->middleware([$perm('workforce.manage'), $employeeScope]);
    Route::post('employees/{id}/rehire', [$dc, 'rehire'])->whereNumber('id')->middleware([$perm('workforce.manage'), $employeeScope]);
    // W-HR-UX-3 — accès à l'espace collaborateur depuis la fiche (réutilise l'invitation Members, gated members.invite).
    // ADR-771 : l'état d'accès (e-mail du compte, statut, rôle, motif de suspension) est une donnée de
    // COMPTE — facette comptes, plus `workforce.view`. Un gestionnaire de comptes sans droit RH y accède.
    Route::get('employees/{id}/access', [\App\Modules\Workforce\Employees\Http\EmployeeAccessController::class, 'accessStatus'])->whereNumber('id')->middleware('company.access:use-any-permission,members.view|members.invite|members.manage');
    Route::post('employees/{id}/access', [\App\Modules\Workforce\Employees\Http\EmployeeAccessController::class, 'grantAccess'])->whereNumber('id')->middleware($perm('members.invite'));
    Route::post('employees/{id}/access/resend', [\App\Modules\Workforce\Employees\Http\EmployeeAccessController::class, 'resendAccess'])->whereNumber('id')->middleware($perm('members.invite'));
    // SECURITY-1 (ADR-688): access lifecycle — sensitive, gated members.manage.
    Route::post('employees/{id}/access/suspend', [\App\Modules\Workforce\Employees\Http\EmployeeAccessController::class, 'suspendAccess'])->whereNumber('id')->middleware($perm('members.manage'));
    Route::post('employees/{id}/access/restore', [\App\Modules\Workforce\Employees\Http\EmployeeAccessController::class, 'restoreAccess'])->whereNumber('id')->middleware($perm('members.manage'));
    Route::post('employees/{id}/access/revoke', [\App\Modules\Workforce\Employees\Http\EmployeeAccessController::class, 'revokeAccess'])->whereNumber('id')->middleware($perm('members.manage'));

    // Contracts — view to read, contracts to create/activate
    Route::get('contracts', [\App\Modules\Workforce\Employees\Http\ContractController::class, 'register'])->middleware($perm('workforce.view'))->middleware($perm('workforce.contracts')); // ADR-914 A (FA-06) : the register needs the contract right // ADR-822 : registre
    Route::get('employees/{employeeId}/contracts', [\App\Modules\Workforce\Employees\Http\ContractController::class, 'index'])->middleware([$perm('workforce.view'), $employeeScope]);
    // ADR-867 — avenants : situation à une date (lecture) et cycle de vie (écriture, verrou + version)
    $am = \App\Modules\Workforce\Contract\Amendments\AmendmentController::class;
    // C2 (ADR-907) — regulatory context at a date (read) ; HR confirms a term Leezr only proposed (fills an empty term once)
    Route::get('employees/{employeeId}/regulatory-context', [\App\Modules\Workforce\Contract\Http\RegulatoryContextController::class, 'show'])->whereNumber('employeeId')->middleware([$perm('workforce.view'), $employeeScope]);
    Route::post('employees/{employeeId}/contracts/{contractId}/confirm-terms', [\App\Modules\Workforce\Contract\Http\RegulatoryContextController::class, 'confirm'])->whereNumber(['employeeId', 'contractId'])->middleware([$perm('workforce.contracts'), $employeeScope]);
    Route::get('employees/{employeeId}/amendments', [$am, 'index'])->whereNumber('employeeId')->middleware([$perm('workforce.view'), $employeeScope]);
    Route::post('employees/{employeeId}/contracts/{contractId}/amendments', [$am, 'store'])->whereNumber(['employeeId', 'contractId'])->middleware([$perm('workforce.contracts'), $employeeScope]);
    Route::post('employees/{employeeId}/amendments/{amendmentId}/submit', [$am, 'submit'])->whereNumber(['employeeId', 'amendmentId'])->middleware([$perm('workforce.contracts'), $employeeScope]);
    Route::post('employees/{employeeId}/amendments/{amendmentId}/sign', [$am, 'sign'])->whereNumber(['employeeId', 'amendmentId'])->middleware([$perm('workforce.contracts'), $employeeScope]);
    // ADR-885 — amendment document (generation engine) and electronic signature (signature module)
    Route::post('employees/{employeeId}/amendments/{amendmentId}/document', [$am, 'document'])->whereNumber(['employeeId', 'amendmentId'])->middleware([$perm('workforce.contracts'), $perm('workforce_contract.generate'), $employeeScope]);
    Route::post('employees/{employeeId}/amendments/{amendmentId}/request-signature', [$am, 'requestSignature'])->whereNumber(['employeeId', 'amendmentId'])->middleware([$perm('workforce.contracts'), $perm('workforce_signature.request'), $employeeScope]);
    Route::post('employees/{employeeId}/amendments/{amendmentId}/cancel', [$am, 'cancel'])->whereNumber(['employeeId', 'amendmentId'])->middleware([$perm('workforce.contracts'), $employeeScope]);
    Route::post('employees/{employeeId}/contracts', [\App\Modules\Workforce\Employees\Http\ContractController::class, 'store'])->middleware([$perm('workforce.contracts'), $employeeScope]); // ADR-962.12
    Route::post('employees/{employeeId}/contracts/{contractId}/activate', [\App\Modules\Workforce\Employees\Http\ContractController::class, 'activate'])->middleware([$perm('workforce.contracts'), $employeeScope]); // ADR-962.12

    Route::post('employees/{employeeId}/contracts/{contractId}/cancel', [\App\Modules\Workforce\Employees\Http\ContractController::class, 'cancel'])->middleware([$perm('workforce.contracts'), $employeeScope]); // ADR-773 ; ADR-962.12
    Route::get('conventions', [\App\Modules\Workforce\Employees\Http\ContractController::class, 'conventions'])->middleware($perm('workforce.view'));

    // Timesheets — view to read, time_manage to generate, submit/approve per action, time_approve to lock
    Route::get('timesheets/statistics', [\App\Modules\Workforce\Employees\Http\TimesheetController::class, 'statistics'])->middleware($perm('workforce.timesheet_view'));
    Route::get('timesheets', [\App\Modules\Workforce\Employees\Http\TimesheetController::class, 'index'])->middleware($perm('workforce.timesheet_view'));
    Route::post('timesheets', [\App\Modules\Workforce\Employees\Http\TimesheetController::class, 'generate'])->middleware($perm('workforce.time_manage'));
    Route::get('timesheets/{id}', [\App\Modules\Workforce\Employees\Http\TimesheetController::class, 'show'])->middleware($perm('workforce.timesheet_view'));
    Route::get('timesheets/{id}/history', [\App\Modules\Workforce\Employees\Http\TimesheetController::class, 'history'])->middleware($perm('workforce.timesheet_view'));
    Route::get('timesheets/{id}/compliance', [\App\Modules\Workforce\Employees\Http\TimesheetController::class, 'compliance'])->middleware($perm('workforce.timesheet_view'));
    Route::post('timesheets/{id}/submit', [\App\Modules\Workforce\Employees\Http\TimesheetController::class, 'submit'])->middleware($perm('workforce.timesheet_submit'));
    // B3-checkpoint (ADR-699) — approuver/refuser : droit d'action = timesheet_approve (Company) OU
    // timesheet_approve_team (équipe) ; le PÉRIMÈTRE de données est contrôlé dans le contrôleur.
    // ADR-912 (U4) — approve the ready sheets in one gesture (same use case per sheet, perimeter per sheet, refusals per sheet)
    Route::post('timesheets/approve-batch', \App\Modules\Workforce\Employees\Http\TimesheetBatchController::class)->middleware('company.access:use-any-permission,workforce.timesheet_approve|workforce.timesheet_approve_team');
    Route::post('timesheets/{id}/approve', [\App\Modules\Workforce\Employees\Http\TimesheetController::class, 'approve'])->middleware('company.access:use-any-permission,workforce.timesheet_approve|workforce.timesheet_approve_team');
    Route::post('timesheets/{id}/reject', [\App\Modules\Workforce\Employees\Http\TimesheetController::class, 'reject'])->middleware('company.access:use-any-permission,workforce.timesheet_approve|workforce.timesheet_approve_team');
    Route::post('timesheets/{id}/reopen', [\App\Modules\Workforce\Employees\Http\TimesheetController::class, 'reopen'])->middleware($perm('workforce.time_manage'));
    Route::post('timesheets/{id}/lock', [\App\Modules\Workforce\Employees\Http\TimesheetController::class, 'lock'])->middleware($perm('workforce.time_approve'));

    // Time Entries — view to read, time_manage to mutate
    Route::get('time-entries', [\App\Modules\Workforce\Employees\Http\TimeEntryController::class, 'index'])->middleware($perm('workforce.timesheet_view'));
    Route::get('time-entries/company', [\App\Modules\Workforce\Employees\Http\TimeEntryController::class, 'companyIndex'])->middleware($perm('workforce.timesheet_view'));
    Route::get('time-entries/active', [\App\Modules\Workforce\Employees\Http\TimeEntryController::class, 'active'])->middleware($perm('workforce.timesheet_view'));
    Route::get('time-entries/anomalies', [\App\Modules\Workforce\Employees\Http\TimeEntryController::class, 'anomalies'])->middleware($perm('workforce.timesheet_view'));
    // W-G5 : cockpit Pointage (synthèse + tableau prévu/réalisé réconcilié, scopé).
    Route::get('time-entries/cockpit/summary', [\App\Modules\Workforce\Employees\Http\TimeEntryController::class, 'cockpitSummary'])->middleware($perm('workforce.timesheet_view'));
    Route::get('time-entries/cockpit/board', [\App\Modules\Workforce\Employees\Http\TimeEntryController::class, 'cockpitBoard'])->middleware($perm('workforce.timesheet_view'));
    Route::post('time-entries', [\App\Modules\Workforce\Employees\Http\TimeEntryController::class, 'store'])->middleware($perm('workforce.time_manage'));
    Route::put('time-entries/{id}', [\App\Modules\Workforce\Employees\Http\TimeEntryController::class, 'update'])->middleware($perm('workforce.time_manage'));
    Route::delete('time-entries/{id}', [\App\Modules\Workforce\Employees\Http\TimeEntryController::class, 'destroy'])->middleware($perm('workforce.time_manage'));
    Route::post('time-entries/clock-in', [\App\Modules\Workforce\Employees\Http\TimeEntryController::class, 'clockIn'])->middleware($perm('workforce.time_manage'));
    Route::post('time-entries/{id}/clock-out', [\App\Modules\Workforce\Employees\Http\TimeEntryController::class, 'clockOut'])->middleware($perm('workforce.time_manage'));
    Route::post('time-entries/{id}/break/start', [\App\Modules\Workforce\Employees\Http\TimeEntryController::class, 'startBreak'])->middleware($perm('workforce.time_manage'));
    Route::post('time-entries/{id}/break/end', [\App\Modules\Workforce\Employees\Http\TimeEntryController::class, 'endBreak'])->middleware($perm('workforce.time_manage'));

    // Leave — leave_request to view/create, leave_approve to approve/reject/cancel, leave_manage for types
    Route::get('leaves/types', [\App\Modules\Workforce\Employees\Http\LeaveTypeController::class, 'index'])->middleware('company.access:use-any-permission,workforce.leave_request|workforce.leave_view_all|workforce.leave_approve|workforce.leave_manage')->middleware('company.access:use-module,workforce_leave')->middleware('module.history:workforce_leave'); // ADR-804
    // ADR-962.73 — changes of the validated Market absence catalog : read (pure) and decided one by one
    Route::get('leaves/reference-review', [\App\Modules\Workforce\Leave\Http\ReferenceReviewController::class, 'index'])->middleware($perm('workforce.leave_manage'))->middleware('company.access:use-module,workforce_leave');
    Route::post('leaves/reference-review/{code}', [\App\Modules\Workforce\Leave\Http\ReferenceReviewController::class, 'decide'])->where('code', '[A-Za-z0-9_\-]{1,50}')->middleware($perm('workforce.leave_manage'))->middleware('company.access:use-module,workforce_leave');
    Route::post('leaves/types', [\App\Modules\Workforce\Employees\Http\LeaveTypeController::class, 'store'])->middleware($perm('workforce.leave_manage'))->middleware('company.access:use-module,workforce_leave'); // ADR-804
    Route::post('leaves/types/{id}/archive', [\App\Modules\Workforce\Employees\Http\LeaveTypeController::class, 'archive'])->whereNumber('id')->middleware($perm('workforce.leave_manage'))->middleware('company.access:use-module,workforce_leave'); // ADR-804
    // ADR-965.3 — leave-accrual months missed while the module was off : HR previews then credits or acknowledges them
    $reg = \App\Modules\Workforce\Leave\Http\LeaveAccrualRegularisationController::class;
    Route::get('leaves/accrual-regularisations', [$reg, 'index'])->middleware($perm('workforce.leave_manage'))->middleware('company.access:use-module,workforce_leave')->middleware('module.history:workforce_leave');
    Route::get('leaves/accrual-regularisations/{period}', [$reg, 'preview'])->where('period', '\d{4}-\d{2}')->middleware($perm('workforce.leave_manage'))->middleware('company.access:use-module,workforce_leave');
    Route::post('leaves/accrual-regularisations/{period}', [$reg, 'decide'])->where('period', '\d{4}-\d{2}')->middleware($perm('workforce.leave_manage'))->middleware(['company.access:use-module,workforce_leave', 'throttle:20,1']);
    Route::get('leaves/closing-preview', [\App\Modules\Workforce\Leave\LeaveClosingController::class, 'preview'])->middleware($perm('workforce.leave_manage'))->middleware('company.access:use-module,workforce_leave'); // C5 (ADR-909) : consequences only, never applied
    // ADR-926 — paid-leave counting basis (ouvrables / ouvrés) : preview then explicit adoption
    Route::get('leaves/types/{id}/paid-leave', [\App\Modules\Workforce\Leave\Http\PaidLeaveSetupController::class, 'preview'])->whereNumber('id')->middleware($perm('workforce.leave_manage'))->middleware('company.access:use-module,workforce_leave');
    Route::post('leaves/types/{id}/paid-leave', [\App\Modules\Workforce\Leave\Http\PaidLeaveSetupController::class, 'adopt'])->whereNumber('id')->middleware($perm('workforce.leave_manage'))->middleware('company.access:use-module,workforce_leave');
    Route::put('leaves/types/{id}', [\App\Modules\Workforce\Employees\Http\LeaveTypeController::class, 'update'])->middleware($perm('workforce.leave_manage'))->middleware('company.access:use-module,workforce_leave'); // ADR-804
    Route::delete('leaves/types/{id}', [\App\Modules\Workforce\Employees\Http\LeaveTypeController::class, 'destroy'])->middleware($perm('workforce.leave_manage'))->middleware('company.access:use-module,workforce_leave'); // ADR-804
    Route::get('leaves/calendar', [\App\Modules\Workforce\Employees\Http\LeaveController::class, 'calendar'])->middleware('company.access:use-any-permission,workforce.leave_request|workforce.leave_view_all|workforce.leave_approve|workforce.leave_manage')->middleware('company.access:use-module,workforce_leave')->middleware('module.history:workforce_leave'); // ADR-804
    Route::get('leaves/statistics', [\App\Modules\Workforce\Employees\Http\LeaveController::class, 'statistics'])->middleware('company.access:use-any-permission,workforce.leave_request|workforce.leave_view_all|workforce.leave_approve|workforce.leave_manage')->middleware('company.access:use-module,workforce_leave')->middleware('module.history:workforce_leave'); // ADR-804
    Route::get('leaves', [\App\Modules\Workforce\Employees\Http\LeaveController::class, 'index'])->middleware('company.access:use-any-permission,workforce.leave_request|workforce.leave_view_all|workforce.leave_approve|workforce.leave_manage')->middleware('company.access:use-module,workforce_leave')->middleware('module.history:workforce_leave'); // ADR-804
    Route::post('leaves', [\App\Modules\Workforce\Employees\Http\LeaveController::class, 'store'])->middleware($perm('workforce.leave_request'))->middleware('company.access:use-module,workforce_leave'); // ADR-804
    Route::post('leaves/deduction-preview', [\App\Modules\Workforce\Employees\Http\LeaveController::class, 'deductionPreview'])->middleware($perm('workforce.leave_request'))->middleware('company.access:use-module,workforce_leave'); // ADR-804
    Route::post('employees/{employeeId}/leave-adjustments', [\App\Modules\Workforce\Employees\Http\LeaveAdjustmentController::class, 'store'])->whereNumber('employeeId')->middleware($perm('workforce.leave_manage'))->middleware('company.access:use-module,workforce_leave'); // ADR-895 : ajustement de solde audité
    // MF-2 (M-E J-03) — explicit HR take-over of a backdated contract's leave rights (never credited automatically)
    Route::get('employees/{employeeId}/leave-rights-takeover', [\App\Modules\Workforce\Employees\Http\LeaveRightsTakeOverController::class, 'show'])->whereNumber('employeeId')->middleware($perm('workforce.leave_manage'))->middleware('company.access:use-module,workforce_leave');
    Route::post('employees/{employeeId}/leave-rights-takeover', [\App\Modules\Workforce\Employees\Http\LeaveRightsTakeOverController::class, 'store'])->whereNumber('employeeId')->middleware($perm('workforce.leave_manage'))->middleware(['company.access:use-module,workforce_leave', 'throttle:20,1']);
    Route::get('leaves/balances', \App\Modules\Workforce\Employees\Http\LeaveTeamBalanceController::class)->middleware('company.access:use-any-permission,workforce.leave_request|workforce.leave_view_all|workforce.leave_approve|workforce.leave_manage')->middleware('company.access:use-module,workforce_leave')->middleware('module.history:workforce_leave'); // ADR-804 // ADR-823 : soldes de l'équipe (périmètre)
    Route::get('leaves/{id}', [\App\Modules\Workforce\Employees\Http\LeaveController::class, 'show'])->whereNumber('id')->middleware($perm('workforce.leave_request'))->middleware('company.access:use-module,workforce_leave')->middleware('module.history:workforce_leave'); // ADR-804
    Route::get('leaves/{id}/impacted-shifts', [\App\Modules\Workforce\Employees\Http\LeaveController::class, 'impactedShifts'])->whereNumber('id')->middleware($perm('workforce.leave_approve'))->middleware('company.access:use-module,workforce_leave'); // ADR-804
    Route::post('leaves/{id}/approve', [\App\Modules\Workforce\Employees\Http\LeaveController::class, 'approve'])->whereNumber('id')->middleware($perm('workforce.leave_approve'))->middleware('company.access:use-module,workforce_leave'); // ADR-804
    Route::post('leaves/{id}/reject', [\App\Modules\Workforce\Employees\Http\LeaveController::class, 'reject'])->whereNumber('id')->middleware($perm('workforce.leave_approve'))->middleware('company.access:use-module,workforce_leave'); // ADR-804
    Route::post('leaves/{id}/cancel', [\App\Modules\Workforce\Employees\Http\LeaveController::class, 'cancel'])->whereNumber('id')->middleware($perm('workforce.leave_approve'))->middleware('company.access:use-module,workforce_leave'); // ADR-804
    Route::get('employees/{employeeId}/leave-balances', [\App\Modules\Workforce\Employees\Http\LeaveController::class, 'balances'])->middleware($perm('workforce.leave_request'))->middleware('company.access:use-module,workforce_leave')->middleware('module.history:workforce_leave'); // ADR-804
});

// ── Workforce Planning ────────────────────────────────────────
Route::prefix('workforce/planning')->middleware('company.access:use-module,workforce_planning')->group(function () {
    // ANO-014: management endpoints also enforce the granular permission (mirrors v-can).
    $perm = fn (string $key) => 'company.access:use-permission,'.$key;
    // ADR-962.13 : the planning WRITE perimeter (current owner of the shift + target people) on the shift writes
    $planningWriteScope = \App\Modules\Workforce\Security\EnsurePlanningWriteInScope::class;

    // Work Locations
    Route::get('locations', [\App\Modules\Workforce\Planning\Http\WorkLocationController::class, 'index'])->middleware($perm('workforce.planning_view'))->middleware('module.history:workforce_planning');
    Route::post('locations', [\App\Modules\Workforce\Planning\Http\WorkLocationController::class, 'store'])->middleware($perm('workforce.planning_manage'));
    Route::put('locations/{id}', [\App\Modules\Workforce\Planning\Http\WorkLocationController::class, 'update'])->middleware($perm('workforce.planning_manage'));
    Route::delete('locations/{id}', [\App\Modules\Workforce\Planning\Http\WorkLocationController::class, 'destroy'])->middleware($perm('workforce.planning_manage'));

    // Coverage categories (catalogue) — Smart Planning Lot A
    Route::get('coverage-categories', [\App\Modules\Workforce\Planning\Http\CoverageCategoryController::class, 'index'])->middleware($perm('workforce.planning_view'))->middleware('module.history:workforce_planning');
    Route::post('coverage-categories', [\App\Modules\Workforce\Planning\Http\CoverageCategoryController::class, 'store'])->middleware($perm('workforce.coverage_manage'));
    Route::put('coverage-categories/{id}', [\App\Modules\Workforce\Planning\Http\CoverageCategoryController::class, 'update'])->middleware($perm('workforce.coverage_manage'));
    Route::delete('coverage-categories/{id}', [\App\Modules\Workforce\Planning\Http\CoverageCategoryController::class, 'destroy'])->middleware($perm('workforce.coverage_manage'));

    // Activity presets (catalogue de tâches types) — Smart Planning M2 (ADR-725). Lecture planning_view, écriture planning_manage.
    Route::get('activity-presets', [\App\Modules\Workforce\Planning\Http\ActivityPresetController::class, 'index'])->middleware($perm('workforce.planning_view'))->middleware('module.history:workforce_planning');
    Route::post('activity-presets', [\App\Modules\Workforce\Planning\Http\ActivityPresetController::class, 'store'])->middleware($perm('workforce.planning_manage'));
    Route::put('activity-presets/{id}', [\App\Modules\Workforce\Planning\Http\ActivityPresetController::class, 'update'])->middleware($perm('workforce.planning_manage'));
    Route::delete('activity-presets/{id}', [\App\Modules\Workforce\Planning\Http\ActivityPresetController::class, 'destroy'])->middleware($perm('workforce.planning_manage'));

    // Presets métier JobDomain (import) — Smart Planning M5 (ADR-728).
    Route::get('presets/import-preview', [\App\Modules\Workforce\Presets\Http\WorkforcePresetController::class, 'preview'])->middleware($perm('workforce.planning_view'));
    Route::post('presets/import', [\App\Modules\Workforce\Presets\Http\WorkforcePresetController::class, 'import'])->middleware($perm('workforce.planning_manage'));

    // Favoris personnels — Smart Planning M5 (ADR-728).
    Route::get('favorites', [\App\Modules\Workforce\Favorites\Http\WorkforceFavoriteController::class, 'index'])->middleware($perm('workforce.planning_view'))->middleware('module.history:workforce_planning');
    Route::post('favorites/toggle', [\App\Modules\Workforce\Favorites\Http\WorkforceFavoriteController::class, 'toggle'])->middleware($perm('workforce.planning_view'));

    // Week templates (semaines types) — Smart Planning M3 (ADR-726). capture AVANT {id}. Lecture planning_view, écriture planning_manage.
    Route::get('week-templates', [\App\Modules\Workforce\Planning\Http\WeekTemplateController::class, 'index'])->middleware($perm('workforce.planning_view'))->middleware('module.history:workforce_planning');
    Route::post('week-templates', [\App\Modules\Workforce\Planning\Http\WeekTemplateController::class, 'store'])->middleware($perm('workforce.planning_manage'));
    Route::post('week-templates/capture', [\App\Modules\Workforce\Planning\Http\WeekTemplateController::class, 'capture'])->middleware($perm('workforce.planning_manage'));
    Route::post('week-templates/{id}/preview', [\App\Modules\Workforce\Planning\Http\WeekTemplateController::class, 'preview'])->middleware($perm('workforce.planning_view'));
    Route::post('week-templates/{id}/apply', [\App\Modules\Workforce\Planning\Http\WeekTemplateController::class, 'apply'])->middleware($perm('workforce.planning_manage'));
    Route::post('week-templates/{id}/repeat-preview', [\App\Modules\Workforce\Planning\Http\WeekTemplateController::class, 'repeatPreview'])->middleware($perm('workforce.planning_view')); // M4 (ADR-727)
    Route::post('week-templates/{id}/repeat-apply', [\App\Modules\Workforce\Planning\Http\WeekTemplateController::class, 'repeatApply'])->middleware($perm('workforce.planning_manage'));
    Route::put('week-templates/{id}', [\App\Modules\Workforce\Planning\Http\WeekTemplateController::class, 'update'])->middleware($perm('workforce.planning_manage'));
    Route::delete('week-templates/{id}', [\App\Modules\Workforce\Planning\Http\WeekTemplateController::class, 'destroy'])->middleware($perm('workforce.planning_manage'));

    // Coverage requirements (besoins de personnel) — Smart Planning SP1a
    Route::get('coverage', [\App\Modules\Workforce\Planning\Http\CoverageRequirementController::class, 'index'])->middleware($perm('workforce.planning_view'))->middleware('module.history:workforce_planning');
    Route::post('coverage/replicate', [\App\Modules\Workforce\Planning\Http\CoverageRequirementController::class, 'replicate'])->middleware($perm('workforce.coverage_manage'));
    Route::get('coverage/summary', [\App\Modules\Workforce\Planning\Http\CoverageRequirementController::class, 'summary'])->middleware($perm('workforce.planning_view'))->middleware('module.history:workforce_planning');
    Route::post('coverage', [\App\Modules\Workforce\Planning\Http\CoverageRequirementController::class, 'store'])->middleware($perm('workforce.coverage_manage'));
    Route::put('coverage/{id}', [\App\Modules\Workforce\Planning\Http\CoverageRequirementController::class, 'update'])->middleware($perm('workforce.coverage_manage'));
    Route::delete('coverage/{id}', [\App\Modules\Workforce\Planning\Http\CoverageRequirementController::class, 'destroy'])->middleware($perm('workforce.coverage_manage'));

    // Schedule Templates
    Route::get('templates', [\App\Modules\Workforce\Planning\Http\ScheduleTemplateController::class, 'index'])->middleware($perm('workforce.planning_view'))->middleware('module.history:workforce_planning');
    Route::post('templates', [\App\Modules\Workforce\Planning\Http\ScheduleTemplateController::class, 'store'])->middleware($perm('workforce.planning_manage'));
    Route::put('templates/{id}', [\App\Modules\Workforce\Planning\Http\ScheduleTemplateController::class, 'update'])->middleware($perm('workforce.planning_manage'));
    Route::delete('templates/{id}', [\App\Modules\Workforce\Planning\Http\ScheduleTemplateController::class, 'destroy'])->middleware($perm('workforce.planning_manage'));

    // Scheduled activities (multi-activités dans un shift) — Smart Planning SP1b
    Route::get('activities', [\App\Modules\Workforce\Planning\Http\ScheduledActivityController::class, 'index'])->middleware($perm('workforce.planning_view'))->middleware('module.history:workforce_planning');
    Route::post('activities', [\App\Modules\Workforce\Planning\Http\ScheduledActivityController::class, 'store'])->middleware($perm('workforce.planning_manage'));
    Route::put('activities/{id}', [\App\Modules\Workforce\Planning\Http\ScheduledActivityController::class, 'update'])->middleware($perm('workforce.planning_manage'));
    Route::post('activities/{id}/cancel', [\App\Modules\Workforce\Planning\Http\ScheduledActivityController::class, 'cancel'])->middleware($perm('workforce.planning_manage'));
    Route::post('activities/{id}/duplicate', [\App\Modules\Workforce\Planning\Http\ScheduledActivityController::class, 'duplicate'])->middleware($perm('workforce.planning_manage'));
    Route::delete('activities/{id}', [\App\Modules\Workforce\Planning\Http\ScheduledActivityController::class, 'destroy'])->middleware($perm('workforce.planning_manage'));

    // Shifts
    Route::get('shifts/week', [\App\Modules\Workforce\Planning\Http\ShiftQueryController::class, 'week'])->middleware($perm('workforce.planning_view'))->middleware('module.history:workforce_planning');
    Route::get('shifts/calendar', [\App\Modules\Workforce\Planning\Http\ShiftQueryController::class, 'calendar'])->middleware($perm('workforce.planning_view'))->middleware('module.history:workforce_planning');
    // W-G4A : tableau Planning (shifts + absences + conflits) + comparaison prévu/réalisé.
    Route::get('shifts/board', [\App\Modules\Workforce\Planning\Http\ShiftQueryController::class, 'board'])->middleware($perm('workforce.planning_view'))->middleware('module.history:workforce_planning');
    Route::get('shifts/comparison', [\App\Modules\Workforce\Planning\Http\ShiftQueryController::class, 'comparison'])->middleware($perm('workforce.planning_view'));
    Route::get('shifts/availability', [\App\Modules\Workforce\Planning\Http\ShiftQueryController::class, 'availability'])->middleware($perm('workforce.planning_manage')); // W-G4B
    Route::get('shifts/statistics', [\App\Modules\Workforce\Planning\Http\ShiftQueryController::class, 'statistics'])->middleware($perm('workforce.planning_view'))->middleware('module.history:workforce_planning');
    // ADR-719 — prévisualisation sureffectif (lecture) avant affectation.
    Route::post('shifts/overstaffing-preview', [\App\Modules\Workforce\Planning\Http\ShiftController::class, 'overstaffingPreview'])->middleware($perm('workforce.planning_view'));
    // ADR-720 — application groupée de modèle : prévisualisation (view) + commit atomique (manage).
    Route::post('shifts/bulk-template/preview', [\App\Modules\Workforce\Planning\Http\ShiftOperationController::class, 'bulkApplyTemplatePreview'])->middleware($perm('workforce.planning_view'));
    Route::post('shifts/bulk-template', [\App\Modules\Workforce\Planning\Http\ShiftOperationController::class, 'bulkApplyTemplate'])->middleware($perm('workforce.planning_manage'));
    // ADR-722 — annuler / rétablir (commandes inverses persistées, validées serveur).
    Route::post('operations/{id}/undo', [\App\Modules\Workforce\Planning\Http\ShiftOperationController::class, 'undoOperation'])->middleware($perm('workforce.planning_manage'));
    Route::post('operations/{id}/redo', [\App\Modules\Workforce\Planning\Http\ShiftOperationController::class, 'redoOperation'])->middleware($perm('workforce.planning_manage'));
    // ADR-721 — copie de shifts (menu/journée) + copie de semaine : prévisualisation (view) + commit (manage).
    Route::post('shifts/copy/preview', [\App\Modules\Workforce\Planning\Http\ShiftOperationController::class, 'copyPreview'])->middleware($perm('workforce.planning_view'));
    Route::post('shifts/copy', [\App\Modules\Workforce\Planning\Http\ShiftOperationController::class, 'copy'])->middleware($perm('workforce.planning_manage'));
    Route::post('shifts/copy-week/preview', [\App\Modules\Workforce\Planning\Http\ShiftOperationController::class, 'copyWeekPreview'])->middleware($perm('workforce.planning_view'));
    Route::post('shifts/copy-week/apply', [\App\Modules\Workforce\Planning\Http\ShiftOperationController::class, 'copyWeekApply'])->middleware($perm('workforce.planning_manage'));
    Route::get('shifts', [\App\Modules\Workforce\Planning\Http\ShiftQueryController::class, 'index'])->middleware($perm('workforce.planning_view'))->middleware('module.history:workforce_planning');
    Route::post('shifts', [\App\Modules\Workforce\Planning\Http\ShiftController::class, 'store'])->middleware([$perm('workforce.planning_manage'), $planningWriteScope]); // ADR-962.13
    Route::get('employees/{employeeId}/functions-held', [\App\Modules\Workforce\Functions\EmployeeFunctionController::class, 'heldAt'])->whereNumber('employeeId')->middleware($perm('workforce.planning_view'))->middleware('module.history:workforce_planning'); // Lot 2
    Route::post('shifts/publish', [\App\Modules\Workforce\Planning\Http\ShiftController::class, 'publish'])->middleware('company.access:use-any-permission,workforce.planning_publish|workforce.planning_publish_team');
    // C2.2 (ADR-907) — prospective compliance : alerts of the planned weeks + preview of a publication (read only)
    Route::post('shifts/publish/preview', [\App\Modules\Workforce\Planning\Http\PlanningComplianceController::class, 'publishPreview'])->middleware($perm('workforce.planning_view'));
    Route::get('compliance', [\App\Modules\Workforce\Planning\Http\PlanningComplianceController::class, 'board'])->middleware($perm('workforce.planning_view'))->middleware('module.history:workforce_planning');
    Route::post('shifts/bulk', [\App\Modules\Workforce\Planning\Http\ShiftController::class, 'bulkCreate'])->middleware([$perm('workforce.planning_manage'), $planningWriteScope]); // ADR-962.13
    Route::post('shifts/copy-week', [\App\Modules\Workforce\Planning\Http\ShiftOperationController::class, 'copyWeek'])->middleware($perm('workforce.planning_manage'));
    Route::post('shifts/{id}/duplicate', [\App\Modules\Workforce\Planning\Http\ShiftOperationController::class, 'duplicate'])->whereNumber('id')->middleware([$perm('workforce.planning_manage'), $planningWriteScope]); // ADR-962.13 : source too
    // ADR-904 — presence incidents (time perimeter) : list, detail, request a justification, decide
    Route::get('presence-incidents', [\App\Modules\Workforce\Presence\Http\PresenceIncidentController::class, 'index'])->middleware('company.access:use-any-permission,workforce.time_manage|workforce.timesheet_approve|workforce.timesheet_approve_team|workforce.presence_qualify')->middleware('module.history:workforce_planning');
    Route::get('presence-incidents/{id}', [\App\Modules\Workforce\Presence\Http\PresenceIncidentController::class, 'show'])->whereNumber('id')->middleware('company.access:use-any-permission,workforce.time_manage|workforce.timesheet_approve|workforce.timesheet_approve_team|workforce.presence_qualify')->middleware('module.history:workforce_planning');
    Route::get('presence-incidents/{id}/document', [\App\Modules\Workforce\Presence\Http\PresenceIncidentController::class, 'document'])->whereNumber('id')->middleware('company.access:use-any-permission,workforce.time_manage|workforce.timesheet_approve|workforce.timesheet_approve_team|workforce.presence_qualify')->middleware('module.history:workforce_planning'); // ADR-962.76
    // decide : time_manage (whole company) or timesheet_approve_team (own team only — the perimeter is applied by the controller)
    Route::post('presence-incidents/{id}/request-justification', [\App\Modules\Workforce\Presence\Http\PresenceIncidentController::class, 'requestJustification'])->whereNumber('id')->middleware('company.access:use-any-permission,workforce.time_manage|workforce.timesheet_approve_team|workforce.presence_qualify'); // C3.1 : + presence_qualify (perimeter checked by the controller)
    Route::get('presence-detection/health', [\App\Modules\Workforce\Presence\Http\PresenceIncidentController::class, 'detectionHealth'])
        ->middleware('company.access:use-any-permission,workforce.time_manage|workforce.timesheet_approve|workforce.timesheet_approve_team|workforce.presence_qualify'); // C3.1
    Route::post('presence-incidents/{id}/decide', [\App\Modules\Workforce\Presence\Http\PresenceIncidentController::class, 'decide'])->whereNumber('id')->middleware('company.access:use-any-permission,workforce.time_manage|workforce.timesheet_approve_team|workforce.presence_qualify'); // C3.1 : + presence_qualify (perimeter checked by the controller)
    // ADR-717 — remplacement guidé (candidats en lecture ; création+publication du remplacement).
    Route::get('shifts/{id}/replacement-candidates', [\App\Modules\Workforce\Planning\Http\ShiftReplacementController::class, 'replacementCandidates'])->middleware($perm('workforce.planning_view'));
    Route::post('shifts/{id}/replace', [\App\Modules\Workforce\Planning\Http\ShiftReplacementController::class, 'replace'])->whereNumber('id')->middleware('company.access:use-any-permission,workforce.planning_publish|workforce.planning_publish_team'); // Lot 3 : non-numeric id = 404, never a 500
    // ADR-869 — validation des échanges de créneaux (périmètre planning des DEUX collaborateurs contrôlé au contrôleur)
    Route::get('shift-swaps', [\App\Modules\Workforce\Planning\Swaps\ShiftSwapController::class, 'pending'])->middleware($perm('workforce.planning_view'));
    Route::post('shift-swaps/{id}/decide', [\App\Modules\Workforce\Planning\Swaps\ShiftSwapController::class, 'decide'])->whereNumber('id')->middleware('company.access:use-any-permission,workforce.planning_publish|workforce.planning_publish_team');
    Route::put('shifts/{id}', [\App\Modules\Workforce\Planning\Http\ShiftController::class, 'update'])->whereNumber('id')->middleware([$perm('workforce.planning_manage'), $planningWriteScope]); // ADR-962.13 : current owner too // ADR-822 : id non numérique = 404, plus 500
    Route::delete('shifts/{id}', [\App\Modules\Workforce\Planning\Http\ShiftController::class, 'destroy'])->whereNumber('id')->middleware([$perm('workforce.planning_manage'), $planningWriteScope]); // ADR-962.13
    Route::post('shifts/{id}/cancel', [\App\Modules\Workforce\Planning\Http\ShiftController::class, 'cancel'])->whereNumber('id')->middleware([$perm('workforce.planning_manage'), $planningWriteScope]); // ADR-962.13
});

// ── Workforce Payroll ────────────────────────────────────────
Route::prefix('workforce/payroll')->middleware('company.access:use-module,workforce_payroll')->group(function () {
    // ANO-014: prepare to read/compute, validate to validate, export to export.
    $perm = fn (string $key) => 'company.access:use-permission,'.$key;
    $history = 'module.history:workforce_payroll'; // P3-b : readable once the module is archived (reads only, permission kept)

    // Payroll Runs
    Route::get('statistics', [\App\Modules\Workforce\Payroll\Http\PayrollRunController::class, 'statistics'])->middleware([$perm('workforce.payroll_prepare'), $history]);
    Route::get('/', [\App\Modules\Workforce\Payroll\Http\PayrollRunController::class, 'index'])->middleware([$perm('workforce.payroll_prepare'), $history]);
    Route::post('/', [\App\Modules\Workforce\Payroll\Http\PayrollRunController::class, 'store'])->middleware($perm('workforce.payroll_prepare'));
    // C3.1 (ADR-907) — corrections after validation : distinct adjustments of a later open period (literal routes first)
    $reg = \App\Modules\Workforce\Payroll\Http\PayrollRegularizationController::class;
    Route::get('regularizations', [$reg, 'index'])->middleware([$perm('workforce.payroll_prepare'), $history]);
    Route::post('regularizations/{id}/include', [$reg, 'include'])->whereNumber('id')->middleware($perm('workforce.payroll_prepare'));
    Route::post('regularizations/{id}/dismiss', [$reg, 'dismiss'])->whereNumber('id')->middleware($perm('workforce.payroll_prepare'));
    Route::post('regularizations/{id}/reopen', [$reg, 'reopen'])->whereNumber('id')->middleware($perm('workforce.payroll_prepare'));
    Route::get('{id}/regularizations', [$reg, 'forRun'])->whereNumber('id')->middleware([$perm('workforce.payroll_prepare'), $history]);
    Route::get('{id}', [\App\Modules\Workforce\Payroll\Http\PayrollRunController::class, 'show'])->whereNumber('id')->middleware([$perm('workforce.payroll_prepare'), $history]);
    Route::delete('{id}', [\App\Modules\Workforce\Payroll\Http\PayrollRunController::class, 'destroy'])->whereNumber('id')->middleware($perm('workforce.payroll_prepare'));

    // Payroll Run Actions
    Route::post('{id}/compute', [\App\Modules\Workforce\Payroll\Http\PayrollRunController::class, 'compute'])->whereNumber('id')->middleware($perm('workforce.payroll_prepare'));
    Route::post('{id}/compute-calculations', [\App\Modules\Workforce\Payroll\Http\PayrollRunController::class, 'computeCalculations'])->whereNumber('id')->middleware($perm('workforce.payroll_prepare'));
    Route::post('{id}/validate', [\App\Modules\Workforce\Payroll\Http\PayrollRunController::class, 'validate'])->whereNumber('id')->middleware($perm('workforce.payroll_validate'));
    // C6 (ADR-909) — controlled reopening (validated, not exported, reason) and the decision history
    Route::post('{id}/reopen', [\App\Modules\Workforce\Payroll\Http\PayrollDecisionController::class, 'reopen'])->whereNumber('id')->middleware($perm('workforce.payroll_validate'));
    Route::get('{id}/history', [\App\Modules\Workforce\Payroll\Http\PayrollDecisionController::class, 'history'])->whereNumber('id')->middleware([$perm('workforce.payroll_prepare'), $history]);
    // ADR-910 R0 — expected population, named exclusions, bulk completion of a period (never a note)
    $pop = \App\Modules\Workforce\Payroll\Http\PayrollPopulationController::class;
    Route::get('{id}/population', [$pop, 'show'])->whereNumber('id')->middleware([$perm('workforce.payroll_prepare'), $history]);
    Route::post('{id}/exclusions', [$pop, 'exclude'])->whereNumber('id')->middleware($perm('workforce.payroll_validate'));
    Route::post('{id}/exclusions/{employeeId}/approve', [$pop, 'approve'])->whereNumber('id')->whereNumber('employeeId')->middleware($perm('workforce.payroll_validate')); // R1.1 four eyes
    Route::post('{id}/hours-decisions', [$pop, 'decideHours'])->whereNumber('id')->middleware($perm('workforce.payroll_validate')); // R1.1 hours not valued
    Route::post('{id}/partial-export', [$pop, 'partialExport'])->whereNumber('id')->middleware([$perm('workforce.payroll_export'), 'throttle:10,1']); // R1.1
    Route::delete('{id}/exclusions/{employeeId}', [$pop, 'unexclude'])->whereNumber('id')->whereNumber('employeeId')->middleware($perm('workforce.payroll_validate'));
    Route::post('{id}/prepare-timesheets', [$pop, 'generate'])->whereNumber('id')->middleware($perm('workforce.payroll_prepare'));
    Route::post('{id}/lock-timesheets', [$pop, 'lock'])->whereNumber('id')->middleware($perm('workforce.payroll_prepare'));
    Route::post('{id}/export', [\App\Modules\Workforce\Payroll\Http\PayrollRunController::class, 'export'])->whereNumber('id')->middleware($perm('workforce.payroll_export'));
    Route::post('{id}/recompute', [\App\Modules\Workforce\Payroll\Http\PayrollRunController::class, 'recompute'])->whereNumber('id')->middleware($perm('workforce.payroll_prepare'));

    // Payroll Run Data
    Route::get('{id}/lines', [\App\Modules\Workforce\Payroll\Http\PayrollRunController::class, 'lines'])->whereNumber('id')->middleware([$perm('workforce.payroll_prepare'), $history]);
    Route::get('{id}/lines/{lineId}', [\App\Modules\Workforce\Payroll\Http\PayrollRunController::class, 'showLine'])->whereNumber('id')->middleware([$perm('workforce.payroll_prepare'), $history]);
    Route::get('{id}/calculations', [\App\Modules\Workforce\Payroll\Http\PayrollRunController::class, 'calculations'])->whereNumber('id')->middleware([$perm('workforce.payroll_prepare'), $history]);
    Route::get('{id}/documents', [\App\Modules\Workforce\Payroll\Http\PayrollRunController::class, 'documents'])->whereNumber('id')->middleware([$perm('workforce.payroll_prepare'), $history]);
});

// ── Workforce DSN Declarations ────────────────────────────────
Route::prefix('workforce/dsn')->middleware('company.access:use-module,workforce_payroll')->group(function () {
    // ANO-014: DSN is a social declaration to authorities — gate on payroll_export (its nav gate).
    $perm = fn (string $key) => 'company.access:use-permission,'.$key;
    $history = 'module.history:workforce_payroll'; // P3-b : readable once the module is archived (reads only, permission kept)
    Route::get('statistics', [\App\Modules\Workforce\Payroll\Http\DsnDeclarationController::class, 'statistics'])->middleware([$perm('workforce.payroll_export'), $history]);
    // Capability is informational (honest gateway mode) — readable by preparers.
    Route::get('capability', [\App\Modules\Workforce\Payroll\Http\DsnDeclarationController::class, 'capability'])->middleware([$perm('workforce.payroll_prepare'), $history]);
    Route::get('/', [\App\Modules\Workforce\Payroll\Http\DsnDeclarationController::class, 'index'])->middleware([$perm('workforce.payroll_export'), $history]);
    Route::post('export', [\App\Modules\Workforce\Payroll\Http\DsnDeclarationController::class, 'export'])->middleware($perm('workforce.payroll_export'));
    Route::get('{id}', [\App\Modules\Workforce\Payroll\Http\DsnDeclarationController::class, 'show'])->middleware([$perm('workforce.payroll_export'), $history]);
    Route::post('{id}/submit', [\App\Modules\Workforce\Payroll\Http\DsnDeclarationController::class, 'submit'])->middleware($perm('workforce.payroll_export'));
    Route::post('{id}/poll', [\App\Modules\Workforce\Payroll\Http\DsnDeclarationController::class, 'poll'])->middleware($perm('workforce.payroll_export'));
    Route::post('{id}/resolve', [\App\Modules\Workforce\Payroll\Http\DsnDeclarationController::class, 'resolve'])->middleware($perm('workforce.payroll_export')); // M-D.2
    Route::get('{id}/validation', [\App\Modules\Workforce\Payroll\Http\DsnDeclarationController::class, 'validationErrors'])->middleware([$perm('workforce.payroll_export'), $history]);
    Route::get('{id}/history', [\App\Modules\Workforce\Payroll\Http\DsnDeclarationController::class, 'history'])->middleware([$perm('workforce.payroll_export'), $history]);
});

// ── Workforce Documents ───────────────────────────────────────
Route::prefix('workforce/documents')->middleware('company.access:use-module,workforce_documents')->group(function () {
    // ANO-014: view to read, generate to produce documents/payslips.
    $perm = fn (string $key) => 'company.access:use-permission,'.$key;
    Route::get('statistics', [\App\Modules\Workforce\Documents\Http\WorkforceDocumentController::class, 'statistics'])->middleware($perm('workforce_documents.view'))->middleware('module.history:workforce_documents');
    Route::get('templates', [\App\Modules\Workforce\Documents\Http\WorkforceDocumentController::class, 'templates'])->middleware($perm('workforce_documents.view')); // W-G1 : modèles disponibles pour le sélecteur
    Route::get('/', [\App\Modules\Workforce\Documents\Http\WorkforceDocumentController::class, 'index'])->middleware($perm('workforce_documents.view'))->middleware('module.history:workforce_documents');
    Route::post('generate', [\App\Modules\Workforce\Documents\Http\WorkforceDocumentController::class, 'generate'])->middleware($perm('workforce_documents.generate'));
    Route::post('payslip-drafts', [\App\Modules\Workforce\Documents\Http\WorkforceDocumentController::class, 'generatePayslipDrafts'])->middleware($perm('workforce_documents.generate'));
    Route::post('payslip-official', [\App\Modules\Workforce\Documents\Http\WorkforceDocumentController::class, 'generateOfficialPayslips'])->middleware($perm('workforce_documents.generate'));
    Route::get('payroll-run/{runId}', [\App\Modules\Workforce\Documents\Http\WorkforceDocumentController::class, 'forPayrollRun'])->middleware($perm('workforce_documents.view'))->middleware('module.history:workforce_documents');
    // ADR-771 — dossier d'un collaborateur : ses documents générés (contrat compris), par RÉFÉRENCE ;
    // la version signée au même endroit. Périmètre + confidentialité de la rémunération : autorité unique.
    $g = \App\Modules\Workforce\Documents\Http\EmployeeGeneratedDocumentController::class;
    $open = \App\Modules\Workforce\Documents\Security\EnsureCanOpenGeneratedDocument::class;
    Route::get('by-employee/{employeeId}', [$g, 'byEmployee'])->whereNumber('employeeId')->middleware([$perm('workforce_documents.view'), \App\Modules\Workforce\Security\EnsureEmployeeInScope::class])->middleware('module.history:workforce_documents');
    Route::get('{id}/signed', [$g, 'signed'])->whereNumber('id')->middleware([$perm('workforce_documents.view'), $open])->middleware('module.history:workforce_documents');
    Route::get('{id}/download', [\App\Modules\Workforce\Documents\Http\WorkforceDocumentController::class, 'download'])->middleware($perm('workforce_documents.view'))->middleware('module.history:workforce_documents'); // ADR-634 : téléchargement authentifié
    Route::get('{id}', [\App\Modules\Workforce\Documents\Http\WorkforceDocumentController::class, 'show'])->middleware($perm('workforce_documents.view'))->middleware('module.history:workforce_documents');
});

// ── Workforce Contract (ADR-647, W-CONTRACT-1) — module distinct, réutilise les docs horizontaux ──
Route::prefix('workforce/contract')->middleware('company.access:use-module,workforce_contract')->group(function () {
    $perm = fn (string $key) => 'company.access:use-permission,'.$key;
    $c = \App\Modules\Workforce\Contract\Http\ContractController::class;
    Route::get('templates/variables', [$c, 'variables'])->middleware($perm('workforce_contract.view'));
    Route::get('templates', [$c, 'templates'])->middleware($perm('workforce_contract.view'));
    Route::get('templates/{id}', [$c, 'showTemplate'])->middleware($perm('workforce_contract.view'));
    Route::post('templates/{id}/duplicate', [$c, 'duplicate'])->middleware($perm('workforce_contract.manage_templates'));
    Route::post('templates/{id}/version', [$c, 'createVersion'])->middleware($perm('workforce_contract.manage_templates'));
    Route::put('templates/{id}', [$c, 'updateTemplate'])->middleware($perm('workforce_contract.manage_templates'));
    Route::post('templates/{id}/publish', [$c, 'publish'])->middleware($perm('workforce_contract.manage_templates'));
    Route::post('templates/{id}/archive', [$c, 'archive'])->middleware($perm('workforce_contract.manage_templates'));
    Route::post('templates/{id}/default', [$c, 'setDefault'])->middleware($perm('workforce_contract.manage_templates')); // W-CONTRACT-3
    Route::post('preview', [$c, 'preview'])->middleware($perm('workforce_contract.generate'));
    Route::post('preview-pdf', [$c, 'previewPdf'])->middleware($perm('workforce_contract.generate')); // W-CONTRACT-2 : aperçu PDF fidèle
    Route::post('generate', [$c, 'generate'])->middleware($perm('workforce_contract.generate'));
    // ADR-934 — the smart contract of the employee's job function (template, free choice of type, missing information)
    Route::get('smart', [\App\Modules\Workforce\Contract\Http\SmartContractController::class, 'show'])->middleware($perm('workforce_contract.generate'));
    Route::get('smart/options', [\App\Modules\Workforce\Contract\Http\SmartContractController::class, 'options'])->middleware($perm('workforce_contract.generate')); // ADR-934.1 : hiring assistant
    Route::post('smart/preview', [\App\Modules\Workforce\Contract\Http\SmartContractController::class, 'preview'])->middleware($perm('workforce_contract.generate'));
});

// ── Workforce Signature (ADR-651, W-SIGNATURE-1) — module INDÉPENDANT, signe tout doc RH émis ──
Route::prefix('workforce/signature')->middleware('company.access:use-module,workforce_signature')->group(function () {
    $perm = fn (string $key) => 'company.access:use-permission,'.$key;
    $s = \App\Modules\Workforce\Signature\Http\SignatureController::class;
    // Routes littérales AVANT {id} pour éviter la capture.
    // ADR-769 (M7 LOT 3) — « Mes signatures » : self-service par PROPRIÉTÉ de la ligne signataire (aucune
    // permission de gestion consultée ; un administrateur n'y voit que ses propres signatures).
    $me = \App\Modules\Workforce\Signature\Http\MySignatureController::class;
    Route::get('me', [$me, 'index']);
    Route::post('me/{id}/open', [$me, 'open'])->whereNumber('id')->middleware('throttle:20,1');
    Route::get('me/{id}/download', [$me, 'download'])->whereNumber('id');
    Route::get('options', [$s, 'options'])->middleware($perm('workforce_signature.view'));
    Route::get('eligible-documents', [$s, 'eligibleDocuments'])->middleware($perm('workforce_signature.request'));
    Route::get('by-employee/{employeeId}', [$s, 'byEmployee'])->whereNumber('employeeId')->middleware($perm('workforce_signature.view'))->middleware('module.history:workforce_signature');
    Route::get('settings', [$s, 'getSettings'])->middleware($perm('workforce_signature.admin'));
    Route::put('settings', [$s, 'updateSettings'])->middleware($perm('workforce_signature.admin'));
    Route::get('/', [$s, 'index'])->middleware($perm('workforce_signature.view'))->middleware('module.history:workforce_signature');
    Route::post('/', [$s, 'store'])->middleware($perm('workforce_signature.request'));
    Route::get('{id}', [$s, 'show'])->whereNumber('id')->middleware($perm('workforce_signature.view'))->middleware('module.history:workforce_signature');
    // W-SIGNATURE-12 — supervision opérationnelle + registre des certificats (lecture seule, agrégé/non sensible).
    Route::get('supervision', [$s, 'supervision'])->middleware($perm('workforce_signature.view_evidence'));
    Route::get('reconciliation', [$s, 'reconciliation'])->middleware($perm('workforce_signature.view_evidence'));
    Route::get('certificates', [$s, 'certificates'])->middleware($perm('workforce_signature.view_evidence'))->middleware('module.history:workforce_signature');
    Route::get('{id}/evidence-package', [$s, 'evidencePackage'])->whereNumber('id')->middleware($perm('workforce_signature.view_evidence'))->middleware('module.history:workforce_signature');
    Route::get('{id}/evidence', [$s, 'evidence'])->whereNumber('id')->middleware($perm('workforce_signature.view_evidence'))->middleware('module.history:workforce_signature');
    Route::get('{id}/download', [$s, 'downloadSigned'])->whereNumber('id')->middleware([$perm('workforce_signature.view'), \App\Modules\Workforce\Documents\Security\EnsureCanOpenGeneratedDocument::class.':signature'])->middleware('module.history:workforce_signature'); // ADR-771
    Route::get('{id}/verify', [$s, 'verify'])->whereNumber('id')->middleware($perm('workforce_signature.view'))->middleware('module.history:workforce_signature');
    Route::post('{id}/cancel', [$s, 'cancel'])->whereNumber('id')->middleware($perm('workforce_signature.manage'));
    // DOC-SIGN-01 — one more attempt to propagate a cancellation the provider has not confirmed (pending / failed)
    Route::post('{id}/provider-cancellation/retry', [\App\Modules\Workforce\Signature\Http\SignatureProviderCancellationController::class, 'retry'])->whereNumber('id')->middleware([$perm('workforce_signature.manage'), 'throttle:20,1']);
    Route::post('{id}/remind', [$s, 'remind'])->whereNumber('id')->middleware($perm('workforce_signature.manage'));
    // W-SIGNATURE-9 (§3) — réinitialisation de la clé d'un signataire (révoque + ré-invite). L'émetteur ne signe jamais.
    Route::post('{id}/signers/{signerId}/reset-key', [$s, 'resetSignerKey'])->whereNumber('id')->whereNumber('signerId')->middleware($perm('workforce_signature.manage'));
});

// ── Documentation (ADR-356: routes moved to /api/help-center/* unified API) ──

// ── ADR-871 — API & intégrations (comptes de service, webhooks sortants, journal) ──
Route::prefix('integrations')->middleware('company.access:use-permission,integrations.manage')->group(function () {
    $ic = \App\Modules\Integrations\Http\IntegrationsController::class;
    Route::get('/', [$ic, 'index']);
    Route::post('/api-clients', [$ic, 'createClient'])->middleware('throttle:20,1');
    Route::post('/api-clients/{id}/rotate', [$ic, 'rotateClient'])->whereNumber('id');
    Route::post('/api-clients/{id}/revoke', [$ic, 'revokeClient'])->whereNumber('id');
    Route::post('/webhooks', [$ic, 'createWebhook'])->middleware('throttle:20,1');
    Route::post('/webhooks/{id}/status', [$ic, 'setWebhookStatus'])->whereNumber('id');
    Route::post('/webhook-deliveries/{deliveryId}/replay', [$ic, 'replay'])->whereNumber('deliveryId');
    // connecteur universel & prestataire de paie (fichier)
    $cc = \App\Modules\Integrations\Http\ConnectionsController::class;
    Route::get('/providers', [$cc, 'providers']);
    Route::post('/connections', [$cc, 'store']);
    Route::get('/connections/{id}', [$cc, 'show'])->whereNumber('id');
    Route::post('/connections/{id}/status', [$cc, 'setStatus'])->whereNumber('id');
    Route::post('/connections/{id}/external-ids/preview', [$cc, 'previewExternalIds'])->whereNumber('id')->middleware('throttle:20,1');
    Route::post('/connections/{id}/runs/{runId}/confirm', [$cc, 'confirmRun'])->whereNumber(['id', 'runId']);
    Route::post('/connections/{id}/payroll-export', [$cc, 'exportPayroll'])->whereNumber('id')->middleware('throttle:20,1');
    Route::post('/conflicts/{conflictId}/resolve', [$cc, 'resolveConflict'])->whereNumber('conflictId');
});

// ── ADR-872 — Assistant IA : état / question / brouillons (tout membre : les outils filtrent par droits) ;
// réglages et ordres permanents (integrations.manage). Désactivé par défaut ; « non configuré » sans fournisseur.
Route::prefix('assistant')->group(function () {
    $ac = \App\Modules\Core\Assistant\AssistantController::class;
    Route::get('/status', [$ac, 'status']);
    Route::post('/ask', [$ac, 'ask'])->middleware('throttle:20,1');
    Route::get('/drafts', [$ac, 'drafts']);
    Route::post('/drafts/{id}/discard', [$ac, 'discard'])->whereNumber('id');
    Route::middleware('company.access:use-permission,integrations.manage')->group(function () use ($ac) {
        Route::get('/settings', [$ac, 'settings']);
        Route::put('/settings', [$ac, 'saveSettings']);
        Route::post('/orders', [$ac, 'createOrder']);
        Route::put('/orders/{id}', [$ac, 'setOrder'])->whereNumber('id');
    });
});
