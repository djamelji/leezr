<script setup>
import { useRealtimeSubscription } from '@/core/realtime/useRealtimeSubscription'
import AppPageHeader from '@/components/app/AppPageHeader.vue'

// ADR-821 — fiche MÉTIER simple, trois sections routées (ADR-475) :
//   Métier (identité, vocabulaire, expérience facultative) · Modules (compatibles, au démarrage, recommandés —
//   dépendances ajoutées automatiquement, droits commerciaux affichés) · Configuration initiale (bibliothèque de
//   départ et publication ; versions, autres familles et diagnostics en options avancées).
// Le métier ne possède ni les dépendances (modules), ni les droits (plans), ni les réglages Workforce.
import { $platformApi } from '@/utils/platformApi'
import { useAppToast } from '@/composables/useAppToast'
import { useCatalogText } from '@/composables/useCatalogText'
import JobdomainPresetTab from '../_JobdomainPresetTab.vue'
import JobdomainAdvanced from '../_JobdomainAdvanced.vue'
import JobdomainCompanyFields from '../_JobdomainCompanyFields.vue'
import JobdomainConventions from '../_JobdomainConventions.vue'
import ConventionLegal from '../_ConventionLegal.vue'
import JobdomainClassifications from '../_JobdomainClassifications.vue'
import JobdomainConfigurator from '../_JobdomainConfigurator.vue'
import JobdomainExceptions from '../_JobdomainExceptions.vue'
import JobdomainRoles from '../_JobdomainRoles.vue'
import CatalogContractTemplates from '../../catalog/_CatalogContractTemplates.vue'
import JobdomainCompanyPreview from '../_JobdomainCompanyPreview.vue'
import JobdomainStudioOverview from '../_JobdomainStudioOverview.vue'
import JobdomainPopulation from '../_JobdomainPopulation.vue'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.jobdomains',
    anyPermission: ['manage_jobdomains', 'view_jobdomains', 'review_market_rules_legal'], // ADR-919 : the legal reviewer reads the trade's conventions
    navActiveLink: 'platform-catalog-tab',
  },
})

