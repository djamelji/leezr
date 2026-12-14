<script setup>
// ADR-928 — who the person is for the convention, inside « Cadre de travail » : what Leezr deduced (and from what), what
// is confirmed, and ONLY the answers the convention needs that cannot be deduced. One confirmation, audited.
// Stock components only (AppStatusChip, AppSelect, VBtn).
import AppStatusChip from '@/components/app/AppStatusChip.vue'

const props = defineProps({ rows: { type: Array, default: () => [] }, canConfirm: { type: Boolean, default: false }, busy: { type: Boolean, default: false } })
const emit = defineEmits(['confirm'])
const { t } = useI18n()
const STATUS = { confirmed: ['success', 'popc.status.confirmed'], deduced: ['info', 'popc.status.deduced'], to_complete: ['warning', 'popc.status.toComplete'], to_confirm: ['primary', 'popc.status.toConfirm'] }
const visible = computed(() => props.rows.filter(r => !['not_needed', 'deferred'].includes(r.status))) // ADR-954.5 : a deferred question is not shown
// M-D.3 (K1/K2) — an answer the JobDomain asks to confirm (proposed from the title or the activity) is chosen by the company
const ASK = ['to_complete', 'to_confirm']
const editable = computed(() => visible.value.filter(r => r.choices && (ASK.includes(r.status) || editing.value[r.key])))
const confirmable = computed(() => editable.value.some(r => answers.value[r.key]) && !editable.value.some(r => r.status === 'to_complete' && !answers.value[r.key]))
const editing = ref({})
const answers = ref({})
watch(() => props.rows, rows => { answers.value = Object.fromEntries(rows.filter(r => r.choices).map(r => [r.key, r.value ?? r.proposal ?? null])); editing.value = {} }, { immediate: true })
const value = r => (r.label || (r.value ? t(`popc.values.${r.value}`, r.value) : '—'))
const source = r => (r.source && r.source !== 'unknown' ? t(`popc.source.${r.source}`, { detail: r.detail || '' }) : '')
const submit = () => emit('confirm', { population: Object.fromEntries(editable.value.map(r => [r.key, answers.value[r.key]]).filter(([, v]) => v)) })
</script>

<template>
  <div
    v-if="visible.length"
    data-test="rc-population"
  >
    <div class="text-subtitle-2 mb-2">
      {{ t('popc.title') }}
    </div>
    <div
      v-for="r in visible"
      :key="r.key"
      class="d-flex flex-wrap align-center gap-2 mb-2"
      :data-test="`rc-pop-${r.key}`"
    >
      <span class="text-body-2 font-weight-medium" style="min-inline-size: 11rem;">{{ t(`popc.keys.${r.key}`) }}</span>
      <template v-if="r.choices && (ASK.includes(r.status) || editing[r.key])">
        <AppSelect
          v-model="answers[r.key]"
          :items="r.choices.map(c => ({ value: c, title: t(`popc.values.${c}`) }))"
          density="compact"
          :disabled="!canConfirm"
          :aria-label="t(`popc.keys.${r.key}`)"
          style="min-inline-size: 12rem; max-inline-size: 16rem;"
          :data-test="`rc-pop-select-${r.key}`"
        />
        <span
          v-if="r.proposal"
          class="text-caption text-medium-emphasis"
        >{{ t('popc.proposal', { v: t(`popc.values.${r.proposal}`) }) }}</span>
      </template>
      <span
        v-else
        class="text-body-2"
      >{{ value(r) }}</span>
      <span
        v-if="!r.choices && r.status === 'to_complete'"
        class="text-caption"
        :data-test="`rc-pop-where-${r.key}`"
      >{{ t(`popc.where.${r.key}`) }}</span>
      <AppStatusChip
        v-if="STATUS[r.status]"
        :tone="STATUS[r.status][0]"
        :label="t(STATUS[r.status][1])"
      />
      <span class="text-caption text-medium-emphasis">{{ source(r) }}</span>
      <VBtn
        v-if="canConfirm && r.choices && !ASK.includes(r.status) && !editing[r.key]"
        variant="text"
        size="small"
        :data-test="`rc-pop-edit-${r.key}`"
        @click="editing[r.key] = true"
      >
        {{ t('popc.correct') }}
      </VBtn>
    </div>
    <div
      v-if="visible.some(r => r.status === 'to_confirm')"
      class="text-caption text-medium-emphasis mb-2"
      data-test="rc-pop-confirm-hint"
    >
      {{ t('popc.confirmHint') }}
    </div>
    <VBtn
      v-if="canConfirm && editable.length"
      size="small"
      :loading="busy"
      :disabled="!confirmable"
      data-test="rc-pop-confirm"
      @click="submit"
    >
      {{ t('popc.confirm') }}
    </VBtn>
  </div>
</template>
