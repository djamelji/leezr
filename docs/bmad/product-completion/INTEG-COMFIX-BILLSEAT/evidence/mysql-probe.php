<?php
// INTEG-COMFIX-BILLSEAT — MySQL recipe probe on the marked clone. Drives the REAL HTTP routes (kernel, full middleware
// stack) as the company owner. Usage : php probe.php <step>   (env : the recipe env + PROBE_COMPANY, PROBE_USER)
require '/Users/djamel/Sites/leezr-integ/vendor/autoload.php';
$app = require '/Users/djamel/Sites/leezr-integ/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleCommercialPolicy;
use App\Core\Modules\ModuleGate;
use App\Core\Modules\ModuleLifecycle;
use Illuminate\Support\Facades\DB;

$cid = (int) getenv('PROBE_COMPANY');
$uid = (int) getenv('PROBE_USER');
$step = $argv[1] ?? 'state';
$WF = ['workforce', 'workforce_incidents', 'workforce_discipline', 'workforce_planning'];

function api(string $method, string $uri, array $data = []): array
{
    global $kernel, $app, $cid, $uid;
    $req = Illuminate\Http\Request::create($uri, $method, $method === 'GET' ? $data : [], [], [], [
        'HTTP_ACCEPT' => 'application/json', 'HTTP_X_COMPANY_ID' => (string) $cid, 'CONTENT_TYPE' => 'application/json',
        'REMOTE_ADDR' => '127.0.0.1'], $method === 'GET' ? null : json_encode($data));
    $app['auth']->guard('web')->setUser(User::find($uid));
    $res = $kernel->handle($req);
    $kernel->terminate($req, $res);
    $app['auth']->forgetGuards();

    return [$res->getStatusCode(), json_decode($res->getContent(), true)];
}

function out(string $label, $v): void
{
    echo str_pad($label, 34).' '.(is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)).PHP_EOL;
}

function state(): void
{
    global $cid, $WF;
    $c = Company::find($cid);
    out('now', now()->toIso8601String());
    foreach ($WF as $k) {
        out("active[$k]", ModuleGate::isActive($c, $k) ? 'yes' : 'no');
    }
    out('employees (metric)', \App\Core\Billing\Metrics\BusinessMetricRegistry::count($c, 'employees', \Carbon\CarbonImmutable::now())?->quantity);
    out('addon rows', CompanyAddonSubscription::withoutGlobalScopes()->where('company_id', $cid)->whereIn('module_key', $WF)
        ->get(['module_key', 'pricing_model', 'amount_cents', 'included_quantity', 'unit_amount_cents', 'billed_quantity', 'deactivated_at'])->toArray());
    out('lifecycle intents', DB::table('module_lifecycle_intents')->where('company_id', $cid)
        ->get(['id', 'module_key', 'action', 'timing', 'effective_at', 'cascade', 'dependents', 'status', 'failure_reason'])->toArray());
    out('invoice lines (workforce)', DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
        ->where('invoices.company_id', $cid)->where('invoice_lines.module_key', 'workforce')
        ->get(['invoices.id', 'invoices.status', 'invoice_lines.type', 'invoice_lines.description', 'invoice_lines.quantity', 'invoice_lines.amount'])->toArray());
    out('incidents rows', DB::table('workforce_work_incidents')->where('company_id', $cid)->count());
    out('company_modules incidents', DB::table('company_modules')->where('company_id', $cid)->where('module_key', 'workforce_incidents')->first(['is_enabled_for_company', 'config_json']));
}

