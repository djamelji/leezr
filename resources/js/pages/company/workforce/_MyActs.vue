<script setup>
// Workforce finalisation Lot 1 (ADR-907) — Mon activité › « Mes prestations » : shown only when acts are tracked for
// me (my effective policy). I declare what I did (quantity, optional reference), I see the status and the price at the
// date of the act, I cancel a pending one, I contest a decision. Nobody decides on their own acts.
import AppDateField from '@/components/app/AppDateField.vue'
import AppDialog from '@/components/app/AppDialog.vue'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { formatDate } from '@/utils/datetime'

const { t, locale } = useI18n()
const { toast } = useAppToast()
const data = ref(null)
const errText = e => Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')
const money = (c, cur) => c == null ? '—' : (c / 100).toLocaleString(locale.value, { style: 'currency', currency: cur || 'EUR' })
const tone = s => ({ approved: 'success', declared: 'warning', contested: 'error', rejected: 'error' })[s] || 'secondary'
const load = async () => { data.value = await $api('/workforce/me/acts').catch(() => null) }
onMounted(load)
const form = ref({ act_type_id: null, date: new Date().toISOString().slice(0, 10), quantity: 1, reference: '' })
watch(data, d => { if (d?.types?.length && !form.value.act_type_id) form.value.act_type_id = d.types[0].id })
const busy = ref(false)
const send = async () => {
  busy.value = true
  try {
    const r = await $api('/workforce/me/acts', { method: 'POST', body: form.value })
    toast(r.possible_duplicate ? t('acts.possibleDuplicate') : t('acts.declared'), r.possible_duplicate ? 'warning' : 'success')
    form.value = { ...form.value, quantity: 1, reference: '' }
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
  finally { busy.value = false }
}
const cancel = async r => {
  try { await $api(`/workforce/me/acts/${r.id}/cancel`, { method: 'POST' }); toast(t('acts.done.cancel'), 'success'); await load() }
  catch (e) { toast(errText(e), 'error') }
}
const contest = ref({ open: false, record: null, reason: '' })
const sendContest = async () => {
  try {
    await $api(`/workforce/me/acts/${contest.value.record.id}/contest`, { method: 'POST', body: { reason: contest.value.reason } })
    contest.value.open = false
    toast(t('acts.contested'), 'success')
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
}
const total = computed(() => Object.entries(data.value?.summary?.total_by_currency || {}).map(([cur, c]) => money(c, cur)).join(' · ') || money(0))
</script>

<template>
  <VCard
    v-if="data?.acts_tracked"
    class="mt-4"
    data-test="my-acts"
  >
    <VCardItem>
      <VCardTitle>{{ t('acts.myTitle') }}</VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ data.tracking === 'acts' ? t('acts.myHintActsOnly') : t('acts.myHintMixed') }}
      </VCardSubtitle>
    </VCardItem>
    <VCardText>
      <div
        v-if="!data.types.length"
        class="text-body-2 text-medium-emphasis"
      >
        {{ t('acts.noTypeYet') }}
      </div>
      <VRow
        v-else
        dense
      >
        <VCol
          cols="12"
          sm="4"
        >
          <AppSelect
            v-model="form.act_type_id"
            :items="data.types.map(ty => ({ value: ty.id, title: ty.rate ? `${ty.name} · ${money(ty.rate.amount_cents, ty.rate.currency)}` : ty.name }))"
            :label="t('acts.type')"
            data-test="my-acts-type"
          />
        </VCol>
        <VCol
          cols="6"
          sm="3"
        >
          <AppDateField
            v-model="form.date"
            :max="new Date().toISOString().slice(0, 10)"
            :label="t('acts.date')"
          />
        </VCol>
        <VCol
          cols="6"
          sm="2"
        >
          <AppTextField
            v-model="form.quantity"
            type="number"
            step="0.5"
            :label="t('acts.quantity')"
            data-test="my-acts-quantity"
          />
        </VCol>
        <VCol
          cols="12"
          sm="3"
        >
          <AppTextField
            v-model="form.reference"
            :label="t('acts.reference')"
            data-test="my-acts-reference"
          />
        </VCol>
      </VRow>
      <div
        v-if="data.types.length"
        class="d-flex align-center gap-3 mt-2"
      >
        <span class="text-body-2">{{ t('acts.approvedTotal') }} : <strong data-test="my-acts-total">{{ total }}</strong></span>
        <VSpacer />
        <VBtn
          color="success"
          :loading="busy"
          data-test="my-acts-send"
          @click="send"
        >
          {{ t('acts.declare') }}
        </VBtn>
      </div>
      <VDivider class="my-3" />
      <div
        v-if="!data.records.length"
        class="text-body-2 text-medium-emphasis"
      >
        {{ t('acts.none') }}
      </div>
      <div
        v-for="r in data.records"
        :key="r.id"
        class="d-flex flex-wrap align-center gap-2 py-1"
        :data-test="`my-acts-record-${r.id}`"
      >
        <span class="text-body-2 font-weight-medium">{{ formatDate(r.date) }}</span>
        <span class="text-body-2">{{ Number(r.quantity).toLocaleString(locale) }} × {{ r.type?.name }}</span>
        <span class="text-body-2 text-medium-emphasis">{{ money(r.total_cents, r.currency) }}</span>
        <AppStatusChip
          :tone="tone(r.status)"
          :label="t(`acts.status.${r.status}`)"
        />
        <VSpacer />
        <VBtn
          v-if="r.status === 'declared'"
          size="x-small"
          variant="text"
          color="secondary"
          :data-test="`my-acts-cancel-${r.id}`"
          @click="cancel(r)"
        >
          {{ t('acts.cancel') }}
        </VBtn>
        <VBtn
          v-if="['approved', 'rejected'].includes(r.status)"
          size="x-small"
          variant="text"
          :data-test="`my-acts-contest-${r.id}`"
          @click="contest = { open: true, record: r, reason: '' }"
        >
          {{ t('acts.contest') }}
        </VBtn>
      </div>
    </VCardText>

    <AppDialog
      v-model="contest.open"
      :title="t('acts.contest')"
      :subtitle="t('acts.contestHint')"
    >
      <AppTextField
        v-model="contest.reason"
        :label="t('acts.reason')"
        data-test="my-acts-contest-reason"
      />
      <div class="d-flex justify-end gap-2 mt-4">
        <VBtn
          variant="outlined"
          @click="contest.open = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          data-test="my-acts-contest-send"
          @click="sendContest"
        >
          {{ t('common.confirm') }}
        </VBtn>
      </div>
    </AppDialog>
  </VCard>
</template>
