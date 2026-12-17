// R2.6 LEEZR ONE — Qualification des premiers écrans signature. RED by design: `tests/e2e/support/r26-qualification.js`
// does not exist yet. Contract: docs/bmad/product-completion/R2-leezr-one/R2.6/FRAMING.md §6. Run : node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'

const load = () => import('../e2e/support/r26-qualification.js')

const SCREENS = ['home', 'catalogue', 'mine', 'register']

test('qualificationMatrix: 92 cases (40 core + 30 nav + 16 brand + 6 large), register never combined with a nav mode', async () => {
  const { qualificationMatrix } = await load()
  const cases = qualificationMatrix()

  assert.equal(cases.length, 92)
  assert.deepEqual([...new Set(cases.map(c => c.screen))].sort(), [...SCREENS].sort())
  assert.deepEqual([...new Set(cases.map(c => c.width))].sort((a, b) => a - b), [390, 1024, 1280, 1440, 1920, 2560])
  assert.equal(cases.filter(c => c.block === 'core').length, 40)
  assert.equal(cases.filter(c => c.block === 'nav').length, 30)
  assert.equal(cases.filter(c => c.block === 'brand').length, 16)
  assert.equal(cases.filter(c => c.block === 'large').length, 6)
  assert.ok(cases.filter(c => c.screen === 'register').every(c => c.nav === null))
  assert.ok(cases.filter(c => c.dpr === 2).every(c => [390, 1440].includes(c.width) && c.block === 'core'))
  assert.equal(new Set(cases.map(c => JSON.stringify(c))).size, 92, 'no duplicate case')
})

test('caseId: stable file-safe name screen-nav-brand-scheme-width@dpr', async () => {
  const { caseId } = await load()

  assert.equal(caseId({ screen: 'home', nav: 'semi-dark', brand: 'leezr', scheme: 'light', width: 1440, dpr: 2 }), 'home-semi-dark-leezr-light-1440@2x')
  assert.equal(caseId({ screen: 'register', nav: null, brand: 'teal', scheme: 'dark', width: 390, dpr: 1 }), 'register-none-teal-dark-390@1x')
})

test('mockupFor: the existing design-branch file, or null (never an invented reference)', async () => {
  const { mockupFor } = await load()
  const m = o => mockupFor({ nav: 'semi-dark', brand: 'leezr', scheme: 'light', ...o })

  assert.equal(m({ screen: 'home' }), 'accueil-light.html')
  assert.equal(m({ screen: 'home', scheme: 'dark' }), 'accueil-dark.html')
  assert.equal(m({ screen: 'home', nav: 'light' }), 'accueil-nav-claire.html')
  assert.equal(m({ screen: 'home', nav: 'collapsed' }), 'accueil-nav-reduite-claire.html')
  assert.equal(m({ screen: 'home', nav: 'horizontal' }), 'accueil-nav-horizontale.html')
  assert.equal(m({ screen: 'home', nav: 'bordered' }), 'accueil-skin-bordee.html')
  assert.equal(m({ screen: 'home', brand: 'teal' }), 'accueil-light-marque-teal.html')
  assert.equal(m({ screen: 'home', brand: 'teal', scheme: 'dark' }), null)
  assert.equal(m({ screen: 'catalogue', scheme: 'dark' }), 'catalogue-dark.html')
  assert.equal(m({ screen: 'catalogue', nav: 'horizontal' }), null)
  assert.equal(m({ screen: 'mine' }), 'votre-leezr-light.html')
  assert.equal(m({ screen: 'register', nav: null, step: 'company' }), 'inscription-light.html')
  assert.equal(m({ screen: 'register', nav: null, step: 'convention' }), 'inscription-convention-light.html')
  assert.equal(m({ screen: 'register', nav: null, step: 'prepared', scheme: 'dark' }), 'inscription-configuration-dark.html')
  assert.equal(m({ screen: 'register', nav: null, step: 'account' }), 'inscription-compte-light.html')
  assert.equal(m({ screen: 'register', nav: null, step: 'summary' }), 'inscription-recapitulatif-light.html')
  assert.equal(m({ screen: 'register', nav: null, step: 'summary', scheme: 'dark' }), null)
})

