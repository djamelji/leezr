<script setup>
// ADR-869 (Workforce 6.0 phase 3) — « Demandes & validations »: one inbox of what the user may decide (leave,
// timesheets, shift swaps, amendments to sign). Each action calls the module's OWN endpoint (same rules, audit).
// Live: refreshed when another validator decides or a new request arrives (no reload); 409 explained.
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import AppEmptyState from '@/components/app/AppEmptyState.vue'
import LiveIndicator from '@/components/app/LiveIndicator.vue'
import RejectReasonDialog from './_RejectReasonDialog.vue'
import { live } from '@/core/live/liveClient'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { displayLocale } from '@/utils/datetime'
import { useDisplay } from 'vuetify'

const { t, locale } = useI18n()
const { toast } = useAppToast()
const router = useRouter()
const { xs } = useDisplay() // ADR-881 : sur téléphone, les actions passent sous la demande

const items = ref([])
const loading = ref(true)
const error = ref(false)
const busy = ref(null)
const filter = ref('all')

const fmt = d => (d ? new Date(d).toLocaleDateString(displayLocale(locale.value), { day: 'numeric', month: 'short' }) : '')
const icon = type => ({ time_correction: 'tabler-clock-edit', document: 'tabler-file-search', expense: 'tabler-receipt', day_declaration: 'tabler-calendar-check', leave: 'tabler-beach', timesheet: 'tabler-clock-check', shift_swap: 'tabler-arrows-exchange', amendment: 'tabler-file-plus' })[type]
const tone = type => ({ time_correction: 'error', document: 'info', expense: 'warning', day_declaration: 'success', leave: 'secondary', timesheet: 'info', shift_swap: 'primary', amendment: 'warning' })[type]

const errorInfo = ref(null) // ADR-889 — { pending, message } : an upgrade in progress is not « an error occurred »
async function load() {
  error.value = false
  try { items.value = (await $api('/workforce/requests')).items || [] }
  catch (e) {
    error.value = true
    const body = e?.data || e?.response?._data || {}
    errorInfo.value = { pending: body.code === 'schema_pending', message: body.code === 'schema_pending' ? body.message : null }
  }
  finally { loading.value = false }
}

onMounted(load)
let timer = null
const offs = ['expense.', 'request.', 'time.day', 'leave', 'timesheet', 'shift_swap', 'contract.amendment', 'live.resync_required']
  .map(p => live.on(p, () => { clearTimeout(timer); timer = setTimeout(load, 300) }))
onBeforeUnmount(() => { offs.forEach(o => o()); clearTimeout(timer) })

const types = computed(() => ['all', ...new Set(items.value.map(i => i.type))])
const shown = computed(() => (filter.value === 'all' ? items.value : items.value.filter(i => i.type === filter.value)))

const describe = i => {
  const s = i.summary || {}
  if (i.type === 'leave') return t('requests.leave', { from: fmt(s.start), to: fmt(s.end) })
  if (i.type === 'timesheet') return t('requests.timesheet', { from: fmt(s.start), to: fmt(s.end) })
  if (i.type === 'shift_swap') return t(s.kind === 'give' ? 'requests.give' : 'requests.swap', { with: s.with, day: fmt(s.date), from: s.start, to: s.end })
  if (i.type === 'time_correction') return t('requests.timeCorrection', { date: fmt(s.since) })
  if (i.type === 'document') return t('requests.document', { count: s.count || 0 })
  if (i.type === 'expense') return t('requests.expense', { amount: new Intl.NumberFormat(displayLocale(locale.value), { style: 'currency', currency: s.currency || 'EUR' }).format(s.amount), category: t(`expenses.categories.${s.category}`), date: fmt(s.date) })
  if (i.type === 'day_declaration') return t('requestsDay.day', { kind: t(`myTime.kinds.${s.kind}`), date: fmt(s.date) })
  if (i.type === 'amendment') return t('requests.amendment', { kind: t(`amendments.types.${s.kind}`), date: fmt(s.effective_date) })

  return ''
}

// ADR-887 — a rejection asks its reason first (shared dialog)
const reasonFor = ref(null)
function act(item, action) {
  if (action.reason_field && !action._reason) {
    reasonFor.value = { item, action }

    return
  }

  return run(item, action)
}
async function run(item, action) {
  busy.value = `${item.type}-${item.id}-${action.key}`
  try {
    await $api(action.url, { method: action.method, body: { ...(action.body || {}), ...(item.version !== undefined ? { expected_version: item.version } : {}) } })
    toast(t(`requests.done.${action.key}`), 'success')
    items.value = items.value.filter(x => !(x.type === item.type && x.id === item.id))
  }
  catch (e) {
    const status = e?.statusCode || e?.response?.status
    toast(status === 409 ? t('requests.alreadyHandled') : (e?.data?.message || e?.response?._data?.message || t('common.error')), status === 409 ? 'warning' : 'error')
    await load()
  }
  finally { busy.value = null }
}
</script>

