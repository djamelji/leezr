<script setup>
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import { $api } from '@/utils/api'

// R2.4 (ADR-986, D-5) — consulting the modules : modules.manage OR billing.manage ; configuring / spending are checked per action
definePage({ meta: { surface: 'structure', module: 'core.modules', anyPermission: ['modules.manage', 'billing.manage'] } })

import { useAuthStore } from '@/core/stores/auth'
import { useModuleStore } from '@/core/stores/module'
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import ModuleWhen from '@/components/modules/ModuleWhen.vue'
import { formatMoney } from '@/utils/money'
import { formatDate } from '@/utils/datetime'
import { useRouter } from 'vue-router'
import { useCompanySettingsStore } from '@/modules/company/settings/settings.store'
import { mineRows } from '@/core/modules/moduleCatalog'
import ModulesCatalogue from './_ModulesCatalogue.vue'
import ModulesMine from './_ModulesMine.vue'

const { t, locale } = useI18n()
const auth = useAuthStore()
const moduleStore = useModuleStore()
const { toast } = useAppToast()
const router = useRouter()
const route = useRoute()
const focusModuleKey = route.query.module // ADR-839 : read in setup (inject is unavailable after an await)
const settingsStore = useCompanySettingsStore()

// R2.4 — the two views (D-4), kept in the address (?view=) so a link, a reload and the back button land on the same view
const VIEWS = ['catalogue', 'mine']
const view = computed(() => (route.query.view === 'mine' ? 'mine' : 'catalogue'))

const setView = (v, focus = false) => {
  if (v !== view.value) router.replace({ query: { ...route.query, view: v } })
  if (focus) nextTick(() => document.getElementById(`lz-mods-tab-${v}`)?.focus())
}

const can = p => auth.hasPermission(p)
const loadFailed = ref(false)
const mineCount = computed(() => mineRows(moduleStore.modules).length)

const planLabel = computed(() => { const k = moduleStore.companyPlanKey

  return k ? k.charAt(0).toUpperCase() + k.slice(1) : null })

const reload = async () => {
  isLoading.value = true
  loadFailed.value = false
  try { await moduleStore.fetchModules() }
  catch { loadFailed.value = true }
  finally { isLoading.value = false }
}

// R2.4 — the one primary action of a row, routed to the existing flows (quote + consent, activation preview, setup, plan)
const onAction = (mod, key) => {
  if (key === 'activate') return activateModule(mod)
  if (key === 'configure') return router.push(`/company/modules/${mod.key}`)
  if (key === 'upgrade') return navigateToPlanUpgrade(mod)
  if (key === 'request') return openContactDialog(mod)
  if (key === 'cancel_schedule') return cancelLifecycle(mod)
  if (key === 'open') {
    const entry = router.getRoutes().find(r => r.meta?.module === mod.key && !r.meta?.historyEntry && !String(r.path).includes(':') && canOpen({ name: r.name }))

    return entry ? router.push({ name: entry.name }) : openPreviewDrawer(mod)
  }

  return openPreviewDrawer(mod)
}

const isLoading = ref(true)
const togglingKey = ref(null)
const errorMessage = ref('')

// Tab state
const currentTab = ref(0)

// ADR-821 — un seul catalogue filtré par état
const CATALOG_FILTERS = ['all', 'active', 'included', 'options', 'unavailable']
const catalogFilter = ref('all') // MF-3B : the sections replace the state filter ; kept for the search ranking only
const FILTER_STATES = { active: ['active'], included: ['included'], options: ['available', 'locked_addon'], unavailable: ['locked_plan', 'contact_sales', 'market_not_ready'] }
const matchesFilter = (m, f) => f === 'all' || (FILTER_STATES[f] || []).includes(m.display_state)

// ADR-962.29 — native capabilities (`type: core` : roles, members, documents, notifications, theme, settings…) are part of
// Leezr itself, never an offer : they are not cards of this catalogue (configured from Réglages). Display only — the
// payload, entitlements and engines are unchanged ; lookups (requirements, names) still read the full list.
// Same for a business feature INCLUDED in the offer and in service (e.g. Expéditions for a transport company) : it is used
// from its own tools, never presented as a product (owner's rule relayed by the reviewer, ADR-962.29 bis). An included
// module that is not in service stays listed so it can be put back in service.
// The server decides what is an offer (ModuleCommercialPolicy::presentable, the same rule as the public pages) : a module
// not commercially available is not offered — unless the company already runs it (it stays manageable).
// COM-FIX-01 (R3) : a module off sale the company holds a right to (`reactivatable`) stays listed so it can be put back in service
const offerModules = computed(() => (moduleStore.modules || []).filter(m => m.type !== 'core' && (m.presentable !== false || m.is_active || m.reactivatable) && !(m.display_state === 'included' && m.is_active)))
const filterCount = f => offerModules.value.filter(m => matchesFilter(m, f)).length

const catalogModules = computed(() => {
  const q = (searchQuery.value || '').toLowerCase()
  const rank = { active: 0, included: 1, available: 2, locked_addon: 3, locked_plan: 4, contact_sales: 5, market_not_ready: 6 }

  return offerModules.value.filter(m => matchesFilter(m, catalogFilter.value) && (!q || modName(m).toLowerCase().includes(q) || modDesc(m).toLowerCase().includes(q)))
    .sort((a, b) => (Number(isPreview(a)) - Number(isPreview(b))) || ((rank[a.display_state] ?? 9) - (rank[b.display_state] ?? 9)) || modName(a).localeCompare(modName(b)))
})

// MF-3B — catalogue sections (each module in exactly one), search applied across all of them
const SECTION_META = {
  recommended: { icon: 'tabler-star', color: 'primary' },
  active: { icon: 'tabler-circle-check', color: 'success' },
  toAdd: { icon: 'tabler-circle-plus', color: 'primary' },
  elsewhere: { icon: 'tabler-lock', color: 'warning' },
  soon: { icon: 'tabler-clock', color: 'secondary' },
}

const sectionOf = m => {
  if (m.reactivatable) return 'toAdd' // R3 : held right, put back in service — never « soon »
  if (isPreview(m)) return 'soon'
  if (m.is_active || m.display_state === 'active') return 'active'
  if (['locked_plan', 'contact_sales', 'market_not_ready'].includes(m.display_state)) return 'elsewhere'
  if (m.recommended_for_jobdomain && ['available', 'included'].includes(m.display_state)) return 'recommended'

  return 'toAdd'
}

const catalogSections = computed(() => Object.keys(SECTION_META)
  .map(key => ({ key, ...SECTION_META[key], modules: catalogModules.value.filter(m => sectionOf(m) === key) }))
  .filter(sec => sec.modules.length))

// Search + filters
const addonSearchQuery = ref('')
const searchQuery = ref('')
const categoryFilter = ref('all')

// Quote dialog state
const quoteDialog = ref(false)
const quoteLoading = ref(false)
const quoteData = ref(null)
const quoteModuleKey = ref(null)
const quoteModuleName = ref('')

// ADR-807 — the real activation also activates (and bills) every INACTIVE requirement : the quote covers
// them, and the dialog separates requested / added / already active modules and states the deactivation rule.
const quoteAdded = ref([])
const quoteAlreadyActive = ref([])
const modByKey = k => moduleStore.modules.find(m => m.key === k)

const requiresClosure = key => {
  const seen = new Set()
  const walk = k => { for (const r of (modByKey(k)?.requires || [])) if (!seen.has(r)) { seen.add(r); walk(r) } }

  walk(key)

  return [...seen]
}

const quoteLine = k => quoteData.value?.lines?.find(l => l.key === k)
const quoteName = k => modName(modByKey(k) || { key: k })

// Deactivation confirmation dialog
const deactivateDialog = ref(false)
const deactivateImpact = ref(null) // ADR-805
const deactivateTarget = ref(null)
const deactivatePreview = ref(null)
const deactivatePreviewLoading = ref(false)

// ADR-341: Grace period reactivation dialog
const reactivateDialog = ref(false)
const reactivateModuleKey = ref(null)
const reactivateModuleName = ref('')
const reactivateDeactivateDate = ref(null)

const canManage = computed(() => auth.roleLevel === 'management')

// P3-c — an archived module (deactivated after being used, its data kept) : consult its history read-only on its own
// screens (the page it declares as history entry), extract its data (the P2 personalised request, preselected). Each link
// is offered only if it would open for this person (canOpen : the router's own rules).
const { canOpen } = useCan()
const isArchived = mod => mod.lifecycle_state === 'archived' && !mod.lifecycle