const { t, te, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const { toast } = useAppToast()
const { moduleName } = useCatalogText()

// ADR-919 — ONE trade configuration centre, seven sections : the trade and its countries · its modules and offers · its
// conventions (discovery, synchronisation, legal review in context) · fields and documents (shared models it links) ·
// functions and classifications · preset variants (convention, category, territory) · what a new company receives.
const ALL_SECTIONS = [
  { key: 'general', icon: 'tabler-briefcase' },
  { key: 'modules', icon: 'tabler-puzzle' },
  { key: 'references', icon: 'tabler-scale' }, // ADR-930 : manual references + full legal referential (the activities live in the configurator)
  { key: 'fields', icon: 'tabler-forms' },
  { key: 'functions', icon: 'tabler-hierarchy-2' },
  { key: 'presets', icon: 'tabler-stack-2' },
  { key: 'setup', icon: 'tabler-rocket' },
]

const auth = usePlatformAuthStore()
const canTrade = computed(() => ['manage_jobdomains', 'view_jobdomains'].some(p => auth.hasPermission(p)))
const canReadLegal = computed(() => ['view_markets', 'manage_markets', 'publish_market_rules', 'review_market_rules_legal'].some(p => auth.hasPermission(p)))

// MF-4 — the trade STUDIO : one rail (Leezr section template) — the overview (progress computed from the backend,
// what a company receives, availability, sources), then the configuration in the order a trade is built. Every former
// address (sections ADR-919, spaces ADR-934, configurator ADR-930) lands in its section. A legal reviewer without a trade
// right : the contracts and the rules.
const STUDIO = [
  { key: 'overview', icon: 'tabler-layout-dashboard' },
  { key: 'identity', icon: 'tabler-briefcase' },
  { key: 'modules', icon: 'tabler-puzzle' },
  { key: 'population', icon: 'tabler-users' },
  { key: 'roles', icon: 'tabler-users-group' }, // MF-5 : job function, access and contracts of each role, in one section
  { key: 'file', icon: 'tabler-folder' },
  { key: 'rules', icon: 'tabler-scale' },
]

const SPACE_OF = { overview: 'overview', identity: 'identity', general: 'identity', setup: 'identity', publication: 'identity', experience: 'identity',
  modules: 'modules', population: 'population', activities: 'population', roles: 'roles', functions: 'roles', contracts: 'roles',
  rules: 'rules', references: 'rules', presets: 'rules', configuration: 'rules', automatic: 'rules', conventions: 'rules', exceptions: 'overview', file: 'file', fields: 'file' }

const SECTIONS_OF = { identity: ['general', 'setup'], modules: ['modules'], roles: [], rules: ['references', 'presets'], file: ['fields'] }
const SECTIONS = ALL_SECTIONS
const visibleSpaces = computed(() => canTrade.value ? STUDIO : STUDIO.filter(s => ['roles', 'rules'].includes(s.key)))

// Anciennes sections (ADR-820) → nouvelles
const readiness = ref(null)
const busy = ref(null)
const loadReadiness = async () => { readiness.value = await $platformApi(`/jobdomains/${id.value}/readiness`).catch(() => readiness.value) }

const prepare = async () => {
  busy.value = 'prepare'
  try {
    const r = await $platformApi(`/jobdomains/${id.value}/prepare`, { method: 'POST' })

    toast(t(r.status === 'succeeded' ? 'jobdomainAuto.prepared' : 'jobdomainAuto.preparedWithErrors'), r.status === 'succeeded' ? 'success' : 'warning')
    await Promise.all([loadReadiness(), load()])
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = null }
}

const watchNow = async () => {
  busy.value = 'watch'
  try {
    const r = await $platformApi('/conventions/watch', { method: 'POST' })

    toast(t(`jobdomainAuto.run.${r.status}`), r.status === 'succeeded' ? 'success' : 'error')
    await loadReadiness()
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = null }
}

const go = tab => router.push({ name: 'platform-jobdomains-id-tab', params: { id: route.params.id, tab: SPACE_OF[tab] || 'overview' } })

// families of the starting configuration, each in the section of its subject (ADR-919)
const FAMILIES = { fields: ['catalog', 'requirements'], functions: ['rbac'], presets: ['planning'] } // ADR-934 : the organization (functions) is edited in « Fonctions métier »
const FAMILY_ICON = { catalog: 'tabler-books', requirements: 'tabler-checklist', rbac: 'tabler-shield-lock', organization: 'tabler-sitemap', planning: 'tabler-calendar-time' }


const TERMS = ['employee', 'position', 'team', 'site']

const id = computed(() => Number(route.params.id))
const space = computed(() => (canTrade.value ? (SPACE_OF[route.params.tab] || 'overview') : (['contracts', 'roles', 'functions'].includes(route.params.tab) ? 'roles' : 'rules')))
const section = space // the page title
const shows = key => (SECTIONS_OF[space.value] || []).includes(key) && (canTrade.value || key === 'references') // a legal reviewer : the legal referential only
const exceptionsOpen = ref(route.params.tab === 'exceptions')
// MF-5 — the access editor (opened from a role's sheet), the roles list key (reloaded when the library changes) and the
// library's usage (roles served, other trades) computed by the server
const accessOpen = ref(false)
const rolesKey = ref(0)
const libraryUsage = ref({})
const loadLibrary = async () => {
  const [lib, roles] = await Promise.all([
    $platformApi(`/jobdomains/${id.value}/contract-library`).catch(() => ({ templates: [] })),
    canTrade.value ? $platformApi(`/jobdomains/${id.value}/roles`).catch(() => ({ roles: [] })) : Promise.resolve({ roles: [] }),
  ])
  const usage = {}
  for (const tpl of lib.templates || [])
    usage[tpl.id] = { other_trades: tpl.other_trades, roles: (roles.roles || []).filter(r => r.contracts.some(c => c.id === tpl.id)).map(r => r.label) }
  libraryUsage.value = usage
}
watch(() => [space.value, id.value], ([s]) => { if (s === 'roles') loadLibrary() }, { immediate: true })
watch(accessOpen, (v, was) => { if (was && !v) rolesKey.value++ })
useRealtimeSubscription('jobdomain.updated', e => { if (space.value === 'roles' && (!e?.payload?.jobdomain_id || Number(e.payload.jobdomain_id) === Number(id.value))) { loadLibrary(); loadStudio() } })
const previewOpen = ref(false)

// a former address is replaced by its space (one address per space)
if (route.params.tab !== space.value)
  router.replace({ name: 'platform-jobdomains-id-tab', params: { id: route.params.id, tab: space.value }, query: route.query, hash: route.hash }) // ADR-949 : ?convention= kept

const profile = ref(null)

watchEffect(() => { if (profile.value) document.title = `${profile.value.identity.label} · ${t(`jdStudio.section.${space.value}`)} · ${t('l7.catalog.family')} · Leezr` }) // ADR-861 ; ADR-862 : after `profile` (read before its declaration, the watcher died in the TDZ)

const meta = ref(null)
const orgFamilies = ref([])
const loading = ref(true)
const saving = ref(false)
const identity = ref({})
const experience = ref({ group_order: [], entry_points: [] })
const refs = ref([])
const orgFamily = ref(null)

// ── Composition des modules (ADR-821) ──
const composition = ref({ modules: [], plans: [] })
const compatible = ref([])
const start = ref([])
const recommended = ref([])

const loadComposition = async () => {
  composition.value = await $platformApi(`/jobdomains/${id.value}/composition`)

  const rows = composition.value.modules

  compatible.value = rows.filter(m => m.compatible).map(m => m.key)
  start.value = rows.filter(m => m.start && !m.start_dependency_of.length).map(m => m.key)
  recommended.value = rows.filter(m => m.recommended).map(m => m.key)
}

// ADR-919 — a page never stays blank : a failed load says so, with the server's reason, and can be retried
const loadError = ref(null)
const conv = ref(null) // the trade's conventions (discovered + used by its companies) : read by several sections
const relevantIds = computed(() => conv.value?.relevant_ids || [])

// ADR-949 — cross links to the existing regulatory screens (ADR-919 : no autonomous referential page) : the dated legal
// rules of each market this trade works in, shown with the Markets reading rights only ; ?convention= opens that agreement.
const canReadMarketRules = computed(() => ['manage_markets', 'view_markets', 'publish_market_rules'].some(p => auth.hasPermission(p)))
const tradeMarkets = computed(() => Object.keys(conv.value?.markets || {}))
const conventionFocus = computed(() => (route.query.convention ? { conventionId: Number(route.query.convention) } : null))

const relevantConventions = computed(() => {
  const named = Object.values(conv.value?.markets || {}).flat()

  return relevantIds.value.map(i => ({ value: i, title: named.find(c => c.id === i)?.name || `#${i}` }))
})

const load = async () => {
  loading.value = true
  loadError.value = null
  loadReadiness()
  try {
    conv.value = await $platformApi(`/jobdomains/${id.value}/conventions`).catch(() => null)
    if (!canTrade.value) {
      // legal reviewer : the trade's name comes with its conventions
      if (!conv.value) throw new Error(t('jobdomainProfile.loadFailed'))
      profile.value = { identity: { label: conv.value.jobdomain.label, key: conv.value.jobdomain.key, is_active: true }, compatibility: null, markets: [], conventions: [], workspace: {} }

      return
    }

    const [p, m, orgs] = await Promise.all([
      $platformApi(`/jobdomains/${id.value}/profile`),
      meta.value ? Promise.resolve(meta.value) : $platformApi('/presets/meta'),
      $platformApi('/organization-presets?per_page=100&status=published').catch(() => ({ data: [] })),
      loadComposition(),
    ])

    profile.value = p
    meta.value = m
    orgFamilies.value = (orgs.data || []).filter(o => !o.jobdomain_key || o.jobdomain_key === p.identity.key)
    identity.value = { ...p.identity, terminology: { ...(p.identity.terminology || {}) } }
    experience.value = { group_order: [...(p.identity.experience?.group_order || [])], entry_points: [...(p.identity.experience?.entry_points || [])] }
    refs.value = [...(p.identity.convention_refs || [])]
    orgFamily.value = p.workspace.organization.published?.family_key || null
  }
  catch (e) { loadError.value = e?.data?.message || e?.message || t('jobdomainProfile.loadFailed') }
  finally { loading.value = false }
}

onMounted(load)

// ── Studio (MF-4) : the progress is computed by the server (same as the catalogue card) ; the overview words it ──
const studio = ref({ progress: null, preview: null })

const loadStudio = async () => {
  if (!canTrade.value) return

  const [progress, preview] = await Promise.all([
    $platformApi(`/jobdomains/${id.value}/studio`).catch(() => null),
    $platformApi(`/jobdomains/${id.value}/start-preview`, { query: { market_key: 'FR' } }).catch(() => null),
  ])

  studio.value = { progress, preview }
}

onMounted(loadStudio)
watch(() => route.params.tab, (n, o) => { if (n === 'overview' && o && o !== 'overview') { loadStudio(); loadReadiness() } })

const DETAIL = {
  identity: c => (c.missing.length ? t('jdStudio.detail.identityMissing', { fields: c.missing.map(k => t(`jdStudio.field.${k}`)).join(', ') }) : t('jdStudio.detail.identityDone', { sector: c.sector })),
  modules: c => t('jdStudio.detail.modules', { start: c.start, compatible: c.compatible }),
  population: c => (c.dimensions || c.acts || c.activities ? t('jdStudio.detail.population', { d: c.dimensions, a: c.acts, x: c.activities }) : t('jdStudio.detail.populationNone')),
  roles: (c, s) => (!c.jobs ? t('jdStudio.detail.rolesNone', { a: c.administrative }) : t(s === 'draft' ? 'jdStudio.detail.rolesDraft' : 'jdStudio.detail.roles', { p: c.professional, a: c.administrative, c: c.contracts, j: c.jobs, x: c.to_complete })),
  file: (c, s) => (c.version ? t(s === 'draft' ? 'jdStudio.detail.fileDraft' : 'jdStudio.detail.file', { v: c.version }) : t('jdStudio.detail.fileNone')),
  rules: c => (!c.conventions ? t('jdStudio.detail.rulesNone') : t(c.to_review ? 'jdStudio.detail.rulesReview' : 'jdStudio.detail.rules', { n: c.conventions, r: c.to_review })),
}

const steps = computed(() => (studio.value.progress?.steps || []).map(s => ({ ...s, detail: DETAIL[s.key]?.(s.counts, s.state) || '' })))

const stepState = key => steps.value.find(s => s.key === key)?.state

const errorText = e => e?.data?.message || Object.values(e?.data?.errors || {})[0]?.[0] || t('jobdomainProfile.error')

const run = async (fn, ok) => {
  saving.value = true
  try {
    const res = await fn()

    toast(typeof ok === 'function' ? ok(res) : ok, 'success')
    await load()
  }
  catch (e) { toast(errorText(e), 'error') }
  finally { saving.value = false }
}

const put = body => $platformApi(`/jobdomains/${id.value}`, { method: 'PUT', body })

// ── Métier ──
const saveGeneral = () => run(() => put({
  label: identity.value.label, description: identity.value.description || null, sector: identity.value.sector || null,
  terminology: Object.fromEntries(Object.entries(identity.value.terminology).filter(([, v]) => v)),
  convention_refs: refs.value.filter(r => r.market_key && r.convention_collective_id),
}), t('jobdomainProfile.saved'))

const saveRefs = () => run(() => put({ convention_refs: refs.value.filter(r => r.market_key && r.convention_collective_id) }), t('jobdomainProfile.saved'))
const saveExperience = () => run(() => put({ experience: { group_order: experience.value.group_order, entry_points: experience.value.entry_points.slice(0, 6) } }), t('jobdomainProfile.saved'))

const when = iso => (iso ? new Date(iso).toLocaleString(locale.value, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—')

const conventionsFor = market => (profile.value?.conventions || []).filter(c => c.market_key === market)
  .map(c => ({ value: c.id, title: `${c.name} (IDCC ${c.idcc})${c.verified ? '' : ` — ${t('jobdomainTabs.unverified')}`}` }))

const activeMarkets = computed(() => (profile.value?.markets || []).filter(m => m.is_active))

const groupTitle = g => {
  const key = (profile.value?.nav_catalog || []).find(x => x.key === g)?.title_key
  if (g === 'main') return t('jobdomainExperience.mainGroup')

  return key && te(key) ? t(key) : (te(`nav.groups.${g}`) ? t(`nav.groups.${g}`) : g)
}

const itemTitle = i => (te(`nav.company.${i.key}`) ? t(`nav.company.${i.key}`) : i.title)
const groupItems = computed(() => (profile.value?.nav_catalog || []).map(g => ({ value: g.key, title: groupTitle(g.key) })))
const entryItems = computed(() => (profile.value?.nav_catalog || []).flatMap(g => g.items.map(i => ({ value: i.key, title: itemTitle(i), subtitle: groupTitle(g.key) }))))

// ── Modules : résolution locale des dépendances (déclarées par les modules, renvoyées par le serveur) ──
const byKey = computed(() => Object.fromEntries(composition.value.modules.map(m => [m.key, m])))

const closure = list => {
  const out = {}
  for (const k of list) for (const d of byKey.value[k]?.requires || []) if (!list.includes(d)) (out[d] ||= []).push(k)

  return out
}

const startDeps = computed(() => closure(start.value))
const recommendedDeps = computed(() => closure(recommended.value.filter(k => !start.value.includes(k) && !startDeps.value[k])))
const isStart = k => start.value.includes(k) || !!startDeps.value[k]
const isRecommended = k => !isStart(k) && (recommended.value.includes(k) || !!recommendedDeps.value[k])
const isCompatible = k => compatible.value.includes(k) || isStart(k) || isRecommended(k)

const toggle = (list, k, on) => {
  const i = list.indexOf(k)
  if (on && i < 0) list.push(k)
  if (!on && i >= 0) list.splice(i, 1)
}

const names = keys => keys.map(k => moduleName(k, byKey.value[k]?.name || k)).join(', ')
const COMMERCIAL_TONE = { included: 'success', with_dependency: 'info', option: 'warning', not_included: 'secondary', not_on_sale: 'secondary' }
const startNotIncluded = computed(() => composition.value.modules.filter(m => isStart(m.key) && Object.values(m.commercial).some(s => s !== 'included')))

const MODULE_HEADERS = computed(() => [
  { title: t('jobdomainExperience.module'), key: 'name' },
  { title: t('jobdomainSimple.compatible'), key: 'compatible', width: 120, sortable: false },
  { title: t('jobdomainSimple.start'), key: 'start', width: 230, sortable: false },
  { title: t('jobdomainExperience.recommendedCol'), key: 'recommended', width: 130, sortable: false },
  { title: t('jobdomainSimple.offer'), key: 'commercial', width: 240, sortable: false },
])

const moduleSearch = ref('')
const moduleRows = computed(() => composition.value.modules.map(m => ({ ...m, name: moduleName(m.key, m.name) })))

const saveModules = () => run(() => $platformApi(`/jobdomains/${id.value}/composition`, { method: 'PUT', body: {
  compatible: composition.value.modules.filter(m => isCompatible(m.key)).map(m => m.key),
  start: start.value, recommended: recommended.value.filter(k => !isStart(k)),
} }), res => {
  const added = Object.entries(res.added || {})
  if (!added.length) return t('jobdomainProfile.saved')

  return added.map(([dep, by]) => t('jobdomainSimple.addedDependency', { modules: names(by), dependency: names([dep]) })).join(' ')
})

// ── Configuration initiale ──
const familyState = kind => profile.value?.workspace?.[kind]

const familyStatus = kind => {
  const s = familyState(kind)
  if (s?.draft) return { tone: 'warning', text: t('jobdomainExperience.draft') }
  if (s?.published) return { tone: 'success', text: t('jobdomainExperience.publishedV', { v: s.published.version }) }

  return { tone: 'secondary', text: t('jobdomainExperience.none') }
}

const linkFamily = (kind, familyKey) => run(() => {
  const links = profile.value.recommendations.filter(r => !(r.kind === kind && !r.market_key))
    .map(r => ({ kind: r.kind, family_key: r.family_key, market_key: r.market_key, pinned_version: r.pinned_version }))

  if (familyKey) links.push({ kind, family_key: familyKey })

  return $platformApi(`/jobdomains/${profile.value.identity.key}/preset-recommendations`, { method: 'PUT', body: { links } })
}, t('jobdomainProfile.saved'))

const saveOrganization = () => linkFamily('organization', orgFamily.value)
const orgStructure = computed(() => profile.value?.workspace.organization.published?.content?.structure || null)
const toggleFlag = (key, v) => run(() => put({ [key]: !!v }), t('jobdomainProfile.saved'))
const advanced = ref(null)
</script>

<template>
  <div
    v-if="loading && !profile"
    class="d-flex justify-center pa-12"
  >
    <VProgressCircular indeterminate />
  </div>

  <div
    v-else-if="loadError"
    data-test="jd-load-error"
  >
    <AppPageHeader
      :back="{ to: { name: 'platform-catalog-tab', params: { tab: 'jobdomains' } }, label: t('l7.catalog.family') }"
      :eyebrow="t('l7.jobdomain.eyebrow')"
      :title="t('jobdomainProfile.loadFailedTitle')"
    />
    <VAlert
      type="error"
      variant="tonal"
    >
      {{ t('jobdomainProfile.loadFailedHint') }}
      <div class="text-caption mt-1">
        {{ loadError }}
      </div>
      <template #append>
        <VBtn
          size="small"
          variant="tonal"
          data-test="jd-retry"
          @click="load"
        >
          {{ t('jobdomainProfile.retry') }}
        </VBtn>
      </template>
    </VAlert>
  </div>

  <div
    v-else-if="profile"
    data-test="jd-page"
  >
    <AppPageHeader
      :back="{ to: { name: 'platform-catalog-tab', params: { tab: 'jobdomains' } }, label: t('l7.catalog.family') }"
      :eyebrow="t('l7.jobdomain.eyebrow')"
      :title="profile.identity.label"
      :description="profile.compatibility ? t('jobdomainProfile.companies', { n: profile.compatibility.companies }) : t('jobdomainProfile.legalContext')"
      data-test="jd-header"
    >
      <template #meta>
        <VChip
          :color="profile.identity.is_active ? 'success' : 'secondary'"
          variant="tonal"
          size="small"
          label
        >
          {{ profile.identity.is_active ? t('jobdomainProfile.active') : t('jobdomainProfile.inactive') }}
        </VChip>
        <VChip
          v-if="profile.identity.signup_available"
          color="primary"
          variant="tonal"
          size="small"
          label
        >
          {{ t('jobdomainExperience.openToSignup') }}
        </VChip>
      </template>
    </AppPageHeader>
    <!--
      MF-4 — the trade studio : the Leezr section rail (below 960px a horizontal strip), each section marked with its
      state computed from the backend ; the overview says what is missing and opens where it is done.
    -->
    <div class="lz-section-layout">
      <nav
        class="lz-section-rail"
        :aria-label="t('jdStudio.rail')"
        data-test="jd-spaces"
      >
        <div class="lz-section-rail__group">
          <RouterLink
            v-for="s in visibleSpaces"
            :key="s.key"
            :to="{ name: 'platform-jobdomains-id-tab', params: { id: route.params.id, tab: s.key } }"
            class="lz-section-rail__item"
            :class="{ 'lz-section-rail__item--active': s.key === space }"
            :aria-current="s.key === space ? 'page' : undefined"
            :data-test="`jd-space-${s.key}`"
          >
            <VIcon
              :icon="s.icon"
              size="18"
            />
            <span class="flex-grow-1">{{ t(`jdStudio.section.${s.key}`) }}</span>
            <VIcon
              v-if="stepState(s.key) === 'done' || stepState(s.key) === 'optional'"
              icon="tabler-circle-check-filled"
              color="success"
              size="16"
              :aria-label="t('jdStudio.state.done')"
            />
            <VIcon
              v-else-if="stepState(s.key)"
              icon="tabler-point-filled"
              :color="stepState(s.key) === 'todo' ? 'secondary' : 'warning'"
              size="16"
              :aria-label="t(`jdStudio.state.${stepState(s.key)}`)"
            />
          </RouterLink>
        </div>
        <button
          v-if="canTrade"
          type="button"
          class="lz-section-rail__item lz-section-rail__item--link"
          data-test="jd-open-preview"
          @click="previewOpen = true"
        >
          <VIcon
            icon="tabler-eye"
            size="16"
          />
          {{ t('jdSpace.preview') }}
        </button>
      </nav>

      <div class="lz-section-layout__content">
        <div class="mb-5">
          <h2 class="text-h5 mb-1">
            {{ t(`jdStudio.section.${space}`) }}
          </h2>
          <p class="text-body-2 text-medium-emphasis mb-0">
            {{ t(`jdStudio.intro.${space}`) }}
          </p>
        </div>

        <JobdomainStudioOverview
          v-if="space === 'overview'"
          :profile="profile"
          :readiness="readiness"
          :steps="steps"
          :progress="studio.progress"
          :preview="studio.preview"
          :can-manage="auth.hasPermission('manage_jobdomains')"
          @go="go"
          @preview="previewOpen = true"
          @exceptions="exceptionsOpen = true"
        />

        <JobdomainPopulation
          v-if="space === 'population'"
          :jobdomain-id="id"
          :can-manage="auth.hasPermission('manage_jobdomains')"
          @changed="loadStudio"
        />

        <!-- ── MF-5 Rôles du métier : one list, one sheet per role ; then the trade's contract library (its models and the
             common ones it uses — the only place they are managed) ── -->
        <template v-if="space === 'roles'">
          <JobdomainRoles
            v-if="canTrade"
            :key="`roles-${rolesKey}`"
            :jobdomain-id="id"
            :can-manage="auth.hasPermission('manage_jobdomains')"
            :can-review="auth.hasPermission('review_market_rules_legal')"
            @edit-access="accessOpen = true"
            @go="go"
            @changed="loadStudio(); loadLibrary()"
          />
          <div
            class="mt-8"
            data-test="jd-contract-library"
          >
            <h3 class="text-h5 mb-1">
              {{ t('jdRoles.library.title') }}
            </h3>
            <p class="text-body-2 text-medium-emphasis">
              {{ t('jdRoles.library.intro') }}
            </p>
            <CatalogContractTemplates
              v-if="profile"
              :jobdomain-key="profile.identity.key"
              :usage="libraryUsage"
              @changed="rolesKey++"
            />
          </div>
          <JobdomainClassifications
            v-if="canTrade"
            :ids="relevantIds"
            class="mt-8"
          />
        </template>

        <!-- ── Règles de travail : the trade's activities, its convention, the configuration computed ── -->
        <template v-if="space === 'rules'">
          <div
            v-if="readiness && auth.hasPermission('manage_jobdomains')"
            class="d-flex flex-wrap gap-2 mb-4"
          >
            <VBtn
              size="small"
              variant="tonal"
              :loading="busy === 'prepare'"
              data-test="jd-prepare"
              @click="prepare"
            >
              {{ t('jobdomainAuto.prepare') }}
            </VBtn>
            <VBtn
              size="small"
              variant="tonal"
              :disabled="!readiness.automation?.enabled"
              :loading="busy === 'watch'"
              data-test="jd-watch"
              @click="watchNow"
            >
              {{ t('jobdomainAuto.watchNow') }}
            </VBtn>
          </div>
          <JobdomainConfigurator
            :jobdomain-id="id"
            :can-manage="auth.hasPermission('manage_jobdomains')"
            :can-review="auth.hasPermission('review_market_rules_legal')"
            :can-structure="canTrade"
            :conventions="(canTrade ? (profile?.conventions || []).filter(c => c.market_key === 'FR') : (conv?.conventions || [])).map(c => ({ id: c.id, idcc: c.idcc, name: c.name || c.short_name }))"
          />
        </template>

        <!-- exceptions : what needs a person, on demand -->
        <VDialog
          v-model="exceptionsOpen"
          max-width="860"
          scrollable
        >
          <VCard
            :title="t('jobdomainAuto.view.exceptions')"
            data-test="jd-exceptions-dialog"
          >
            <template #append>
              <IconBtn
                :aria-label="t('common.close')"
                @click="exceptionsOpen = false"
              >
                <VIcon icon="tabler-x" />
              </IconBtn>
            </template>
            <VCardText>
              <JobdomainExceptions
                v-if="readiness"
                :data="readiness"
                :jobdomain-id="id"
                @go="tab => { exceptionsOpen = false; go(tab) }"
              />
            </VCardText>
          </VCard>
        </VDialog>

        <!-- « Aperçu Company » : what a company created now receives, each item leading to its space -->
        <VNavigationDrawer
          v-model="previewOpen"
          temporary
          location="end"
          :width="640"
          data-test="jd-preview-drawer"
        >
          <JobdomainCompanyPreview
            v-if="previewOpen"
            :jobdomain-id="id"
            @go="tab => { previewOpen = false; go(tab) }"
            @close="previewOpen = false"
          />
        </VNavigationDrawer>

        <!-- ADR-934.1 : the modules first — the purpose of this space ; the trade's identity after -->
        <template v-if="shows('modules')">
          <VCard
            class="mb-6"
            data-test="jd-modules"
          >
            <VCardItem>
              <VCardTitle>{{ t('jobdomainExperience.modulesTitle') }}</VCardTitle>
              <template #append>
                <AppTextField
                  v-model="moduleSearch"
                  prepend-inner-icon="tabler-search"
                  :placeholder="t('jobdomainExperience.search')"
                  style="inline-size: 220px"
                />
              </template>
            </VCardItem>
            <VCardText class="text-body-2 text-medium-emphasis pb-2">
              {{ t('jobdomainSimple.modulesHint') }}
            </VCardText>
            <VCardText
              v-if="startNotIncluded.length"
              class="pt-0"
            >
              <VAlert
                type="info"
                variant="tonal"
                density="compact"
                data-test="jd-start-commercial"
              >
                {{ t('jobdomainSimple.startNotIncluded', { list: names(startNotIncluded.map(m => m.key)) }) }}
              </VAlert>
            </VCardText>
            <VDataTable
              :headers="MODULE_HEADERS"
              :items="moduleRows"
              :search="moduleSearch"
              :items-per-page="-1"
              hide-default-footer
              class="text-no-wrap"
              data-test="jd-modules-table"
            >
              <template #item.name="{ item }">
                <RouterLink
                  :to="`/platform/modules/${item.key}`"
                  class="font-weight-medium"
                >
                  {{ item.name }}
                </RouterLink>
                <div
                  v-if="item.requires.length"
                  class="text-caption text-medium-emphasis"
                >
                  {{ t('jobdomainSimple.needs', { list: names(item.requires) }) }}
                </div>
              </template>
              <template #item.compatible="{ item }">
                <VCheckbox
                  v-platform-can:disable="'manage_jobdomains'"
                  :model-value="isCompatible(item.key)"
                  :disabled="isStart(item.key) || isRecommended(item.key)"
                  hide-details
                  :data-test="`jd-compatible-${item.key}`"
                  @update:model-value="v => toggle(compatible, item.key, v)"
                />
              </template>
              <template #item.start="{ item }">
                <div class="d-flex align-center gap-2">
                  <VCheckbox
                    v-platform-can:disable="'manage_jobdomains'"
                    :model-value="isStart(item.key)"
                    :disabled="!!startDeps[item.key]"
                    hide-details
                    :data-test="`jd-include-${item.key}`"
                    @update:model-value="v => { toggle(start, item.key, v); if (v) toggle(recommended, item.key, false) }"
                  />
                  <VChip
                    v-if="startDeps[item.key]"
                    size="x-small"
                    color="info"
                    variant="tonal"
                    label
                    class="text-wrap h-auto py-1"
                    style="max-inline-size: 170px;"
                    :data-test="`jd-dependency-${item.key}`"
                  >
                    {{ t('jobdomainSimple.requiredBy', { list: names(startDeps[item.key]) }) }}
                  </VChip>
                </div>
              </template>
              <template #item.recommended="{ item }">
                <VCheckbox
                  v-platform-can:disable="'manage_jobdomains'"
                  :model-value="isRecommended(item.key)"
                  :disabled="isStart(item.key) || !!recommendedDeps[item.key]"
                  hide-details
                  :data-test="`jd-recommend-${item.key}`"
                  @update:model-value="v => toggle(recommended, item.key, v)"
                />
              </template>
              <template #item.commercial="{ item }">
                <VChip
                  v-if="new Set(Object.values(item.commercial)).size === 1"
                  size="small"
                  label
                  variant="tonal"
                  :color="COMMERCIAL_TONE[Object.values(item.commercial)[0]]"
                >
                  {{ t(`jobdomainSimple.commercialAll.${Object.values(item.commercial)[0]}`) }}
                </VChip>
                <div
                  v-else
                  class="d-flex flex-wrap gap-1"
                >
                  <VChip
                    v-for="p in composition.plans"
                    :key="p"
                    size="x-small"
                    label
                    variant="tonal"
                    :color="COMMERCIAL_TONE[item.commercial[p]]"
                    :title="t(`jobdomainSimple.commercial.${item.commercial[p]}`)"
                  >
                    {{ p }} · {{ t(`jobdomainSimple.commercialShort.${item.commercial[p]}`) }}
                  </VChip>
                </div>
              </template>
            </VDataTable>
            <VCardActions class="justify-end">
              <VBtn
                v-platform-can="'manage_jobdomains'"
                color="primary"
                variant="elevated"
                :loading="saving"
                data-test="jd-save-modules"
                @click="saveModules"
              >
                {{ t('jobdomainProfile.save') }}
              </VBtn>
            </VCardActions>
          </VCard>
        </template>

        <!-- ── Métier ── -->
        <template v-if="shows('general')">
          <VCard data-test="jd-identity">
            <VCardItem>
              <VCardTitle>{{ t('jobdomainExperience.identityTitle') }}</VCardTitle>
              <VCardSubtitle class="text-wrap">
                {{ t('jobdomainExperience.identityHint') }}
              </VCardSubtitle>
            </VCardItem>
            <VCardText>
              <VRow>
                <VCol
                  cols="12"
                  md="6"
                >
                  <AppTextField
                    v-model="identity.label"
                    :label="t('jobdomainProfile.name')"
                  />
                </VCol>
                <VCol
                  cols="12"
                  md="6"
                >
                  <AppTextField
                    v-model="identity.sector"
                    :label="t('jobdomainProfile.sector')"
                    data-test="jd-sector"
                  />
                </VCol>
                <VCol cols="12">
                  <AppTextarea
                    v-model="identity.description"
                    rows="2"
                    :label="t('jobdomainProfile.description')"
                  />
                </VCol>
              </VRow>
              <div class="text-body-1 font-weight-medium mt-4 mb-1">
                {{ t('jobdomainExperience.vocabulary') }}
              </div>
              <p class="text-body-2 text-medium-emphasis">
                {{ t('jobdomainExperience.vocabularyHint') }}
              </p>
              <VRow>
                <VCol
                  v-for="term in TERMS"
                  :key="term"
                  cols="12"
                  sm="6"
                  md="3"
                >
                  <AppTextField
                    v-model="identity.terminology[term]"
                    :label="t(`jobdomainProfile.term.${term}`)"
                    :placeholder="t(`jobdomainProfile.termDefault.${term}`)"
                  />
                </VCol>
              </VRow>
            </VCardText>
            <VCardActions class="justify-end">
              <VBtn
                v-platform-can="'manage_jobdomains'"
                color="primary"
                variant="elevated"
                :loading="saving"
                data-test="jd-save-general"
                @click="saveGeneral"
              >
                {{ t('jobdomainProfile.save') }}
              </VBtn>
            </VCardActions>
          </VCard>

          <VExpansionPanels class="mt-6">
            <VExpansionPanel data-test="jd-experience">
              <VExpansionPanelTitle data-test="jd-experience-toggle">
                <div>
                  <div class="text-body-1 font-weight-medium">
                    {{ t('jobdomainSimple.experienceTitle') }}
                  </div>
                  <div class="text-body-2 text-medium-emphasis">
                    {{ t('jobdomainExperience.navHint') }}
                  </div>
                </div>
              </VExpansionPanelTitle>
              <VExpansionPanelText>
                <AppAutocomplete
                  v-model="experience.group_order"
                  :items="groupItems"
                  multiple
                  chips
                  closable-chips
                  :label="t('jobdomainExperience.groupOrder')"
                  :hint="t('jobdomainExperience.groupOrderHint')"
                  persistent-hint
                  class="mb-6"
                  data-test="jd-group-order"
                />
                <AppAutocomplete
                  v-model="experience.entry_points"
                  :items="entryItems"
                  item-props
                  multiple
                  chips
                  closable-chips
                  :counter="6"
                  :label="t('jobdomainExperience.entryPoints')"
                  :hint="t('jobdomainExperience.entryPointsHint')"
                  persistent-hint
                  data-test="jd-entry-points"
                />
                <div class="d-flex justify-end mt-4">
                  <VBtn
                    v-platform-can="'manage_jobdomains'"
                    color="primary"
                    :loading="saving"
                    data-test="jd-save-experience"
                    @click="saveExperience"
                  >
                    {{ t('jobdomainProfile.save') }}
                  </VBtn>
                </div>
              </VExpansionPanelText>
            </VExpansionPanel>
          </VExpansionPanels>
        </template>

        <!-- ── Métier : pays et territoires (parcours de création par pays) ── -->
        <template v-if="shows('general')">
          <VCard
            class="mt-6"
            data-test="jd-creation-path"
          >
            <VCardItem>
              <VCardTitle>{{ t('jobdomainExperience.creationTitle') }}</VCardTitle>
              <VCardSubtitle class="text-wrap">
                {{ t('jobdomainExperience.creationHint') }}
              </VCardSubtitle>
            </VCardItem>
            <VList density="compact">
              <VListItem
                v-for="c in profile.creation"
                :key="c.market_key"
                :title="profile.markets.find(m => m.key === c.market_key)?.name || c.market_key"
              >
                <template #append>
                  <VChip
                    size="small"
                    label
                    :color="c.path === 'versioned' ? 'success' : 'warning'"
                    variant="tonal"
                    :data-test="`jd-creation-${c.market_key}`"
                  >
                    {{ t(`jobdomainExperience.path.${c.path}`) }}
                  </VChip>
                </template>
              </VListItem>
            </VList>
            <VCardText
              v-if="profile.creation.some(c => c.path === 'historical')"
              class="text-body-2 text-medium-emphasis"
            >
              {{ t('jobdomainExperience.historicalHint') }}
            </VCardText>
          </VCard>
        </template>

        <!-- ── Modules ── -->
        <template v-if="shows('setup')">
          <VRow class="card-grid card-grid-md">
            <!-- ADR-930 : « what a new company receives » is the configurator itself (no second preview here) -->
            <VCol cols="12">
              <VCard
                class="mb-6"
                data-test="jd-publication"
              >
                <VCardItem>
                  <VCardTitle>{{ t('jobdomainExperience.publicationTitle') }}</VCardTitle>
                  <VCardSubtitle class="text-wrap">
                    {{ t('jobdomainExperience.publicationHint') }}
                  </VCardSubtitle>
                </VCardItem>
                <VList>
                  <VListItem :title="t('jobdomainExperience.activeLabel')">
                    <template #append>
                      <VSwitch
                        v-platform-can:disable="'manage_jobdomains'"
                        :model-value="!!profile.identity.is_active"
                        :disabled="saving"
                        hide-details
                        color="success"
                        data-test="jd-active"
                        @update:model-value="v => toggleFlag('is_active', v)"
                      />
                    </template>
                  </VListItem>
                  <VListItem :title="t('jobdomainProfile.signupAvailable')">
                    <template #append>
                      <VSwitch
                        v-platform-can:disable="'manage_jobdomains'"
                        :model-value="!!profile.identity.signup_available"
                        :disabled="saving || !profile.identity.is_active"
                        hide-details
                        color="success"
                        data-test="jd-signup-available"
                        @update:model-value="v => toggleFlag('signup_available', v)"
                      />
                    </template>
                  </VListItem>
                </VList>
              </VCard>
            </VCol>
          </VRow>
          <VExpansionPanels
            v-model="advanced"
            class="mt-6"
            data-test="jd-advanced"
          >
            <VExpansionPanel value="diagnostics">
              <VExpansionPanelTitle data-test="jd-advanced-diagnostics">
                <div>
                  <div class="text-body-1 font-weight-medium">
                    {{ t('jobdomainTabs.advanced') }}
                  </div>
                  <div class="text-body-2 text-medium-emphasis">
                    {{ t('jobdomainTabs.advancedHint') }}
                  </div>
                </div>
              </VExpansionPanelTitle>
              <VExpansionPanelText>
                <JobdomainAdvanced
                  :profile="profile"
                  :jobdomain-id="id"
                  @changed="load"
                />
              </VExpansionPanelText>
            </VExpansionPanel>
          </VExpansionPanels>
        </template>

        <!-- ── Conventions : découverte, synchronisation, référentiel juridique partagé (lecture / validation) ── -->
        <template v-if="shows('references')">
          <VCard
            v-if="canTrade"
            class="mb-6"
            data-test="jd-convention-refs"
          >
            <VCardItem
              :title="t('jobdomainTabs.conventionTitle')"
              :subtitle="t('jobdomainTabs.conventionHint')"
            />
            <VCardText>
              <div
                v-for="m in activeMarkets"
                :key="m.key"
                class="mb-3"
                :data-test="`jd-conventions-${m.key}`"
              >
                <div
                  v-for="(r, i) in refs.filter(x => x.market_key === m.key)"
                  :key="i"
                  class="d-flex gap-2 align-center mb-2"
                >
                  <AppSelect
                    v-model="r.convention_collective_id"
                    :items="conventionsFor(m.key)"
                    :label="`${t('jobdomainTabs.convention')} · ${m.name}`"
                    :no-data-text="t('jobdomainTabs.noConvention')"
                    class="flex-grow-1"
                  />
                  <IconBtn
                    v-platform-can="'manage_jobdomains'"
                    :aria-label="t('presetEditor.remove')"
                    @click="refs.splice(refs.indexOf(r), 1)"
                  >
                    <VIcon icon="tabler-x" />
                  </IconBtn>
                </div>
                <VBtn
                  v-platform-can="'manage_jobdomains'"
                  size="small"
                  variant="text"
                  prepend-icon="tabler-plus"
                  :disabled="!conventionsFor(m.key).length"
                  @click="refs.push({ market_key: m.key, convention_collective_id: null })"
                >
                  {{ conventionsFor(m.key).length ? `${t('jobdomainTabs.addConvention')} (${m.name})` : t('jobdomainTabs.noConventionMarket') }}
                </VBtn>
              </div>
              <p class="text-body-2 text-medium-emphasis mb-0">
                {{ t('jobdomainTabs.notWorkPolicy') }}
              </p>
            </VCardText>
            <VCardActions class="justify-end">
              <VBtn
                v-platform-can="'manage_jobdomains'"
                color="primary"
                variant="elevated"
                :loading="saving"
                data-test="jd-save-refs"
                @click="saveRefs"
              >
                {{ t('jobdomainProfile.save') }}
              </VBtn>
            </VCardActions>
          </VCard>
          <!-- ADR-930 : the activities (NAF) and their conventions live in the configurator (no duplicate here) -->
          <VCard
            v-if="canReadMarketRules && tradeMarkets.length"
            class="mb-6"
            data-test="jd-market-rules-links"
          >
            <VCardItem
              :title="t('regulatoryNav.title')"
              :subtitle="t('regulatoryNav.marketRulesHint')"
            />
            <VList class="pt-0">
              <VListItem
                v-for="m in tradeMarkets"
                :key="m"
                :to="{ name: 'platform-markets-key', params: { key: m }, query: { rule: '' } }"
                prepend-icon="tabler-world"
                append-icon="tabler-chevron-right"
                :title="t('regulatoryNav.marketRules', { market: m })"
                :data-test="`jd-market-rules-${m}`"
              />
            </VList>
          </VCard>
          <ConventionLegal
            v-if="canReadLegal"
            :ids="relevantIds"
            :focus="conventionFocus"
          />
        </template>

        <!-- ── Champs et documents : modèles partagés associés au métier ── -->
        <template v-if="shows('fields')">
          <JobdomainCompanyFields
            :jobdomain-id="id"
            class="mb-6"
          />
          <VCard
            v-for="k in FAMILIES.fields"
            :key="k"
            class="mb-6"
            :data-test="`jd-family-card-${k}`"
          >
            <VCardItem>
              <template #prepend>
                <VAvatar
                  :icon="FAMILY_ICON[k]"
                  color="primary"
                  variant="tonal"
                  rounded
                />
              </template>
              <VCardTitle>{{ t(`jobdomainExperience.family.${k}`) }}</VCardTitle>
              <VCardSubtitle class="text-wrap">
                {{ t(`jobdomainExperience.familyDetail.${k}`) }}
              </VCardSubtitle>
              <template #append>
                <VChip
                  size="small"
                  label
                  variant="tonal"
                  :color="familyStatus(k).tone"
                >
                  {{ familyStatus(k).text }}
                </VChip>
              </template>
            </VCardItem>
            <VCardText>
              <div
                v-if="k === 'organization'"
                class="d-flex flex-wrap gap-2 align-center"
              >
                <AppSelect
                  v-model="orgFamily"
                  :items="orgFamilies.map(o => ({ value: o.family_key, title: o.label || o.family_key }))"
                  clearable
                  :label="t('jobdomainTabs.organizationModel')"
                  :no-data-text="t('jobdomainTabs.noOrganization')"
                  style="flex: 1 1 280px"
                />
                <VBtn
                  v-platform-can="'manage_jobdomains'"
                  color="primary"
                  :loading="saving"
                  @click="saveOrganization"
                >
                  {{ t('jobdomainProfile.save') }}
                </VBtn>
                <VBtn
                  variant="tonal"
                  prepend-icon="tabler-edit"
                  :to="profile.workspace.organization.published ? `/platform/organization-presets/${profile.workspace.organization.published.id}` : '/platform/organization-presets'"
                >
                  {{ t('jobdomainTabs.openOrganizationEditor') }}
                </VBtn>
                <span
                  v-if="orgStructure"
                  class="text-body-2 w-100"
                >{{ t('jobdomainExperience.orgSummary', { departments: (orgStructure.departments || []).length, positions: (orgStructure.job_roles || []).length }) }}</span>
              </div>
              <JobdomainPresetTab
                v-else
                :jobdomain-id="id"
                :kind="k"
                :state="familyState(k)"
                :meta="meta"
                @changed="load"
                @link="fk => linkFamily(k, fk)"
              />
            </VCardText>
          </VCard>
        </template>

        <!-- ── MF-5 : the access profiles' permission sets, opened from a role's sheet (never a second list of roles) ── -->
        <AppDialog
          v-model="accessOpen"
          :title="t('jdRoles.accessEditor.title')"
          :subtitle="t('jdRoles.accessEditor.subtitle')"
          :max-width="1100"
        >
          <VCard
            v-for="k in FAMILIES.functions"
            :key="k"
            class="mb-6"
            :data-test="`jd-family-card-${k}`"
          >
            <VCardItem>
              <template #prepend>
                <VAvatar
                  :icon="FAMILY_ICON[k]"
                  color="primary"
                  variant="tonal"
                  rounded
                />
              </template>
              <VCardTitle>{{ t(`jobdomainExperience.family.${k}`) }}</VCardTitle>
              <VCardSubtitle class="text-wrap">
                {{ t(`jobdomainExperience.familyDetail.${k}`) }}
              </VCardSubtitle>
              <template #append>
                <VChip
                  size="small"
                  label
                  variant="tonal"
                  :color="familyStatus(k).tone"
                >
                  {{ familyStatus(k).text }}
                </VChip>
              </template>
            </VCardItem>
            <VCardText>
              <div
                v-if="k === 'organization'"
                class="d-flex flex-wrap gap-2 align-center"
              >
                <AppSelect
                  v-model="orgFamily"
                  :items="orgFamilies.map(o => ({ value: o.family_key, title: o.label || o.family_key }))"
                  clearable
                  :label="t('jobdomainTabs.organizationModel')"
                  :no-data-text="t('jobdomainTabs.noOrganization')"
                  style="flex: 1 1 280px"
                />
                <VBtn
                  v-platform-can="'manage_jobdomains'"
                  color="primary"
                  :loading="saving"
                  @click="saveOrganization"
                >
                  {{ t('jobdomainProfile.save') }}
                </VBtn>
                <VBtn
                  variant="tonal"
                  prepend-icon="tabler-edit"
                  :to="profile.workspace.organization.published ? `/platform/organization-presets/${profile.workspace.organization.published.id}` : '/platform/organization-presets'"
                >
                  {{ t('jobdomainTabs.openOrganizationEditor') }}
                </VBtn>
                <span
                  v-if="orgStructure"
                  class="text-body-2 w-100"
                >{{ t('jobdomainExperience.orgSummary', { departments: (orgStructure.departments || []).length, positions: (orgStructure.job_roles || []).length }) }}</span>
              </div>
              <JobdomainPresetTab
                v-else
                :jobdomain-id="id"
                :kind="k"
                :state="familyState(k)"
                :meta="meta"
                @changed="load"
                @link="fk => linkFamily(k, fk)"
              />
            </VCardText>
          </VCard>
        </AppDialog>

        <!-- ── Presets : variantes par convention, catégorie et territoire ── -->
        <template v-if="shows('presets')">
          <VCard
            v-for="k in FAMILIES.presets"
            :key="k"
            class="mb-6"
            :data-test="`jd-family-card-${k}`"
          >
            <VCardItem>
              <template #prepend>
                <VAvatar
                  :icon="FAMILY_ICON[k]"
                  color="primary"
                  variant="tonal"
                  rounded
                />
              </template>
              <VCardTitle>{{ t(`jobdomainExperience.family.${k}`) }}</VCardTitle>
              <VCardSubtitle class="text-wrap">
                {{ t(`jobdomainExperience.familyDetail.${k}`) }}
              </VCardSubtitle>
              <template #append>
                <VChip
                  size="small"
                  label
                  variant="tonal"
                  :color="familyStatus(k).tone"
                >
                  {{ familyStatus(k).text }}
                </VChip>
              </template>
            </VCardItem>
            <VCardText>
              <div
                v-if="k === 'organization'"
                class="d-flex flex-wrap gap-2 align-center"
              >
                <AppSelect
                  v-model="orgFamily"
                  :items="orgFamilies.map(o => ({ value: o.family_key, title: o.label || o.family_key }))"
                  clearable
                  :label="t('jobdomainTabs.organizationModel')"
                  :no-data-text="t('jobdomainTabs.noOrganization')"
                  style="flex: 1 1 280px"
                />
                <VBtn
                  v-platform-can="'manage_jobdomains'"
                  color="primary"
                  :loading="saving"
                  @click="saveOrganization"
                >
                  {{ t('jobdomainProfile.save') }}
                </VBtn>
                <VBtn
                  variant="tonal"
                  prepend-icon="tabler-edit"
                  :to="profile.workspace.organization.published ? `/platform/organization-presets/${profile.workspace.organization.published.id}` : '/platform/organization-presets'"
                >
                  {{ t('jobdomainTabs.openOrganizationEditor') }}
                </VBtn>
                <span
                  v-if="orgStructure"
                  class="text-body-2 w-100"
                >{{ t('jobdomainExperience.orgSummary', { departments: (orgStructure.departments || []).length, positions: (orgStructure.job_roles || []).length }) }}</span>
              </div>
              <JobdomainPresetTab
                v-else
                :jobdomain-id="id"
                :kind="k"
                :state="familyState(k)"
                :meta="meta"
                @changed="load"
                @link="fk => linkFamily(k, fk)"
              />
            </VCardText>
          </VCard>
          <JobdomainConventions
            :jobdomain-id="id"
            part="links"
          />
        </template>
      </div>
    </div>
  </div>
</template>
