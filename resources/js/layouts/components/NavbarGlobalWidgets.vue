<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { useDisplay } from 'vuetify'
import { useNavStore } from '@/core/stores/nav'
import NavBarNotifications from '@/layouts/components/NavBarNotifications.vue'
import NotificationToast from '@/layouts/components/NotificationToast.vue'
import NavbarShortcuts from '@/layouts/components/NavbarShortcuts.vue'
import NavBarSupport from '@/layouts/components/NavBarSupport.vue'
import NavbarThemeSwitcher from '@/layouts/components/NavbarThemeSwitcher.vue'
import WorkforceClockWidget from '@/layouts/components/WorkforceClockWidget.vue'
import NavBarI18n from '@core/components/I18n.vue'
import { themeConfig } from '@themeConfig'

const route = useRoute()
const navStore = useNavStore()

// E3-R / R2 — app bar mobile : sous md, les OUTILS SECONDAIRES (langue, thème, apps, aide)
// passent dans un menu « plus ». Restent VISIBLES : pointeuse (action primaire employé) et
// notifications. Rien n'est supprimé — tout reste accessible. Desktop inchangé.
// R2.2 LEEZR ONE : inline from 1280 ; between 960 and 1279 the full rail leaves the bar narrower, the four tools go to
// the same « plus » menu (the trail and the search keep their room)
const { lgAndUp: inlineTools } = useDisplay()

// ADR-161: Component registry — maps backend component key → Vue component
const widgetComponents = {
  NavbarThemeSwitcher,
}

// ADR-161: Dynamic widgets from module capabilities (filtered by backend)
const activeWidgets = computed(() => {
  const widgets = route.meta?.platform
    ? navStore.platformWidgets
    : navStore.companyWidgets

  return (widgets || [])
    .filter(w => widgetComponents[w.component])
    .sort((a, b) => a.sortOrder - b.sortOrder)
})

// ADR-912 U0 (UX-20) — only the languages offered as a choice, plus the one currently in use (a preference made
// before a language was withdrawn is kept and stays visible, so the user can leave it).
const { locale } = useI18n()
const languages = computed(() => (themeConfig.app.i18n.langConfig || []).filter(l => l.selectable !== false || l.i18nLang === locale.value))
const i18nEnabled = computed(() => themeConfig.app.i18n.enable && languages.value.length > 1)
</script>

<template>
  <!-- Pointeuse : action primaire employé — toujours visible (se masque elle-même hors contexte) -->
  <WorkforceClockWidget />

  <!-- Desktop/tablette large : tous les outils inline (R2.2 : one quiet group, separated from notifications + account) -->
  <div
    v-if="inlineTools"
    class="lz-topbar__tools"
  >
    <NavBarI18n
      :aria-label="$t('navbar.language')"
      v-if="i18nEnabled"
      :languages="languages"
    />
    <component
      v-for="widget in activeWidgets"
      :key="widget.key"
      :is="widgetComponents[widget.component]"
    />
    <NavbarShortcuts />
    <NavBarSupport />
  </div>
  <span
    v-if="inlineTools"
    class="lz-topbar__sep"
    aria-hidden="true"
  />

  <!-- Mobile : outils secondaires regroupés dans un menu « plus » (reste accessible, cibles ≥44px) -->
  <IconBtn
    v-else
    :aria-label="$t('navbar.moreTools')"
    data-test="navbar-more"
  >
    <VIcon icon="tabler-dots-vertical" />
    <VMenu
      activator="parent"
      location="bottom end"
      :close-on-content-click="false"
      offset="8"
    >
      <VList
        density="comfortable"
        min-width="200"
        class="pa-1"
      >
        <VListItem v-if="i18nEnabled">
          <template #prepend>
            <NavBarI18n
              :aria-label="$t('navbar.language')"
              :languages="languages"
            />
          </template>
          <VListItemTitle>{{ $t('navbar.language') }}</VListItemTitle>
        </VListItem>
        <VListItem
          v-for="widget in activeWidgets"
          :key="widget.key"
        >
          <template #prepend>
            <component :is="widgetComponents[widget.component]" />
          </template>
          <VListItemTitle>{{ $t('navbar.theme', 'Thème') }}</VListItemTitle>
        </VListItem>
        <VListItem>
          <template #prepend>
            <NavbarShortcuts />
          </template>
          <VListItemTitle>{{ $t('navbar.shortcuts', 'Raccourcis') }}</VListItemTitle>
        </VListItem>
        <VListItem>
          <template #prepend>
            <NavBarSupport />
          </template>
          <VListItemTitle>{{ $t('navbar.help', 'Aide') }}</VListItemTitle>
        </VListItem>
      </VList>
    </VMenu>
  </IconBtn>

  <!-- Notifications : prioritaires — toujours visibles -->
  <NavBarNotifications />
  <NotificationToast />
</template>
