<!--
  R2.2 LEEZR ONE — phone navigation (< 600 px ; maquettes accueil-light-390-ecran / -390-menu) : a bottom bar of at most
  five entries within thumb reach, the iOS tab bar model of the owner's reference device, and a « Plus » sheet with the
  context and every other entry. The entries are the navigation the server built for this user (splitForBottomBar :
  nothing invented, nothing lost) ; the bar and the sheet clear the iPhone home indicator (env(safe-area-inset-*)).
-->
<script setup>
import { isNavGroupActive, isNavLinkActive } from '@layouts/utils'
import { splitForBottomBar } from '@/core/navigation/shellNav'
import { useTheme } from 'vuetify'
import { useConfigStore } from '@core/stores/config'
import ShellContextCard from './ShellContextCard.vue'

const props = defineProps({
  items: { type: Array, default: () => [] },
  space: { type: String, default: 'company' },
})

const { t } = useI18n()
const router = useRouter()
const route = useRoute()

// the bar and the sheet wear the navigation's theme : a semi-dark nav (the opposite theme, useSkins) on a phone too
const configStore = useConfigStore()
const vuetifyTheme = useTheme()

const navTheme = computed(() => configStore.isVerticalNavSemiDark
  ? (vuetifyTheme.global.name.value === 'dark' ? 'light' : 'dark')
  : undefined)

const split = computed(() => splitForBottomBar(props.items))
const isOpen = ref(false)

const active = item => {
  void route.fullPath

  const children = item.group?.children || item.children

  return children?.length ? isNavGroupActive(children, router) : isNavLinkActive(item, router)
}

const moreActive = computed(() => split.value.more.some(i => !i.heading && active(i)))

// the sheet : first the other pages of the groups that are tabs (one tap from their group), then the other entries
const sheetItems = computed(() => [...split.value.barGroups, ...split.value.more])
const hasSheet = computed(() => sheetItems.value.length > 0)

watch(() => route.fullPath, () => { isOpen.value = false })

// keyboard : the sheet takes the focus when it opens, Escape closes it, the focus goes back to « Plus »
const moreBtn = ref(null)
const sheetEl = ref(null)

const onKey = event => {
  if (event.key === 'Escape' && isOpen.value) {
    event.stopPropagation()
    isOpen.value = false
  }
}

watch(isOpen, async open => {
  if (open) {
    window.addEventListener('keydown', onKey, true)
    await nextTick()
    setTimeout(() => sheetEl.value?.querySelector('a[href], button')?.focus(), 50)
  }
  else {
    window.removeEventListener('keydown', onKey, true)

    // after the overlay's own focus handling (its leave transition), unless the user navigated away
    setTimeout(() => { if (moreBtn.value && !document.activeElement?.closest('.v-overlay--active')) moreBtn.value.focus() }, 350)
  }
})

onBeforeUnmount(() => window.removeEventListener('keydown', onKey, true))
</script>

<template>
  <!-- with-background : the provider renders its theme class (the bar's tokens), its own box is empty -->
  <VThemeProvider
    v-if="split.bar.length"
    :theme="navTheme"
    with-background
    class="lz-tabbar-theme"
  >
    <nav
      class="lz-tabbar"
      :aria-label="t('appShell.bottomBar')"
      data-test="shell-bottom-bar"
    >
      <RouterLink
        v-for="item in split.bar"
        :key="item.title"
        :to="item.to"
        class="lz-tabbar__item"
        :class="{ 'lz-tabbar__item--active': active(item) }"
        :aria-current="active(item) ? 'page' : undefined"
      >
        <VIcon
          v-bind="item.icon"
          size="22"
          aria-hidden="true"
        />
        <span class="lz-tabbar__label">{{ t(item.title) }}</span>
        <span
          v-if="item.badgeContent"
          class="lz-tabbar__badge"
        >{{ item.badgeContent }}</span>
      </RouterLink>
      <button
        v-if="hasSheet"
        ref="moreBtn"
        type="button"
        class="lz-tabbar__item"
        :class="{ 'lz-tabbar__item--active': moreActive }"
        :aria-expanded="String(isOpen)"
        aria-haspopup="dialog"
        data-test="shell-bottom-more"
        @click="isOpen = true"
      >
        <VIcon
          icon="tabler-menu-2"
          size="22"
          aria-hidden="true"
        />
        <span class="lz-tabbar__label">{{ t('appShell.more') }}</span>
      </button>
    </nav>
  </VThemeProvider>

  <VBottomSheet
    v-model="isOpen"
    content-class="lz-sheet-wrap"
    :theme="navTheme"
    :aria-label="t('appShell.moreTitle')"
  >
    <div
      ref="sheetEl"
      class="lz-sheet"
      data-test="shell-bottom-sheet"
    >
      <span
        class="lz-sheet__grab"
        aria-hidden="true"
      />
      <ShellContextCard :space="space" />
      <nav :aria-label="t('appShell.moreTitle')">
        <ul class="lz-sheet__list">
          <template
            v-for="(item, i) in sheetItems"
            :key="i"
          >
            <li
              v-if="item.heading"
              class="lz-sheet__heading"
            >
              {{ t(item.heading) }}
            </li>
            <li v-else-if="item.children?.length">
              <span class="lz-sheet__group">
                <VIcon
                  v-bind="item.icon"
                  size="20"
                  aria-hidden="true"
                />
                {{ t(item.title) }}
              </span>
              <ul class="lz-sheet__sub">
                <li
                  v-for="child in item.children"
                  :key="child.title"
                >
                  <RouterLink
                    :to="child.to"
                    class="lz-sheet__link"
                    :aria-current="active(child) ? 'page' : undefined"
                  >
                    {{ t(child.title) }}
                  </RouterLink>
                </li>
              </ul>
            </li>
            <li v-else>
              <RouterLink
                :to="item.to"
                class="lz-sheet__link"
                :aria-current="active(item) ? 'page' : undefined"
              >
                <VIcon
                  v-bind="item.icon"
                  size="20"
                  aria-hidden="true"
                />
                <span>{{ t(item.title) }}</span>
                <span
                  v-if="item.badgeContent"
                  class="lz-tabbar__badge lz-tabbar__badge--inline"
                >{{ item.badgeContent }}</span>
              </RouterLink>
            </li>
          </template>
        </ul>
      </nav>
    </div>
  </VBottomSheet>
</template>
