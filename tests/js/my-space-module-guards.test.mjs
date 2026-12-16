// P1c-3 ter (ADR-966.29) — browser recette : « Mon espace » queried the shift swaps of Planning while the module was off
// (403 → an error toast to the employee). A section of an optional module is mounted only when that module is active.
// Run : node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const myWork = readFileSync(new URL('../../resources/js/views/pages/my-space/MyWork.vue', import.meta.url), 'utf8')

test('the shift swaps (Planning) are mounted only when Planning is active', () => {
  const tag = myWork.match(/<MyShiftSwaps[\s\S]*?\/>/)?.[0]
  assert.ok(tag, 'MyShiftSwaps is used by MyWork')
  assert.match(tag, /v-if="moduleActive\('workforce_planning'\)"/)
})

// EMP-FIX-01 (E1) — « Aujourd'hui » queried the professional incidents while the Incidents module was off (a 403 toast
// each time it opened). The section is mounted only when the server's personal capability `work_incidents` says so.
test('the professional incidents are mounted only when « Mon espace » serves work_incidents', () => {
  const tag = myWork.match(/<MyWorkIncidents[\s\S]*?\/>/)?.[0]
  assert.ok(tag, 'MyWorkIncidents is used by MyWork')
  assert.match(tag, /v-if="employee && space\.can\('work_incidents'\)"/)
  assert.match(myWork, /const space = usePersonalSpaceStore\(\)/)
  const model = readFileSync(new URL('../../app/Modules/Core/Members/ReadModels/PersonalSpaceReadModel.php', import.meta.url), 'utf8')
  assert.match(model, /'work_incidents' => \$employee && in_array\(\$employee->status, \[Employee::STATUS_ACTIVE, Employee::STATUS_ON_LEAVE, Employee::STATUS_SUSPENDED\], true\)\s*&& ModuleGate::isActive\(\$company, 'workforce_incidents'\)/)
})

// EMP-FIX-01 (E3) — the « on request » option page told everyone to contact sales from Réglages › Fonctionnalités
test('the « on request » option page sends only feature managers to Réglages', () => {
  const page = readFileSync(new URL('../../resources/js/pages/company/module-unavailable.vue', import.meta.url), 'utf8')
  assert.match(page, /canManageModules\.value \? 'moduleUnavailable\.option\.contactSales' : 'moduleUnavailable\.option\.contactSalesMember'/)
  for (const l of ['fr', 'en']) {
    const j = JSON.parse(readFileSync(new URL(`../../resources/js/plugins/i18n/locales/${l}.json`, import.meta.url), 'utf8'))
    const member = j.moduleUnavailable.option.contactSalesMember
    assert.ok(member, `${l} : contactSalesMember exists`)
    assert.doesNotMatch(member, /›|Réglages|Settings|Modules page/, `${l} : no settings path for a non-manager`)
  }
})
