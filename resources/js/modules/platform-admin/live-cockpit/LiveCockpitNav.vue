<script setup>
/**
 * LC-1.3 (ADR-967.9) — the sections of the single Platform › Live Cockpit space, shown on each section page.
 * Preset : VTabs `v-tabs-pill` with router links, as Platform › Settings (resources/ui/presets/pages/account-settings).
 * A section appears only when its MODULE is active AND its PERMISSION is held : the overview never widens access
 * (an operator holding only view_live_cockpit does not see the fleet ; a device manager does not see the metrics).
 * Modern Web Guidance (navbar, tabs) : page navigation, not an ARIA tab widget → a labelled <nav> and
 * aria-current="page" on the current section (UI policy note, docs/bmad/06-ui-policy.md).
 */
import { usePlatformAuthStore } from '@/core/stores/platformAuth'

const { t } = useI18n()
const route = useRoute()
const auth = usePlatformAuthStore()

const SECTIONS = [
  { key: 'overview', route: 'platform-live-cockpit-overview', icon: 'tabler-layout-dashboard', module: 'platform.devices', any: ['view_devices', 'manage_devices', 'view_live_cockpit'] },
  { key: 'devices', route: 'platform-live-cockpit-devices', icon: 'tabler-device-tablet', module: 'platform.devices', any: ['view_devices', 'manage_devices'] },
  { key: 'profiles', route: 'platform-live-cockpit-profiles', icon: 'tabler-layout-board', module: 'platform.live_cockpit', any: ['view_devices', 'manage_devices'] }, // ADR-967.12
  { key: 'metrics', route: 'platform-live-cockpit-metrics', icon: 'tabler-chart-dots', module: 'platform.live_cockpit', any: ['view_live_cockpit'] },
]

const sections = computed(() => SECTIONS.filter(s => !auth.isModuleInactive(s.module) && s.any.some(p => auth.hasPermission(p))))

// the device sheet and the pairing page belong to the « devices » section
const current = computed(() => {
  const name = String(route.name || '')
  if (name.startsWith('platform-live-cockpit-devices'))
    return 'devices'
  if (name.startsWith('platform-live-cockpit-profiles'))
    return 'profiles'

  return SECTIONS.find(s => s.route === name)?.key
})
</script>

<template>
  <nav
    :aria-label="t('liveCockpit.space.navLabel')"
    class="mb-6"
    data-test="live-cockpit-nav"
  >
    <VTabs
      :model-value="current"
      class="v-tabs-pill"
      :mandatory="false"
      show-arrows
    >
      <VTab
        v-for="s in sections"
        :key="s.key"
        :value="s.key"
        :to="{ name: s.route }"
        :aria-current="s.key === current ? 'page' : undefined"
        :data-test="`live-cockpit-nav-${s.key}`"
      >
        <VIcon
          size="20"
          start
          :icon="s.icon"
        />
        {{ t(`liveCockpit.space.sections.${s.key}`) }}
      </VTab>
    </VTabs>
  </nav>
</template>