const historyTo = mod => {
  if (!mod.history_readable) return null

  const entry = router.getRoutes().find(r => r.meta?.module === mod.key && r.meta?.historyEntry)

  return entry && canOpen({ name: entry.name }) ? { name: entry.name } : null
}

// offered only when this person would receive something from it : the Data Extract selection's own answer (P2 exposure
// policy — a dataset locked by policy is never opened here)
const extractable = ref({})

watch(() => (moduleStore.modules || []).some(m => m.lifecycle_state === 'archived'), async any => {
  if (!any || !canManage.value) return
  try {
    const opts = (await $api('/company/data-extracts/options', { _silent403: true }))?.data ?? []

    extractable.value = Object.fromEntries(opts.map(o => [o.key, o.selectable]))
  }
  catch { extractable.value = {} }
}, { immediate: true })

const extractTo = mod => (extractable.value[mod.key] ? { path: '/company/data', query: { extract: mod.key } } : null)

// --- Contact sales dialog state ---
const showContactDialog = ref(false)
const contactModule = ref(null)
const contactForm = reactive({ email: '', message: '' })
const contactSending = ref(false)
const contactSent = ref(false)

const openContactDialog = mod => {
  contactModule.value = mod
  contactForm.email = auth.user?.email || ''
  contactForm.message = ''
  contactSent.value = false
  showContactDialog.value = true
}

const submitContact = () => {
  contactSending.value = true

  const subject = encodeURIComponent(`Demande module: ${contactModule.value?.name}`)
  const body = encodeURIComponent(`Email: ${contactForm.email}\n\nModule: ${contactModule.value?.name}\n\nMessage: ${contactForm.message}`)

  window.open(`mailto:contact@leezr.com?subject=${subject}&body=${body}`)
  contactSent.value = true
  contactSending.value = false
}

// --- Preview drawer state ---
const selectedModule = ref(null)
const showPreviewDrawer = ref(false)

const openPreviewDrawer = mod => {
  selectedModule.value = mod
  showPreviewDrawer.value = true
}

const previewContent = computed(() => {
  if (!selectedModule.value) return null
  const key = selectedModule.value.key

  // ADR-962.29 — only the texts that exist (a module without them showed raw translation keys)
  const tx = k => (te(`modulePreview.${key}.${k}`) ? t(`modulePreview.${key}.${k}`) : '')

  const content = {
    tagline: tx('tagline'),
    benefits: [tx('benefits[0]'), tx('benefits[1]'), tx('benefits[2]')].filter(Boolean),
    example: tx('example'),
    valueProposition: tx('valueProposition'),
  }

  return content.benefits.length || content.example || content.valueProposition ? content : null
})

const previewStatusChip = computed(() => {
  if (!selectedModule.value) return null
  const state = selectedModule.value.display_state
  if (state === 'included') return { text: t('modulePreview.included'), color: 'primary', icon: 'tabler-check' }
  if (state === 'active') return { text: t('modulePreview.alreadyActive'), color: 'success', icon: 'tabler-check' }
  if (['locked_plan', 'locked_addon'].includes(state)) return { text: t('modulePreview.upgradeRequired'), color: 'warning', icon: 'tabler-lock' }
  if (state === 'contact_sales') return { text: t('modulePreview.contactSales'), color: 'secondary', icon: 'tabler-mail' }
  if (state === 'market_not_ready') return { text: t('companyModules.stateMarketNotReady'), color: 'secondary', icon: 'tabler-scale' } // G.1 : regulatory, never sold
  if (selectedModule.value.pricing_mode === 'addon') return { text: t('modulePreview.addon'), color: 'info', icon: 'tabler-puzzle' }

  return { text: t('companyModules.stateAvailable'), color: 'info', icon: 'tabler-circle-check' }
})

onMounted(async () => {
  if (auth.hasPermission('billing.manage') && !settingsStore.company) settingsStore.fetchCompany().catch(() => {}) // capacity (V2)
  try {
    await moduleStore.fetchModules()

    // ADR-839 (M3) — arriving from « module not activated / not in your plan » : open that module's details
    const focus = moduleStore.modules.find(m => m.key === focusModuleKey)
    if (focus) openPreviewDrawer(focus)
  }
  catch {
    loadFailed.value = true
  }
  finally {
    isLoading.value = false
  }
})

// --- Tab-based module filtering (ADR-163) ---

const addonModulesAll = computed(() =>
  offerModules.value.filter(m =>
    ['available', 'locked_plan', 'locked_addon', 'contact_sales'].includes(m.display_state),
  ),
)

const addonModules = computed(() => {
  // ADR-783 (UX6.2) : offres activables d'abord, « Bientôt disponible » ensuite.
  const ordered = [...addonModulesAll.value].sort((a, b) => Number(a?.commercial_status === 'preview') - Number(b?.commercial_status === 'preview'))
  if (!addonSearchQuery.value) return ordered
  const q = addonSearchQuery.value.toLowerCase()

  return ordered.filter(m => modName(m).toLowerCase().includes(q))
})

const includedModules = computed(() =>
  offerModules.value.filter(m => m.display_state === 'included'),
)

// ADR-782 (UX6.1) — produits payants réellement souscrits (vérité Billing, ADR-621), lecture seule.
const subscribedCount = computed(() => moduleStore.modules.filter(m => m.is_subscribed).length)

const activeModules = computed(() =>
  offerModules.value.filter(m => m.display_state === 'active'),
)

// MF-6 — in service but not configured yet (the control centre's first question)
const toConfigure = computed(() => (moduleStore.modules || []).filter(m => m.is_active && m.setup_status && !['ready', 'legacy'].includes(m.setup_status)))

const allFilteredModules = computed(() => {
  return offerModules.value.filter(m => {
    if (categoryFilter.value !== 'all' && m.category !== categoryFilter.value)
      return false
    if (searchQuery.value && !modName(m).toLowerCase().includes(searchQuery.value.toLowerCase()))
      return false

    return true
  })
})

const categoryItems = computed(() => [
  { title: t('companyModules.allCategories'), value: 'all' },
  { title: t('companyModules.categoryAddon'), value: 'addon' },
  { title: t('companyModules.categoryPremium'), value: 'premium' },
  { title: t('companyModules.categoryIndustry'), value: 'industry' },
])

// --- Animated placeholder (cycles addon names, featured first) ---

const placeholderIdx = ref(0)

const addonModulesSorted = computed(() =>
  [...addonModulesAll.value]
    .sort((a, b) => {
      if (a.is_featured !== b.is_featured) return a.is_featured ? -1 : 1

      return a.name.localeCompare(b.name)
    }),
)

const currentPlaceholderModule = computed(() => {
  const mods = addonModulesSorted.value
  if (!mods.length) return null

  return mods[placeholderIdx.value % mods.length]
})

// R2.4 — realtime by design : `modules.changed` refreshes the list over the live stream ; this visible-tab poll is the
// fallback when no stream is open (another session's activation still arrives without a reload)
const MODULES_POLL_MS = 15_000
let pollTimer = null

const pollModules = () => {
  if (typeof document !== 'undefined' && document.visibilityState === 'hidden') return
  moduleStore.fetchModules().catch(() => {})
}

onMounted(() => {
  pollTimer = setInterval(pollModules, MODULES_POLL_MS)
  document.addEventListener('visibilitychange', pollModules)
})

onBeforeUnmount(() => {
  if (pollTimer) clearInterval(pollTimer)
  document.removeEventListener('visibilitychange', pollModules)
})

// --- Display state helpers ---

// ADR-783 (UX6.2) — noms et descriptions traduits par clé (repli : texte du catalogue Platform).
const { te } = useI18n()
const catKey = m => String(m?.key || '').replace(/\./g, '_')
const modName = m => (m && te(`moduleCatalog.${catKey(m)}.name`) ? t(`moduleCatalog.${catKey(m)}.name`) : (m?.name || ''))
const modDesc = m => (m && te(`moduleCatalog.${catKey(m)}.description`) ? t(`moduleCatalog.${catKey(m)}.description`) : (m?.description || ''))

// R2.4 (Q4) — the benefit sentence (FR / EN, Product Analyst), else the description
const modBenefit = m => (m && te(`moduleCatalog.${catKey(m)}.benefit`) ? t(`moduleCatalog.${catKey(m)}.benefit`) : modDesc(m))

// ADR-732 (P0-A) — module « En préparation » : déclaré mais non commercialisable → jamais d'achat/prix.
const isPreview = module => module?.commercial_status === 'preview'

