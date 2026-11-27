<script setup>
// ADR-869 → ADR-912 (U1) — ONE row of « À décider », shared by the inbox page and the home : the decision is taken in
// place (the module's OWN endpoint : same rule, same audit), a reason is asked first when the module requires one, a
// presence incident opens its panel, a link opens the element itself. 409 = decided by someone else : explained.
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import RejectReasonDialog from '@/pages/company/workforce/requests/_RejectReasonDialog.vue'
import PresenceIncidentDrawer from '@/components/workforce/PresenceIncidentDrawer.vue'
import { useAppToast } from '@/composables/useAppToast'
import { useDecisionsStore } from '@/core/stores/decisions'
import { $api } from '@/utils/api'
import { displayLocale } from '@/utils/datetime'
import { REQUEST_ICON, REQUEST_TONE, describeRequest } from '@/modules/company/workforce/requestItems'
import { useDisplay } from 'vuetify'

defineProps({
  items: { type: Array, default: () => [] },
  testId: { type: String, default: 'requests-list' },
})

const { t, locale } = useI18n()
const { toast } = useAppToast()
const router = useRouter()
const { xs } = useDisplay() // ADR-881 : sur téléphone, les actions passent sous la demande
const decisions = useDecisionsStore()
const busy = ref(null)

const incidentOpen = ref(false)
const incidentId = ref(null)
const openIncident = i => { incidentId.value = i.presence_incident_id || i.id; incidentOpen.value = true }

const fmt = d => (d ? new Date(d).toLocaleDateString(displayLocale(locale.value), { day: 'numeric', month: 'short' }) : '')
const icon = type => REQUEST_ICON[type]
const tone = type => REQUEST_TONE[type]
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
    decisions.removeLocally(item)
  }
  catch (e) {
    const status = e?.statusCode || e?.response?.status
    const body = e?.data || e?.response?._data
    // C2.2.1 — essential checks not verifiable : approve again only with an explicit acknowledgement and a reason
    if (body?.code === 'planning_compliance_ack_required' && !action.ack) {
      reasonFor.value = { item, action: { ...action, ack: body.message, reason_field: 'reason', reason_required: true, body: { ...(action.body || {}), acknowledge_unverifiable: true } } }

      return
    }
    toast(status === 409 ? t('requests.alreadyHandled') : (body?.message || t('common.error')), status === 409 ? 'warning' : 'error')
    await decisions.load()
  }
  finally { busy.value = null }
}
</script>

<template>
  <div>
  <VList
    lines="two"
    :data-test="testId"
  >
    <VListItem
      v-for="i in items"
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
      <VListItemSubtitle :class="{ 'request-sub--wrap': xs }">{{ describe(i) }}<template v-if="i.type !== 'time_correction' && i.since"> · {{ t('requests.since', { date: fmt(i.since) }) }}</template></VListItemSubtitle>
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
          :data-test="`request-open-${i.type}-${i.id}`"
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
            :data-test="`request-open-${i.type}-${i.id}`"
            @click="router.push(i.link)"
          >
            {{ t('requests.actions.open') }}
          </VBtn>
        </div>
      </template>
    </VListItem>
  </VList>
    <PresenceIncidentDrawer
      v-model="incidentOpen"
      :incident-id="incidentId"
      @changed="decisions.load()"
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
