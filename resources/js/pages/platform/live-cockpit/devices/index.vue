<script setup>
/**
 * ADR-967.5 (DM-3) — Platform › Devices : fleet overview + inventory.
 * Composed per ADR-782 : AppPageHeader, AppStatStrip (selectable : a cell filters the list), AppStatusText ; filters +
 * VDataTableServer + TablePagination of resources/ui/presets/apps/roles/UserList.vue (as in _UsersTab.vue).
 * Presence is computed by the server (never stored) ; « unknown » while supervision is not reliable.
 */
import { $platformApi } from '@/utils/platformApi'
import { configState, contentEmpty } from '@/modules/platform-admin/devices/presentation'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { formatDateTime } from '@/utils/datetime'
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppStatStrip from '@/components/app/AppStatStrip.vue'
import AppStatusText from '@/components/app/AppStatusText.vue'
import LiveCockpitNav from '@/modules/platform-admin/live-cockpit/LiveCockpitNav.vue'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.devices',
    anyPermission: ['view_devices', 'manage_devices'],
    pageWidth: 'full', // R2.2 : operational page, whole width
  },
})

const { t } = useI18n()
const router = useRouter()

// Mission 2 (owner) : administer a screen from the list, without detours — its profile, its content, its preview
const sheet = (item, hash) => router.push({ name: 'platform-live-cockpit-devices-id', params: { id: item.id }, hash })
const content = (item, hash) => router.push({ name: 'platform-live-cockpit-devices-id-content', params: { id: item.id }, hash })
const manageable = item => item.status !== 'revoked' && auth.hasPermission('manage_devices')
const auth = usePlatformAuthStore()
const canManage = computed(() => auth.hasPermission('manage_devices'))

const searchQuery = ref('')
const selectedStatus = ref()
const selectedPresence = ref()
const itemsPerPage = ref(25)
const page = ref(1)
const isLoading = ref(true)
const loadError = ref(false)
const devices = ref([])
const total = ref(0)
const summary = ref(null)
const supervisionReliable = ref(true)

let seq = 0

const load = async () => {
  const mine = ++seq

  isLoading.value = true
  loadError.value = false
  try {
    const params = new URLSearchParams({ page: String(page.value), per_page: String(itemsPerPage.value) })
    if (searchQuery.value.trim())
      params.set('q', searchQuery.value.trim())
    if (selectedStatus.value)
      params.set('status', selectedStatus.value)
    if (selectedPresence.value)
      params.set('presence', selectedPresence.value)

    const data = await $platformApi(`/devices?${params}`)
    if (mine !== seq)
      return // a newer request superseded this one
    devices.value = data.devices
    total.value = data.total
    summary.value = data.summary
    supervisionReliable.value = data.supervision_reliable
  }
  catch {
    if (mine === seq)
      loadError.value = true
  }
  finally {
    if (mine === seq)
      isLoading.value = false
  }
}

// search : debounced ; filters : immediate ; both return to page 1
let debounce = null
watch(searchQuery, () => {
  clearTimeout(debounce)
  debounce = setTimeout(() => { page.value = 1; load() }, 300)
})
watch([selectedStatus, selectedPresence, itemsPerPage], () => { page.value = 1; load() })
watch(page, load)

// presence changes with time alone : refresh the fleet every 30 s while the page is visible
let timer = null
const tick = () => { if (document.visibilityState === 'visible') load() }

onMounted(() => { load(); timer = setInterval(tick, 30000) })
onBeforeUnmount(() => { clearInterval(timer); clearTimeout(debounce) })

// ADR-782 / ADR-891 : the ONE indicator strip ; a cell filters the list by presence (or the suspended status)
const stripItems = computed(() => {
  const s = summary.value || {}
  const cell = (key, value, icon, tone, active) => ({ key, label: key === 'suspended' ? t('devices.status.suspended') : t(`devices.presence.${key}`), value: value ?? '—', icon, tone, active, dataTest: `devices-strip-${key}` })

  return [
    { ...cell('online', s.online, 'tabler-wifi', 'success', selectedPresence.value === 'online'), sub: summary.value ? t('devices.overview.ofTotal', { total: s.total }) : '' },
    cell('unstable', s.unstable, 'tabler-wifi-2', 'warning', selectedPresence.value === 'unstable'),
    cell('offline', s.offline, 'tabler-wifi-off', 'error', selectedPresence.value === 'offline'),
    cell('suspended', s.suspended, 'tabler-player-pause', 'muted', selectedStatus.value === 'suspended'),
  ]
})