const stateChip = module => {
  if (module.reactivatable) return { text: t('companyModules.stateAvailable'), color: 'info' } // R3 : held right
  if (isPreview(module)) return { text: t('companyModules.statePreparing'), color: 'secondary' }

  const map = {
    included: { text: t('companyModules.stateIncluded'), color: 'primary' },
    active: { text: t('companyModules.stateActive'), color: 'success' },
    available: { text: t('companyModules.stateAvailable'), color: 'info' },
    locked_plan: { text: t('companyModules.stateLocked'), color: 'warning' },
    locked_addon: { text: t('companyModules.stateLockedAddon'), color: 'warning' },
    contact_sales: { text: t('companyModules.stateContactSales'), color: 'secondary' },
    market_not_ready: { text: t('companyModules.stateMarketNotReady'), color: 'secondary' },
  }

  return map[module.display_state] || { text: module.display_state, color: 'secondary' }
}

const categoryChip = module => {
  const map = {
    core: { text: t('companyModules.categoryCore'), color: 'primary' },
    addon: { text: t('companyModules.categoryAddon'), color: 'info' },
    premium: { text: t('companyModules.categoryPremium'), color: 'warning' },
    industry: { text: t('companyModules.categoryIndustry'), color: 'success' },
  }

  return map[module.category] || map.addon
}

const isLocked = module =>
  ['locked_plan', 'locked_addon', 'contact_sales'].includes(module.display_state)

// --- Pricing helpers (ADR-210) ---

const modulePriceLabel = mod => {
  if (isPreview(mod)) return null // ADR-732 : aucun prix commandable pour un module en préparation
  if (['included', 'active'].includes(mod.display_state)) return null
  if (!mod.addon_pricing) return t('companyModules.pricingContactSales')

  const { pricing_model, pricing_params, pricing_metric } = mod.addon_pricing
  const planKey = moduleStore.companyPlanKey || 'starter'

  if (pricing_model === 'flat') {
    const price = pricing_params?.price_monthly
    
    return price != null ? `${price} \u20AC HT/${t('companyModules.perMonth')}` : null
  }

  if (pricing_model === 'plan_flat') {
    const price = pricing_params?.[planKey]
    
    return price != null ? `${price} \u20AC HT/${t('companyModules.perMonth')}` : null
  }

  // MF-3B (OD-02 open) — a per-employee price is configured but NOT billed today (ModuleQuoteCalculator : per_seat = 0) :
  // never shown as a price the company would pay
  if (pricing_model === 'per_seat') return t('companyModules.pricingNoChargeToday')

  if (pricing_model === 'usage') {
    const metricLabel = t(`companyModules.metric_${pricing_metric || 'units'}`)
    const price = pricing_params?.price_per_unit
    
    return price != null ? `${price} \u20AC HT/${metricLabel}` : null
  }

  if (pricing_model === 'tiered') {
    return t('companyModules.pricingTiered')
  }

  return null
}

// ADR-624 (LOT 6g): for a SUBSCRIBED paid addon, show its FROZEN contractual price (snapshot, HT),
// which may differ from the current catalog price. Distinct from modulePriceLabel (catalog).
const contractualPriceLabel = mod => {
  if (!mod.is_subscribed || mod.contracted_amount_cents == null) return null

  const period = mod.subscribed_interval === 'yearly'
    ? t('common.annually').toLowerCase()
    : t('companyModules.perMonth')

  return `${formatMoney(mod.contracted_amount_cents)} ${t('companyModules.previewHT')}/${period}`
}

const dependencyLabel = reqKey => {
  const dep = moduleStore.modules.find(m => m.key === reqKey)
  if (!dep) return null

  if (['included', 'active'].includes(dep.display_state))
    return { name: modName(dep), label: t('companyModules.depIncluded'), color: 'success', icon: 'tabler-check' }

  const price = modulePriceLabel(dep)
  if (price)
    return { name: modName(dep), label: price, color: 'warning', icon: 'tabler-plus' }

  return { name: modName(dep), label: t('companyModules.pricingContactSales'), color: 'secondary', icon: 'tabler-plus' }
}

const dependentNames = mod => {
  if (!mod.dependents?.length) return null
  
  return mod.dependents
    .map(k => modName(moduleStore.modules.find(m => m.key === k) || { key: k, name: k })) // ADR-818 : un module = un nom
    .join(', ')
}

// --- Actions ---

const formatPeriodEnd = dateStr => {
  if (!dateStr) return ''

  // ADR-818 : dates dans la langue de l'interface (le dialogue de désactivation affichait l'anglais).
  return new Date(dateStr).toLocaleDateString(locale.value, {
    year: 'numeric',
    month: 'long',
    day: 'numeric',
  })
}

const activateModule = async module => {
  errorMessage.value = ''

  const closure = requiresClosure(module.key)
  const missing = closure.filter(k => !modByKey(k)?.is_active)
  const paidMissing = missing.some(k => modByKey(k)?.pricing_mode === 'addon')

  // Addon pricing (requested module OR one of its inactive requirements) → check grace period, then fetch quote
  if (module.pricing_mode === 'addon' || paidMissing) {
    // ADR-341: Check if addon is in grace period (deactivated_at in the future)
    const addonSub = module.pricing_mode === 'addon' ? moduleStore.getAddonSub(module.key) : null
    if (addonSub?.deactivated_at && new Date(addonSub.deactivated_at) > new Date()) {
      reactivateModuleKey.value = module.key
      reactivateModuleName.value = modName(module)
      reactivateDeactivateDate.value = addonSub.deactivated_at
      reactivateDialog.value = true

      return
    }

    quoteModuleKey.value = module.key
    quoteModuleName.value = modName(module)
    quoteAdded.value = missing
    quoteAlreadyActive.value = closure.filter(k => modByKey(k)?.is_active)
    quoteLoading.value = true
    quoteDialog.value = true
    quoteData.value = null

    try {
      quoteData.value = await moduleStore.fetchQuote([module.key, ...missing])
    }
    catch (error) {
      quoteDialog.value = false
      errorMessage.value = error?.data?.message || t('companyModules.failedToToggle')
    }
    finally {
      quoteLoading.value = false
    }

    return
  }

  // ADR-821 — modules sans achat : aperçu serveur (dépendances ajoutées, blocages commerciaux), puis confirmation.
  activationTarget.value = module
  activationPreview.value = null
  activationWhen.value = 'now'
  activationDate.value = ''
  activationDialog.value = true
  try { activationPreview.value = await $api(`/modules/${module.key}/activation-preview`) }
  catch (error) { activationDialog.value = false; errorMessage.value = error?.data?.message || t('companyModules.failedToToggle') }
}

// ── ADR-821 : aperçu d'activation et désactivation cohérente ──
const activationDialog = ref(false)
const activationTarget = ref(null)
const activationPreview = ref(null)

// P3-c — now or on a chosen date (activation / deactivation of a module not billed on its own : the server decides)
const activationWhen = ref('now')
const activationDate = ref('')
const deactivateWhen = ref('now')
const deactivateDate = ref('')
const canChooseDeactivationDate = computed(() => !!deactivatePreview.value && deactivatePreview.value.has_addon === false) // the server : not billed on its own for this company

const confirmActivation = async () => {
  activationDialog.value = false
  if (!activationTarget.value) return
  if (activationWhen.value === 'date' && activationDate.value) {
    const mod = activationTarget.value

    togglingKey.value = mod.key
    errorMessage.value = ''
    try {
      const res = await moduleStore.scheduleActivation(mod.key, activationDate.value)

      toast(t('companyModules.when.activationScheduled', { module: modName(mod), date: formatPeriodEnd(res?.scheduled?.effective_at || activationDate.value) }), 'success')
    }
    catch (error) {
      errorMessage.value = error?.data?.message || t('companyModules.failedToToggle')
    }
    finally {
      togglingKey.value = null
    }

    return
  }
  await doToggle(activationTarget.value.key, false)
}

const deactivateCascade = ref(false)
const deactivateDependents = computed(() => deactivatePreview.value?.dependents || [])

const confirmReactivation = async () => {
  reactivateDialog.value = false
  await doToggle(reactivateModuleKey.value, false)
}

const navigateToPlanUpgrade = mod => {
  router.push({ name: 'company-billing-tab', params: { tab: 'plan' }, query: { suggest: mod.upgrade_target_plan } })
}

