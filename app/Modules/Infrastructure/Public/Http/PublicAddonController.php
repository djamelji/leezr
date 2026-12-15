<?php

namespace App\Modules\Infrastructure\Public\Http;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Markets\Market;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Modules\SignupOffer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * ADR-300: Public (no auth) endpoint for addon module catalog.
 */
class PublicAddonController extends Controller
{
    /**
     * GET /api/public/addons?jobdomain={key}&plan={key}&market={key}
     *
     * Returns the modules a company of this (jobdomain, plan) can subscribe to at signup (SignupOffer).
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'jobdomain' => ['required', 'string', \Illuminate\Validation\Rule::exists('jobdomains', 'key')->where('is_active', true)->where('signup_available', true)],
            'plan' => ['required', 'string'],
            'market' => ['sometimes', 'string', 'exists:markets,key'],
        ]);

        $planKey = $request->query('plan');
        $jobdomainKey = $request->query('jobdomain');

        $jobdomain = Jobdomain::where('key', $jobdomainKey)
            ->where('is_active', true)
            ->first();

        if (! $jobdomain) {
            return response()->json(['addons' => [], 'currency' => 'EUR']);
        }

        // MF-3A (R-004, R-046) — the SAME commercial authority as the company catalogue (ModuleCommercialPolicy, through
        // SignupOffer) : a preview, internal, unlisted or unpriced module is never offered ; each option says the paid
        // modules its activation also activates and bills
        $definitions = ModuleRegistry::definitions();
        $addons = [];
        foreach (SignupOffer::offered($jobdomain, (string) $planKey) as $offer) {
            $manifest = $definitions[$offer['key']];
            $pm = PlatformModule::where('key', $offer['key'])->first();
            $addons[] = [
                'key' => $offer['key'],
                'name' => $pm->display_name_override ?? $manifest->name,
                'description' => $manifest->description ?? '',
                'price' => $offer['amount'],
                'icon' => $manifest->iconRef ?? null,
                'requires' => $offer['paid_requires'],
                // ADR-951 — a per-employee price is SAID (« gratuit jusqu'à N salariés, puis X € ») : 0 € today is not free forever
                'seat_pricing' => self::seatPricing((array) $pm->addon_pricing, (string) $planKey),
            ];
        }

        // Resolve currency from market
        $market = Market::where('key', $request->query('market'))->first();
        $currency = $market?->currency ?? 'EUR';

        return response()->json([
            'addons' => $addons,
            'currency' => $currency,
        ]);
    }

    /** @return array{included: int, then_cents: int}|null */
    private static function seatPricing(array $pricing, string $planKey): ?array
    {
        if (($pricing['pricing_model'] ?? null) !== 'per_seat') {
            return null;
        }
        $params = (array) ($pricing['pricing_params'] ?? []);

        return ['included' => (int) ($params['included'][$planKey] ?? 0), 'then_cents' => (int) round(((float) ($params['overage_unit_price'][$planKey] ?? 0)) * 100)];
    }
}