const onStrip = key => {
  if (key === 'suspended') {
    selectedPresence.value = undefined
    selectedStatus.value = selectedStatus.value === 'suspended' ? undefined : 'suspended'
  }
  else {
    selectedStatus.value = undefined
    selectedPresence.value = selectedPresence.value === key ? undefined : key
  }
}

const presenceTone = p => ({ online: 'success', unstable: 'warning', offline: 'error' }[p] || 'info')
const statusTone = st => ({ active: 'success', suspended: 'warning', revoked: 'error' }[st] || 'info')

const statusOptions = computed(() => ['active', 'suspended', 'revoked'].map(v => ({ title: t(`devices.status.${v}`), value: v })))
const presenceOptions = computed(() => ['online', 'unstable', 'offline', 'unknown'].map(v => ({ title: t(`devices.presence.${v}`), value: v })))

const headers = computed(() => [
  { title: t('devices.columns.device'), key: 'name', sortable: false },
  { title: t('devices.columns.presence'), key: 'presence', sortable: false },
  { title: t('devices.columns.status'), key: 'status', sortable: false },
  { title: t('devices.columns.application'), key: 'application', sortable: false },
  { title: t('devices.columns.profile'), key: 'profile', sortable: false },
  { title: t('devices.columns.config'), key: 'config', sortable: false },
  { title: t('devices.battery.column'), key: 'battery', sortable: false },
  { title: t('devices.columns.lastSeen'), key: 'last_seen_at', sortable: false },
  { title: t('common.actions'), key: 'actions', align: 'center', width: '120px', sortable: false },
])

const batteryTone = b => b.charging !== false ? '' : b.level < 5 ? 'text-error' : b.level < 20 ? 'text-warning' : ''

const kindIcon = kind => ({ android: 'tabler-brand-android', embedded: 'tabler-cpu' }[kind] || 'tabler-browser')
</script>

