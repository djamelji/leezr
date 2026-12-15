<?php

use App\Modules\Infrastructure\Auth\Http\AuthController;
use App\Modules\Infrastructure\Auth\Http\PasswordResetController;
use App\Modules\Infrastructure\Webhooks\Http\WebhookController;
use App\Modules\Infrastructure\Public\Http\PublicAddonController;
use App\Modules\Infrastructure\Public\Http\HelpCenterController;
use App\Modules\Infrastructure\Public\Http\PublicFieldController;
use App\Modules\Infrastructure\Public\Http\PublicCouponController;
use App\Modules\Infrastructure\Public\Http\PublicPlanController;
use App\Modules\Infrastructure\Public\Http\PublicI18nController;
use App\Modules\Infrastructure\Public\Http\PublicMarketController;
use App\Modules\Infrastructure\Public\Http\PublicWorldController;
use App\Modules\Infrastructure\Public\Http\PublicThemeController;
use App\Modules\Infrastructure\System\Http\RuntimeErrorController;
use App\Modules\Platform\Audience\Http\AudienceController;
use Illuminate\Support\Facades\Route;

// Public (no auth) — rate limited
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1,auth-register');
Route::post('/register/funnel-track', \App\Modules\Infrastructure\Auth\Http\FunnelTrackController::class)->middleware('throttle:30,1');
// ADR-918 — public signup reads : company lookup (official directory) and configuration preview ; no write
Route::post('/register/lookup', [\App\Modules\Infrastructure\Auth\Http\RegistrationConventionController::class, 'lookup'])->middleware('throttle:10,1');
Route::post('/register/preview', [\App\Modules\Infrastructure\Auth\Http\RegistrationConventionController::class, 'preview'])->middleware('throttle:30,1');
Route::post('/register/confirm-payment', \App\Modules\Infrastructure\Auth\Http\ConfirmRegistrationPaymentController::class)
    ->middleware(['auth:sanctum', 'throttle:10,1,auth-register-payment']);
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:15,1,auth-login');
Route::post('/2fa/verify', [AuthController::class, 'verify2fa'])->middleware('throttle:5,1,auth-2fa');
Route::post('/forgot-password', [PasswordResetController::class, 'forgotPassword'])->middleware('throttle:5,1,auth-forgot');
Route::post('/reset-password', [PasswordResetController::class, 'resetPassword'])->middleware('throttle:5,1,auth-reset');

// ADR-330: Lightweight version endpoint for live version polling
Route::get('/public/version', fn () => response()->json([
    'version' => config('app.build_version', 'dev'),
]))->middleware('throttle:60,1');

// ADR-831 — E2E target proof : 200 only when the served app runs on a marked isolated clone (never in production).
if (! app()->isProduction()) {
    Route::get('/_recipe/identity', \App\Modules\Infrastructure\System\Http\RecipeIdentityController::class)->middleware('throttle:60,1');
}

// ADR-861 (L7.11) — theme and world are read by EVERY full page load (Company, Platform, public). At 30/min per IP an
// office behind one address (or a few reloads) got 429 and silently fell back to defaults (en-US, USD, default theme).
// Both are platform-wide and user-independent : a bootstrap budget per IP (the api group stays no-store, NoCacheHeaders).
// Public theme (primary color + typography for unauthenticated pages)
Route::get('/public/theme', PublicThemeController::class)->middleware('throttle:600,1');

// Public world settings (locale, currency, timezone for all pages)
Route::get('/public/world', PublicWorldController::class)->middleware('throttle:600,1');

// Public plans & pricing (ADR-100 — no auth)
// MF-3B — the read-only catalogue is read by the public site AND the sign-up (several calls each) : 30/min per IP made a
// visitor behind an office address lose the offer silently (same reasoning as ADR-861). Reads get a browsing budget ;
// the computed estimate and the coupon check keep their stricter ones.
Route::prefix('public')->middleware('throttle:120,1,public-catalogue')->group(function () {
    Route::get('/plans', [PublicPlanController::class, 'index']);
    Route::get('/plans/preview', [PublicPlanController::class, 'preview']);
    Route::get('/fields', [PublicFieldController::class, 'companyFields']);
    Route::get('/addons', [PublicAddonController::class, 'index']);
});
Route::prefix('public')->middleware('throttle:30,1,public-estimate')->group(function () {
    Route::post('/plans/estimate-registration', [PublicPlanController::class, 'estimateRegistration']);
    Route::post('/validate-coupon', PublicCouponController::class)->middleware('throttle:10,1,public-coupon');
});

// Help Center — unified API (ADR-356 — optional auth via session cookies)
Route::prefix('help-center')->middleware('throttle:60,1')->group(function () {
    Route::get('/', [HelpCenterController::class, 'index']);
    Route::get('/search', [HelpCenterController::class, 'search']);
    Route::get('/topic/{slug}', [HelpCenterController::class, 'topic']);
    Route::get('/article/{topicSlug}/{articleSlug}', [HelpCenterController::class, 'article']);
    Route::post('/article/{id}/feedback', [HelpCenterController::class, 'feedback']);
});

// Public markets & i18n (ADR-104 — no auth)
Route::prefix('public')->middleware('throttle:30,1')->group(function () {
    Route::get('/markets', [PublicMarketController::class, 'index']);
    Route::get('/markets/{key}', [PublicMarketController::class, 'show']);
    Route::get('/i18n/{locale}/{namespace?}', [PublicI18nController::class, 'bundle']);
});

