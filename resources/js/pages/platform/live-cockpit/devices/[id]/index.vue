<script setup>
/**
 * ADR-967.5 (DM-3) — device sheet : identity, presence, telemetry, connection history (three instants : last
 * heartbeat, estimated loss, detection), audit trail, and the actions the operator's permissions allow.
 * Composed from presets : resources/ui/presets/apps/user/view/UserBioPanel.vue (identity card),
 * UserTabConnections / VTable (history), dialogs/UserInfoEditDialog.vue (VDialog + DialogCloseBtn) for actions.
 * Revocation and transfer ask a fresh second factor (one-time-code field per Modern Web Guidance forms guide).
 * ADR-967.8 (LC-1.2) : the screen's content (granted capabilities) is shown in words and changed here, without
 * re-pairing — same picker as the approval, fresh second factor, audited ; the device reads it at its next refresh.
 * LC-1.3 (ADR-967.9) : part of the single Live Cockpit space. The content is changed on its own page
 * (/platform/live-cockpit/devices/:id/content, clean URL), APPLICATION included (a generic screen becomes a Live
 * Cockpit screen without being touched). The sheet tells the desired configuration
 * from the one the device confirmed (« pending » while it is offline), and shows a PREVIEW made with the device's
 * real view (discovered, @/core/devices/deviceDisplays) fed by the Platform API with the operator's rights — said
 * to be a preview, never a retransmission of the remote screen.
 */
import { $platformApi } from '@/utils/platformApi'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { formatDateTime } from '@/utils/datetime'
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppStatusText from '@/components/app/AppStatusText.vue'
import { configState, errorKey, scrollToHash, contentEmpty } from '@/modules/platform-admin/devices/presentation'
import LiveCockpitNav from '@/modules/platform-admin/live-cockpit/LiveCockpitNav.vue'
import { displayForApplication } from '@/core/devices/deviceDisplays'
import ScreenStage from '@/modules/platform-admin/live-cockpit/ScreenStage.vue'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.devices',
    anyPermission: ['view_devices', 'manage_devices'],
    navActiveLink: 'platform-live-cockpit-devices',
  },
})

const { t, te } = useI18n()
const route = useRoute('platform-live-cockpit-devices-id')
const auth = usePlatformAuthStore()
const canManage = computed(() => auth.hasPermission('manage_devices'))

const device = ref(null)
const sessions = ref([])
const audit = ref([])
const responsible = ref(null)
const notFound = ref(false)
const loading = ref(true)

const load = async () => {
  try {
    const data = await $platformApi(`/devices/${route.params.id}`)

    device.value = data.device
    loadRevisions()
    sessions.value = data.sessions
    audit.value = data.audit
    responsible.value = data.responsible
  }
  catch (e) {
    if (e?.response?.status === 404)
      notFound.value = true
  }
  finally {
    loading.value = false
  }
}

// ── configuration versions (ADR-967.11, DM-4) ────────────────────────────
// Every version the screen was given, newest first. Restoring re-applies a previous PRESENTATION as a new version (no
// second factor : it extends nothing) ; capabilities and application are never restored.
const revisions = ref([])
const restoring = ref(null)
const restoreDone = ref(false)
const restoreError = ref('')

const loadRevisions = async () => {
  const cfg = await $platformApi(`/devices/${route.params.id}/config`).catch(() => null)
  if (cfg)
    revisions.value = cfg.history || []
}

const canRestore = r => auth.hasPermission('manage_devices') && device.value?.status !== 'revoked' && r.restorable && r.config_version !== device.value?.config_version
const changeLabel = r => t(`liveCockpit.space.revisions.change.${r.change}`)

const restore = async r => {
  restoring.value = r.id
  restoreDone.value = false
  restoreError.value = ''
  try {
    await $platformApi(`/devices/${device.value.id}/config/revisions/${r.id}/restore`, { method: 'POST' })
    restoreDone.value = true
    await load()
  }
  catch (e) {
    restoreError.value = t(errorKey(e))
  }
  finally {
    restoring.value = null
  }
}

let timer = null

