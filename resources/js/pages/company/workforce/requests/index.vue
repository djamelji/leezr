<script setup>
// ADR-869 (Workforce 6.0 phase 3) — « Demandes & validations »: one inbox of what the user may decide (leave,
// timesheets, shift swaps, amendments to sign). Each action calls the module's OWN endpoint (same rules, audit).
// Live: refreshed when another validator decides or a new request arrives (no reload); 409 explained.
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import AppEmptyState from '@/components/app/AppEmptyState.vue'
import LiveIndicator from '@/components/app/LiveIndicator.vue'
import RejectReasonDialog from './_RejectReasonDialog.vue'
import PresenceIncidentDrawer from '@/components/workforce/PresenceIncidentDrawer.vue'
import { live } from '@/core/live/liveClient'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { displayLocale } from '@/utils/datetime'
import { REQUEST_ICON, REQUEST_TONE, describeRequest } from '@/modules/company/workforce/requestItems'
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
// ADR-904 — a presence incident is handled in its panel (detail, justification, decision, replacement)
const incidentOpen = ref(false)
const incidentId = ref(null)
const openIncident = i => { incidentId.value = i.presence_incident_id || i.id; incidentOpen.value = true }

const fmt = d => (d ? new Date(d).toLocaleDateString(displayLocale(locale.value), { day: 'numeric', month: 'short' }) : '')
const icon = type => REQUEST_ICON[type] // ADR-892 — shared with the HR cockpit
const tone = type => REQUEST_TONE[type]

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
const offs = ['presence.', 'expense.', 'request.', 'time.day', 'leave', 'timesheet', 'shift_swap', 'contract.amendment', 'live.resync_required']
  .map(p => live.on(p, () => { clearTimeout(timer); timer = setTimeout(load, 300) }))
onBeforeUnmount(() => { offs.forEach(o => o()); clearTimeout(timer) })

// P1-4 — a forgotten clock-out followed by the presence engine is a punch to correct too : one group, the same number
// as the « Pointages à corriger » of the Vue RH and Temps & pointages
const group = i => (i.type === 'presence_incident' && i.summary?.kind === 'missing_clock_out' ? 'time_correction' : i.type)
const types = computed(() => ['all', ...new Set(items.value.map(group))])
const shown = computed(() => (filter.value === 'all' ? items.value : items.value.filter(i => group(i) === filter.value)))

const describe = i => describeRequest(i, t, locale)
async function openAttachment(i) {
  const res = await $api.raw(i.attachment, { responseType: 'blob' })
  window.open(URL.createObjectURL(res._data), '_blank', 'noopener')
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
    const body = e?.data || e?.response?._data
    // C2.2.1 — essential checks not verifiable : approve again only with an explicit acknowledgement and a reason
    if (body?.code === 'planning_compliance_ack_required' && !action.ack) {
      reasonFor.value = { item, action: { ...action, ack: body.message, reason_field: 'reason', reason_required: true, body: { ...(action.body || {}), acknowledge_unverifiable: true } } }

      return
    }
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
          {{ t(`requests.types.${k}`) }} · {{ k === 'all' ? items.length : items.filter(i => group(i) === k).length }}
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
          <!-- ADR-898 — an attachment (expense receipt, antivirus-clean) opens from the request itself -->
          <VBtn
            v-if="i.attachment"
            size="x-small"
            variant="text"
            prepend-icon="tabler-paperclip"
            class="px-0"
            :data-test="`request-attachment-${i.type}-${i.id}`"
            @click.stop="openAttachment(i)"
          >
            {{ t('expenses.openReceipt') }}
          </VBtn>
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
              v-else-if="i.type === 'presence_incident'"
              size="small"
              variant="tonal"
              color="primary"
              :data-test="`request-handle-presence-${i.id}`"
              @click="openIncident(i)"
            >
              {{ t('presence.actions.handle') }}
            </VBtn>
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
                v-else-if="i.type === 'presence_incident'"
                size="small"
                variant="tonal"
                color="primary"
                :data-test="`request-handle-presence-${i.id}`"
                @click="openIncident(i)"
              >
                {{ t('presence.actions.handle') }}
              </VBtn>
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
    <PresenceIncidentDrawer
      v-model="incidentOpen"
      :incident-id="incidentId"
      @changed="load"
    />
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
