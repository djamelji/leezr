<script setup>
// ADR-962.35 (H4.3, C-056) — Réglages › Paramètres RH › Suivi du temps : the METHOD that counts normal / overtime /
// complementary hours is a company setting, chosen here (it left the payroll period, which keeps reading the method
// applied and simulating). Same endpoint and controls as before (ADR-908) : `workforce.manage`, a coming date, a
// simulation of less than 30 days, past and locked periods never recomputed ; history of the changes from the server.
import AppDateField from '@/components/app/AppDateField.vue'
import AppDialog from '@/components/app/AppDialog.vue'
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import { $api } from '@/utils/api'
import { formatDate } from '@/utils/datetime'

const { t } = useI18n()
const { toast } = useAppToast()
const { can } = useCan()
const state = ref(null)
const errText = e => Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')

onMounted(async () => { state.value = await $api('/workforce/counting/state').catch(() => null) })

const sw = ref({ open: false, engine: 'c4', from: new Date().toISOString().slice(0, 10), reason: '' })
const saving = ref(false)
const openSwitch = () => { sw.value = { open: true, engine: state.value?.mode_today === 'c4' ? 'legacy' : 'c4', from: new Date().toISOString().slice(0, 10), reason: '' } }
const doSwitch = async () => {
  saving.value = true
  try {
    state.value = await $api('/workforce/counting/switch', { method: 'POST', body: { engine: sw.value.engine, from: sw.value.from, reason: sw.value.reason } })
    sw.value.open = false
    toast(t('counting.switched'), 'success')
  }
  catch (e) { toast(errText(e), 'error') }
  finally { saving.value = false }
}
</script>

<template>
  <VCard
    v-if="state"
    class="mt-6"
    data-test="counting-method"
  >
    <VCardItem>
      <VCardTitle class="text-wrap">
        {{ t('counting.settings.title') }}
      </VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ t('counting.settings.subtitle') }}
      </VCardSubtitle>
    </VCardItem>
    <VCardText>
      <div class="d-flex flex-wrap align-center gap-2 mb-3">
        <span class="text-body-2">{{ t('counting.settings.today') }}</span>
        <AppStatusChip
          :tone="state.mode_today === 'c4' ? 'success' : 'secondary'"
          :label="t(`counting.mode.${state.mode_today}`)"
          data-test="counting-method-today"
        />
      </div>
      <div
        v-if="state.history?.length"
        class="mb-3"
        data-test="counting-method-history"
      >
        <div class="text-caption text-medium-emphasis mb-1">
          {{ t('counting.settings.history') }}
        </div>
        <div
          v-for="h in state.history"
          :key="h.from"
          class="text-body-2"
        >
          {{ t(`counting.mode.${h.engine}`) }} {{ t('counting.since') }} {{ formatDate(h.from) }}
        </div>
      </div>
      <div class="text-body-2 text-medium-emphasis mb-4">
        {{ state.last_simulation ? t('counting.lastSimulation', { date: formatDate(state.last_simulation.at) }) : t('counting.settings.noSimulation') }}
        <RouterLink
          :to="{ name: 'company-workforce-payroll' }"
          class="ms-1"
        >
          {{ t('counting.settings.simulateLink') }}
        </RouterLink>
      </div>
      <VBtn
        v-if="can('workforce.manage')"
        variant="tonal"
        prepend-icon="tabler-switch-horizontal"
        data-test="counting-switch"
        @click="openSwitch"
      >
        {{ t('counting.switch') }}
      </VBtn>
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
          :loading="saving"
          :disabled="sw.reason.trim().length < 3"
          data-test="counting-switch-confirm"
          @click="doSwitch"
        >
          {{ t('common.confirm') }}
        </VBtn>
      </div>
    </AppDialog>
  </VCard>
</template>