// re-read every 30 s ; every 5 s while a change waits for the screen's confirmation (LC-2/LC-3 : the operator sees it
// applied without reloading). Timeout chain, never overlapping requests.
const tick = async () => {
  if (document.visibilityState === 'visible')
    await load().catch(() => {})
  timer = setTimeout(tick, configState(device.value) === 'pending' ? 5000 : 30000)
}

onMounted(async () => {
  await load()
  timer = setTimeout(tick, configState(device.value) === 'pending' ? 5000 : 30000)

  // a shortcut from the list (#device-config, #device-preview) : the section exists once the device is loaded
  scrollToHash(route.hash)
})
onBeforeUnmount(() => clearTimeout(timer))

// lot 5 — what the device measured, when (server time), and whether it is still current
const batteryText = b => {
  if (!b)
    return null
  const state = b.charging === null ? '' : ` · ${t(b.charging ? 'devices.battery.charging' : 'devices.battery.discharging')}`

  return `${b.level} %${state} · ${t(b.stale ? 'devices.battery.staleAt' : 'devices.battery.at', { at: formatDateTime(b.measured_at) })}`
}

const telemetryRows = computed(() => {
  const tl = device.value?.telemetry || {}

  return [
    ['battery', batteryText(device.value?.battery)],
    ['power', tl.power ? t(`devices.telemetry.powerValue.${tl.power}`) : null],
    ['screen', tl.screen ? t(`devices.telemetry.screenValue.${tl.screen}`) : null],
    ['transport', tl.transport || null],
    ['wake_lock', tl.wake_lock ? t(`devices.telemetry.wakeLockValue.${tl.wake_lock}`) : null],
    ['os_version', tl.os_version || null],
    ['browser', tl.client?.ua || null],
    ['viewport', tl.client?.viewport ? `${tl.client.viewport}${tl.client.dpr ? ` · ×${tl.client.dpr}` : ''}` : null],
    ['missing', tl.client ? (tl.client.missing?.length ? tl.client.missing.join(', ') : t('devices.telemetry.missingNone')) : null],
    ['app_version', device.value?.app_version || null],
    ['config', device.value ? `${device.value.applied_config_version ?? '—'}` : null],
  ]
})

const presenceTone = p => ({ online: 'success', unstable: 'warning', offline: 'error' }[p] || 'info')
const statusTone = st => ({ active: 'success', suspended: 'warning', revoked: 'error' }[st] || 'info')
const endReason = s => s.ended_at ? t(`devices.history.reason.${s.end_reason || 'unknown'}`) : t('devices.history.open')
const auditLabel = a => te(`audit.actions.${a.action}`) ? t(`audit.actions.${a.action}`) : a.action
const auditActor = a => a.actor_type === 'system' ? t('devices.audit.system') : a.actor_type === 'device' ? t('devices.audit.device') : t('devices.audit.operator', { id: a.actor_id ?? '—' })

// ── actions ──────────────────────────────────────────────────────────────
const dialog = ref(null) // 'suspend' | 'revoke' | 'transfer'  (the content has its own page)
const reason = ref('')
const code = ref('')
const operatorId = ref(null)
const operators = ref([])
const acting = ref(false)
const actionError = ref('')

// a confirmation coming back from the content page travels in the history state, never in the URL ; read once
const actionDone = ref(window.history.state?.done === 'capabilities' ? t('devices.actions.capabilitiesDone') : '')
if (window.history.state?.done)
  window.history.replaceState({ ...window.history.state, done: null }, '')

const INTRINSIC = ['device.heartbeat', 'device.config.read']

const open = async kind => {
  dialog.value = kind
  reason.value = ''
  code.value = ''
  operatorId.value = null
  actionError.value = ''
  if (kind === 'transfer' && !operators.value.length)
    operators.value = (await $platformApi('/devices/operators').catch(() => ({ operators: [] }))).operators
}

// ── configuration and preview (LC-1.3) ───────────────────────────────────
const config = computed(() => configState(device.value))
const view = computed(() => displayForApplication(device.value?.application))

const canPreview = computed(() => !!view.value?.preview
  && (!view.value.previewPermission || auth.hasPermission(view.value.previewPermission))
  && (!view.value.previewModule || !auth.isModuleInactive(view.value.previewModule)))

