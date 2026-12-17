# LEEZR ONE — R2 candidate (leezr-one/r2-candidate)

Base : `leezr-one/r2.5-prep` @ d3c9fd26 (already contains r2.4-prep @ 11e0c590).
Merged in : `leezr-one/r2.2` @ b87704bc (clean), `leezr-one/r2.3-prep` @ dc253df3 (clean),
`integ/comfix-billseat` @ 51c4e1e4 (canonical COM-FIX / BILL-SEAT integration — 2 conflicts).

## Non-trivial resolutions

| File | Reason | Winner |
|---|---|---|
| `app/Core/Modules/ModuleActivationEngine.php` | r2.4-prep carried its own fix for the `$pm` bug (per-key loop `$kpm = PlatformModule::where(...)` + `priceDetermined`). integ fixes it canonically via `ModuleCommercialPolicy::pricingRefusal()` → `priceDetermined()` → `ModuleQuoteCalculator::determinable()`. One implementation only. | integ — r2.4 local workaround removed |
| `tests/Feature/ComFix01CommercialExposureTest.php` | Workforce cascade deactivation: r2.4 asserted only the schedule; integ asserts schedule + dependents operational until the effective date + all three off after `executeDue`. | integ |

## Checked, kept
`ModuleCatalogReadModel` (R2.4 `list_price` / `domain`) differs from integ but reads the price through the same
`ModuleQuoteCalculator` (undetermined → null) : presentation only, no second price rule.
