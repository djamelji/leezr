<script setup>
// ADR-916 — Paramètres RH › Convention : the changes of the company's collective agreement, in plain words. What applies by
// itself on its date, what waits for the legal check (the former value keeps applying), what needs the company's decision
// (accept / keep its own setting, create the proposed functions), and what is preserved (signed contracts, history).
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { formatDate } from '@/utils/datetime'

const props = defineProps({ canManage: { type: Boolean, default: false } })
const { t } = useI18n()
const { toast } = useAppToast()
const items = ref(null)
const busy = ref(null)

const TONE = { company_confirmation: 'warning', legal_review: 'info', automatic: 'success', preserved: 'secondary' }
const ICON = { company_confirmation: 'tabler-hand-click', legal_review: 'tabler-scale', automatic: 'tabler-calendar-check', preserved: 'tabler-lock' }

const load = async () => {
  items.value = await $api('/workforce/convention-changes').then(r => r.items || []).catch(() => [])
}
onMounted(load)

const toDecide = computed(() => (items.value || []).filter(i => i.decidable))
const others = computed(() => (items.value || []).filter(i => !i.decidable))

const when = d => t(d <= new Date().toISOString().slice(0, 10) ? 'conventionChanges.since' : 'conventionChanges.from', { date: formatDate(d) })
const show = v => v == null ? '—' : (typeof v === 'object' ? (v.amount ?? JSON.stringify(v)) : v)

const decide = async (item, decision) => {
  busy.value = item.id
  try {
    await $api(`/workforce/convention-changes/${item.id}/decision`, { method: 'POST', body: { decision } })
    toast(t(decision === 'accept' ? 'conventionChanges.accepted' : 'conventionChanges.declined'), 'success')
    await load()
  } catch (e) {
    toast(e?.data?.message || t('common.error'), 'error')
  } finally { busy.value = null }
}
</script>

<template>
  <div data-test="convention-changes">
    <p class="text-body-1 mb-4">
      {{ t('conventionChanges.intro') }}
    </p>

    <VProgressLinear
      v-if="items === null"
      indeterminate
    />

    <VAlert
      v-else-if="!items.length"
      type="info"
      variant="tonal"
      data-test="convention-changes-empty"
    >
      {{ t('conventionChanges.empty') }}
    </VAlert>

    <template v-else>
      <h6
        v-if="toDecide.length"
        class="text-h6 mb-2"
      >
        {{ t('conventionChanges.toDecide', { n: toDecide.length }) }}
      </h6>
      <VList
        v-if="toDecide.length"
        class="mb-6 border rounded"
        lines="three"
      >
        <VListItem
          v-for="i in toDecide"
          :key="i.id"
          :data-test="`convention-change-${i.id}`"
        >
          <template #prepend>
            <VAvatar
              :color="TONE[i.treatment]"
              variant="tonal"
              rounded
            >
              <VIcon :icon="ICON[i.treatment]" />
            </VAvatar>
          </template>
          <VListItemTitle class="font-weight-medium text-wrap">
            {{ i.title }}
            <span
              v-if="i.effective_from"
              class="text-medium-emphasis"
            >· {{ when(i.effective_from) }}</span>
          </VListItemTitle>
          <VListItemSubtitle v-if="i.kind === 'functions'">
            {{ t('conventionChanges.functions', { list: (i.functions || []).map(f => f.title).join(', ') }) }}
          </VListItemSubtitle>
          <VListItemSubtitle v-else-if="i.customised">
            {{ t('conventionChanges.customised', { value: show(i.proposed) }) }}
          </VListItemSubtitle>
          <template
            v-if="props.canManage"
            #append
          >
            <div class="d-flex gap-2">
              <VBtn
                size="small"
                color="primary"
                :loading="busy === i.id"
                :data-test="`convention-change-accept-${i.id}`"
                @click="decide(i, 'accept')"
              >
                {{ t(i.kind === 'functions' ? 'conventionChanges.createFunctions' : 'conventionChanges.adopt') }}
              </VBtn>
              <VBtn
                size="small"
                variant="tonal"
                color="secondary"
                :disabled="busy === i.id"
                :data-test="`convention-change-decline-${i.id}`"
                @click="decide(i, 'decline')"
              >
                {{ t(i.kind === 'functions' ? 'conventionChanges.notNow' : 'conventionChanges.keepMine') }}
              </VBtn>
            </div>
          </template>
        </VListItem>
      </VList>

      <h6 class="text-h6 mb-2">
        {{ t('conventionChanges.history') }}
      </h6>
      <VList
        class="border rounded"
        lines="two"
      >
        <VListItem
          v-for="i in others"
          :key="i.id"
        >
          <template #prepend>
            <VIcon
              :icon="ICON[i.treatment]"
              :color="TONE[i.treatment]"
            />
          </template>
          <VListItemTitle class="text-wrap">
            {{ i.title }}
            <span
              v-if="i.effective_from"
              class="text-medium-emphasis"
            >· {{ when(i.effective_from) }}</span>
          </VListItemTitle>
          <VListItemSubtitle>
            {{ i.status !== 'proposed' ? t('conventionChanges.status.' + i.status) : (i.treatment === 'legal_review' && i.previous_value_kept ? t('conventionChanges.treatment.legal_review_kept') : t('conventionChanges.treatment.' + i.treatment)) }}
          </VListItemSubtitle>
        </VListItem>
      </VList>
    </template>
  </div>
</template>