switch ($step) {
    case 'state':
        state();
        break;

    case 'prep': // Platform fixture : the activity profile grants Incidents + Discipline (as ComFix01 tests do)
        $jd = \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->first();
        $jd->update(['default_modules' => array_values(array_unique([...$jd->default_modules, 'workforce_incidents', 'workforce_discipline']))]);
        out('jobdomain default_modules', $jd->fresh()->default_modules);
        // the historical (pre BILL-SEAT) Workforce is switched off through the product route, to buy it per seat
        [$s, $b] = api('PUT', '/api/modules/workforce/disable', ['cascade' => true]);
        out('PUT disable historical workforce', [$s, $b['deactivated'] ?? $b['message'] ?? null, $b['scheduled'] ?? null]);
        state();
        break;

    case 'buy':
    case 'buy-flat':
        $key = $step === 'buy' ? 'workforce' : 'workforce_planning';
        out('enableRefusal', \App\Core\Modules\ModuleActivationEngine::enableRefusal(Company::find($cid), $key));
        out('pricingRefusal', ModuleCommercialPolicy::pricingRefusal(Company::find($cid), $key));
        [$s, $q] = api('GET', '/api/modules/quote', ['keys' => [$key]]);
        out("GET quote $key", [$s, ['total' => $q['total'] ?? null, 'lines' => $q['lines'] ?? $q['modules'] ?? null, 'hash' => isset($q['quote_hash'])]]);
        [$s, $b] = api('PUT', "/api/modules/$key/enable");
        out("PUT enable $key (no hash)", [$s, $b['reason'] ?? $b['code'] ?? $b['message'] ?? null]);
        if ($s === 409) {
            [$s, $b] = api('PUT', "/api/modules/$key/enable", ['quote_hash' => $q['quote_hash'] ?? null]);
            out("PUT enable $key (consent hash)", [$s, $b['activated'] ?? $b['reason'] ?? $b['message'] ?? null]);
        }
        state();
        break;

    case 'hire':
        $n = (int) (getenv('PROBE_N') ?: 3);
        \App\Core\Tenancy\CompanyContext::runGlobal(function () use ($cid, $n) {
            for ($i = 0; $i < $n; $i++) {
                app(\App\Modules\Workforce\UseCases\CreateEmployeeUseCase::class)->execute(\App\Modules\Workforce\Data\CreateEmployeeData::fromValidated($cid,
                    ['first_name' => 'Integ '.uniqid(), 'last_name' => 'Probe', 'hire_date' => now()->subDay()->toDateString()]));
            }
        });
        state();
        break;

    case 'incident': // a real write through the product route (operational)
        $emp = DB::table('workforce_employees')->where('company_id', $cid)->value('id');
        [$s, $b] = api('POST', '/api/workforce/work-incidents', ['employee_id' => $emp, 'category' => 'other', 'occurred_on' => now()->subDay()->toDateString(),
            'known_on' => now()->toDateString(), 'title' => 'Integ probe', 'description' => 'Integ probe description', 'employee_summary' => 'Integ probe summary']);
        out('POST work-incident', [$s, $b['id'] ?? $b['data']['id'] ?? $b['message'] ?? null]);
        [$s] = api('GET', '/api/workforce/work-incidents');
        out('GET work-incidents', $s);
        break;

    case 'disable':
        [$s, $b] = api('PUT', '/api/modules/workforce/disable', ['cascade' => true]);
        out('PUT disable workforce cascade', [$s, $b['scheduled'] ?? $b['deactivated'] ?? $b['reason'] ?? $b['message'] ?? null]);
        state();
        break;

    case 'cancel': // the customer keeps the module during the grace : the scheduling is cancelled (P3-a)
        [$s, $b] = api('PUT', '/api/modules/workforce/enable');
        out('PUT enable workforce (cancel)', [$s, $b['message'] ?? null]);
        state();
        break;

    case 'after':
        state();
        $c = Company::find($cid);
        foreach (['workforce_incidents', 'workforce_discipline'] as $k) {
            out("state[$k]", ModuleLifecycle::state($c, $k));
            out("holdsRight[$k]", ModuleCommercialPolicy::holdsRight($c, $k));
            out("activationRefusal[$k]", ModuleCommercialPolicy::activationRefusal($c, $k));
        }
        $emp = DB::table('workforce_employees')->where('company_id', $cid)->value('id');
        [$s, $b] = api('POST', '/api/workforce/work-incidents', ['employee_id' => $emp, 'category' => 'other', 'occurred_on' => now()->subDay()->toDateString(),
            'known_on' => now()->toDateString(), 'title' => 'x', 'description' => 'x', 'employee_summary' => 'x']);
        out('POST work-incident (suspended)', [$s, $b['message'] ?? null]);
        [$s, $b] = api('GET', '/api/workforce/work-incidents');
        out('GET work-incidents (history)', [$s, is_array($b) ? count($b['data'] ?? $b['items'] ?? $b) : null]);
        [$s, $b] = api('PUT', '/api/modules/workforce/enable');
        out('PUT enable workforce (re-buy)', [$s, $b['reason'] ?? $b['message'] ?? null]);
        break;
}

if ($step === 'enable-dependents') {
    foreach (['workforce_incidents', 'workforce_discipline'] as $k) {
        out("saleRefusal[$k]", ModuleCommercialPolicy::saleRefusal(Company::find($cid), $k));
        [$s, $b] = api('PUT', "/api/modules/$k/enable");
        out("PUT enable $k (no sale)", [$s, $b['activated'] ?? $b['reason'] ?? $b['message'] ?? null]);
    }
    DB::table('company_modules')->where('company_id', $cid)->where('module_key', 'workforce_incidents')->update(['config_json' => json_encode(['integ_probe' => 'kept'])]);
    state();
}
