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