const previewHidden = ref(0)
const previewConfig = ref({}) // the presentation the screen applies (profile + its overrides) : same composition
const previewNow = ref(Date.now())
let previewClock = null

onMounted(() => { previewClock = setInterval(() => { previewNow.value = Date.now() }, 1000) })
onBeforeUnmount(() => clearInterval(previewClock))

const previewRequest = computed(() => canPreview.value && device.value
  ? view.value.preview(device.value, $platformApi, info => {
    if ('hidden' in info)
      previewHidden.value = info.hidden
    if (info.config)
      previewConfig.value = info.config
  })
  : null)

// the preview at the device's OWN resolution (its last telemetry : CSS viewport), scaled to the card — automatic (owner)
const previewSize = computed(() => {
  const m = /^(\d{3,5})x(\d{3,5})$/.exec(device.value?.telemetry?.client?.viewport || '')

  return m ? { w: Number(m[1]), h: Number(m[2]), known: true } : { w: 1920, h: 1080, known: false }
})

// What the device was granted, in words (never raw capability codes on screen, ADR-782)
const granted = computed(() => (device.value?.capabilities || []).filter(c => !INTRINSIC.includes(c)))

const capabilityLabel = c => {
  if (c.startsWith('cockpit.metric.')) {
    const key = `liveCockpit.metrics.${c.slice('cockpit.metric.'.length)}.label`

    return te(key) ? t(key) : c
  }

  return c
}

const operatorItems = computed(() => operators.value.filter(o => o.id !== device.value?.responsible_user_id).map(o => ({ title: o.display_name, value: o.id })))

const needsCode = computed(() => ['revoke', 'transfer'].includes(dialog.value))

const canConfirm = computed(() => {
  if (acting.value)
    return false
  if (needsCode.value && !/^(?:\d{6}|[\da-z]{4}-[\da-z]{4})$/i.test(code.value))
    return false
  if (dialog.value === 'transfer')
    return !!operatorId.value

  return reason.value.trim().length > 0
})

const confirmAction = async () => {
  acting.value = true
  actionError.value = ''
  try {
    const body = dialog.value === 'transfer'
      ? { operator_id: operatorId.value, code: code.value }
      : { reason: reason.value.trim(), ...(needsCode.value ? { code: code.value } : {}) }

    await $platformApi(`/devices/${device.value.id}/${dialog.value}`, { method: 'POST', body })
    actionDone.value = t(`devices.actions.${dialog.value}Done`)
    dialog.value = null
    await load()
  }
  catch (e) {
    actionError.value = t(errorKey(e))
    code.value = ''
  }
  finally {
    acting.value = false
  }
}
</script>

