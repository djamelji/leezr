<!--
  R2.2 LEEZR ONE — head of the side navigation : the wordmark aligned on the menu's text column (not centred), the
  collapse toggle (the same `isVerticalNavCollapsed` the Platform setting `nav_collapsed` seeds — a real, labelled
  button now, it was a clickable <div>) and, in the drawer, its close button.
-->
<script setup>
import { useLayoutConfigStore } from '@layouts/stores/config'

const props = defineProps({
  home: { type: [String, Object], default: '/' },
})

// the drawer is closed through its scrim (the layout's own close path, as Escape does) : VerticalNavLayout does not hand
// its toggle to the header slot
const closeDrawer = () => document.querySelector('.layout-overlay.visible')?.click()

const { t } = useI18n()
const configStore = useLayoutConfigStore()
</script>

<template>
  <div class="lz-nav-head">
    <RouterLink
      :to="props.home"
      class="lz-nav-head__brand app-logo"
      :aria-label="t('appShell.home')"
    >
      <BrandLogo
        size="md"
        class="lz-nav-head__wordmark"
      />
      <BrandLogo
        size="md"
        compact
        class="lz-nav-head__mono"
      />
    </RouterLink>
    <IconBtn
      v-if="!configStore.isLessThanOverlayNavBreakpoint"
      class="lz-nav-head__action"
      size="small"
      :aria-label="configStore.isVerticalNavCollapsed ? t('appShell.expandNav') : t('appShell.collapseNav')"
      :aria-pressed="String(configStore.isVerticalNavCollapsed)"
      data-test="shell-nav-collapse"
      @click="configStore.isVerticalNavCollapsed = !configStore.isVerticalNavCollapsed"
    >
      <VIcon
        :icon="configStore.isVerticalNavCollapsed ? 'tabler-layout-sidebar-left-expand' : 'tabler-layout-sidebar-left-collapse'"
        size="20"
      />
    </IconBtn>
    <IconBtn
      v-else
      class="lz-nav-head__action"
      size="small"
      :aria-label="t('appShell.closeNav')"
      @click="closeDrawer"
    >
      <VIcon
        icon="tabler-x"
        size="20"
      />
    </IconBtn>
  </div>
</template>
