<script setup>
/**
 * LC-1.3 (ADR-967.9) — Platform › Live Cockpit › Overview : the entry point to administer the screens.
 * Every block keeps its OWN permission (the page being reachable is no general read right) :
 *  - fleet counters and « my screens » : view_devices | manage_devices (Device Manager API) ;
 *  - open availability alerts : security.alerts.view (security module) ;
 *  - shortcuts : pair (manage_devices), metrics (view_live_cockpit, Live Cockpit module on).
 * Composed per ADR-782 : AppPageHeader, AppStatStrip, VCard + VList (preset apps/user/view cards), AppStatusText.
 * Modern Web Guidance : card (one article per screen, content order), navbar (labelled nav, aria-current).
 */
import { $platformApi } from '@/utils/platformApi'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { formatDateTime } from '@/utils/datetime'
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppStatStrip from '@/components/app/AppStatStrip.vue'
import AppStatusText from '@/components/app/AppStatusText.vue'
import LiveCockpitNav from '@/modules/platform-admin/live-cockpit/LiveCockpitNav.vue'
import { configState, grantedContent, presenceColor } from '@/modules/platform-admin/devices/presentation'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.devices',
    anyPermission: ['view_devices', 'manage_devices', 'view_live_cockpit'],
  },
})

const { t } = useI18n()
const auth = usePlatformAuthStore()

const canSeeFleet = computed(() => auth.hasPermission('view_devices') || auth.hasPermission('manage_devices'))
const canPair = computed(() => auth.hasPermission('manage_devices'))
const canSeeMetrics = computed(() => auth.hasPermission('view_live_cockpit') && !auth.isModuleInactive('platform.live_cockpit'))
const canSeeAlerts = computed(() => auth.hasPermission('security.alerts.view') && !auth.isModuleInactive('platform.security'))

const summary = ref(null)
const screens = ref([])
const alerts = ref([])
const alertsTotal = ref(0)
const fleetError = ref(false)

const load = async () => {
  if (canSeeFleet.value) {
    try {
      const data = await $platformApi('/devices?status=active&per_page=12')

      summary.value = data.summary
      screens.value = data.devices
      fleetError.value = false
    }
    catch {
      fleetError.value = true
    }
  }
  if (canSeeAlerts.value) {
    const data = await $platformApi('/security/alerts?alert_type=device.offline&status=open&per_page=5').catch(() => null)

    alerts.value = data?.data || []
    alertsTotal.value = data?.total ?? 0
  }
}

let timer = null
onMounted(() => { load(); timer = setInterval(() => document.visibilityState === 'visible' && load(), 30000) })
onBeforeUnmount(() => clearInterval(timer))

const stripItems = computed(() => {
  const s = summary.value || {}
  const cell = (key, value, icon, tone, label) => ({ key, label, value: value ?? '—', icon, tone, dataTest: `overview-strip-${key}` })

  return [
    cell('total', s.total, 'tabler-device-tablet', 'primary', t('liveCockpit.space.overview.devices')),
    cell('online', s.online, 'tabler-wifi', 'success', t('devices.presence.online')),
    cell('offline', s.offline, 'tabler-wifi-off', 'error', t('devices.presence.offline')),
    cell('suspended', s.suspended, 'tabler-player-pause', 'muted', t('devices.status.suspended')),
  ]
})

const applicationLabel = d => d.application ? t(`devices.applications.${d.application}`) : '—'
const contentCount = d => grantedContent(d).length
</script>

