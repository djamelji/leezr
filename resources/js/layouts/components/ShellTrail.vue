<!--
  R2.2 LEEZR ONE — the top bar's « where am I » (maquettes : « Transports Morel / Accueil ») : the context, then the
  current page's place in the navigation the server built (entry, or group › page). A page that is not in the menu (a
  record, a hub page) shows the context only — never an invented label.
-->
<script setup>
import { isNavLinkActive } from '@layouts/utils'
import { activeTrail } from '@/core/navigation/shellNav'

const props = defineProps({
  items: { type: Array, default: () => [] },
  context: { type: String, default: '' },
})

const { t } = useI18n()
const router = useRouter()
const route = useRoute()

const trail = computed(() => {
  void route.fullPath // re-evaluated on every navigation

  return activeTrail(props.items, link => isNavLinkActive(link, router)).map(i => t(i.title))
})

const crumbs = computed(() => [props.context, ...trail.value].filter(Boolean).filter((v, i, a) => a.indexOf(v) === i))
</script>

<template>
  <nav
    v-if="crumbs.length"
    class="lz-trail"
    :aria-label="t('appShell.breadcrumb')"
    data-test="shell-trail"
  >
    <ol>
      <li
        v-for="(crumb, i) in crumbs"
        :key="i"
        :aria-current="i === crumbs.length - 1 ? 'page' : undefined"
      >
        {{ crumb }}
      </li>
    </ol>
  </nav>
</template>
