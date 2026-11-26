<script setup>
// ADR-910 R0 — WHO the period must cover and where each person stands (computed, excluded with a reason, missing,
// blocked), with what to do. A note never replaces these decisions : a person is excluded BY NAME (reason + note), the
// missing timesheets are generated and the approved ones locked in one action each. The server decides (population).
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import { $api } from '@/utils/api'

const props = defineProps({ run: { type: Object, required: true } })
const emit = defineEmits(['changed', 'loaded'])
const { t, locale } = useI18n()
const { toast } = useAppToast()
const { can } = useCan()
const data = ref(null)
const busy = ref(false)
const excl = ref({ open: false, person: null, reason: null, note: '' })
const open = computed(() => ['draft', 'computed'].includes(props.run.status))
const STATES = ['calculated', 'excluded', 'missing', 'blocked']
const COLORS = { calculated: 'success', excluded: 'secondary', missing: 'error', blocked: 'warning' }
const toFix = computed(() => (data.value?.people || []).filter(p => p.state !== 'calculated'))

const load = async () => {
  data.value = await $api(`/workforce/payroll/${props.run.id}/population`).catch(() => null)
  emit('loaded', data.value)
}

watch(() => [props.run.id, props.run.status, props.run.updated_at], load, { immediate: true })

const act = async (url, body, method = 'POST') => {
  busy.value = true
  try {
    const r = await $api(`/workforce/payroll/${props.run.id}/${url}`, { method, body })
    if (r?.message) toast(r.message, 'success')
    data.value = r?.counts ? r : data.value
    emit('loaded', data.value)
    emit('changed')

    return true
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = false }
}

const openExclude = p => { excl.value = { open: true, person: p, reason: null, note: '' } }

const confirmExclude = async () => {
  if (await act('exclusions', { employee_id: excl.value.person.employee_id, reason: excl.value.reason, note: excl.value.note })) excl.value.open = false
}

const d = v => new Date(`${v}T12:00:00`).toLocaleDateString(locale.value, { day: 'numeric', month: 'short' })
const reasonText = r => (r.uncovered?.length ? t('payrollPopulation.uncovered', { ranges: r.uncovered.map(u => (u.from === u.to ? d(u.from) : `${d(u.from)} → ${d(u.to)}`)).join(', ') }) : r.message)
</script>

<template>
  <VCard
    v-if="data"
    class="mb-4"
    data-test="payroll-population"
  >
    <VCardItem>
      <VCardTitle>{{ t('payrollPopulation.title') }}</VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ t('payrollPopulation.subtitle') }}
      </VCardSubtitle>
    </VCardItem>
    <VCardText>
      <div class="d-flex flex-wrap gap-2 mb-3">
        <VChip
          label
          data-test="pop-expected"
        >
          {{ t('payrollPopulation.expected', { n: data.counts.expected }) }}
        </VChip>
        <VChip
          v-for="s in STATES"
          :key="s"
          :color="COLORS[s]"
          label
          variant="tonal"
          :data-test="`pop-${s}`"
        >
          {{ t(`payrollPopulation.states.${s}`, { n: data.counts[s] }) }}
        </VChip>
      </div>
      <VAlert
        :type="data.complete ? 'success' : 'warning'"
        variant="tonal"
        density="compact"
        class="mb-3"
        data-test="pop-verdict"
      >
        {{ data.complete ? t('payrollPopulation.complete') : t('payrollPopulation.incomplete') }}
      </VAlert>
      <div
        v-if="open"
        class="d-flex flex-wrap gap-2 mb-3"
      >
        <VBtn
          v-if="can('workforce.payroll_prepare')"
          size="small"
          variant="tonal"
          :loading="busy"
          data-test="pop-generate"
          @click="act('prepare-timesheets')"
        >
          <VIcon
            start
            icon="tabler-file-plus"
          />{{ t('payrollPopulation.generate') }}
        </VBtn>
        <VBtn
          v-if="can('workforce.time_approve')"
          size="small"
          variant="tonal"
          :loading="busy"
          data-test="pop-lock"
          @click="act('lock-timesheets')"
        >
          <VIcon
            start
            icon="tabler-lock"
          />{{ t('payrollPopulation.lock') }}
        </VBtn>
      </div>
      <VList
        v-if="toFix.length"
        density="compact"
        class="border rounded"
        data-test="pop-people"
      >
        <VListItem
          v-for="p in toFix"
          :key="p.employee_id"
          :data-test="`pop-person-${p.employee_id}`"
        >
          <VListItemTitle class="d-flex flex-wrap align-center gap-2">
            <span class="font-weight-medium">{{ p.name }}</span>
            <VChip
              size="x-small"
              :color="COLORS[p.state]"
              label
            >
              {{ t(`payrollPopulation.stateLabels.${p.state}`) }}
            </VChip>
          </VListItemTitle>
          <div class="text-body-2 text-medium-emphasis text-wrap">
            <template v-if="p.state === 'excluded'">
              {{ t(`payrollPopulation.reasons.${p.exclusion.reason}`) }} — {{ p.exclusion.note }}
            </template>
            <template v-else>
              <div
                v-for="(r, i) in p.reasons"
                :key="i"
              >
                {{ reasonText(r) }}
              </div>
            </template>
          </div>
          <template #append>
            <VBtn
              v-if="open && p.state === 'missing' && can('workforce.payroll_validate')"
              size="small"
              variant="text"
              :data-test="`pop-exclude-${p.employee_id}`"
              @click="openExclude(p)"
            >
              {{ t('payrollPopulation.exclude') }}
            </VBtn>
            <VBtn
              v-if="open && p.state === 'excluded' && p.exclusion.by && can('workforce.payroll_validate')"
              size="small"
              variant="text"
              @click="act(`exclusions/${p.employee_id}`, undefined, 'DELETE')"
            >
              {{ t('payrollPopulation.unexclude') }}
            </VBtn>
          </template>
        </VListItem>
      </VList>
    </VCardText>
    <VDialog
      v-model="excl.open"
      max-width="520"
    >
      <VCard>
        <VCardTitle>{{ t('payrollPopulation.excludeTitle', { name: excl.person?.name }) }}</VCardTitle>
        <VCardText>
          <p class="text-body-2 mb-3">
            {{ t('payrollPopulation.excludeHint') }}
          </p>
          <AppSelect
            v-model="excl.reason"
            :items="data.reasons.map(r => ({ value: r, title: t(`payrollPopulation.reasons.${r}`) }))"
            :label="t('payrollPopulation.reason')"
            class="mb-3"
            data-test="pop-exclude-reason"
          />
          <AppTextField
            v-model="excl.note"
            :label="t('payrollPopulation.note')"
            data-test="pop-exclude-note"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="excl.open = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="busy"
            :disabled="!excl.reason || excl.note.trim().length < 5"
            data-test="pop-exclude-confirm"
            @click="confirmExclude"
          >
            {{ t('payrollPopulation.exclude') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </VCard>
</template>