const requestDeactivation = async module => {
  deactivateTarget.value = module
  deactivatePreview.value = null
  deactivateImpact.value = null
  deactivateDialog.value = true
  deactivateCascade.value = false
  deactivateWhen.value = 'now'
  deactivateDate.value = ''

  // ADR-821 : modules actifs qui dépendent de celui-ci (et, pour une option payante, l'aperçu commercial)
  moduleStore.fetchDeactivationPreview(module.key).then(r => { deactivatePreview.value = { ...(deactivatePreview.value || {}), ...r } }).catch(() => {})

  // ADR-805 : processus en cours / documents émis concernés (lecture seule, la désactivation ne change pas)
  $api(`/modules/${module.key}/deactivation-impact`).then(r => { deactivateImpact.value = r }).catch(() => {})

  // Fetch deactivation preview for addon modules
  if (module.pricing_mode === 'addon') {
    deactivatePreviewLoading.value = true
    try {
      deactivatePreview.value = await moduleStore.fetchDeactivationPreview(module.key)
    }
    catch {
      // Fallback — dialog still works without preview
    }
    finally {
      deactivatePreviewLoading.value = false
    }
  }
}

const confirmDeactivation = async () => {
  deactivateDialog.value = false
  if (deactivateTarget.value) {
    errorMessage.value = ''
    await doToggle(deactivateTarget.value.key, true, deactivateCascade.value, deactivateWhen.value === 'date' && canChooseDeactivationDate.value ? deactivateDate.value : null)
    deactivateTarget.value = null
  }
}

const cancelDeactivation = () => {
  deactivateDialog.value = false
  deactivateTarget.value = null
  deactivatePreview.value = null
}

// Billing Lot 6b — not deferrable, not covered by the wallet : pay now by card (the server decides, the quote says so)
const settleDialog = ref(false)
const canPay = computed(() => auth.hasPermission('billing.manage'))
const immediateSettlement = computed(() => !!quoteData.value?.payment?.immediate_available)

const onSettled = async () => {
  await moduleStore.fetchModules()
}

const confirmQuoteEnable = async () => {
  quoteDialog.value = false
  if (immediateSettlement.value) {
    settleDialog.value = true

    return
  }
  if (quoteModuleKey.value) {
    await doToggle(quoteModuleKey.value, false, false, null, quoteData.value?.quote_hash ?? null)
  }
}

// P3-a — cancelling a scheduled deactivation (the module is kept, its option renewed) or a scheduled activation
const cancelLifecycle = async mod => {
  togglingKey.value = mod.key
  errorMessage.value = ''
  try {
    await moduleStore.cancelLifecycle(mod.key)
    toast(t('companyModules.lifecycle.cancelled', { module: modName(mod) }), 'success')
  }
  catch (error) {
    errorMessage.value = error?.data?.message || t('companyModules.failedToToggle')
  }
  finally {
    togglingKey.value = null
  }
}

const doToggle = async (key, isCurrentlyEnabled, cascade = false, effectiveAt = null, quoteHash = null) => {
  togglingKey.value = key
  errorMessage.value = ''

  const mod = moduleStore.modules.find(m => m.key === key)
  const label = mod ? modName(mod) : key

  try {
    if (isCurrentlyEnabled) {
      const res = await moduleStore.disableModule(key, cascade, effectiveAt)

      // P3-a — a paid option stays available until the end of the period paid : the date is said, not « deactivated »
      toast(res?.scheduled
        ? t('companyModules.lifecycle.deactivationScheduled', { module: label, date: formatPeriodEnd(res.scheduled.effective_at) })
        : t('companyModules.deactivatedSuccess', { module: label }), 'success')
    }
    else {
      await moduleStore.enableModule(key, quoteHash)
      toast(t('companyModules.activatedSuccess', { module: label }), 'success')


      // ADR-803 : un module configurable enchaîne sur son assistant (qui peut faire quoi, réglages, confirmation).
      const enabled = moduleStore.modules.find(m => m.key === key)
      if (enabled?.setup_status && enabled.setup_status !== 'legacy') router.push(`/company/modules/${key}`)
    }
  }
  catch (error) {
    errorMessage.value = error?.data?.message || t('companyModules.failedToToggle')

    // MF-3A — the price changed since the quote (or none was accepted) : nothing was activated nor billed ; the new quote
    // is shown again, to be accepted or not
    if (!isCurrentlyEnabled && ['quote_changed', 'quote_required'].includes(error?.data?.code) && mod)
      await activateModule(mod)
  }
  finally {
    togglingKey.value = null
  }
}
</script>

