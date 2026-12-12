// ADR-914 phase A (FA-15, FA-31) — no Platform-internal term is ever shown to a Company user : neither in the
// Company translations of the SPA nor in the server messages a Company receives. Platform namespaces are listed
// explicitly ; a new Company text containing Market / JobDomain / Preset / Platform fails here.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'

const ROOT = new URL('../../', import.meta.url).pathname
const BAD = /(?<![\p{L}\p{N}_])(?:Market|Markets|Marchés?|JobDomain|Jobdomain|jobdomain|Preset|Platform)(?![\p{L}\p{N}_])/u

// namespaces rendered only in the Platform console (or the Platform login)
const PLATFORM_NS = new Set(['Platform Users', 'regulatoryNav', /* ADR-949 : Platform regulatory navigation */ 'jobdomainConventions', 'conventionSupervision', /* ADR-918 : Platform screens */ 'jobdomainStart', 'jobdomainFunctions', /* ADR-920 : JobDomain › Démarrage, Fonctions */ 'jobdomainAuto', /* ADR-921 */
  'documentation',
  'activity',
  'alerts',
  'payments',
  'markets',
  'languages',
  'translatePage',
  'marketImport',
  'international',
  'jobdomainCompanyFields',
  'cockpit',
  'onboardingFunnel',
  'workforceRef',
  'orgPresetAdmin',
  'jobdomainProfile',
  'presetEditor',
  'presetAdmin',
  'marketRules',
  'marketGeo',
  'platformJobdomains',
  'platformModules',
  'platformContract',
  'liveCockpit', /* ADR-967.6 : Platform › Live Cockpit (and the Platform screens it feeds) */
])

const isCompany = path => !PLATFORM_NS.has(path[0]) && !path[0].startsWith('platform') && !path.at(-1).toLowerCase().includes('platform')
  && !(path[0] === 'nav' && path[1] === 'platform') && !(path[0] === 'l7' && ['settings', 'access'].includes(path[1]))
  && !(path[0] === 'globalSearch' && path[1] === 'markets') // ADR-949 : the Platform « Markets » page in the shared search
  && !(path[0] === 'audit' && (path[1] === 'subtitle' || (path[1] === 'actions' && path[2]?.startsWith('platform'))))
  && !(path[0] === 'roles' && path[1] === 'platformModules')

function offenders(obj, path = [], out = []) {
  for (const [k, v] of Object.entries(obj)) {
    const p = [...path, k]
    if (v && typeof v === 'object') offenders(v, p, out)
    else if (typeof v === 'string' && isCompany(p) && BAD.test(v)) out.push(`${p.join('.')} : ${v.slice(0, 90)}`)
  }

  return out
}

for (const lang of ['fr', 'en']) {
  test(`Company translations (${lang}) never name an internal Platform concept`, () => {
    const dict = JSON.parse(fs.readFileSync(`${ROOT}resources/js/plugins/i18n/locales/${lang}.json`, 'utf8'))

    assert.deepEqual(offenders(dict), [])
  })

  test(`server messages sent to a Company (${lang}) never name an internal Platform concept`, () => {
    const files = ['absences', 'acts', 'contracts', 'counting', 'establishments', 'planning_compliance', 'time_policy', 'validation', 'workforce_errors']
    const found = []
    for (const f of files) {
      const file = `${ROOT}lang/${lang}/${f}.php`
      if (!fs.existsSync(file)) continue
      fs.readFileSync(file, 'utf8').split('\n').forEach((line, i) => {
        if (!line.trim().startsWith('//') && BAD.test(line)) found.push(`${f}.php:${i + 1}`)
      })
    }
    assert.deepEqual(found, [])
  })
}
