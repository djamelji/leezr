<script setup>
// ADR-935 — Company global search (Vuexy AppBarSearch preset, Ctrl/Cmd+K). Everything shown comes from the server
// for THIS user and company : pages / actions (menu pipeline, re-read on every opening) and business rows (sources of
// the active modules, each authorising its rows). The browser only ranks the entries it received.
import { useAuthStore } from '@/core/stores/auth'
import { useCatalogText } from '@/composables/useCatalogText'
import { parseGroups, rankEntries } from '@/core/search/globalSearchMatch'
import { $api } from '@/utils/api'

defineOptions({ inheritAttrs: false })

const { t, te, tm, rt } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const { moduleName } = useCatalogText()

const isOpen = ref(false)
const query = ref('')
const entries = ref([])
const dataGroups = ref([])
const dataLoading = ref(false)
const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform || '')

const list = key => (te(key) ? tm(key).map(v => rt(v)) : [])
const synonymGroups = computed(() => parseGroups(list('globalSearch.synonyms')))
const verbs = computed(() => list('globalSearch.verbs').map(v => v.toLowerCase()))

const labelOf = e => {
  if (te(`globalSearch.entry.${e.key}`)) return t(`globalSearch.entry.${e.key}`)
  if (e.kind === 'action' && te(`actions.${e.key}`)) return t(`actions.${e.key}`)
  if (te(`nav.company.${e.key}`)) return t(`nav.company.${e.key}`)

  return null // an entry without a label is not offered (never a technical key)
}

const labelled = raw => raw.map(e => ({
  ...e,
  label: labelOf(e),
  keywords: te(`globalSearch.keywords.${e.key.replaceAll('.', '_')}`) ? t(`globalSearch.keywords.${e.key.replaceAll('.', '_')}`) : '', // action keys contain dots
  module: e.module ? moduleName(e.module, '') : '',
})).filter(e => e.label)

// Rights are re-read at every opening (a permission removed during the session is no longer offered).
const loadEntries = async () => {
  try {
    const r = await $api('/company/search/entries')

    entries.value = labelled(r?.entries || [])
  }
  catch { entries.value = [] }
}

watch(isOpen, v => {
  if (v) loadEntries()
  else { query.value = ''; dataGroups.value = [] }
})
watch(() => auth.currentCompanyId, () => { entries.value = []; dataGroups.value = [] })

let timer = null
let controller = null
watch(query, q => {
  clearTimeout(timer)
  controller?.abort()
  dataGroups.value = []
  const term = (q || '').trim()
  if (term.length < 2) { dataLoading.value = false

    return }
  dataLoading.value = true
  timer = setTimeout(async () => {
    controller = new AbortController()
    try {
      const r = await $api('/company/search', { query: { q: term }, signal: controller.signal })

      dataGroups.value = r?.groups || []
    }
    catch { /* aborted or refused : nothing shown, nothing revealed */ }
    finally { dataLoading.value = false }
  }, 220)
})

const item = (e, extra = {}) => ({ key: e.key, title: e.label, icon: e.icon, to: e.to, kind: e.kind, subtitle: e.module && e.module !== e.label ? e.module : null, ...extra })

const results = computed(() => {
  const q = (query.value || '').trim()
  if (!q) return []
  const ranked = rankEntries(entries.value, q, synonymGroups.value, verbs.value)
  const actions = ranked.filter(e => e.kind === 'action').slice(0, 4)
  const pages = ranked.filter(e => e.kind !== 'action').slice(0, 6)
  const nav = [
    { key: 'actions', top: actions[0]?.score || 0, children: actions.map(e => item(e)) },
    { key: 'pages', top: pages[0]?.score || 0, children: pages.map(e => item(e)) },
  ].filter(g => g.children.length).sort((a, b) => b.top - a.top)
  const data = dataGroups.value.map(g => ({
    key: g.key,
    children: g.rows.map(r => ({ key: `${g.key}:${r.id}`, title: r.title, subtitle: r.subtitle, icon: r.icon, to: r.to, kind: 'data' })),
  }))
  const out = [...nav, ...data].map(g => ({ ...g, title: t(`globalSearch.group.${g.key}`) }))
  if (dataLoading.value) out.push({ key: 'loading', title: '', children: [] })

  return out
})

// Suggestions (empty field) : quick actions, then the first pages of the menu.
const suggestions = computed(() => [
  { key: 'actions', title: t('globalSearch.group.actions'), items: entries.value.filter(e => e.kind === 'action').slice(0, 6) },
  { key: 'pages', title: t('globalSearch.goTo'), items: entries.value.filter(e => e.kind !== 'action' && e.group !== 'personal').slice(0, 6) },
].filter(g => g.items.length))

const go = target => {
  // A target the router does not know is never followed (no theoretical URL) ; the page re-checks its own rights.
  if (!target?.name || !router.hasRoute(target.name)) return
  router.push(target)
  isOpen.value = false
}

