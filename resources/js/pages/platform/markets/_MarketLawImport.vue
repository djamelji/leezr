<script setup>
// ADR-945 — Market › Règles › Code du travail : import of the labour code rules as PROPOSALS « to review ».
// Simulate first (nothing written), then import (backup of the Market's rule versions first). Never a legal validation :
// the designated legal reviewer validates each rule in the list below.
import { useAppToast } from '@/composables/useAppToast'
import { $platformApi } from '@/utils/platformApi'

const props = defineProps({ marketKey: { type: String, required: true } })
const emit = defineEmits(['imported'])
const { t, te } = useI18n()
const { toast } = useAppToast()
const data = ref(null)
const busy = ref('')
const selected = ref([]) // ADR-945 : the rules to import (empty = none chosen yet)
const importable = r => ['to_create', 'to_add_version'].includes(r.outcome)
const toggle = k => { selected.value = selected.value.includes(k) ? selected.value.filter(x => x !== k) : [...selected.value, k] }
const last = computed(() => data.value?.runs?.[0] || null)
const simulation = computed(() => (last.value?.status === 'simulated' ? last.value : null))
const outcome = k => (te(`marketLaw.outcome.${k}`) ? t(`marketLaw.outcome.${k}`) : k)
const OUTCOME_COLOR = { to_create: 'warning', to_add_version: 'warning', created: 'success', new_version: 'success', confirmed: 'default', held: 'info', conflict: 'error', no_match: 'error', ungrounded: 'error', unavailable: 'error' }

async function load() {
  try { data.value = await $platformApi(`/markets/${props.marketKey}/law-import`) }
  catch { data.value = null }
}
async function run(kind) {
  busy.value = kind
  try {
    await $platformApi(kind === 'simulate' ? `/markets/${props.marketKey}/law-import/simulate` : `/markets/${props.marketKey}/law-import`,
      { method: 'POST', body: kind === 'import' ? { simulation_run_id: simulation.value.id, rules: selected.value } : {} })
    selected.value = []
    toast(t(`marketLaw.done.${kind}`), 'success')
    await load()
    if (kind === 'import') emit('imported')
  }
  catch (e) { toast(Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = '' }
}
onMounted(load)
</script>

<template>
  <VCard
    v-if="data"
    variant="outlined"
    class="ma-4"
    data-test="market-law-import"
  >
    <VCardItem>
      <VCardTitle class="text-body-1">
        {{ t('marketLaw.title') }}
      </VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ t('marketLaw.hint', { source: data.source || '—' }) }}
      </VCardSubtitle>
    </VCardItem>
    <VCardText v-if="last">
      <div class="text-body-2 mb-2">
        {{ t(`marketLaw.last.${last.status}`, { date: new Date(last.at).toLocaleString() }) }}
        <span
          v-if="last.backup"
          class="text-medium-emphasis"
          data-test="market-law-backup"
        > — {{ t('marketLaw.backup', { rows: last.backup.rows, path: last.backup.path }) }}</span>
      </div>
      <div class="d-flex flex-wrap gap-1">
        <VChip
          v-for="r in last.rules"
          :key="r.rule_key"
          size="small"
          label
          :color="OUTCOME_COLOR[r.outcome] || 'default'"
          :variant="simulation && importable(r) && selected.includes(r.rule_key) ? 'flat' : 'tonal'"
          :prepend-icon="simulation && importable(r) ? (selected.includes(r.rule_key) ? 'tabler-square-check' : 'tabler-square') : undefined"
          :data-test="`market-law-rule-${r.rule_key}`"
          @click="simulation && importable(r) && toggle(r.rule_key)"
        >
          {{ r.rule_key }} · {{ outcome(r.outcome) }}
        </VChip>
      </div>
    </VCardText>
    <VCardActions class="flex-wrap gap-2">
      <VBtn
        variant="tonal"
        :loading="busy === 'simulate'"
        data-test="market-law-simulate"
        @click="run('simulate')"
      >
        {{ t('marketLaw.simulate') }}
      </VBtn>
      <VBtn
        color="primary"
        :disabled="!simulation || !selected.length"
        :loading="busy === 'import'"
        data-test="market-law-import-btn"
        @click="run('import')"
      >
        {{ t('marketLaw.import', { n: selected.length }) }}
      </VBtn>
      <span class="text-caption text-medium-emphasis text-wrap">{{ simulation ? t('marketLaw.select') + ' ' : '' }}{{ t('marketLaw.never') }}</span>
    </VCardActions>
  </VCard>
</template>
