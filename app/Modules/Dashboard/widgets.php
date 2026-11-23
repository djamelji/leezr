<?php

// Dashboard module widget declarations (ADR-149, ADR-156)
return [
    // Existing (ADR-149)
    \App\Modules\Dashboard\Widgets\BillingRevenueTrendWidget::class,
    \App\Modules\Dashboard\Widgets\BillingRefundRatioWidget::class,
    \App\Modules\Dashboard\Widgets\BillingArOutstandingWidget::class,

    // Activity (ADR-156)
    \App\Modules\Dashboard\Widgets\BillingLastPaymentsWidget::class,
    \App\Modules\Dashboard\Widgets\BillingLastInvoicesWidget::class,
    \App\Modules\Dashboard\Widgets\BillingLastRefundsWidget::class,

    // KPIs (ADR-156)
    \App\Modules\Dashboard\Widgets\BillingRevenueMtdWidget::class,
    \App\Modules\Dashboard\Widgets\BillingMrrWidget::class,

    // Risk (ADR-156)
    \App\Modules\Dashboard\Widgets\BillingFailedPayments7dWidget::class,
    \App\Modules\Dashboard\Widgets\BillingPendingDunningWidget::class,
    \App\Modules\Dashboard\Widgets\BillingTopFailureReasonsWidget::class,

    // Timeseries (ADR-156)
    \App\Modules\Dashboard\Widgets\BillingCashflowTrendWidget::class,

    // Compliance — company-side, client-resolved (ADR-327)
    \App\Modules\Dashboard\Widgets\ComplianceRateWidget::class,
    \App\Modules\Dashboard\Widgets\CompliancePendingWidget::class,
    \App\Modules\Dashboard\Widgets\WorkforceRequestsWidget::class, // ADR-869 — « À valider » (inbox scoped to the user)
    \App\Modules\Dashboard\Widgets\ComplianceOverdueWidget::class,
    \App\Modules\Dashboard\Widgets\ComplianceRolesWidget::class,
    \App\Modules\Dashboard\Widgets\ComplianceTypesWidget::class,

    // Workforce / Planning — P1 (ADR-744), server-resolved sur données réelles
    \App\Modules\Dashboard\Widgets\WorkforceClockLiveWidget::class,
    \App\Modules\Dashboard\Widgets\WorkforceHeadcountWidget::class,
    \App\Modules\Dashboard\Widgets\WorkforceAnomaliesWidget::class,
    \App\Modules\Dashboard\Widgets\WorkforceTimesheetPendingWidget::class,
    \App\Modules\Dashboard\Widgets\WorkforceLeavePendingWidget::class,
    \App\Modules\Dashboard\Widgets\WorkforceHoursTrendWidget::class,
    \App\Modules\Dashboard\Widgets\PlanningShiftsWidget::class,

    // Onboarding + Plan (ADR-372: pipeline-driven, client-resolved)
    \App\Modules\Dashboard\Widgets\OnboardingSetupWidget::class,
    \App\Modules\Dashboard\Widgets\PlanBadgeWidget::class,

    // Operations — panneaux composites éditoriaux (ADR-745)
    \App\Modules\Dashboard\Widgets\ShipmentsOverviewWidget::class,
    \App\Modules\Dashboard\Widgets\LogisticsFleetWidget::class,
    \App\Modules\Dashboard\Widgets\DocumentsDetailWidget::class,

    // Operations — shipment KPIs, server-resolved (ADR-374)
    \App\Modules\Dashboard\Widgets\ShipmentsTodayWidget::class,
    \App\Modules\Dashboard\Widgets\ShipmentsInTransitWidget::class,
    \App\Modules\Dashboard\Widgets\ShipmentsLateWidget::class,
    \App\Modules\Dashboard\Widgets\ShipmentsUnassignedWidget::class,
    \App\Modules\Dashboard\Widgets\DriversActiveWidget::class,

    // Operations — delivery KPIs, server-resolved (ADR-374)
    \App\Modules\Dashboard\Widgets\DeliveriesMyTodayWidget::class,
    \App\Modules\Dashboard\Widgets\DeliveriesNextWidget::class,
    \App\Modules\Dashboard\Widgets\DeliveriesCompletedTodayWidget::class,

    // AI — platform KPIs, server-resolved, batch datasetKey (ADR-413)
    \App\Modules\Dashboard\Widgets\AiDocsAnalyzedWidget::class,
    \App\Modules\Dashboard\Widgets\AiDetectionsWidget::class,
    \App\Modules\Dashboard\Widgets\AiAutoActionsWidget::class,
    \App\Modules\Dashboard\Widgets\AiConfidenceWidget::class,

    // Platform — panneaux composites éditoriaux (ADR-746, P2)
    \App\Modules\Dashboard\Widgets\PlatformCommercialOverviewWidget::class,
    \App\Modules\Dashboard\Widgets\PlatformPlanDistributionWidget::class,
    \App\Modules\Dashboard\Widgets\PlatformCompaniesOverviewWidget::class,
    \App\Modules\Dashboard\Widgets\PlatformSystemHealthWidget::class,
    \App\Modules\Dashboard\Widgets\PlatformSupportOverviewWidget::class,
    \App\Modules\Dashboard\Widgets\PlatformSecurityOverviewWidget::class,
    \App\Modules\Dashboard\Widgets\PlatformCatalogOverviewWidget::class,

    // Platform — cockpit Leezr 5.0 (ADR-855) : sources existantes (parcours ADR-849, abonnements, journal d'audit)
    \App\Modules\Dashboard\Widgets\PlatformSignupsWidget::class,
    \App\Modules\Dashboard\Widgets\PlatformTrialsEndingWidget::class,
    \App\Modules\Dashboard\Widgets\PlatformRecentActivityWidget::class,
];
