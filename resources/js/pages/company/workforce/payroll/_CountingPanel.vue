<script setup>
// Finalisation Lot 5 (C4, ADR-908) — Préparation de paie › « Décompte du temps » : which counting applies (inherited /
// new), the COMPARATIVE simulation of the run's period (old overtime vs new overtime + complementary hours, status and
// reasons per person — read only), and the DATED switch of the Company (never retroactive, never without a simulation).
import AppDateField from '@/components/app/AppDateField.vue'
import AppDialog from '@/components/app/AppDialog.vue'
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import { $api } from '@/utils/api'
import { formatDate } from '@/utils/datetime'

const props = defineProps({ from: { type: String, required: true }, to: { type: String, required: true } })
const { t } = useI18n()
const { toast } = useAppToast()
const { can } = useCan()
const state = ref(null)
const sim = ref(null)
const busy = ref(false)
const errText = e => Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')
const hm = m => `${Math.floor(Math.abs(m) / 60)} h ${String(Math.abs(m) % 60).padStart(2, '0')}`
const reason = r => t(`counting.reasons.${r}`, r)
onMounted(async () => { state.value = await $api('/workforce/counting/state').catch(() => null) })
const simulate = async () => {
  busy.value = true
  try { sim.value = await $api('/workforce/counting/simulate', { method: 'POST', body: { from: props.from, to: props.to } }); state.value = sim.value.state }
  catch (e) { toast(errText(e), 'error') }
  finally { busy.value = false }
}
const sw = ref({ open: false, engine: 'c4', from: new Date().toISOString().slice(0, 10), reason: '' })
const doSwitch = async () => {
  try {
    state.value = await $api('/workforce/counting/switch', { method: 'POST', body: { engine: sw.value.engine, from: sw.value.from, reason: sw.value.reason } })
    sw.value.open = false
    toast(t('counting.switched'), 'success')
  }
  catch (e) { toast(errText(e), 'error') }
}
const tone = s => ({ computed: 'success', partial: 'warning', unverifiable: 'warning', not_applicable: 'secondary' })[s] || 'secondary'
</script>

<template>
  <VCard
    class="mb-5"
    data-test="counting-panel"
  >
    <VCardItem>
      <VCardTitle>{{ t('counting.title') }}</VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ t('counting.subtitle') }}
      </VCardSubtitle>
    </VCardItem>
    <VCardText>
      <div
        v-if="state"
        class="d-flex flex-wrap align-center gap-2 mb-3"
      >
        <AppStatusChip
          :tone="state.mode_today === 'c4' ? 'success' : 'secondary'"
          :label="t(`counting.mode.${state.mode_today}`)"
          data-test="counting-mode"
        />
        <span
          v-for="h in state.history"
          :key="h.from"
          class="text-caption text-medium-emphasis"
        >{{ t(`counting.mode.${h.engine}`) }} {{ t('counting.since') }} {{ formatDate(h.from) }}</span>
        <span
          v-if="state.last_simulation"
          class="text-caption text-medium-emphasis"
        >· {{ t('counting.lastSimulation', { date: formatDate(state.last_simulation.at) }) }}</span>
        <VSpacer />
        <VBtn
          size="small"
          variant="tonal"
          prepend-icon="tabler-scale"
          :loading="busy"
          data-test="counting-simulate"
          @click="simulate"
        >
          {{ t('counting.simulate') }}
        </VBtn>
        <VBtn
          v-if="can('workforce.manage')"
          size="small"
          variant="outlined"
          prepend-icon="tabler-switch-horizontal"
          data-test="counting-switch"
          @click="sw.open = true"
        >
          {{ t('counting.switch') }}
        </VBtn>
      </div>
      <template v-if="sim">
        <div
          class="text-body-2 mb-2"
          data-test="counting-summary"
        >
          {{ t('counting.summary', sim.summary) }}
        </div>
        <VTable
          density="compact"
          data-test="counting-rows"
        >
          <thead>
            <tr>
              <th>{{ t('counting.cols.name') }}</th>
              <th>{{ t('counting.cols.old') }}</th>
              <th>{{ t('counting.cols.new') }}</th>
              <th>{{ t('counting.cols.complementary') }}</th>
              <th>{{ t('counting.cols.status') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="r in sim.rows"
              :key="r.employee_id"
              :data-test="`counting-row-${r.employee_id}`"
            >
              <td>{{ r.name }}</td>
              <td>{{ hm(r.old_overtime_minutes) }}</td>
              <td>{{ hm(r.new_overtime_minutes) }}</td>
              <td>{{ hm(r.new_complementary_minutes) }}</td>
              <td>
                <AppStatusChip
                  :tone="tone(r.status)"
                  :label="t(`counting.status.${r.status}`)"
                />
                <div
                  v-if="r.reasons.length"
                  class="text-caption text-medium-emphasis"
                >
                  {{ r.reasons.map(reason).join(' · ') }}
                </div>
              </td>
            </tr>
          </tbody>
        </VTable>
      </template>
    </VCardText>

    <AppDialog
      v-model="sw.open"
      :title="t('counting.switch')"
      :subtitle="t('counting.switchHint')"
    >
      <AppSelect
        v-model="sw.engine"
        :items="['c4', 'legacy'].map(e => ({ value: e, title: t(`counting.mode.${e}`) }))"
        :label="t('counting.engine')"
        class="mb-3"
      />
      <AppDateField
        v-model="sw.from"
        :min="new Date().toISOString().slice(0, 10)"
        :label="t('counting.from')"
        class="mb-3"
        data-test="counting-switch-from"
      />
      <AppTextField
        v-model="sw.reason"
        :label="t('counting.reason')"
        data-test="counting-switch-reason"
      />
      <div class="d-flex justify-end gap-2 mt-4">
        <VBtn
          variant="outlined"
          @click="sw.open = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          data-test="counting-switch-confirm"
          @click="doSwitch"
        >
          {{ t('common.confirm') }}
        </VBtn>
      </div>
    </AppDialog>
  </VCard>
</template>