// Enter in the field opens the FIRST result (the preset only moves the focus with the arrows).
const firstResult = computed(() => results.value.find(g => g.children?.length)?.children[0] || null)
useEventListener(document, 'keydown', e => {
  if (!isOpen.value || e.key !== 'Enter' || e.isComposing) return
  if (!e.target?.closest?.('.app-bar-search-input')) return
  e.preventDefault()
  if (firstResult.value) go(firstResult.value.to)
})

const LazyAppBarSearch = defineAsyncComponent(() => import('@core/components/AppBarSearch.vue'))
</script>

<template>
  <!-- R2.2 LEEZR ONE : one real button, a search field's shape (icon, invitation, shortcut) ; an icon on a phone -->
  <button
    type="button"
    class="lz-search-trigger"
    v-bind="$attrs"
    :aria-label="t('globalSearch.open')"
    aria-haspopup="dialog"
    data-test="global-search-trigger"
    @click="isOpen = true"
  >
    <VIcon
      icon="tabler-search"
      size="20"
      aria-hidden="true"
    />
    <span class="lz-search-trigger__text">{{ t('globalSearch.companyPlaceholder') }}</span>
    <kbd
      class="lz-search-trigger__kbd"
      aria-hidden="true"
    >{{ isMac ? '⌘ K' : 'Ctrl K' }}</kbd>
  </button>

  <LazyAppBarSearch
    v-model:is-dialog-visible="isOpen"
    :search-results="results"
    :is-loading="false"
    @search="query = $event"
  >
    <template #suggestions>
      <VCardText
        class="app-bar-search-suggestions pa-6 pa-sm-8"
        data-test="global-search-suggestions"
      >
        <VRow v-if="suggestions.length">
          <VCol
            v-for="group in suggestions"
            :key="group.key"
            cols="12"
            sm="6"
          >
            <p class="custom-letter-spacing text-disabled text-uppercase py-2 px-4 mb-0 text-caption">
              {{ group.title }}
            </p>
            <VList class="card-list">
              <VListItem
                v-for="e in group.items"
                :key="e.key"
                class="app-bar-search-suggestion mx-2 mt-1"
                :prepend-icon="e.icon"
                :title="e.label"
                @click="go(e.to)"
              />
            </VList>
          </VCol>
        </VRow>
        <div
          v-else
          class="text-center text-disabled pa-6"
        >
          {{ t('globalSearch.hint') }}
        </div>
      </VCardText>
    </template>

    <template #searchResult="{ item: group }">
      <div
        v-if="group.key === 'loading'"
        class="px-4 py-3"
        data-test="global-search-loading"
      >
        <VProgressLinear
          indeterminate
          color="primary"
          height="2"
        />
      </div>
      <template v-else>
        <VListSubheader class="text-disabled custom-letter-spacing font-weight-regular ps-4">
          {{ group.title }}
        </VListSubheader>
        <VListItem
          v-for="r in group.children"
          :key="r.key"
          link
          :data-test="`global-search-result-${r.key}`"
          @click="go(r.to)"
        >
          <template #prepend>
            <VIcon
              size="20"
              :icon="r.icon || 'tabler-point'"
              class="me-n1"
            />
          </template>
          <VListItemTitle>{{ r.title }}</VListItemTitle>
          <VListItemSubtitle v-if="r.subtitle">
            {{ r.subtitle }}
          </VListItemSubtitle>
          <template #append>
            <VChip
              v-if="r.kind === 'action'"
              size="x-small"
              label
              color="primary"
              variant="tonal"
              class="me-2"
            >
              {{ t('globalSearch.actionChip') }}
            </VChip>
            <VIcon
              size="18"
              icon="tabler-corner-down-left"
              class="enter-icon flip-in-rtl"
            />
          </template>
        </VListItem>
      </template>
    </template>

    <template #noData>
      <VCardText class="h-100">
        <div
          class="app-bar-search-suggestions d-flex flex-column align-center justify-center text-high-emphasis pa-8"
          data-test="global-search-empty"
        >
          <VIcon
            size="48"
            icon="tabler-search-off"
          />
          <div class="text-h6 mt-3 text-center">
            {{ t('globalSearch.noResultsFor', { q: query }) }}
          </div>
          <div class="text-body-2 text-disabled mt-1 text-center">
            {{ t('globalSearch.noResultsHint') }}
          </div>
          <div class="d-flex flex-wrap justify-center gap-2 mt-4">
            <VChip
              v-for="e in suggestions[0]?.items.slice(0, 3) || []"
              :key="e.key"
              :prepend-icon="e.icon"
              variant="outlined"
              @click="go(e.to)"
            >
              {{ e.label }}
            </VChip>
          </div>
        </div>
      </VCardText>
    </template>
  </LazyAppBarSearch>
</template>

<style lang="scss" scoped>
.meta-key {
  border: thin solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  font-size: 0.8125rem;
  line-height: 1.3125rem;
  padding-block: 0.125rem;
  padding-inline: 0.25rem;
}
</style>
