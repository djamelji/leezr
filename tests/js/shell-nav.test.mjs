// R2.2 LEEZR ONE — the application shell derives its phone bottom bar, its « Plus » sheet and the top bar's trail from
// the navigation the server built (manifests, permissions, context) : nothing is invented, nothing is lost.
// Run : node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { activeTrail, dropOrphanHeadings, monogram, splitForBottomBar, topLevelEntries } from '../../resources/js/core/navigation/shellNav.js'

const link = (key, extra = {}) => ({ title: `nav.company.${key}`, to: { name: key }, icon: { icon: 'tabler-x' }, ...extra })
const group = (key, children) => ({ title: `nav.company.${key}`, icon: { icon: 'tabler-x' }, children: children.map(c => link(c)) })

const company = [link('home'), group('team', ['people', 'members']), link('planning'), link('documents'), link('payroll'), link('modules'), link('settings', { hub: true })]

const keys = list => list.map(i => i.heading ? `#${i.heading}` : i.to?.name || i.title)

test('the bar takes the first four direct links in the server order, groups go to the sheet with their pages', () => {
  const { bar, more } = splitForBottomBar(company)

  assert.deepEqual(keys(bar), ['home', 'planning', 'documents', 'payroll'])
  assert.deepEqual(keys(more), ['nav.company.team', 'modules', 'settings'])
  assert.deepEqual(more[0].children.map(c => c.to.name), ['people', 'members'])
})

test('nothing is lost : bar + sheet hold every top-level entry exactly once', () => {
  for (const items of [company, company.slice(0, 3), [link('a'), link('b'), link('c'), link('d'), link('e')], []]) {
    const { bar, more } = splitForBottomBar(items)

    assert.deepEqual([...bar, ...topLevelEntries(more)].map(i => i.title).sort(), topLevelEntries(items).map(i => i.title).sort())
  }
})

test('five direct links and nothing else : five tabs, no « Plus » sheet holding a single entry', () => {
  const five = ['today', 'planning', 'hours', 'absences', 'documents'].map(k => link(k))
  const { bar, more } = splitForBottomBar(five)

  assert.equal(bar.length, 5)
  assert.deepEqual(more, [])
  assert.equal(splitForBottomBar([...five, link('profile')]).bar.length, 4)
})

test('a role with fewer entries gets a shorter bar and no sheet (the menu differs per role)', () => {
  const employee = [link('my-space'), link('my-documents')]
  const { bar, more } = splitForBottomBar(employee)

  assert.deepEqual(keys(bar), ['my-space', 'my-documents'])
  assert.deepEqual(more, [])
})

test('headings stay in the sheet only when an entry follows them (Platform groups)', () => {
  const platform = [{ heading: 'nav.groups.cockpit' }, link('dashboard'), { heading: 'nav.groups.clients' }, link('companies'), link('support'), { heading: 'nav.groups.finance' }, group('billing', ['invoices']), link('plans'), { heading: 'nav.groups.system' }]
  const { bar, more } = splitForBottomBar(platform)

  assert.deepEqual(keys(bar), ['dashboard', 'companies', 'support', 'plans'])
  assert.deepEqual(keys(more), ['#nav.groups.finance', 'nav.company.billing'])
  assert.deepEqual(keys(dropOrphanHeadings([{ heading: 'a' }, { heading: 'b' }, link('x'), { heading: 'c' }])), ['#b', 'x'])
})

test('the trail of the current page : a link, a group page, or nothing when the page is not in the menu', () => {
  const at = name => item => item.to?.name === name

  assert.deepEqual(activeTrail(company, at('planning')).map(i => i.title), ['nav.company.planning'])
  assert.deepEqual(activeTrail(company, at('members')).map(i => i.title), ['nav.company.team', 'nav.company.members'])
  assert.deepEqual(activeTrail(company, at('a-record-page')), [])
  assert.deepEqual(activeTrail([{ heading: 'x' }, link('dashboard')], at('dashboard')).length, 1)
})

test('monogram of a company or a person', () => {
  assert.equal(monogram('Transports Morel'), 'TM')
  assert.equal(monogram('Leezr Logistics'), 'LL')
  assert.equal(monogram('leezr'), 'L')
  assert.equal(monogram('Jean-Luc Picard'), 'JP')
  assert.equal(monogram('  Élodie   Ödegaard '), 'ÉÖ')
  assert.equal(monogram(''), '')
  assert.equal(monogram(null), '')
})