<template>
  <section>
    <AppPageHeader
      :title="t('liveCockpit.title')"
      :description="t('liveCockpit.space.overview.description')"
      data-test="live-cockpit-overview-header"
    >
      <template
        v-if="canPair"
        #actions
      >
        <VBtn
          prepend-icon="tabler-plus"
          data-test="overview-pair"
          :to="{ name: 'platform-live-cockpit-devices-pair' }"
        >
          {{ t('devices.pairAction') }}
        </VBtn>
      </template>
    </AppPageHeader>
    <LiveCockpitNav />

    <template v-if="canSeeFleet">
      <AppStatStrip
        :items="stripItems"
        :loading="!summary && !fleetError"
        :aria-label="t('devices.overview.stripLabel')"
        class="mb-6"
      />

      <!-- LC-2/LC-3 (owner) : cards of one row share their height (h-100 + flex column), header / body / footer aligned -->
      <VRow class="overview-row">
        <VCol
          cols="12"
          :lg="canSeeAlerts ? 8 : 12"
        >
          <VCard
            class="h-100 d-flex flex-column"
            data-test="overview-screens"
          >
            <VCardItem>
              <template #prepend>
                <VAvatar
                  color="primary"
                  variant="tonal"
                  rounded
                >
                  <VIcon icon="tabler-device-tv" />
                </VAvatar>
              </template>
              <VCardTitle>{{ t('liveCockpit.space.overview.screens') }}</VCardTitle>
              <VCardSubtitle>{{ t('liveCockpit.space.overview.screensHint') }}</VCardSubtitle>
            </VCardItem>
            <VDivider />
            <div class="flex-grow-1">
              <VAlert
                v-if="fleetError"
                type="warning"
                variant="tonal"
                class="ma-4"
              >
                {{ t('devices.loadError') }}
              </VAlert>
              <VList
                v-else-if="screens.length"
                lines="two"
                class="py-2"
              >
                <VListItem
                  v-for="d in screens"
                  :key="d.id"
                  :to="{ name: 'platform-live-cockpit-devices-id', params: { id: d.id } }"
                  :data-test="`overview-screen-${d.id}`"
                >
                  <template #prepend>
                    <VAvatar
                      :color="presenceColor(d.presence)"
                      variant="tonal"
                      rounded
                      size="40"
                    >
                      <VIcon icon="tabler-device-tablet" />
                    </VAvatar>
                  </template>
                  <VListItemTitle class="font-weight-medium">
                    {{ d.name }}
                  </VListItemTitle>
                  <VListItemSubtitle>
                    {{ applicationLabel(d) }} · {{ t('devices.sheet.contentCount', { n: contentCount(d) }, contentCount(d)) }}
                    <span v-if="configState(d) === 'pending'"> · {{ t('liveCockpit.space.config.pending') }}</span>
                  </VListItemSubtitle>
                  <template #append>
                    <AppStatusText
                      :tone="presenceColor(d.presence) === 'secondary' ? 'info' : presenceColor(d.presence)"
                      :text="t(`devices.presence.${d.presence}`)"
                    />
                    <VIcon
                      icon="tabler-chevron-right"
                      size="18"
                      class="ms-2 text-disabled"
                      aria-hidden="true"
                    />
                  </template>
                </VListItem>
              </VList>
              <div
                v-else-if="summary"
                class="overview-empty"
                data-test="overview-screens-empty"
              >
                <VAvatar
                  color="secondary"
                  variant="tonal"
                  size="48"
                  rounded
                >
                  <VIcon icon="tabler-device-tv-off" />
                </VAvatar>
                <div class="text-body-1 font-weight-medium mt-3">
                  {{ t('liveCockpit.space.overview.noScreenTitle') }}
                </div>
                <div class="text-body-2 text-medium-emphasis">
                  {{ t('liveCockpit.space.overview.noScreen') }}
                </div>
              </div>
            </div>
            <VDivider />
            <VCardActions class="px-6 py-3">
              <span class="text-body-2 text-medium-emphasis">{{ t('liveCockpit.space.overview.screensCount', { n: summary?.total ?? 0 }, summary?.total ?? 0) }}</span>
              <VSpacer />
              <VBtn
                variant="text"
                append-icon="tabler-arrow-right"
                :to="{ name: 'platform-live-cockpit-devices' }"
              >
                {{ t('liveCockpit.space.overview.allDevices') }}
              </VBtn>
            </VCardActions>
          </VCard>
        </VCol>

        <VCol
          v-if="canSeeAlerts"
          cols="12"
          lg="4"
        >
          <VCard
            class="h-100 d-flex flex-column"
            data-test="overview-alerts"
          >
            <VCardItem>
              <template #prepend>
                <VAvatar
                  :color="alerts.length ? 'error' : 'success'"
                  variant="tonal"
                  rounded
                >
                  <VIcon :icon="alerts.length ? 'tabler-alert-triangle' : 'tabler-shield-check'" />
                </VAvatar>
              </template>
              <VCardTitle>{{ t('liveCockpit.space.overview.alerts') }}</VCardTitle>
              <VCardSubtitle>{{ t('liveCockpit.space.overview.alertsHint') }}</VCardSubtitle>
            </VCardItem>
            <VDivider />
            <div class="flex-grow-1">
              <div
                v-if="!alerts.length"
                class="overview-empty"
                data-test="overview-alerts-empty"
              >
                <VAvatar
                  color="success"
                  variant="tonal"
                  size="48"
                  rounded
                >
                  <VIcon icon="tabler-circle-check" />
                </VAvatar>
                <div class="text-body-1 font-weight-medium mt-3">
                  {{ t('liveCockpit.space.overview.noAlertTitle') }}
                </div>
                <div class="text-body-2 text-medium-emphasis">
                  {{ t('liveCockpit.space.overview.noAlert') }}
                </div>
              </div>
              <VList
                v-else
                lines="two"
                class="py-2"
              >
                <VListItem
                  v-for="a in alerts"
                  :key="a.id"
                  :to="a.evidence?.device ? { name: 'platform-live-cockpit-devices-id', params: { id: a.evidence.device } } : undefined"
                >
                  <template #prepend>
                    <VAvatar
                      color="error"
                      variant="tonal"
                      rounded
                      size="40"
                    >
                      <VIcon icon="tabler-wifi-off" />
                    </VAvatar>
                  </template>
                  <VListItemTitle class="font-weight-medium">
                    {{ a.evidence?.name || a.evidence?.device || '—' }}
                  </VListItemTitle>
                  <VListItemSubtitle>{{ t('liveCockpit.space.overview.offlineSince', { at: formatDateTime(a.created_at) }) }}</VListItemSubtitle>
                </VListItem>
                <VListItem
                  v-if="alertsTotal > alerts.length"
                  class="text-body-2 text-disabled"
                >
                  {{ t('liveCockpit.space.overview.moreAlerts', { n: alertsTotal - alerts.length }) }}
                </VListItem>
              </VList>
            </div>
            <VDivider />
            <VCardActions class="px-6 py-3">
              <span class="text-body-2 text-medium-emphasis">{{ t('liveCockpit.space.overview.alertsCount', { n: alertsTotal }, alertsTotal) }}</span>
            </VCardActions>
          </VCard>
        </VCol>
      </VRow>
    </template>

    <!-- what this operator may open from here : never more than the sections he holds -->
    <VCard
      v-if="canSeeMetrics"
      class="mt-6"
      data-test="overview-metrics"
    >
      <VCardText class="d-flex flex-wrap align-center gap-4">
        <VAvatar
          color="primary"
          variant="tonal"
          rounded
        >
          <VIcon icon="tabler-chart-dots" />
        </VAvatar>
        <div class="me-auto">
          <div class="text-h6">
            {{ t('liveCockpit.metricsTitle') }}
          </div>
          <div class="text-body-2">
            {{ t('liveCockpit.space.overview.metricsHint') }}
          </div>
        </div>
        <VBtn
          variant="tonal"
          :to="{ name: 'platform-live-cockpit-metrics' }"
        >
          {{ t('liveCockpit.space.overview.openMetrics') }}
        </VBtn>
      </VCardText>
    </VCard>
  </section>
</template>

<style scoped>
/* an empty card body : centred, same rhythm in both cards */
.overview-empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding-block: 2rem;
  padding-inline: 1.5rem;
  block-size: 100%;
  text-align: center;
}
</style>
