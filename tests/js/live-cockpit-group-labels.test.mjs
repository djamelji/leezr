// Owner (DEV) : « liveCockpit.profiles.groups.celebrations non traduit » — every presentation group a screen can
// override has its label in French and English.
import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const card = readFileSync(new URL('../../resources/js/modules/platform-admin/live-cockpit/DevicePresentationCard.vue', import.meta.url), 'utf8')
const groups = JSON.parse(card.match(/const GROUPS = (\[[^\]]*\])/)[1].replace(/'/g, '"'))

for (const lang of ['fr', 'en']) {
  test(`every overridable group is labelled in ${lang}`, () => {
    const locale = JSON.parse(readFileSync(new URL(`../../resources/js/plugins/i18n/locales/${lang}.json`, import.meta.url), 'utf8'))
    const labels = locale.liveCockpit.profiles.groups

    assert.deepEqual(groups.filter(g => typeof labels[g] !== 'string' || !labels[g]), [])
  })
}
