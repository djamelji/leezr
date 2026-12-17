// R2.2 — the Platform's relative date reads past AND future distances in a readable unit (the companies list showed
// « dans 2 947 365 s » for a date 34 days ahead). Run : node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { relativeTime } from '../../resources/js/views/platform-dashboard/cockpit/cockpitFormat.js'

const NOW = Date.parse('2026-12-17T12:00:00Z')
const at = sec => new Date(NOW + sec * 1000).toISOString()
const fr = (sec, locale = 'fr') => relativeTime(at(sec), locale, NOW)

test('a date 34 days ahead reads in a readable unit, never in seconds', () => {
  assert.equal(fr(2947365), 'le mois prochain')
  assert.equal(fr(20 * 86400), 'dans 20 jours')
  assert.doesNotMatch(fr(2947365), /\ds|seconde/)
})

test('large future and past distances climb to months and years', () => {
  assert.equal(fr(90 * 86400), 'dans 3 mois')
  assert.equal(fr(-90 * 86400), 'il y a 3 mois')
  assert.equal(fr(3 * 365 * 86400), 'dans 3 ans')
  assert.equal(fr(-3 * 365 * 86400), 'il y a 3 ans')
  assert.equal(fr(-2947365), 'le mois dernier')
  assert.equal(fr(-20 * 86400), 'il y a 20 jours')
})

test('short distances keep their unit, both directions', () => {
  assert.equal(fr(-30), 'il y a 30 secondes')
  assert.equal(fr(-5 * 60), 'il y a 5 minutes')
  assert.equal(fr(2 * 3600), 'dans 2 heures')
})

test('the interface language is honoured, empty or invalid input gives nothing', () => {
  assert.equal(fr(-3 * 365 * 86400, 'en'), '3 years ago')
  assert.equal(fr(2947365, 'en'), 'next month')
  assert.equal(relativeTime(null), '')
  assert.equal(relativeTime('not a date'), '')
})

test('a ready Intl.RelativeTimeFormat (the interface language) is accepted', () => {
  const rtf = new Intl.RelativeTimeFormat('en', { numeric: 'auto' })
  assert.equal(relativeTime(at(-3 * 365 * 86400), rtf, NOW), '3 years ago')
})