// Audience — public (throttled, no auth, module-gated)
Route::prefix('audience')->middleware(['module.active:platform.audience', 'throttle:10,1'])->group(function () {
    Route::post('/subscribe', [AudienceController::class, 'subscribe']);
    Route::post('/confirm', [AudienceController::class, 'confirm']);
    Route::post('/unsubscribe', [AudienceController::class, 'unsubscribe']);
    Route::get('/maintenance-page', [AudienceController::class, 'maintenancePage']);
});

// Webhooks — public (no auth, external services)
Route::post('/webhooks/billing', WebhookController::class)->middleware('throttle:60,1');

// Provider-specific webhooks with idempotency (ADR-124)
Route::post('/webhooks/payments/{providerKey}', \App\Modules\Infrastructure\Webhooks\Http\PaymentWebhookController::class)
    ->middleware('throttle:120,1');

// W-SIGNATURE-1 (ADR-651) — webhooks prestataire de signature (vérifiés + idempotents).
Route::post('/webhooks/signatures/{provider}', \App\Modules\Workforce\Signature\Http\SignatureWebhookController::class)
    ->middleware('throttle:120,1');

// W-SIGNATURE-1 (ADR-651) — parcours PUBLIC du signataire (token opaque, sans auth ni contexte tenant).
// ADR-871 — inbound events of an integration connection (public, HMAC-signed, deduplicated, rate-limited).
Route::post('/public/integrations/{connection}/events', [\App\Modules\Integrations\Http\ConnectionsController::class, 'inbound'])->middleware('throttle:120,1');

Route::prefix('public/signature')->middleware('throttle:30,1')->group(function () {
    Route::get('/{token}', [\App\Modules\Workforce\Signature\Http\SignerController::class, 'show']);
    Route::get('/{token}/document', [\App\Modules\Workforce\Signature\Http\SignerController::class, 'document']);
    // W-SIGNATURE-7/8 — phase 1 PAdES externe (preuve de possession → émission cert → octets to_sign).
    // 30/min : un parcours légitime enchaîne show→prepare→sign et peut re-enrôler (changement d'appareil) ;
    // sous NAT d'entreprise plusieurs collaborateurs partagent une IP. La garde principale reste le token
    // opaque à usage unique (404 à la moindre erreur). Reste protecteur contre l'abus.
    Route::post('/{token}/prepare', [\App\Modules\Workforce\Signature\Http\SignerController::class, 'prepare'])->middleware('throttle:30,1');
    Route::post('/{token}/sign', [\App\Modules\Workforce\Signature\Http\SignerController::class, 'sign'])->middleware('throttle:30,1');
    Route::post('/{token}/decline', [\App\Modules\Workforce\Signature\Http\SignerController::class, 'decline'])->middleware('throttle:10,1');
});

// ADR-796 (L6) — portail PUBLIC du dossier d'intégration : le jeton du lien (fragment d'URL) n'est envoyé
// qu'une fois, dans le CORPS de la requête, puis échangé contre un cookie HttpOnly limité à ce chemin.
Route::prefix('public/onboarding')->middleware([\App\Modules\Workforce\Onboarding\Http\OnboardingPublicHeaders::class, 'throttle:60,1,onb'])->group(function () {
    $c = \App\Modules\Workforce\Onboarding\Http\OnboardingPortalController::class;
    Route::post('/session', [$c, 'open'])->middleware('throttle:10,1,onb-open');
    Route::get('/', [$c, 'show']);
    Route::put('/values', [$c, 'save'])->middleware('throttle:30,1,onb-save');
    Route::post('/documents/{code}', [$c, 'upload'])->where('code', '[a-z0-9_]{1,60}')->middleware('throttle:20,1,onb-upload');
    Route::post('/code', [$c, 'sendCode'])->middleware('throttle:3,10,onb-code');
    Route::post('/verify', [$c, 'verify'])->middleware('throttle:10,10,onb-verify');
    Route::post('/submit', [$c, 'submit'])->middleware('throttle:10,1,onb-submit');
    Route::post('/close', [$c, 'close']);
});

// ADR-819 — page PUBLIQUE de candidature par parrainage : jeton dans le corps, liens expirables à usage unique.
Route::prefix('public/referral')->middleware([\App\Modules\Workforce\Onboarding\Http\OnboardingPublicHeaders::class, 'throttle:30,1,ref'])->group(function () {
    $c = \App\Modules\Workforce\Referral\Http\ReferralPortalController::class;
    Route::post('/view', [$c, 'view'])->middleware('throttle:20,1,ref-view');
    Route::post('/apply', [$c, 'apply'])->middleware('throttle:5,10,ref-apply');
});

// Runtime error reporting — public (no auth, frontend → backend)
Route::post('/runtime-error', RuntimeErrorController::class)->middleware('throttle:10,1');

// Authenticated (auth:sanctum)
Route::middleware(['auth:sanctum', 'session.governance'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/my-companies', [AuthController::class, 'myCompanies']);

    // M7 LOT 2 — the invited person's own pending invitations (no company context: no access yet).
    Route::get('/my-invitations', [\App\Modules\Infrastructure\Auth\Http\MyInvitationController::class, 'index']);
    Route::post('/my-invitations/{id}/accept', [\App\Modules\Infrastructure\Auth\Http\MyInvitationController::class, 'accept'])->whereNumber('id')->middleware('throttle:20,1');
    Route::post('/my-invitations/{id}/decline', [\App\Modules\Infrastructure\Auth\Http\MyInvitationController::class, 'decline'])->whereNumber('id')->middleware('throttle:20,1');

    // Heartbeat (session keepalive — governance middleware handles TTL header)
    Route::post('/heartbeat', fn () => response()->noContent());
});
