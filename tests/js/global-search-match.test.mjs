// ADR-935 — global search matching : accents, synonyms, typos, ranking. Run : node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { distance, fold, parseGroups, rankEntries, scoreEntry } from '../../resources/js/core/search/globalSearchMatch.js'

const groups = parseGroups([
  'salarié, employé, collaborateur, personne, équipe',
  'congé, absence, vacances',
  'paie, salaire, bulletin',
  'facture, facturation, abonnement',
  'expédition, livraison, colis',
])
const verbs = ['ajouter', 'créer', 'déclarer', 'demander', 'nouveau', 'embaucher', 'préparer']
const entries = [
  { key: 'people', label: 'Collaborateurs', kind: 'page' },
  { key: 'workforce-leave', label: 'Congés et absences', kind: 'page' },
  { key: 'search-request-leave', label: 'Déclarer une absence', kind: 'action' },
  { key: 'workforce-payroll', label: 'Préparation de la paie', kind: 'page' },
  { key: 'billing', label: 'Abonnement', keywords: 'factures, paiement', kind: 'page' },
  { key: 'shipments', label: 'Expéditions', kind: 'page' },
  { key: 'team.add-person', label: 'Ajouter une personne', kind: 'action' },
]

test('folding removes accents, case and punctuation', () => {
  assert.equal(fold('Déclarer  une Absence !'), 'declarer une absence')
})

test('accents and case are ignored', () => {
  assert.equal(rankEntries(entries, 'EXPEDITION')[0].key, 'shipments')
  assert.equal(rankEntries(entries, 'conges')[0].key, 'workforce-leave')
})

test('business synonyms find the page under its own name', () => {
  assert.equal(rankEntries(entries, 'salarié', groups)[0].key, 'people')
  assert.equal(rankEntries(entries, 'employe', groups)[0].key, 'people')
  assert.ok(rankEntries(entries, 'vacances', groups).some(e => e.key === 'workforce-leave'))
  assert.ok(rankEntries(entries, 'facture', groups).some(e => e.key === 'billing'))
  assert.ok(rankEntries(entries, 'livraison', groups).some(e => e.key === 'shipments'))
  assert.ok(rankEntries(entries, 'salaire', groups).some(e => e.key === 'workforce-payroll'))
})

test('small typos are tolerated, unrelated words are not', () => {
  assert.equal(rankEntries(entries, 'collaborateru', groups)[0].key, 'people')
  assert.equal(rankEntries(entries, 'expedtion', groups)[0].key, 'shipments')
  assert.deepEqual(rankEntries(entries, 'zzzz', groups), [])
  assert.equal(distance('abc', 'xyz'), 3)
})

test('every typed word must match ; an action verb ranks the action first', () => {
  assert.deepEqual(rankEntries(entries, 'absence paie', groups), [])
  const r = rankEntries(entries, 'declarer absence', groups, verbs)
  assert.equal(r[0].key, 'search-request-leave')
  assert.equal(rankEntries(entries, 'ajouter', groups, verbs)[0].key, 'team.add-person')
})

test('« salarié » does not pull the payroll page through « salaires » (no typo on keywords)', () => {
  const pay = [{ key: 'workforce-payroll', label: 'Préparation de la paie', keywords: 'paie, salaires, bulletins' }]
  assert.deepEqual(rankEntries(pay, 'salarie', groups), [])
  assert.equal(rankEntries(pay, 'salaire', groups).length, 1)
})

test('a label match outranks a keyword match', () => {
  assert.ok(scoreEntry({ label: 'Factures' }, 'factures') > scoreEntry({ label: 'Abonnement', keywords: 'factures' }, 'factures'))
})
