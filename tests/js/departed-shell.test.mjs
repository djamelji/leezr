// EMP-FIX-01 (round 3) — a departed person whose access is kept (ADR-940.1) is served only his personal read-only surface :
// the shell never calls /api/modules, /api/live/config nor /api/realtime/stream, polls only his personal space, keeps the
// menu and the routes to « Mon espace », and never shows a raw refusal. A person in post : unchanged (live refresh kept).
// Run : node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { companyResources } from '../../resources/js/core/runtime/resources.js'

const src = p => readFileSync(new URL(`../../${p}`, import.meta.url), 'utf8')
const between = (s, a, b) => s.slice(s.indexOf(a), b ? s.indexOf(b, s.indexOf(a)) : undefined)

test('boot : modules and job domain are not requested by a departed person ; the personal shell (nav) still is', () => {
  const byKey = Object.fromEntries(companyResources.map(r => [r.key, r]))
  assert.equal(byKey['features:modules'].skipWhenDeparted, true)
  assert.equal(byKey['tenant:jobdomain'].skipWhenDeparted, true)
  assert.ok(!byKey['features:nav'].skipWhenDeparted, '/api/nav is part of the personal surface')
  assert.ok(!byKey['auth:companies'].skipWhenDeparted)
  const job = src('resources/js/core/runtime/job.js')
  const skip = between(job, "if (this.resource.skipWhenDeparted", "this.status = 'running'")
  assert.match(skip, /deps\.resolveStore\('auth'\)\.isDepartedPersonal/)
  assert.match(skip, /this\.status = 'done'[\s\S]*return/)
})

test('realtime : no live config and no stream for a departed person ; unchanged for a person in post', () => {
  const runtime = src('resources/js/core/runtime/runtime.js')
  const init = between(runtime, '_initRealtime() {', '_startSseStream(companyId) {')
  const guard = init.indexOf('if (authStore.isDepartedPersonal) return')
  assert.ok(guard > 0, 'guarded')
  assert.ok(guard < init.indexOf('live.start('), 'before /api/live/config')
  assert.ok(guard < init.indexOf('_startSseStream'), 'before the EventSource')
  assert.match(init, /live\.start\(\{ company: Number\(companyId\)/, 'a person in post still gets the live core')
})

test('polling : a departed person refreshes only his personal space ; a person in post keeps nav + companies + space', () => {
  const runtime = src('resources/js/core/runtime/runtime.js')
  const poll = between(runtime, '_refreshNavAndAuth() {', '_refreshPlatformNav() {')
  const departed = between(poll, "if (resolveStore('auth').isDepartedPersonal) {", "cacheRemove('features:nav')")
  assert.match(departed, /refreshTenantScoped\(\)\s*return/)
  assert.doesNotMatch(departed, /fetchCompanyNav|fetchMyCompanies|fetchModules/)
  const inPost = poll.slice(poll.indexOf("cacheRemove('features:nav')"))
  assert.match(inPost, /navStore\.fetchCompanyNav\(\)/)
  assert.match(inPost, /authStore\.fetchMyCompanies\(\)/)
  assert.match(inPost, /refreshTenantScoped\(\)/)
})

test('menu and routes : limited to the personal space', () => {
  const nav = src('resources/js/core/stores/nav.js')
  assert.match(nav, /export const DEPARTED_ROUTES = \['company-my-space', 'account-settings', 'notifications', 'company403'\]/)
  assert.match(nav, /companyGroups: state => \(suspended\(\) \? SUSPENDED_GROUPS : departed\(\) \? personalOnly\(state\._companyGroups\) : state\._companyGroups\)/)
  for (const g of ['companyWidgets', 'companyFooterLinks', 'companyActions'])
    assert.match(nav, new RegExp(`${g}: state => \\(suspended\\(\\) \\|\\| departed\\(\\) \\? \\[\\]`), g)
  const guards = src('resources/js/plugins/1.router/guards.js')
  const block = between(guards, 'if (auth.isDepartedPersonal) {', 'Surface guard')
  assert.match(block, /DEPARTED_ROUTES\.some/)
  assert.match(block, /return \{ name: 'company-my-space-tab', params: \{ tab: 'documents' \} \}/)
  for (const l of ['DefaultLayoutWithVerticalNav', 'DefaultLayoutWithHorizontalNav'])
    assert.match(src(`resources/js/layouts/components/${l}.vue`), /!authStore\.isDepartedPersonal/, `${l} : no company search`)
})

test('refusals : never a raw toast — personal-only refusals silent, access ended said once in the person\'s language', () => {
  const api = src('resources/js/utils/api.js')
  const b = between(api, "if (response._data?.reason === 'departure_personal_only')", 'if (!options._silent403)')
  assert.match(b, /=== 'departure_personal_only'\)\s*return/)
  assert.match(b, /toast\(getI18n\(\)\.global\.t\('departure\.accessEnded'\), 'warning'\)/)
  for (const l of ['fr', 'en']) {
    assert.ok(JSON.parse(src(`resources/js/plugins/i18n/locales/${l}.json`)).departure.accessEnded, `${l} front key`)
    const php = src(`lang/${l}/departures.php`)
    assert.match(php, /'access_ended' => '/)
    assert.match(php, /'personal_only' => '/)
  }
  const ctx = src('app/Company/Http/Middleware/SetCompanyContext.php')
  assert.match(ctx, /__\('departures\.access_ended'\) : __\('departures\.personal_only'\)/)
  assert.doesNotMatch(ctx, /Since your departure/)
})

test('the departed flag comes from the existing companies read model (no new route)', () => {
  const rm = src('app/Core/Auth/ReadModels/UserCompaniesReadModel.php')
  assert.match(rm, /'departed' => \\App\\Modules\\Workforce\\Departures\\DepartureAccess::state\(\(int\) \$membership->company_id, \(int\) \$membership->user_id\) === 'personal'/)
  assert.match(src('resources/js/core/stores/auth.js'), /isDepartedPersonal\(\) \{ return Boolean\(this\.currentCompany\?\.departed\) \}/)
})