<template>
  <section>
    <AppPageHeader
      :back="{ to: { name: 'platform-live-cockpit-devices' }, label: t('devices.pair.backToFleet') }"
      :title="device?.name || t('devices.title')"
      :description="device?.application ? t(`devices.applications.${device.application}`) : ''"
      data-test="device-header"
    />
    <LiveCockpitNav />

    <VAlert
      v-if="notFound"
      type="warning"
      variant="tonal"
    >
      {{ t('devices.notFound') }}
    </VAlert>

    <VProgressLinear
      v-else-if="loading"
      indeterminate
    />

    <VRow v-else-if="device">
      <!-- Identity (preset UserBioPanel) -->
      <VCol
        cols="12"
        md="5"
        lg="4"
      >
        <VCard class="mb-6">
          <VCardText class="text-center pt-8">
            <VAvatar
              rounded
              :size="88"
              color="primary"
              variant="tonal"
            >
              <VIcon
                icon="tabler-device-tablet"
                size="48"
              />
            </VAvatar>
            <h5 class="text-h5 mt-4">
              {{ device.name }}
            </h5>
            <div class="d-flex justify-center gap-4 mt-2">
              <AppStatusText
                :tone="presenceTone(device.presence)"
                :text="t(`devices.presence.${device.presence}`)"
              />
              <AppStatusText
                :tone="statusTone(device.status)"
                :text="t(`devices.status.${device.status}`)"
              />
            </div>
          </VCardText>

          <VCardText>
            <h5 class="text-h5">
              {{ t('devices.sheet.details') }}
            </h5>
            <VDivider class="my-4" />
            <VList class="card-list">
              <VListItem>
                <span class="font-weight-medium">{{ t('devices.columns.application') }} :</span>
                {{ device.application ? t(`devices.applications.${device.application}`) : '—' }}
              </VListItem>
              <VListItem>
                <span class="font-weight-medium">{{ t('devices.declared.authMode') }} :</span>
                {{ t(`devices.authMode.${device.auth_mode}`) }}
              </VListItem>
              <VListItem>
                <span class="font-weight-medium">{{ t('devices.sheet.responsible') }} :</span>
                {{ responsible?.display_name || '—' }}
              </VListItem>
              <VListItem>
                <span class="font-weight-medium">{{ t('devices.sheet.approvedAt') }} :</span>
                {{ device.approved_at ? formatDateTime(device.approved_at) : '—' }}
              </VListItem>
              <VListItem>
                <span class="font-weight-medium">{{ t('devices.columns.lastSeen') }} :</span>
                {{ device.last_seen_at ? formatDateTime(device.last_seen_at) : t('devices.neverSeen') }}
              </VListItem>
              <VListItem v-if="device.suspend_reason">
                <span class="font-weight-medium">{{ t('devices.sheet.suspendReason') }} :</span>
                {{ device.suspend_reason }}
              </VListItem>
              <VListItem v-if="device.revoked_at">
                <span class="font-weight-medium">{{ t('devices.sheet.revokedAt') }} :</span>
                {{ formatDateTime(device.revoked_at) }}
              </VListItem>
              <VListItem>
                <span class="font-weight-medium">{{ t('devices.sheet.capabilities') }} :</span>
                {{ t('devices.sheet.contentCount', { n: granted.length }, granted.length) }}
              </VListItem>
            </VList>
          </VCardText>

          <VCardText
            v-if="canManage && device.status !== 'revoked'"
            class="d-flex flex-wrap gap-3 justify-center"
          >
            <VBtn
              v-if="device.status === 'active'"
              color="warning"
              variant="tonal"
              data-test="device-suspend"
              @click="open('suspend')"
            >
              {{ t('devices.actions.suspend') }}
            </VBtn>
            <VBtn
              variant="tonal"
              data-test="device-transfer"
              @click="open('transfer')"
            >
              {{ t('devices.actions.transfer') }}
            </VBtn>
            <VBtn
              color="error"
              variant="tonal"
              data-test="device-revoke"
              @click="open('revoke')"
            >
              {{ t('devices.actions.revoke') }}
            </VBtn>
          </VCardText>
          <VCardText
            v-if="canManage && device.status === 'suspended'"
            class="text-body-2 text-center pt-0"
          >
            {{ t('devices.sheet.suspendedHint') }}
          </VCardText>
        </VCard>
      </VCol>

      <VCol
        cols="12"
        md="7"
        lg="8"
      >
        <VAlert
          v-if="actionDone"
          type="success"
          variant="tonal"
          class="mb-6"
          role="status"
          closable
          @click:close="actionDone = ''"
        >
          {{ actionDone }}
        </VAlert>

        <!-- Screen content (ADR-967.8) -->
        <VCard
          class="mb-6"
          :title="t('devices.sheet.content')"
          data-test="device-content"
        >
          <template
            v-if="canManage && device.status !== 'revoked'"
            #append
          >
            <VBtn
              variant="tonal"
              size="small"
              data-test="device-capabilities"
              :to="{ name: 'platform-live-cockpit-devices-id-content', params: { id: device.id } }"
            >
              {{ t('devices.actions.capabilities') }}
            </VBtn>
          </template>
          <VCardText>
            <VAlert
              v-if="contentEmpty(device)"
              type="warning"
              variant="tonal"
              class="mb-4"
              data-test="device-content-empty"
            >
              <div class="d-flex flex-wrap align-center gap-4">
                <span>{{ t('devices.content.emptyHint') }}</span>
                <VBtn
                  v-if="canManage"
                  size="small"
                  data-test="device-configure-display"
                  :to="{ name: 'platform-live-cockpit-devices-id-content', params: { id: device.id }, hash: '#device-content' }"
                >
                  {{ t('devices.content.configure') }}
                </VBtn>
              </div>
            </VAlert>
            <div
              v-if="granted.length"
              class="d-flex flex-wrap gap-2"
            >
              <VChip
                v-for="c in granted"
                :key="c"
                size="small"
                label
              >
                {{ capabilityLabel(c) }}
              </VChip>
            </div>
            <p
              v-else
              class="text-body-2 text-disabled mb-0"
            >
              {{ t('devices.sheet.contentEmpty') }}
            </p>
            <!-- desired configuration vs. the one the device confirmed (LC-1.3) -->
            <div
              id="device-config"
              class="d-flex flex-wrap align-center gap-2 mt-4 text-body-2"
              data-test="device-config"
              :data-config="config"
            >
              <AppStatusText
                :tone="config === 'pending' ? 'warning' : 'success'"
                :text="t(`liveCockpit.space.config.${config === 'pending' ? 'pending' : 'applied'}`)"
              />
              <span class="text-disabled">
                {{ t('liveCockpit.space.config.versions', { desired: device.config_version ?? '—', applied: device.applied_config_version ?? '—' }) }}
              </span>
            </div>
            <p
              v-if="config === 'pending'"
              class="text-body-2 text-medium-emphasis mt-2 mb-0"
            >
              {{ t('liveCockpit.space.config.pendingHint') }}
            </p>
          </VCardText>
        </VCard>

        <!-- Preview : the device's real view, with the operator's rights (LC-1.3) — never a retransmission -->
        <VCard
          v-if="view && device.status !== 'revoked'"
          id="device-preview"
          class="mb-6"
          :title="t('liveCockpit.space.preview.title')"
          data-test="device-preview"
        >
          <VCardText>
            <!-- said in full (never truncated) : a preview, not a retransmission of the remote screen -->
            <p
              class="text-body-2 text-medium-emphasis"
              data-test="device-preview-notice"
            >
              {{ t('liveCockpit.space.preview.subtitle') }}
            </p>
            <template v-if="previewRequest">
              <VAlert
                v-if="previewHidden > 0"
                type="info"
                variant="tonal"
                density="compact"
                class="mb-4"
                data-test="device-preview-hidden"
              >
                {{ t('liveCockpit.space.preview.hidden', { n: previewHidden }, previewHidden) }}
              </VAlert>
              <p
                class="text-body-2 mb-3"
                data-test="device-preview-size"
              >
                {{ previewSize.known ? t('liveCockpit.space.preview.size', { w: previewSize.w, h: previewSize.h }) : t('liveCockpit.space.preview.sizeUnknown') }}
              </p>
              <ScreenStage
                :width="previewSize.w"
                :height="previewSize.h"
                data-test="device-preview-stage"
              >
                <component
                  :is="view.component"
                  :key="`${device.id}-${device.config_version}`"
                  :request="previewRequest"
                  :config="previewConfig"
                  connection="connected"
                  :config-version="device.config_version"
                  :now="previewNow"
                  preview
                />
              </ScreenStage>
            </template>
            <p
              v-else
              class="text-body-2 text-disabled mb-0"
              data-test="device-preview-forbidden"
            >
              {{ t('liveCockpit.space.preview.forbidden') }}
            </p>
          </VCardText>
        </VCard>

        <!-- Telemetry -->
        <VCard
          class="mb-6"
          :title="t('devices.telemetry.title')"
          :subtitle="t('devices.telemetry.subtitle')"
        >
          <VCardText>
            <VRow>
              <VCol
                v-for="[key, value] in telemetryRows"
                :key="key"
                cols="6"
                sm="4"
              >
                <div class="text-body-2 text-disabled">
                  {{ t(`devices.telemetry.${key}`) }}
                </div>
                <div class="text-body-1 font-weight-medium">
                  {{ value ?? '—' }}
                </div>
              </VCol>
            </VRow>
          </VCardText>
        </VCard>

        <!-- Connection history (preset VTable) -->
        <VCard
          class="mb-6"
          :title="t('devices.history.title')"
          :subtitle="t('devices.history.subtitle')"
        >
          <VTable class="text-no-wrap">
            <thead>
              <tr>
                <th scope="col">
                  {{ t('devices.history.started') }}
                </th>
                <th scope="col">
                  {{ t('devices.history.lastHeartbeat') }}
                </th>
                <th scope="col">
                  {{ t('devices.history.ended') }}
                </th>
                <th scope="col">
                  {{ t('devices.history.detected') }}
                </th>
                <th scope="col">
                  {{ t('devices.history.reasonTitle') }}
                </th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(s, i) in sessions"
                :key="i"
              >
                <td>{{ formatDateTime(s.started_at) }}</td>
                <td>{{ s.last_heartbeat_at ? formatDateTime(s.last_heartbeat_at) : '—' }}</td>
                <td>{{ s.ended_at ? formatDateTime(s.ended_at) : '—' }}</td>
                <td>{{ s.closed_at ? formatDateTime(s.closed_at) : '—' }}</td>
                <td>
                  <AppStatusText
                    :tone="s.ended_at ? 'info' : 'success'"
                    :text="endReason(s)"
                  />
                </td>
              </tr>
              <tr v-if="!sessions.length">
                <td
                  colspan="5"
                  class="text-center text-disabled"
                >
                  {{ t('devices.history.empty') }}
                </td>
              </tr>
            </tbody>
          </VTable>
        </VCard>

        <!-- Configuration versions (ADR-967.11) -->
        <VCard
          class="mb-6"
          :title="t('liveCockpit.space.revisions.title')"
          data-test="device-revisions"
        >
          <VCardText class="pt-0 text-body-2 text-medium-emphasis">
            {{ t('liveCockpit.space.revisions.subtitle') }}
          </VCardText>
          <VCardText
            v-if="restoreDone || restoreError"
            class="pt-0"
          >
            <VAlert
              :type="restoreError ? 'error' : 'success'"
              variant="tonal"
              density="compact"
              role="status"
              data-test="revision-restored"
            >
              {{ restoreError || t('liveCockpit.space.revisions.restored') }}
            </VAlert>
          </VCardText>
          <VTable density="comfortable">
            <thead>
              <tr>
                <th scope="col">
                  {{ t('liveCockpit.space.revisions.version') }}
                </th>
                <th scope="col">
                  {{ t('devices.audit.when') }}
                </th>
                <th scope="col">
                  {{ t('liveCockpit.space.revisions.changeTitle') }}
                </th>
                <th scope="col">
                  {{ t('devices.audit.who') }}
                </th>
                <th
                  scope="col"
                  class="text-end"
                >
                  <span class="d-sr-only">{{ t('liveCockpit.space.revisions.restore') }}</span>
                </th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="r in revisions"
                :key="r.id"
                :data-test="`revision-${r.id}`"
              >
                <td class="text-no-wrap">
                  v{{ r.config_version }}
                  <VChip
                    v-if="r.config_version === device.config_version && r === revisions[0]"
                    size="x-small"
                    color="primary"
                    variant="tonal"
                    class="ms-2"
                  >
                    {{ t('liveCockpit.space.revisions.current') }}
                  </VChip>
                </td>
                <td class="text-no-wrap">
                  {{ formatDateTime(r.created_at) }}
                </td>
                <td>{{ changeLabel(r) }}</td>
                <td class="text-no-wrap">
                  {{ auditActor(r) }}
                </td>
                <td class="text-end">
                  <VBtn
                    v-if="canRestore(r)"
                    icon
                    size="small"
                    variant="tonal"
                    :loading="restoring === r.id"
                    :disabled="!!restoring"
                    :aria-label="t('liveCockpit.space.revisions.restoreVersion', { version: r.config_version })"
                    :data-test="`revision-restore-${r.id}`"
                    @click="restore(r)"
                  >
                    <VIcon icon="tabler-history" />
                    <VTooltip
                      activator="parent"
                      location="top"
                    >
                      {{ t('liveCockpit.space.revisions.restore') }}
                    </VTooltip>
                  </VBtn>
                </td>
              </tr>
              <tr v-if="!revisions.length">
                <td
                  colspan="5"
                  class="text-center text-disabled"
                >
                  {{ t('liveCockpit.space.revisions.empty') }}
                </td>
              </tr>
            </tbody>
          </VTable>
        </VCard>

        <!-- Audit trail -->
        <VCard :title="t('devices.audit.title')">
          <VTable class="text-no-wrap">
            <thead>
              <tr>
                <th scope="col">
                  {{ t('devices.audit.when') }}
                </th>
                <th scope="col">
                  {{ t('devices.audit.what') }}
                </th>
                <th scope="col">
                  {{ t('devices.audit.who') }}
                </th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(a, i) in audit"
                :key="i"
              >
                <td>{{ formatDateTime(a.at) }}</td>
                <td>
                  <AppStatusText
                    :tone="a.severity === 'warning' ? 'warning' : a.severity === 'critical' ? 'error' : 'info'"
                    :text="auditLabel(a)"
                  />
                </td>
                <td>{{ auditActor(a) }}</td>
              </tr>
              <tr v-if="!audit.length">
                <td
                  colspan="3"
                  class="text-center text-disabled"
                >
                  {{ t('devices.audit.empty') }}
                </td>
              </tr>
            </tbody>
          </VTable>
        </VCard>
      </VCol>
    </VRow>

    <!-- Action dialog (preset UserInfoEditDialog : VDialog + DialogCloseBtn) -->
    <VDialog
      :width="$vuetify.display.smAndDown ? 'auto' : 560"
      :model-value="!!dialog"
      @update:model-value="v => !v && (dialog = null)"
    >
      <DialogCloseBtn @click="dialog = null" />
      <VCard
        v-if="dialog"
        class="pa-sm-8 pa-2"
      >
        <VCardText>
          <h4 class="text-h4 text-center mb-2">
            {{ t(`devices.actions.${dialog}Title`) }}
          </h4>
          <p class="text-body-1 text-center mb-6">
            {{ t(`devices.actions.${dialog}Hint`, { name: device?.name }) }}
          </p>
          <VForm @submit.prevent="confirmAction">
            <VRow>
              <VCol
                v-if="dialog !== 'transfer'"
                cols="12"
              >
                <AppTextarea
                  v-model="reason"
                  :label="t('devices.actions.reason')"
                  maxlength="300"
                  rows="3"
                  autofocus
                  data-test="action-reason"
                />
              </VCol>
              <VCol
                v-else
                cols="12"
              >
                <AppSelect
                  v-model="operatorId"
                  data-test="transfer-operator"
                  :label="t('devices.actions.newResponsible')"
                  :items="operatorItems"
                  :no-data-text="t('devices.actions.noOperator')"
                />
              </VCol>
              <VCol
                v-if="needsCode"
                cols="12"
                sm="7"
              >
                <div
                  id="action-otp-hint"
                  class="text-body-2 mb-2"
                >
                  {{ auth.twoFactorEnabled ? t('devices.secondFactor.hint') : t('devices.secondFactor.notEnabled') }}
                </div>
                <AppTextField
                  v-model="code"
                  :label="t('devices.secondFactor.label')"
                  type="text"
                  inputmode="numeric"
                  autocomplete="one-time-code"
                  maxlength="9"
                  aria-describedby="action-otp-hint"
                  style="letter-spacing: 4px;"
                  data-test="action-otp"
                />
              </VCol>
            </VRow>
            <VAlert
              v-if="actionError"
              type="error"
              variant="tonal"
              class="mt-4"
              role="alert"
            >
              {{ actionError }}
            </VAlert>
            <div class="d-flex justify-center gap-4 mt-6">
              <VBtn
                color="secondary"
                variant="tonal"
                @click="dialog = null"
              >
                {{ t('common.cancel') }}
              </VBtn>
              <VBtn
                type="submit"
                :color="dialog === 'revoke' ? 'error' : dialog === 'suspend' ? 'warning' : 'primary'"
                :loading="acting"
                :disabled="!canConfirm"
                data-test="action-confirm"
              >
                {{ t(`devices.actions.${dialog}`) }}
              </VBtn>
            </div>
          </VForm>
        </VCardText>
      </VCard>
    </VDialog>
  </section>
</template>
