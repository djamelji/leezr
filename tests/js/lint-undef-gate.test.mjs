// MF-1 — the undefined-identifier gate (.eslintrc.undef.cjs, `pnpm lint:undef`, run in CI) must catch a J-01-class
// defect — an identifier used in <script setup> but never declared — while accepting the auto-imported composables
// and Vue compiler macros the code relies on. Run : node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'
import path from 'node:path'

const require = createRequire(import.meta.url)
const { ESLint } = require('eslint')

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')
const eslint = new ESLint({ cwd: root, useEslintrc: false, overrideConfigFile: path.join(root, '.eslintrc.undef.cjs') })
const page = path.join(root, 'resources/js/pages/company/workforce/planning/gate-probe.vue')

async function undefinedNames(code) {
  const [result] = await eslint.lintText(code, { filePath: page })

  return result.messages.map(m => {
    assert.equal(m.ruleId, 'no-undef', `unexpected message: ${m.message}`)

    return m.message.split("'")[1]
  })
}

test('J-01: an identifier provided to children but never declared is reported', async () => {
  const code = `<script setup>
definePage({ meta: { module: 'workforce', permission: 'planning.view' } })
const { canWrite } = useCan()
provide('planningGrid', {
  can,
  canWrite,
})
</script>
<template><div /></template>
`

  assert.deepEqual(await undefinedNames(code), ['can'])
})

test('auto-imported composables, Vue APIs and compiler macros are accepted', async () => {
  const code = `<script setup>
definePage({ meta: { module: 'workforce' } })
const props = defineProps({ id: Number })
const emit = defineEmits(['done'])
const { can } = useCan()
const { t } = useI18n()
const open = ref(false)
const label = computed(() => (can('x') && open.value ? t('a') : String(props.id)))
watch(open, () => emit('done'))
onMounted(() => nextTick())
</script>
<template><div>{{ label }}</div></template>
`

  assert.deepEqual(await undefinedNames(code), [])
})

test('the gate is clean on the whole front-end today', async () => {
  const results = await eslint.lintFiles(['resources/js/**/*.{js,vue}'])
  const offenders = results.flatMap(r => r.messages.map(m => `${path.relative(root, r.filePath)}:${m.line} ${m.message}`))

  assert.ok(results.length > 500, `the gate must actually lint the front-end (linted ${results.length} files)`)
  assert.deepEqual(offenders, [])
})