test('fidelityDelta: within tolerance → []; beyond → finding with delta; metric missing on one side → unmeasured', async () => {
  const { fidelityDelta } = await load()
  const ref = { navWidth: 264, navEntryHeight: 44, topbarHeight: 72, contentMaxWidth: 1240, contentPadding: 40, bodySize: 14, bodyLineHeight: 22, titleSize: 34 }

  assert.deepEqual(fidelityDelta({ ...ref, navWidth: 266, bodySize: 14.4, bodyLineHeight: 23 }, ref), [])

  const f = fidelityDelta({ ...ref, topbarHeight: 54, bodySize: 15 }, ref)

  assert.deepEqual(f.map(x => x.metric).sort(), ['bodySize', 'topbarHeight'])
  assert.equal(f.find(x => x.metric === 'topbarHeight').delta, -18)

  const noTitle = { ...ref }

  delete noTitle.titleSize
  assert.deepEqual(fidelityDelta(noTitle, ref), [{ metric: 'titleSize', kind: 'unmeasured' }])
  assert.deepEqual(fidelityDelta({ ...ref, navWidth: 270 }, ref, { box: 8 }), [])
})

test('contrastFindings: 4.5:1 normal, 3:1 large (≥ 24 px, or ≥ 18.66 px at weight ≥ 700)', async () => {
  const { contrastFindings } = await load()
  const s = (ratio, size, weight = 400) => ({ text: 'x', ratio, size, weight })

  assert.deepEqual(contrastFindings([s(4.5, 14), s(3, 24), s(3.1, 19, 700)]), [])
  assert.equal(contrastFindings([s(4.49, 14)]).length, 1)
  assert.equal(contrastFindings([s(3.5, 19, 600)]).length, 1)
  assert.equal(contrastFindings([{ text: 'x', ratio: null, size: 14, weight: 400 }])[0].kind, 'unmeasurable')
})

test('axeBlocking: serious and critical block in light AND dark; minor/moderate reported only', async () => {
  const { axeBlocking } = await load()
  const v = [{ id: 'color-contrast', impact: 'serious', nodes: [1, 2] }, { id: 'region', impact: 'moderate', nodes: [1] }, { id: 'aria-hidden-focus', impact: 'critical', nodes: [1] }]

  assert.deepEqual(axeBlocking(v, 'dark').map(x => x.id), ['color-contrast', 'aria-hidden-focus'])
  assert.deepEqual(axeBlocking(v, 'light').map(x => x.id), ['color-contrast', 'aria-hidden-focus'])
  assert.deepEqual(axeBlocking([], 'dark'), [])
})

test('overflowFindings: zero tolerance on page width, spills and geometry rules', async () => {
  const { overflowFindings } = await load()

  assert.deepEqual(overflowFindings({ scrollWidth: 390, clientWidth: 390, overflow: [], geometry: [] }), [])
  assert.equal(overflowFindings({ scrollWidth: 391, clientWidth: 390, overflow: [], geometry: [] })[0].kind, 'page')
  assert.equal(overflowFindings({ scrollWidth: 390, clientWidth: 390, overflow: [{ sel: '.a' }], geometry: [{ rule: 'spills' }] }).length, 2)
})

test('receptionVerdict: GO only with all captures, 0 finding, owner iPhone and an independent Guardian GO', async () => {
  const { receptionVerdict } = await load()
  const ok = { id: 'home-semi-dark-leezr-light-1440@1x', real: 'a.png', reference: 'b.png', findings: [] }
  const base = { cases: [ok], iphone: { by: 'owner', at: '2026-12-18' }, guardian: { verdict: 'GO', author: 'reviewer' }, implementer: 'cc1' }

  assert.deepEqual(receptionVerdict(base), { verdict: 'GO', missing: [] })
  assert.equal(receptionVerdict({ ...base, iphone: null }).verdict, 'NO-GO')
  assert.equal(receptionVerdict({ ...base, guardian: { verdict: 'GO', author: 'cc1' } }).verdict, 'NO-GO')
  assert.equal(receptionVerdict({ ...base, cases: [{ ...ok, findings: [{ kind: 'page' }] }] }).verdict, 'NO-GO')
  assert.equal(receptionVerdict({ ...base, cases: [{ ...ok, real: null }] }).verdict, 'NO-GO')

  // a case without mockup is valid only when its reason is recorded
  assert.equal(receptionVerdict({ ...base, cases: [{ ...ok, reference: null, noReference: 'G2' }] }).verdict, 'GO')
  assert.equal(receptionVerdict({ ...base, cases: [{ ...ok, reference: null }] }).verdict, 'NO-GO')
})
