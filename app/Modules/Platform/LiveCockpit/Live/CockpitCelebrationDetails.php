<?php

namespace App\Modules\Platform\LiveCockpit\Live;

use App\Core\Billing\Payment;
use App\Core\Billing\Subscription;
use App\Core\Live\Platform\PlatformLiveEvent;
use App\Core\Models\Company;
use App\Core\Plans\Plan;
use App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication as App;

/**
 * Mission 2 (ChatGPT D2-E) — what a celebration may say about the new customer, for ONE screen, computed when it reads
 * the feed (never written to the journal, never in a realtime signal) :
 *  - company   : the trade name, only with `cockpit.celebration.company_name` (view_companies) ;
 *  - plan / interval : the plan's name and the billing period, only with `cockpit.celebration.subscription` (view_billing).
 * Nothing else ever : no address, e-mail, phone or person. The entity is found through the fact's internal dedup key
 * (company:{id}, payment:{id}, subscription:{id}) — the key itself never leaves the server. The capabilities are those
 * the device holds NOW (the Device Manager re-checks the responsible operator's coverage on every request) : a
 * withdrawn capability stops the details at the next read.
 */
final class CockpitCelebrationDetails
{
    private const TYPES = ['company.created', 'payment.succeeded', 'trial.converted', 'subscription.activated'];

    /** @param  list<string>  $capabilities @return array{company?: string, plan?: string, interval?: string}|null */
    public static function for(PlatformLiveEvent $event, array $capabilities): ?array
    {
        $name = in_array(App::CELEBRATION_COMPANY_NAME, $capabilities, true);
        $subscription = in_array(App::CELEBRATION_SUBSCRIPTION, $capabilities, true);
        if ((! $name && ! $subscription) || ! in_array($event->type, self::TYPES, true)) {
            return null;
        }
        if (! preg_match('/^(company|payment|subscription):(\d+):/', (string) $event->dedup_key, $m)) {
            return null;
        }
        [$company, $sub] = match ($m[1]) {
            'company' => [Company::query()->find((int) $m[2]), null],
            'payment' => self::fromPayment((int) $m[2]),
            'subscription' => self::fromSubscription((int) $m[2]),
        };
        if ($company === null) {
            return null;
        }
        $sub ??= Subscription::withoutCompanyScope()->where('company_id', $company->id)->whereIn('status', ['active', 'trialing'])->latest('id')->first();

        $out = [];
        if ($name && is_string($company->name) && $company->name !== '') {
            $out['company'] = $company->name;
        }
        if ($subscription) {
            $planKey = $sub?->plan_key ?? $company->plan_key;
            $plan = $planKey ? Plan::query()->where('key', $planKey)->value('name') : null;
            if (is_string($plan) && $plan !== '') {
                $out['plan'] = $plan;
            }
            if (in_array($sub?->interval, ['monthly', 'yearly'], true)) {
                $out['interval'] = $sub->interval;
            }
        }

        return $out === [] ? null : $out;
    }

    /** @return array{0: ?Company, 1: ?Subscription} */
    private static function fromPayment(int $id): array
    {
        $p = Payment::withoutCompanyScope()->find($id);
        if ($p === null) {
            return [null, null];
        }
        $sub = $p->subscription_id ? Subscription::withoutCompanyScope()->find($p->subscription_id) : null;

        return [Company::query()->find($p->company_id), $sub];
    }

    /** @return array{0: ?Company, 1: ?Subscription} */
    private static function fromSubscription(int $id): array
    {
        $s = Subscription::withoutCompanyScope()->find($id);

        return $s ? [Company::query()->find($s->company_id), $s] : [null, null];
    }
}