<template>
  <div>
    <AppPageHeader
      :title="t('requests.title')"
      :description="t('requests.subtitle')"
      :eyebrow="t('l7.family.team')"
    >
      <template #actions>
        <LiveIndicator />
      </template>
    </AppPageHeader>

    <VCard class="lzr-card lzr-card--flat">
      <div class="d-flex flex-wrap gap-2 pa-4">
        <VChip
          v-for="k in types"
          :key="k"
          :color="filter === k ? 'primary' : undefined"
          :variant="filter === k ? 'flat' : 'tonal'"
          size="small"
          :data-test="`requests-filter-${k}`"
          @click="filter = k"
        >
          {{ t(`requests.types.${k}`) }} · {{ k === 'all' ? items.length : items.filter(i => i.type === k).length }}
        </VChip>
      </div>
      <VDivider />

      <VCardText v-if="loading">
        <VSkeletonLoader type="list-item-two-line@4" />
      </VCardText>
      <VCardText v-else-if="error">
        <VAlert
          :type="errorInfo?.pending ? 'info' : 'error'"
          variant="tonal"
        >
          {{ errorInfo?.message || t('common.error') }}
          <template #append>
            <VBtn
              variant="text"
              size="small"
              @click="load"
            >
              {{ t('common.retry') }}
            </VBtn>
          </template>
        </VAlert>
      </VCardText>
      <AppEmptyState
        v-else-if="!shown.length"
        icon="tabler-circle-check"
        :title="t('requests.empty')"
        data-test="requests-empty"
      />
      <VList
        v-else
        lines="two"
        data-test="requests-list"
      >
        <VListItem
          v-for="i in shown"
          :key="`${i.type}-${i.id}`"
          :data-test="`request-${i.type}-${i.id}`"
        >
          <template #prepend>
            <VAvatar
              :color="tone(i.type)"
              variant="tonal"
              rounded="lg"
            >
              <VIcon :icon="icon(i.type)" />
            </VAvatar>
          </template>
          <VListItemTitle class="d-flex flex-wrap align-center gap-2">
            {{ i.employee?.name }}
            <AppStatusChip
              :tone="tone(i.type)"
              :label="t(`requests.types.${i.type}`)"
            />
          </VListItemTitle>
          <VListItemSubtitle :class="{ 'request-sub--wrap': xs }">{{ describe(i) }}<template v-if="i.type !== 'time_correction'"> · {{ t('requests.since', { date: fmt(i.since) }) }}</template></VListItemSubtitle>
          <div
            v-if="xs"
            class="d-flex gap-2 mt-2"
          >
            <template v-if="i.actions">
              <VBtn
                v-for="a in i.actions"
                :key="a.key"
                size="small"
                :color="a.key === 'approve' ? 'success' : undefined"
                :variant="a.key === 'approve' ? 'tonal' : 'outlined'"
                :loading="busy === `${i.type}-${i.id}-${a.key}`"
                :data-test="`request-${a.key}-${i.type}-${i.id}`"
                @click="act(i, a)"
              >
                {{ t(`requests.actions.${a.key}`) }}
              </VBtn>
            </template>
            <VBtn
              v-else-if="i.link"
              size="small"
              variant="tonal"
              @click="router.push(i.link)"
            >
              {{ t('requests.actions.open') }}
            </VBtn>
          </div>
          <template
            v-if="!xs"
            #append
          >
            <div class="d-flex gap-1">
              <template v-if="i.actions">
                <VBtn
                  v-for="a in i.actions"
                  :key="a.key"
                  size="small"
                  :color="a.key === 'approve' ? 'success' : undefined"
                  :variant="a.key === 'approve' ? 'tonal' : 'text'"
                  :loading="busy === `${i.type}-${i.id}-${a.key}`"
                  :data-test="`request-${a.key}-${i.type}-${i.id}`"
                  @click="act(i, a)"
                >
                  {{ t(`requests.actions.${a.key}`) }}
                </VBtn>
              </template>
              <VBtn
                v-else-if="i.link"
                size="small"
                variant="tonal"
                @click="router.push(i.link)"
              >
                {{ t('requests.actions.open') }}
              </VBtn>
            </div>
          </template>
        </VListItem>
      </VList>
    </VCard>
    <RejectReasonDialog
      :target="reasonFor"
      @cancel="reasonFor = null"
      @confirm="(i, a) => { reasonFor = null; run(i, a) }"
    />
  </div>
</template>

<style scoped>
.request-sub--wrap { white-space: normal; -webkit-line-clamp: unset; }
</style>