<template>
  <div class="lz27 lz27-modules">
    <VAlert
      v-if="errorMessage"
      type="error"
      class="mb-4"
      closable
      @click:close="errorMessage = ''"
    >
      {{ errorMessage }}
    </VAlert>

    <!-- R2.4 LEEZR ONE — one entry « Modules », two views : Découvrir (catalogue) · Mes modules (D-4) -->
    <header
      class="lz-mods__head"
      data-test="r24-modules-header"
    >
      <h1 class="lz-mods__title">
        {{ t('modulesHub.title') }}
      </h1>
      <p class="lz-mods__lead">
        {{ view === 'mine' ? t('modulesHub.mine.lead') : t('modulesHub.catalogue.lead') }}
      </p>
    </header>
    <div
      class="lz-mods__tabs"
      role="tablist"
      :aria-label="t('modulesHub.title')"
    >
      <button
        v-for="v in VIEWS"
        :id="`lz-mods-tab-${v}`"
        :key="v"
        type="button"
        role="tab"
        class="lz-mods__tab"
        :aria-selected="view === v"
        :tabindex="view === v ? 0 : -1"
        data-test="r24-tab"
        :data-view="v"
        :data-count="v === 'mine' ? mineCount : undefined"
        @click="setView(v)"
        @keydown.right.prevent="setView(VIEWS[(VIEWS.indexOf(v) + 1) % VIEWS.length], true)"
        @keydown.left.prevent="setView(VIEWS[(VIEWS.indexOf(v) + VIEWS.length - 1) % VIEWS.length], true)"
      >
        {{ t(`modulesHub.tab.${v}`) }}<span
          v-if="v === 'mine' && !isLoading"
          class="lz-mods__tab-n"
        >{{ mineCount }}</span>
      </button>
    </div>
    <div
      role="tabpanel"
      :aria-labelledby="`lz-mods-tab-${view}`"
      class="lz-mods__panel"
    >
      <ModulesCatalogue
        v-if="view === 'catalogue'"
        :modules="moduleStore.modules"
        :upcoming="moduleStore.upcoming"
        :loading="isLoading"
        :failed="loadFailed"
        :can="can"
        :busy-key="togglingKey"
        :jobdomain-key="auth.currentCompany?.jobdomain_key || auth.currentCompany?.jobdomain?.key || null"
        :name="modName"
        :benefit="modBenefit"
        @action="onAction"
        @details="openPreviewDrawer"
        @quote="activateModule"
        @retry="reload"
      />
      <ModulesMine
        v-else
        :modules="moduleStore.modules"
        :loading="isLoading"
        :failed="loadFailed"
        :can="can"
        :busy-key="togglingKey"
        :member-quota="settingsStore.company?.member_quota || null"
        :plan-key="planLabel"
        :currency="moduleStore.currency"
        :name="modName"
        @action="onAction"
        @details="openPreviewDrawer"
        @deactivate="requestDeactivation"
        @retry="reload"
      />
    </div>

    <!-- ADR-821 — aperçu d'activation : modules ajoutés automatiquement, blocages commerciaux -->
    <VDialog
      v-model="activationDialog"
      max-width="520"
    >
      <VCard data-test="activation-preview">
        <VCardItem>
          <VCardTitle>{{ t('companyModules.activationTitle', { module: modName(activationTarget) }) }}</VCardTitle>
        </VCardItem>
        <VCardText>
          <VSkeletonLoader
            v-if="!activationPreview"
            type="list-item-two-line"
          />
          <template v-else>
            <p
              v-for="(by, dep) in activationPreview.added"
              :key="dep"
              class="text-body-1"
              :data-test="`activation-added-${dep}`"
            >
              {{ t('companyModules.addedAutomatically', { modules: by.map(k => quoteName(k)).join(', '), dependency: quoteName(dep) }) }}
            </p>
            <p
              v-if="!Object.keys(activationPreview.added || {}).length && activationPreview.can_activate"
              class="text-body-1"
            >
              {{ t('companyModules.activationSimple', { module: modName(activationTarget) }) }}
            </p>
            <VList
              density="compact"
              class="py-0"
            >
              <VListItem
                v-for="k in activationPreview.to_activate"
                :key="k"
                prepend-icon="tabler-plus"
                :title="quoteName(k)"
                :subtitle="t('companyModules.willBeActivated')"
              />
              <VListItem
                v-for="k in activationPreview.already_active"
                :key="k"
                prepend-icon="tabler-check"
                :title="quoteName(k)"
                :subtitle="t('companyModules.alreadyActive')"
              />
            </VList>
            <VAlert
              v-for="b in activationPreview.blocked"
              :key="b.module"
              type="warning"
              variant="tonal"
              density="compact"
              class="mt-2"
              :data-test="`activation-blocked-${b.module}`"
            >
              {{ t(`companyModules.blocked.${b.reason}`, { module: quoteName(b.module) }) }}
            </VAlert>
            <ModuleWhen
              v-if="activationPreview.can_activate"
              v-model:mode="activationWhen"
              v-model:date="activationDate"
              action="activate"
            />
          </template>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="activationDialog = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            variant="elevated"
            :disabled="!activationPreview?.can_activate || (activationWhen === 'date' && !activationDate)"
            :loading="togglingKey === activationTarget?.key"
            data-test="activation-confirm"
            @click="confirmActivation"
          >
            {{ t('companyModules.confirmActivation', { n: activationPreview?.to_activate?.length || 1 }) }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <VDialog
      v-model="deactivateDialog"
      max-width="420"
      persistent
    >
      <VCard>
        <VCardTitle class="d-flex align-center pt-5 px-6">
          <VIcon
            icon="tabler-alert-triangle"
            color="warning"
            class="me-2"
          />
          {{ t('companyModules.deactivateConfirmTitle') }}
        </VCardTitle>

        <VCardText class="px-6">
          <p class="text-body-1">
            <!-- P3-a — an option kept until the end of the period paid is not « removed » now -->
            {{ deactivatePreview?.timing === 'end_of_period' && deactivatePreview?.active_until
              ? t('companyModules.lifecycle.deactivateConfirmUntil', { module: modName(deactivateTarget), date: formatPeriodEnd(deactivatePreview.active_until) })
              : t('companyModules.deactivateConfirmMessage', { module: modName(deactivateTarget) }) }}
          </p>
          <!-- ADR-821 : jamais un module actif privé de sa dépendance -->
          <VAlert
            v-if="deactivateDependents.length"
            type="warning"
            variant="tonal"
            density="compact"
            class="mt-3"
            data-test="deactivate-dependents"
          >
            {{ t('companyModules.dependentsWarning', { module: modName(deactivateTarget), list: deactivateDependents.map(k => quoteName(k)).join(', ') }) }}
            <VCheckbox
              v-model="deactivateCascade"
              :label="t('companyModules.dependentsCascade', { list: deactivateDependents.map(k => quoteName(k)).join(', ') })"
              density="compact"
              hide-details
              class="mt-1"
              data-test="deactivate-cascade"
            />
          </VAlert>

          <!-- ADR-341: Deactivation preview — loaded from backend -->
          <VSkeletonLoader
            v-if="deactivatePreviewLoading"
            type="list-item-three-line"
            class="mt-3"
          />

          <!-- Addon billing breakdown -->
          <template v-else-if="deactivatePreview?.has_addon">
            <!-- Timing badge -->
            <VAlert
              :type="deactivatePreview.timing === 'immediate' ? 'warning' : 'info'"
              variant="tonal"
              density="compact"
              class="mt-3"
            >
              <div class="text-body-2 font-weight-medium">
                {{ deactivatePreview.timing === 'immediate'
                  ? t('companyModules.deactivateImmediate')
                  : t('companyModules.deactivateActiveUntil', { date: formatPeriodEnd(deactivatePreview.active_until) })
                }}
              </div>
            </VAlert>

            <!-- Billing breakdown table -->
            <VTable
              density="compact"
              class="mt-3 text-body-2 billing-breakdown"
            >
              <tbody>
                <!-- Period -->
                <tr>
                  <td class="text-disabled">
                    {{ t('companyModules.previewPeriod') }}
                  </td>
                  <td class="text-end font-weight-medium">
                    {{ formatPeriodEnd(deactivatePreview.period_start) }} → {{ formatPeriodEnd(deactivatePreview.period_end) }}
                  </td>
                </tr>

                <!-- Days used / total -->
                <tr>
                  <td class="text-disabled">
                    {{ t('companyModules.previewDaysUsed') }}
                  </td>
                  <td class="text-end font-weight-medium">
                    {{ deactivatePreview.days_used }} / {{ deactivatePreview.total_days }} {{ t('companyModules.previewDays') }}
                  </td>
                </tr>

                <!-- Amount paid -->
                <tr>
                  <td class="text-disabled">
                    {{ t('companyModules.previewAmountPaid') }}
                  </td>
                  <td class="text-end font-weight-medium">
                    {{ formatMoney(deactivatePreview.amount_paid_ht, { currency: deactivatePreview.currency }) }} {{ t('companyModules.previewHT') }}
                  </td>
                </tr>

                <!-- Consumed -->
                <tr>
                  <td class="text-disabled">
                    {{ t('companyModules.previewConsumed') }}
                  </td>
                  <td class="text-end font-weight-medium">
                    {{ formatMoney(deactivatePreview.consumed_ht, { currency: deactivatePreview.currency }) }} {{ t('companyModules.previewHT') }}
                    <span class="text-disabled ms-1">({{ deactivatePreview.days_used }} j.)</span>
                  </td>
                </tr>

                <!-- Separator -->
                <tr v-if="deactivatePreview.timing === 'immediate' && deactivatePreview.credit_ht > 0">
                  <td colspan="2">
                    <VDivider />
                  </td>
                </tr>

                <!-- Credit (immediate only) -->
                <tr
                  v-if="deactivatePreview.timing === 'immediate' && deactivatePreview.credit_ht > 0"
                  class="text-success"
                >
                  <td class="font-weight-bold">
                    {{ t('companyModules.previewCredit') }}
                  </td>
                  <td class="text-end font-weight-bold">
                    + {{ formatMoney(deactivatePreview.credit_ht, { currency: deactivatePreview.currency }) }} {{ t('companyModules.previewHT') }}
                  </td>
                </tr>

                <!-- Credit TTC (if tax exclusive) -->
                <tr
                  v-if="deactivatePreview.timing === 'immediate' && deactivatePreview.credit_ht > 0 && deactivatePreview.tax_rate_bps > 0"
                  class="text-success"
                >
                  <td class="text-disabled font-weight-regular">
                    {{ t('companyModules.previewCreditTTC') }}
                  </td>
                  <td class="text-end text-disabled font-weight-regular">
                    + {{ formatMoney(deactivatePreview.credit_ttc, { currency: deactivatePreview.currency }) }} {{ t('companyModules.previewTTC') }}
                  </td>
                </tr>
              </tbody>
            </VTable>

            <!-- Wallet impact -->
            <VAlert
              v-if="deactivatePreview.timing === 'immediate' && deactivatePreview.credit_ht > 0"
              type="success"
              variant="tonal"
              density="compact"
              class="mt-3"
            >
              <div class="text-body-2">
                {{ t('companyModules.previewWalletCredit', {
                  amount: formatMoney(deactivatePreview.credit_ht, { currency: deactivatePreview.currency }),
                  balance: formatMoney(deactivatePreview.wallet_balance_after, { currency: deactivatePreview.currency }),
                }) }}
              </div>
            </VAlert>

            <!-- No refund (end_of_period) -->
            <VAlert
              v-if="deactivatePreview.timing === 'end_of_period'"
              type="info"
              variant="tonal"
              density="compact"
              class="mt-3"
            >
              <div class="text-body-2">
                {{ t('companyModules.deactivateNoRefund') }}
              </div>
            </VAlert>
          </template>

          <!-- Non-addon modules (included in plan) -->
          <VAlert
            v-else-if="deactivatePreview && !deactivatePreview.has_addon"
            type="info"
            variant="tonal"
            density="compact"
            class="mt-3"
          >
            <div class="text-body-2">
              {{ t('companyModules.deactivateIncludedInPlan') }}
            </div>
          </VAlert>

          <VAlert
            v-if="deactivateTarget?.dependents?.length"
            type="warning"
            variant="tonal"
            density="compact"
            class="mt-3"
          >
            {{ t('companyModules.deactivateWillAffect', { modules: dependentNames(deactivateTarget) }) }}
          </VAlert>

          <VAlert
            v-if="deactivateImpact?.items?.length"
            type="info"
            variant="tonal"
            density="compact"
            class="mt-3"
            data-test="module-deactivate-impact"
          >
            <div
              v-for="it in deactivateImpact.items"
              :key="`${it.module}-${it.key}`"
              class="text-body-2 mb-1"
            >
              <strong>{{ modName({ key: it.module, name: it.module_name }) }}</strong> — {{ t(`companyModules.impact.${it.key}`, { n: it.count }) }}
            </div>
            <div class="text-body-2 mt-1">
              {{ t('companyModules.impact.nothingDeleted') }}
            </div>
          </VAlert>
          <ModuleWhen
            v-if="canChooseDeactivationDate"
            v-model:mode="deactivateWhen"
            v-model:date="deactivateDate"
            action="deactivate"
          />
        </VCardText>

        <VCardActions class="px-6 pb-5">
          <VSpacer />
          <VBtn
            color="secondary"
            variant="tonal"
            @click="cancelDeactivation"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            v-can="'modules.manage'"
            color="error"
            variant="elevated"
            data-test="module-deactivate-confirm"
            :loading="togglingKey === deactivateTarget?.key"
            :disabled="(deactivateDependents.length > 0 && !deactivateCascade) || (deactivateWhen === 'date' && canChooseDeactivationDate && !deactivateDate)"
            @click="confirmDeactivation"
          >
            {{ t('companyModules.deactivate') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- ADR-341: Grace period reactivation dialog (no charge) -->
    <VDialog
      v-model="reactivateDialog"
      max-width="420"
    >
      <VCard>
        <VCardTitle>{{ t('companyModules.reactivateTitle', { module: reactivateModuleName }) }}</VCardTitle>
        <VCardText>
          <VAlert
            type="info"
            variant="tonal"
            class="mb-4"
          >
            {{ t('companyModules.reactivateNoCharge', { date: formatPeriodEnd(reactivateDeactivateDate) }) }}
          </VAlert>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="reactivateDialog = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            v-can="'modules.manage'"
            color="primary"
            @click="confirmReactivation"
          >
            {{ t('companyModules.reactivateConfirm') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Quote confirmation dialog -->
    <VDialog
      v-model="quoteDialog"
      max-width="480"
      persistent
    >
      <VCard>
        <VCardTitle class="d-flex align-center pt-5 px-6">
          <VIcon
            icon="tabler-receipt"
            class="me-2"
          />
          {{ t('companyModules.quoteTitle', { module: quoteModuleName }) }}
        </VCardTitle>

        <VCardText class="px-6">
          <VSkeletonLoader
            v-if="quoteLoading"
            type="paragraph"
          />

          <template v-else-if="quoteData">
            <!-- ADR-340: Line items HT -->
            <!-- ADR-807 : module demandé, puis modules nécessaires ajoutés (facturés s'ils sont payants) -->
            <div class="text-caption text-medium-emphasis">
              {{ t('companyModules.quoteRequested') }}
            </div>
            <div
              class="d-flex justify-space-between align-center py-1"
              data-test="quote-requested"
            >
              <span class="text-body-1">{{ quoteName(quoteModuleKey) }}</span>
              <span class="text-body-1 font-weight-medium">
                <template v-if="quoteLine(quoteModuleKey)">{{ formatMoney(quoteLine(quoteModuleKey).amount, { currency: quoteData.currency }) }}/{{ t('companyModules.quoteMonth') }}</template>
                <template v-else>{{ t('companyModules.quoteNoCharge') }}</template>
              </span>
            </div>
            <template v-if="quoteAdded.length">
              <div class="text-caption text-medium-emphasis mt-2">
                {{ t('companyModules.quoteAdded') }}
              </div>
              <div
                v-for="k in quoteAdded"
                :key="k"
                class="d-flex justify-space-between align-center py-1"
                :data-test="`quote-added-${k}`"
              >
                <span class="text-body-1">{{ quoteName(k) }}</span>
                <span class="text-body-1 font-weight-medium">
                  <template v-if="quoteLine(k) && quoteLine(k).amount > 0">{{ formatMoney(quoteLine(k).amount, { currency: quoteData.currency }) }}/{{ t('companyModules.quoteMonth') }}</template>
                  <template v-else>{{ t('companyModules.quoteNoCharge') }}</template>
                </span>
              </div>
            </template>

            <VDivider class="my-3" />

            <!-- ADR-340: Tax breakdown -->
            <div class="d-flex justify-space-between align-center py-1">
              <span class="text-body-2 text-medium-emphasis">{{ t('companyPlan.planChangePreview.subtotalHT') }}</span>
              <span class="text-body-2">
                {{ formatMoney(quoteData.subtotal, { currency: quoteData.currency }) }}
              </span>
            </div>

            <div
              v-if="quoteData.tax_amount > 0"
              class="d-flex justify-space-between align-center py-1"
            >
              <span class="text-body-2 text-medium-emphasis">
                {{ t('companyPlan.planChangePreview.tax') }} ({{ (quoteData.tax_rate_bps / 100).toFixed(1) }}%)
              </span>
              <span class="text-body-2">
                +{{ formatMoney(quoteData.tax_amount, { currency: quoteData.currency }) }}
              </span>
            </div>

            <VDivider class="my-2" />

            <div class="d-flex justify-space-between align-center">
              <span class="text-body-1 font-weight-bold">{{ t('companyPlan.planChangePreview.totalTTC') }}</span>
              <span class="text-body-1 font-weight-bold">
                {{ formatMoney(quoteData.total_ttc, { currency: quoteData.currency }) }}/{{ t('companyModules.quoteMonth') }}
              </span>
            </div>

            <!-- ADR-340: Charged immediately notice -->
            <VAlert
              v-if="quoteData.total_ttc > 0"
              type="info"
              variant="tonal"
              density="compact"
              class="mt-4"
            >
              <!-- ADR-952 : the amount invoiced now (prorata to the subscription's due date, or full), then the monthly price -->
              {{ quoteData.charged_until
                ? t(quoteData.prorated ? 'companyModules.quoteChargedNowProrated' : 'companyModules.quoteChargedNowFull', { amount: formatMoney(quoteData.charged_now_ttc, { currency: quoteData.currency }), date: formatDate(quoteData.charged_until) })
                : t('companyModules.quoteChargedImmediately') }}
            </VAlert>

            <!-- ADR-952 (owner decision) : deferred payment is reserved to companies authorised by Leezr -->
            <VAlert
              v-if="quoteData.payment_blocked"
              type="warning"
              variant="tonal"
              density="compact"
              class="mt-4"
              data-test="quote-payment-blocked"
            >
              {{ t('companyModules.quotePaymentBlocked') }}
            </VAlert>

            <!-- Billing Lot 6b : immediate card settlement of this quote -->
            <VAlert
              v-if="immediateSettlement"
              type="info"
              variant="tonal"
              density="compact"
              class="mt-4"
              data-test="quote-immediate-settlement"
            >
              {{ canPay ? (quoteData.payment.immediate_wallet_amount > 0
                ? t('companyModules.settle.offerMixed', { amount: formatMoney(quoteData.payment.immediate_amount_ttc), wallet: formatMoney(quoteData.payment.immediate_wallet_amount), card: formatMoney(quoteData.payment.immediate_card_amount) })
                : t('companyModules.settle.offer', { amount: formatMoney(quoteData.payment.immediate_amount_ttc) })) : t('companyModules.settle.needsBillingManager') }}
            </VAlert>

            <!-- ADR-951 (owner decision) : a paid activation needs the billing identity the invoice will carry -->
            <VAlert
              v-if="quoteData.billing_identity_missing?.length"
              type="warning"
              variant="tonal"
              density="compact"
              class="mt-4"
              data-test="quote-billing-identity"
            >
              {{ t('companyModules.quoteBillingIdentity', { list: quoteData.billing_identity_missing.map(c => t(`companyModules.billingField.${c}`)).join(', ') }) }}
              <template #append>
                <VBtn
                  size="small"
                  variant="text"
                  :to="{ name: 'company-profile-tab', params: { tab: 'overview' } }"
                >
                  {{ t('companyModules.quoteBillingIdentityAction') }}
                </VBtn>
              </template>
            </VAlert>

            <!-- ADR-340: Included modules (no charge) -->
            <div
              v-if="quoteAlreadyActive.length"
              class="mt-4"
              data-test="quote-already-active"
            >
              <span class="text-body-2 text-medium-emphasis">
                {{ t('companyModules.quoteAlreadyActive') }}
              </span>
              <div class="d-flex flex-wrap gap-1 mt-1">
                <VChip
                  v-for="k in quoteAlreadyActive"
                  :key="k"
                  size="small"
                  variant="tonal"
                  color="info"
                >
                  {{ quoteName(k) }}
                </VChip>
              </div>
            </div>
            <!-- ADR-807 : conséquence d'une désactivation future (règle réelle de ModuleActivationEngine::disable) -->
            <VAlert
              type="warning"
              variant="tonal"
              density="compact"
              class="mt-4"
              data-test="quote-deactivation"
            >
              <template v-if="quoteAdded.length">
                {{ t('companyModules.quoteDeactivationWithAdded', { module: quoteModuleName, list: quoteAdded.map(quoteName).join(', ') }) }}
              </template>
              <template v-else>
                {{ t('companyModules.quoteDeactivation', { module: quoteModuleName }) }}
              </template>
              {{ moduleStore.addonDeactivationTiming === 'immediate' ? t('companyModules.quoteBillingStopsNow') : t('companyModules.quoteBillingStopsEndOfPeriod') }}
            </VAlert>
          </template>
        </VCardText>

        <VCardActions class="px-6 pb-5">
          <VSpacer />
          <VBtn
            color="secondary"
            variant="tonal"
            @click="quoteDialog = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            v-if="can('modules.manage')"
            color="primary"
            variant="elevated"
            data-test="module-quote-confirm"
            :disabled="quoteLoading || !quoteData || !!quoteData.billing_identity_missing?.length || !!quoteData.payment_blocked || (immediateSettlement && !canPay)"
            @click="confirmQuoteEnable"
          >
            {{ immediateSettlement ? t('companyModules.settle.continue') : t('companyModules.quoteConfirm') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <ImmediateSettlementDialog
      v-if="settleDialog"
      v-model:is-dialog-visible="settleDialog"
      :accept-path="`/modules/${quoteModuleKey}/settle`"
      :subject="quoteModuleName"
      :quote-hash="quoteData?.payment?.quote_hash"
      :amount-ttc="quoteData?.payment?.immediate_amount_ttc ?? 0"
      :wallet-amount="quoteData?.payment?.immediate_wallet_amount ?? 0"
      @settled="onSettled"
    />

    <!-- Module preview drawer -->
    <VNavigationDrawer
      v-model="showPreviewDrawer"
      temporary
      location="end"
      width="420"
    >
      <template v-if="selectedModule">
        <!-- Header -->
        <div class="pa-6 pb-4">
          <div class="d-flex align-center gap-3 mb-4">
            <VAvatar
              size="48"
              :color="selectedModule.type === 'core' ? 'primary' : 'info'"
              variant="tonal"
            >
              <VIcon
                :icon="selectedModule.icon_name || 'tabler-puzzle'"
                size="24"
              />
            </VAvatar>
            <div class="flex-grow-1">
              <h5 class="text-h5">
                {{ modName(selectedModule) }}
              </h5>
              <p
                v-if="previewContent?.tagline"
                class="text-body-2 text-medium-emphasis mb-0"
              >
                {{ previewContent.tagline }}
              </p>
            </div>
            <VBtn
              :aria-label="$t('common.close')"
              icon
              variant="text"
              size="small"
              @click="showPreviewDrawer = false"
            >
              <VIcon icon="tabler-x" />
            </VBtn>
          </div>

          <!-- Status chip -->
          <VChip
            v-if="previewStatusChip"
            :color="previewStatusChip.color"
            variant="tonal"
            size="small"
          >
            <template #prepend>
              <VIcon
                :icon="previewStatusChip.icon"
                size="16"
              />
            </template>
            {{ previewStatusChip.text }}
          </VChip>
        </div>

        <VDivider />

        <!-- Benefits -->
        <div
          v-if="previewContent?.benefits.length"
          class="pa-6 pb-2"
        >
          <h6 class="text-h6 mb-3">
            {{ t('modulePreview.benefits') }}
          </h6>
          <VList density="compact">
            <VListItem
              v-for="(benefit, idx) in previewContent.benefits"
              :key="idx"
              class="px-0"
            >
              <template #prepend>
                <VIcon
                  icon="tabler-circle-check-filled"
                  color="success"
                  size="20"
                  class="me-2"
                />
              </template>
              <VListItemTitle class="text-body-2 text-wrap">
                {{ benefit }}
              </VListItemTitle>
            </VListItem>
          </VList>
        </div>

        <!-- Usage example -->
        <div
          v-if="previewContent?.example"
          class="px-6 pb-4"
        >
          <h6 class="text-h6 mb-3">
            {{ t('modulePreview.usageExample') }}
          </h6>
          <VCard
            color="primary"
            variant="tonal"
          >
            <VCardText class="text-body-2">
              <VIcon
                icon="tabler-bulb"
                size="18"
                class="me-1"
              />
              {{ previewContent.example }}
            </VCardText>
          </VCard>
        </div>

        <!-- Value proposition (ROI) -->
        <div
          v-if="previewContent?.valueProposition"
          class="px-6 pb-4"
        >
          <h6 class="text-h6 mb-3">
            {{ t('modulePreview.roi') }}
          </h6>
          <VAlert
            type="success"
            variant="tonal"
            density="comfortable"
          >
            <template #prepend>
              <VIcon icon="tabler-trending-up" />
            </template>
            <span class="text-body-1 font-weight-medium">
              {{ previewContent.valueProposition }}
            </span>
          </VAlert>
        </div>

        <VSpacer />

        <!-- CTA -->
        <div class="pa-6 pt-2">
          <!-- ADR-732 (P0-A) : module en préparation → aucune action d'achat -->
          <VBtn
            v-if="isPreview(selectedModule)"
            color="secondary"
            variant="tonal"
            block
            disabled
          >
            <template #prepend>
              <VIcon icon="tabler-tools" />
            </template>
            {{ t('companyModules.statePreparing') }}
          </VBtn>

          <!-- Already active -->
          <VBtn
            v-else-if="['included', 'active'].includes(selectedModule.display_state)"
            color="success"
            variant="tonal"
            block
            disabled
          >
            <template #prepend>
              <VIcon icon="tabler-check" />
            </template>
            {{ t('modulePreview.alreadyActive') }}
          </VBtn>

          <!-- Available → Activate -->
          <VBtn
            v-else-if="selectedModule.display_state === 'available' && canManage"
            color="primary"
            variant="elevated"
            block
            :loading="togglingKey === selectedModule.key"
            @click="showPreviewDrawer = false; activateModule(selectedModule)"
          >
            <template #prepend>
              <VIcon icon="tabler-power" />
            </template>
            {{ t('modulePreview.activate') }}
          </VBtn>

          <!-- Locked plan → Upgrade -->
          <VBtn
            v-else-if="selectedModule.display_state === 'locked_plan'"
            color="warning"
            variant="elevated"
            block
            @click="showPreviewDrawer = false; navigateToPlanUpgrade(selectedModule)"
          >
            <template #prepend>
              <VIcon icon="tabler-lock" />
            </template>
            {{ t('modulePreview.upgradeRequired') }}
          </VBtn>

          <!-- Locked addon → Purchase -->
          <VBtn
            v-else-if="selectedModule.display_state === 'locked_addon'"
            color="warning"
            variant="elevated"
            block
            :loading="togglingKey === selectedModule.key"
            @click="showPreviewDrawer = false; activateModule(selectedModule)"
          >
            <template #prepend>
              <VIcon icon="tabler-shopping-cart" />
            </template>
            {{ t('modulePreview.activate') }}
          </VBtn>

          <!-- Contact sales -->
          <VBtn
            v-else-if="selectedModule.display_state === 'contact_sales'"
            color="secondary"
            variant="elevated"
            block
            @click="showPreviewDrawer = false; openContactDialog(selectedModule)"
          >
            <template #prepend>
              <VIcon icon="tabler-mail" />
            </template>
            {{ t('modulePreview.contactSales') }}
          </VBtn>
        </div>
      </template>
    </VNavigationDrawer>

    <!-- Contact sales dialog -->
    <VDialog
      v-model="showContactDialog"
      max-width="500"
    >
      <VCard>
        <VCardTitle class="d-flex align-center pt-5 px-6">
          <VIcon
            icon="tabler-lock"
            color="secondary"
            class="me-2"
          />
          {{ t('contactSales.title') }}
        </VCardTitle>

        <VCardText class="px-6">
          <p class="text-body-1 mb-4">
            {{ t('contactSales.description') }}
          </p>

          <div
            v-if="contactModule"
            class="d-flex align-center gap-2 mb-4"
          >
            <span class="text-body-2 text-medium-emphasis">{{ t('contactSales.moduleName') }} :</span>
            <VChip
              size="small"
              variant="tonal"
              color="info"
            >
              <template #prepend>
                <VIcon
                  :icon="contactModule.icon_name || 'tabler-puzzle'"
                  size="16"
                />
              </template>
              {{ modName(contactModule) }}
            </VChip>
          </div>

          <!-- MF-3A (R-053) — a mailto only OPENS the person's email app : never « sent » -->
          <VAlert
            v-if="contactSent"
            type="info"
            variant="tonal"
            class="mb-4"
          >
            {{ t('contactSales.sent') }}
          </VAlert>

          <template v-if="!contactSent">
            <AppTextField
              v-model="contactForm.email"
              :label="t('contactSales.emailLabel')"
              type="email"
              class="mb-4"
            />

            <VTextarea
              v-model="contactForm.message"
              :label="t('contactSales.messageLabel')"
              :placeholder="t('contactSales.messagePlaceholder')"
              rows="3"
              auto-grow
            />
          </template>
        </VCardText>

        <VCardActions class="px-6 pb-5">
          <VSpacer />
          <VBtn
            color="secondary"
            variant="tonal"
            @click="showContactDialog = false"
          >
            {{ contactSent ? t('common.close') : t('contactSales.cancel') }}
          </VBtn>
          <VBtn
            v-if="!contactSent"
            color="info"
            variant="tonal"
            @click="router.push({ name: 'company-billing-tab', params: { tab: 'plan' }, query: { change: '1' } }); showContactDialog = false"
          >
            <template #prepend>
              <VIcon icon="tabler-credit-card" />
            </template>
            {{ t('contactSales.viewPlans') }}
          </VBtn>
          <VBtn
            v-if="!contactSent"
            color="primary"
            variant="elevated"
            :loading="contactSending"
            :disabled="!contactForm.email"
            @click="submitContact"
          >
            <template #prepend>
              <VIcon icon="tabler-send" />
            </template>
            {{ t('contactSales.submit') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped>
.module-name-link {
  padding: 0;
  background: none;
  border: 0;
  cursor: pointer;
}

.module-name-link:hover {
  color: rgb(var(--v-theme-primary-on-tint)) !important; /* R2.1 : >= 4.5 : 1 on the hovered row */
}

.module-soon {
  color: rgb(var(--v-theme-muted)); /* R2.1 : opaque secondary ink, never an opacity on text */
}

/* Animated search placeholder — slide from top, exit to bottom */
.search-wrap {
  position: relative;
}

.search-placeholder {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  padding-inline-start: 2.75rem;
  pointer-events: none;
  color: rgb(var(--v-theme-muted));
  font-size: 1rem;
  white-space: nowrap;
  gap: 6px;
}

.search-placeholder-static {
  flex-shrink: 0;
}

.search-placeholder-slot {
  position: relative;
  overflow: hidden;
  display: inline-flex;
  align-items: center;
  block-size: 1.5em;
}

.search-placeholder-slot span {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

/* R2.2 (R2.1 reception, 4 hits) : the name slides in and out of the clipped slot at full ink — no opacity fade, so no
   frame of the rotation reads under 4.5 : 1 ; no motion at all when the user asks for less */
.slide-v-enter-active,
.slide-v-leave-active {
  transition: transform 0.3s ease;
}

.slide-v-enter-from {
  transform: translateY(-110%);
}

.slide-v-leave-to {
  transform: translateY(110%);
}

@media (prefers-reduced-motion: reduce) {
  .slide-v-enter-active,
  .slide-v-leave-active { transition: none; }
}
.modules-summary :deep(.app-status-text) { white-space: nowrap; }

/* Leezr 2027 pilot (art direction : resources/styles/leezr/_lz27.scss) */
/* the control-centre band : brand-tinted, the dot grid of the signature fading in on the right */
.lz27-board { position: relative; display: grid; align-items: center; gap: 1.25rem 2.5rem; grid-template-columns: repeat(3, minmax(0, max-content)) 1fr; overflow: hidden; padding: 1.5rem 1.75rem; border: 1px solid rgba(var(--v-theme-primary), 0.18); border-radius: 16px; background: linear-gradient(120deg, color-mix(in srgb, rgb(var(--v-theme-brand-tint)) 60%, rgb(var(--v-theme-surface))), rgb(var(--v-theme-surface)) 60%); /* R2.1 : opaque brand tint → panel (muted reads >= 4.5 : 1 on both) */ }
.lz27-board::after { position: absolute; inset: 0 0 0 55%; background-image: radial-gradient(rgba(var(--v-theme-primary), 0.22) 1.5px, transparent 1.6px); background-size: 14px 14px; content: ""; mask-image: linear-gradient(90deg, transparent, #000 70%); pointer-events: none; }
.lz27-board__cell { position: relative; z-index: 1; display: flex; flex-direction: column; gap: 0.25rem; }
.lz27-board__figure { color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)); font-size: var(--lz-type-page-size); font-variant-numeric: tabular-nums; font-weight: 600; letter-spacing: -0.02em; line-height: 1.1; }
.lz27-board__label { color: rgb(var(--v-theme-muted)); font-size: 0.8125rem; }
.lz27-board__plan { font-size: 1rem; font-weight: 600; }
.lz27-board__plan::first-letter { text-transform: uppercase; }
.lz27-board__cta { position: relative; z-index: 1; justify-self: end; }
@media (max-width: 959px) { .lz27-board { grid-template-columns: repeat(2, minmax(0, 1fr)); } .lz27-board__cta { grid-column: 1 / -1; justify-self: start; } .lz27-board::after { inset: 0 0 0 40%; } }
.lz27-rel { display: flex; flex-wrap: wrap; align-items: center; gap: 0.25rem 0.5rem; margin-block-start: 0.375rem; }
.lz27-rel__label { color: rgb(var(--v-theme-muted)); font-size: 0.75rem; }
.lz27-rel__node { display: inline-flex; align-items: center; gap: 0.25rem; padding: 0.125rem 0.5rem 0.125rem 0.375rem; border-radius: 999px; background: rgb(var(--v-theme-brand-tint)); color: rgb(var(--v-theme-primary-on-tint)); font-size: 0.75rem; font-weight: 500; transition: background-color 0.15s ease; }
.lz27-rel__node:hover { box-shadow: inset 0 0 0 1px rgb(var(--v-theme-primary-on-tint)); } /* R2.1 : the tint stays (the text keeps 4.5 : 1) */
@media (prefers-reduced-motion: reduce) { .lz27-rel__node { transition: none; } }
.lz27-modules .lz27-row .module-name-link { font-weight: 600; }
.lz27-offer :deep(.v-card-title) { font-size: 1rem; font-weight: 600; }
.lz27-offer__price { color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)); font-size: 1.125rem; font-variant-numeric: tabular-nums; font-weight: 600; letter-spacing: -0.01em; }
.lz27-offer--recommended { box-shadow: inset 0 0 0 1px rgb(var(--v-theme-primary)), var(--lz27-shadow) !important; }

/* R2.4 LEEZR ONE — page head and the two tabs (catalogue-light.html, catalogue-mobile.svg) */
.lz-mods__head { margin-block-end: 1.5rem; }
.lz-mods__title { margin: 0; font-size: var(--lz-type-commercial-size); line-height: var(--lz-type-commercial-line); font-weight: 600; letter-spacing: -.03em; color: rgb(var(--v-theme-on-surface)); text-wrap: balance; overflow-wrap: anywhere; }
.lz-mods__lead { margin: .375rem 0 0; font-size: var(--lz-type-component-size); line-height: var(--lz-type-component-line); color: rgb(var(--v-theme-muted)); overflow-wrap: anywhere; }
.lz-mods__tabs { display: inline-flex; max-inline-size: 100%; gap: .25rem; padding: .25rem; margin-block-end: 2rem; border-radius: 12px; background: rgb(var(--v-theme-inset)); }
.lz-mods__tab { display: inline-flex; align-items: center; gap: .5rem; min-inline-size: 0; block-size: 2.5rem; padding-inline: 1rem; border: 0; border-radius: 9px; background: transparent; font: inherit; font-size: var(--lz-type-label-size); font-weight: 500; color: rgb(var(--v-theme-on-surface)); white-space: nowrap; cursor: pointer; }
.lz-mods__tab[aria-selected="true"] { background: rgb(var(--v-theme-surface)); font-weight: 600; box-shadow: 0 1px 2px rgba(var(--v-shadow-key-umbra-color), .08); }
.lz-mods__tab:focus-visible { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: 1px; }
.lz-mods__tab-n { font-size: var(--lz-type-caption-size); font-variant-numeric: tabular-nums; color: rgb(var(--v-theme-muted)); }
@media (max-width: 599px) {
  .lz-mods__head { margin-block-end: 1rem; }
  .lz-mods__tabs { margin-block-end: 1.25rem; }
}
</style>