<template>
  <section>
    <AppPageHeader
      :eyebrow="t('liveCockpit.title')"
      :title="t('devices.title')"
      :description="t('devices.subtitle')"
    >
      <template #actions>
        <VBtn
          v-if="canManage"
          prepend-icon="tabler-plus"
          data-test="devices-pair"
          :to="{ name: 'platform-live-cockpit-devices-pair' }"
        >
          {{ t('devices.pairAction') }}
        </VBtn>
      </template>
    </AppPageHeader>
    <LiveCockpitNav />

    <AppStatStrip
      :items="stripItems"
      :loading="!summary"
      :aria-label="t('devices.overview.stripLabel')"
      selectable
      class="mb-6"
      @select="onStrip"
    />

    <VAlert
      v-if="!supervisionReliable"
      type="info"
      variant="tonal"
      class="mb-6"
      role="status"
    >
      {{ t('devices.overview.supervisionGap') }}
    </VAlert>

    <VCard>
      <!-- Preset pattern: filters + actions row (UserList) -->
      <VCardText class="d-flex flex-wrap gap-4">
        <AppTextField
          v-model="searchQuery"
          :placeholder="t('devices.searchPlaceholder')"
          :aria-label="t('devices.searchPlaceholder')"
          type="search"
          style="inline-size: 15.625rem;"
        />
        <AppSelect
          v-model="selectedPresence"
          :placeholder="t('devices.filterPresence')"
          :aria-label="t('devices.filterPresence')"
          :items="presenceOptions"
          clearable
          clear-icon="tabler-x"
          style="inline-size: 11rem;"
        />
        <AppSelect
          v-model="selectedStatus"
          :placeholder="t('devices.filterStatus')"
          :aria-label="t('devices.filterStatus')"
          :items="statusOptions"
          clearable
          clear-icon="tabler-x"
          style="inline-size: 11rem;"
        />
      </VCardText>

      <VAlert
        v-if="loadError"
        type="error"
        variant="tonal"
        class="mx-6 mb-4"
        role="alert"
      >
        {{ t('devices.loadError') }}
      </VAlert>

      <VDivider />

      <!-- Preset pattern: VDataTableServer -->
      <VDataTableServer
        v-model:items-per-page="itemsPerPage"
        v-model:page="page"
        :items="devices"
        :items-length="total"
        :headers="headers"
        :loading="isLoading"
        :no-data-text="t('devices.empty')"
        class="text-no-wrap"
      >
        <template #item.name="{ item }">
          <div class="d-flex align-center gap-x-4">
            <VAvatar
              size="34"
              variant="tonal"
              color="primary"
            >
              <VIcon :icon="kindIcon(item.kind)" />
            </VAvatar>
            <div class="d-flex flex-column">
              <RouterLink
                :to="{ name: 'platform-live-cockpit-devices-id', params: { id: item.id } }"
                class="font-weight-medium text-link"
              >
                {{ item.name }}
              </RouterLink>
              <div class="text-sm text-disabled">
                {{ item.app_version || '—' }}
              </div>
            </div>
          </div>
        </template>

        <template #item.presence="{ item }">
          <AppStatusText
            :tone="presenceTone(item.presence)"
            :text="t(`devices.presence.${item.presence}`)"
          />
        </template>

        <template #item.status="{ item }">
          <AppStatusText
            :tone="statusTone(item.status)"
            :text="t(`devices.status.${item.status}`)"
          />
        </template>

        <template #item.application="{ item }">
          {{ item.application ? t(`devices.applications.${item.application}`) : '—' }}
        </template>

        <template #item.profile="{ item }">
          <span :data-test="`device-row-profile-${item.id}`">
            {{ item.application === 'live_cockpit' ? (item.profile?.name || t('devices.noProfile')) : '—' }}
          </span>
        </template>

        <template #item.config="{ item }">
          <div
            v-if="contentEmpty(item)"
            class="d-flex flex-wrap align-center gap-2"
          >
            <AppStatusText
              tone="warning"
              :text="t('devices.content.toConfigure')"
              :data-test="`device-row-content-empty-${item.id}`"
            />
            <VBtn
              v-if="manageable(item)"
              size="small"
              variant="tonal"
              :data-test="`device-row-configure-${item.id}`"
              @click.stop="content(item, '#device-content')"
            >
              {{ t('devices.content.configure') }}
            </VBtn>
          </div>
          <AppStatusText
            v-else-if="item.status !== 'revoked' && configState(item) !== 'unknown'"
            :tone="configState(item) === 'pending' ? 'warning' : 'success'"
            :text="t(`liveCockpit.space.config.${configState(item)}`)"
            :data-test="`device-row-config-${item.id}`"
          />
          <span v-else>—</span>
        </template>

        <!-- lot 5 : the measured level ; low / critical only on battery ; a stale measure is greyed, never alarming -->
        <template #item.battery="{ item }">
          <span
            v-if="item.battery"
            class="d-inline-flex align-center gap-1"
            :class="item.battery.stale ? 'text-disabled' : batteryTone(item.battery)"
            :title="item.battery.stale ? t('devices.battery.staleAt', { at: formatDateTime(item.battery.measured_at) }) : t('devices.battery.at', { at: formatDateTime(item.battery.measured_at) })"
            :data-test="`device-row-battery-${item.id}`"
            :data-stale="item.battery.stale"
          >
            <VIcon
              :icon="item.battery.charging ? 'tabler-battery-charging' : 'tabler-battery-2'"
              size="18"
            />
            {{ item.battery.level }} %
          </span>
          <span
            v-else
            class="text-disabled"
          >—</span>
        </template>

        <template #item.last_seen_at="{ item }">
          {{ item.last_seen_at ? formatDateTime(item.last_seen_at) : t('devices.neverSeen') }}
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-center">
            <IconBtn
              v-tooltip="t('devices.open')"
              :aria-label="t('devices.open')"
              @click="sheet(item)"
            >
              <VIcon icon="tabler-eye" />
            </IconBtn>
            <IconBtn
              v-if="item.application === 'live_cockpit' && item.status !== 'revoked'"
              :aria-label="t('devices.more', { name: item.name })"
              :data-test="`device-row-menu-${item.id}`"
            >
              <VIcon icon="tabler-dots-vertical" />
              <VMenu activator="parent">
                <VList density="compact">
                  <VListItem
                    v-if="manageable(item)"
                    prepend-icon="tabler-layout-dashboard"
                    :title="t('devices.shortcuts.profile')"
                    data-test="device-shortcut-profile"
                    @click="content(item, '#device-content')"
                  />
                  <VListItem
                    v-if="manageable(item)"
                    prepend-icon="tabler-list-check"
                    :title="t('devices.shortcuts.content')"
                    data-test="device-shortcut-content"
                    @click="content(item, '#device-content')"
                  />
                  <VListItem
                    prepend-icon="tabler-settings-check"
                    :title="t('devices.shortcuts.config')"
                    data-test="device-shortcut-config"
                    @click="sheet(item, '#device-config')"
                  />
                  <VListItem
                    prepend-icon="tabler-device-tv"
                    :title="t('devices.shortcuts.preview')"
                    data-test="device-shortcut-preview"
                    @click="sheet(item, '#device-preview')"
                  />
                </VList>
              </VMenu>
            </IconBtn>
          </div>
        </template>

        <template #bottom>
          <TablePagination
            v-model:page="page"
            :items-per-page="itemsPerPage"
            :total-items="total"
          />
        </template>
      </VDataTableServer>
    </VCard>
  </section>
</template>
