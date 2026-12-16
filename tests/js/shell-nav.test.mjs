// R2.2 LEEZR ONE — the application shell derives its phone bottom bar, its « Plus » sheet and the top bar's trail from
// the navigation the server built (manifests, permissions, context) : nothing is invented, nothing is lost.
// Run : node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { activeTrail, dropOrphanHeadings, isHubEntry, monogram, splitForBottomBar, topLevelEntries } from '../../resources/js/core/navigation/shellNav.js'

const link = (key, extra = {}) => ({ title: `nav.company.${key}`, to: { name: key }, icon: { icon: 'tabler-x' }, ...extra })
const group = (key, children) => ({ title: `nav.company.${key}`, icon: { icon: 'tabler-x' }, children: children.map(c => link(c)) })

const company = [link('home'), group('team', ['people', 'members']), link('planning'), link('documents'), link('payroll'), link('modules'), link('settings', { hub: true })]

const keys = list => list.map(i => i.heading ? `#${i.heading}` : i.to?.name || i.title)

test('the bar follows the server order (manifest priority) : a group is a tab opening its main page, the hub goes to the sheet', () => {
  const hubbed = company.map(i => i.to?.name === 'settings' ? { ...i, hub: undefined, icon: { icon: 'tabler-settings', class: 'lz-nav-hub' } } : i)
  for (const items of [company, hubbed]) {
    const { bar, more, barGroups } = splitForBottomBar(items)

    assert.deepEqual(bar.map(i => i.title), ['nav.company.home', 'nav.company.team', 'nav.company.planning', 'nav.company.documents'])
    assert.deepEqual(bar[1].to, { name: 'people' }, 'the group tab opens its first page')
    assert.equal(bar[1].group.children.length, 2)
    assert.deepEqual(keys(more), ['payroll', 'modules', 'settings'])
    assert.deepEqual(barGroups.map(g => g.children.map(c => c.to.name)), [['people', 'members']], 'the group\'s other pages stay one tap away in the sheet')
  }
})

test('a group without any page is not a tab (nothing to open) and stays in the sheet', () => {
  const empty = { title: 'nav.company.empty', icon: { icon: 'tabler-x' }, children: [{ heading: 'x' }] }
  const { bar, more } = splitForBottomBar([link('home'), empty, link('documents')])

  assert.deepEqual(bar.map(i => i.title), ['nav.company.home', 'nav.company.documents'])
  assert.deepEqual(more.map(i => i.title), ['nav.company.empty'])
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

  // five destinations and only headings besides : five tabs, the headings alone are dropped (no empty sheet)
  assert.deepEqual(bar.map(i => i.title), ['nav.company.dashboard', 'nav.company.companies', 'nav.company.support', 'nav.company.billing', 'nav.company.plans'])
  assert.deepEqual(more, [])
  assert.deepEqual(keys(splitForBottomBar([...platform, link('access')]).more), ['#nav.groups.finance', 'plans', '#nav.groups.system', 'access'])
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

test('the hub is recognised from the server flag or from the icon mark useCompanyNav puts on it', () => {
  assert.equal(isHubEntry(link('settings', { hub: true })), true)
  assert.equal(isHubEntry({ icon: { icon: 'x', class: 'lz-nav-hub' } }), true)
  assert.equal(isHubEntry(link('home')), false)
})
