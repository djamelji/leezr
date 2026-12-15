<script setup>
import { useCatalogText } from '@/composables/useCatalogText'

const { t, locale } = useI18n()
const { toast } = useAppToast()

import { loadStripe } from '@stripe/stripe-js'
import { formatMoney } from '@/utils/money'
import { useAuthStore } from '@/core/stores/auth'
import { useRuntimeStore } from '@/core/runtime/runtime'
import { usePublicPlans } from '@/composables/usePublicPlans'
import { usePublicFields } from '@/composables/usePublicFields'
import { usePublicMarkets } from '@/composables/usePublicMarkets'
import { usePublicAddons } from '@/composables/usePublicAddons'
import { useAppName } from '@/composables/useAppName'
import { useAnalytics } from '@/composables/useAnalytics'
import { useRegistrationFunnel } from '@/composables/useRegistrationFunnel'
import { useTunnelPersistence } from '@/composables/useTunnelPersistence'
import { useGenerateImageVariant } from '@core/composable/useGenerateImageVariant'
import authV2RegisterIllustrationBorderedDark from '@images/pages/auth-v2-register-illustration-bordered-dark.png'
import authV2RegisterIllustrationBorderedLight from '@images/pages/auth-v2-register-illustration-bordered-light.png'
import authV2RegisterIllustrationDark from '@images/pages/auth-v2-register-illustration-dark.png'
import authV2RegisterIllustrationLight from '@images/pages/auth-v2-register-illustration-light.png'
import authV2MaskDark from '@images/pages/misc-mask-dark.png'
import authV2MaskLight from '@images/pages/misc-mask-light.png'
import { VNodeRenderer } from '@layouts/components/VNodeRenderer'
import { themeConfig } from '@themeConfig'
import RegisterStepIndustry from './_RegisterStepIndustry.vue'
import RegisterStepPlan from './_RegisterStepPlan.vue'
import RegisterStepAddons from './_RegisterStepAddons.vue'
import RegisterStepCompany from './_RegisterStepCompany.vue'
import RegisterStepAccount from './_RegisterStepAccount.vue'
import RegisterStepSummary from './_RegisterStepSummary.vue'
import RegisterStepConvention from './_RegisterStepConvention.vue'
import RegisterStepScope from './_RegisterStepScope.vue'
import RegisterStepPrepared from './_RegisterStepPrepared.vue'
import RegisterStepNeeds from './_RegisterStepNeeds.vue'
import { applyFieldDefaults, companyFieldIssues } from '@/core/fields/companyCreationFieldRules'

definePage({
  meta: {
    layout: 'blank',
    public: true,
    unauthenticatedOnly: true,
  },
})

usePublicTheme()

const appName = useAppName()

const auth = useAuthStore()
const runtime = useRuntimeStore()
const router = useRouter()
const { track } = useAnalytics()
const { moduleName } = useCatalogText()
const funnel = useRegistrationFunnel() // ADR-849 : measured public registration funnel
const persistence = useTunnelPersistence()

// ─── Wizard state ──────────────────────────────────────────
const currentStep = ref(0)

// ADR-918 — DYNAMIC steps : the convention step only when a choice is needed, the sub-sector step only when validated
// provisions depend on it ; offer and options are part of « what Leezr prepared ».
const lookup = ref(null)          // official lookup result (identity, candidates, suggested, needs_choice, establishments)
const lookupLoading = ref(false)
const siret = ref('')
const conventionChoice = ref(null) // convention step : candidate id (string) or 'none'
const conventionConfirmed = ref(false) // « it is my convention », when Leezr proposes ONE
const scopeChoice = ref(null)      // sub-sector slug or 'other'
const scopeProbe = ref(null)       // preview without sub-sector : does the convention need one ?
const preview = ref(null)
const previewLoading = ref(false)

const effectiveConventionId = computed(() => lookup.value?.needs_choice
  ? (conventionChoice.value && conventionChoice.value !== 'none' ? Number(conventionChoice.value) : null)
  : (lookup.value?.suggested ?? null))

const effectiveConfirmed = computed(() => lookup.value?.needs_choice ? !!effectiveConventionId.value : (!!effectiveConventionId.value && conventionConfirmed.value))
const effectiveScope = computed(() => scopeChoice.value && scopeChoice.value !== 'other' ? scopeChoice.value : null)
const scopeNeeded = computed(() => !!effectiveConventionId.value && !!scopeProbe.value?.scope?.required && (scopeProbe.value?.scope?.options || []).length > 0)
const proposedConvention = computed(() => !lookup.value?.needs_choice && lookup.value?.suggested ? (lookup.value.candidates || []).find(c => c.id === lookup.value.suggested) : null)

const STEP_META = {
  industry: { title: 'register.industryStep', subtitle: 'register.industryStepSubtitle', icon: 'tabler-briefcase' },
  company: { title: 'register.companyStep', subtitle: 'register.companyStepSubtitle', icon: 'tabler-building' },
  convention: { title: 'register.intelligent.conventionStep', subtitle: 'register.intelligent.conventionStepSubtitle', icon: 'tabler-scale' },
  scope: { title: 'register.intelligent.scopeStep', subtitle: 'register.intelligent.scopeStepSubtitle', icon: 'tabler-category' },
  prepared: { title: 'register.intelligent.preparedStep', subtitle: 'register.intelligent.preparedStepSubtitle', icon: 'tabler-sparkles' },
  account: { title: 'register.accountStep', subtitle: 'register.accountStepSubtitle', icon: 'tabler-user' },
  summary: { title: 'register.summaryStep', subtitle: 'register.summaryStepSubtitle', icon: 'tabler-check' },
}


// ADR-962.7 (H2) — the trade is chosen on the company screen (one screen less ; nothing removed, nothing moved after)
const stepKeys = computed(() => ['company', ...(lookup.value?.needs_choice ? ['convention'] : []), ...(scopeNeeded.value ? ['scope'] : []), 'prepared', 'account', 'summary'])
const currentKey = computed(() => stepKeys.value[Math.min(currentStep.value, stepKeys.value.length - 1)])
const stepItems = computed(() => stepKeys.value.map(k => ({ title: t(STEP_META[k].title), subtitle: t(STEP_META[k].subtitle), icon: STEP_META[k].icon })))
const goToKey = key => { const i = stepKeys.value.indexOf(key); if (i >= 0) currentStep.value = i }

// ─── Public data ──────────────────────────────────────────
const { plans, jobdomains, billingPolicy, loading: plansLoading, previewModules, fetchPlans, fetchPreview } = usePublicPlans()
const { fields: companyFields, loading: fieldsLoading, fetchFields } = usePublicFields()
const { markets, legalStatuses, loading: marketsLoading, legalStatusesLoading, fetchMarkets, fetchLegalStatuses } = usePublicMarkets()
const { addons, currency: addonCurrency, loading: addonsLoading, fetchAddons } = usePublicAddons()

// ─── Locale detection ────────────────────────────────────
function detectLocaleFromBrowser() {
  const lang = navigator.language || navigator.userLanguage || 'fr'

  return lang.startsWith('fr') ? 'fr' : 'en'
}

function detectMarketFromBrowser(availableMarkets) {
  const lang = navigator.language || navigator.userLanguage || 'fr-FR'
  const parts = lang.split('-')
  const countryCode = (parts[1] || parts[0]).toUpperCase()

  const byCountry = availableMarkets.find(m => m.key === countryCode)
  if (byCountry) return byCountry.key

  const langLower = parts[0].toLowerCase()
  const langToCountry = { fr: 'FR', en: 'GB', de: 'DE', es: 'ES', it: 'IT', nl: 'NL', pt: 'PT' }

  if (langToCountry[langLower]) {
    const byLang = availableMarkets.find(m => m.key === langToCountry[langLower])
    if (byLang) return byLang.key
  }

  return availableMarkets[0]?.key || null
}

onMounted(() => {
  const browserLocale = detectLocaleFromBrowser()

  locale.value = browserLocale
  useCookie('language').value = browserLocale

  fetchPlans().catch(() => toast(t('register.loadError'), 'error'))
  fetchMarkets().catch(() => toast(t('register.loadError'), 'error'))

  track('registration_started', { source: document.referrer || 'direct' })
  funnel.started()

  const saved = persistence.load()
  if (saved) {
    // ADR-918 : the official lookup is not persisted — resume at most on the Company step, where it is re-run
    if (saved.currentStep != null) currentStep.value = 0 // the draft resumes on the first screen (trade + company)
    if (saved.siret) siret.value = saved.siret
    if (saved.selectedJobdomain) selectedJobdomain.value = saved.selectedJobdomain
    if (saved.selectedPlan) selectedPlan.value = saved.selectedPlan
    if (saved.annualToggle != null) annualToggle.value = saved.annualToggle
    if (saved.selectedAddons) { selectedAddons.value = saved.selectedAddons; wantedAddons.value = saved.wantedAddons || saved.selectedAddons }
    if (saved.selectedMarket) selectedMarket.value = saved.selectedMarket
    if (saved.needsSize) needsSize.value = saved.needsSize
    if (saved.needsChosen) needsChosen.value = saved.needsChosen
    if (saved.legalStatusKey) legalStatusKey.value = saved.legalStatusKey
    if (saved.dynamicFieldValues) dynamicFieldValues.value = saved.dynamicFieldValues
    if (saved.billingIsSameAsCompany != null) billingIsSameAsCompany.value = saved.billingIsSameAsCompany
    if (saved.first_name) form.value.first_name = saved.first_name
    if (saved.last_name) form.value.last_name = saved.last_name
    if (saved.email) form.value.email = saved.email
    if (saved.company_name) form.value.company_name = saved.company_name
  }

  // MF-3B — the plan chosen on the public pricing (/register?plan=pro&interval=yearly) ; checked against the loaded plans
  const query = router.currentRoute.value.query
  if (typeof query.plan === 'string') selectedPlan.value = query.plan
  if (query.interval === 'yearly') annualToggle.value = true
})

// ─── Form state ───────────────────────────────────────────
const selectedJobdomain = ref(null)


// ADR-950.2 (G) : a single activity offered is selected for the person (still shown, still changeable)
watch(() => jobdomains.value?.length, n => { if (n === 1 && !selectedJobdomain.value) selectedJobdomain.value = jobdomains.value[0].key })

const selectedMarket = ref(null)
const selectedPlan = ref('starter')
const annualToggle = ref(false)
const legalStatusKey = ref(null)
const dynamicFieldValues = ref({})


// ADR-962.7 (H2) — the SIRET is asked ONCE (the lookup field) : it feeds the company's SIRET field, hidden below
watch(siret, v => {
  const digits = (v || '').replace(/\s/g, '') || null
  if (dynamicFieldValues.value.siret !== digits) dynamicFieldValues.value = { ...dynamicFieldValues.value, siret: digits }
})

// a restored draft (or a lookup) that already holds the SIRET shows it in the one visible field
watch(() => dynamicFieldValues.value.siret, v => { if (v && !(siret.value || '').trim()) siret.value = v })

const selectedAddons = ref([])

// Retour propriétaire — the needs (team size, chosen needs) and the options the person asked for, kept across plan changes
const needsSize = ref(null)
const needsChosen = ref([])
const wantedAddons = ref([])

// MF-3A (R-047) — an option whose activation also activates a PAID module brings it along, ticked and said (« nécessaire
// à … ») : nothing is billed that was not shown and accepted. Unticking a needed module unticks what needs it.
const requiresOf = key => addons.value.find(a => a.key === key)?.requires || []

watch(selectedAddons, (now, before) => {
  const removed = (before || []).filter(k => !now.includes(k))
  const kept = now.filter(k => !requiresOf(k).some(r => removed.includes(r)))
  const next = [...new Set(kept.flatMap(k => [k, ...requiresOf(k)]))]
  if (next.length !== now.length || next.some(k => !now.includes(k)))
    selectedAddons.value = next
})

const billingIsSameAsCompany = ref(true)

const form = ref({
  first_name: '',
  last_name: '',
  email: '',
  password: '',
  company_name: '',
})

const isLoading = ref(false)
const errorMessage = ref('')
const errors = ref({})

// ─── Stripe payment state (ADR-302) ─────────────────────
const paymentPhase = ref(false)
const cardError = ref('')
const isConfirmingPayment = ref(false)
const paymentSuccess = ref(false)
let stripe = null
let cardElement = null
const pendingCheckout = ref(null)

// ADR-964.1 — registration convergence : the first period of a paid subscription without trial is settled through the
// SAME spend intent as everywhere else (canonical quote : plan + chosen modules + coupon + tax, 3-D Secure, one invoice,
// one payment, activation by the server once paid). The amount shown to pay is the quote's, never a local sum.
const firstPeriod = ref(null)

const needsPayment = computed(() => hasCost.value)

// ─── Persistence auto-save & step tracking ──────────────
let stepEnteredAt = Date.now()
const stepName = i => stepKeys.value[i] ?? String(i)

watch(currentStep, (newStep, oldStep) => {
  const durationMs = Date.now() - stepEnteredAt

  if (oldStep != null)
    track('registration_step_completed', { step: oldStep, step_name: stepName(oldStep), duration_ms: durationMs })
  funnel.moved(oldStep, newStep) // forward moves only
  track('registration_step_viewed', { step: newStep, step_name: stepName(newStep) })
  stepEnteredAt = Date.now()
})

const tunnelState = computed(() => ({
  currentStep: currentStep.value,
  selectedJobdomain: selectedJobdomain.value,
  selectedPlan: selectedPlan.value,
  annualToggle: annualToggle.value,
  selectedAddons: selectedAddons.value,
  wantedAddons: wantedAddons.value,
  needsSize: needsSize.value,
  needsChosen: needsChosen.value,
  selectedMarket: selectedMarket.value,
  legalStatusKey: legalStatusKey.value,
  dynamicFieldValues: dynamicFieldValues.value,
  billingIsSameAsCompany: billingIsSameAsCompany.value,
  first_name: form.value.first_name,
  last_name: form.value.last_name,
  email: form.value.email,
  company_name: form.value.company_name,
  siret: siret.value,
}))

persistence.autoSave(tunnelState)

if (typeof window !== 'undefined') {
  window.addEventListener('beforeunload', () => {
    if (!paymentSuccess.value)
      track('registration_abandoned', { step: currentStep.value, step_name: stepName(currentStep.value) })
  })
}

// ─── Reactive data fetching ──────────────────────────────
const languageCookie = useCookie('language')

watch([selectedJobdomain, selectedMarket], async ([jd, mk]) => {
  if (jd) {
    const market = markets.value.find(m => m.key === mk)
    const marketLocale = market?.locale?.substring(0, 2) || 'fr'

    locale.value = marketLocale
    languageCookie.value = marketLocale

    await nextTick()
    await fetchFields(jd, mk)

    const newCodes = new Set(companyFields.value.map(f => f.code))
    const pruned = {}

    for (const [k, v] of Object.entries(dynamicFieldValues.value)) {
      if (newCodes.has(k))
        pruned[k] = v
    }

    // ADR-835 : default values configured in Platform (catalog or JobDomain) pre-filled, never over a typed value
    dynamicFieldValues.value = applyFieldDefaults(companyFields.value, pruned)
  }
  if (mk) {
    await fetchLegalStatuses(mk)
    if (!legalStatuses.value.find(ls => ls.key === legalStatusKey.value))
      legalStatusKey.value = null
  }
})

watch([selectedJobdomain, selectedPlan], ([jd, plan]) => {
  if (jd && plan)
    fetchPreview(jd, plan)
})

watch(selectedPlan, planKey => {
  if (!planKey) return
  const plan = plans.value.find(p => p.key === planKey)

  track('plan_selected', {
    plan_key: planKey,
    interval: annualToggle.value ? 'yearly' : 'monthly',
    price: plan ? (annualToggle.value ? plan.price_yearly : plan.price_monthly) : 0,
    trial_days: plan?.trial_days || 0,
  })
})

// Retour propriétaire — what the person ASKED for (needs applied, options ticked) is kept across plan changes : the
// options are recalculated against the new plan's offer once it is loaded (price, inclusion, availability), never cleared.
// Only another trade or market starts the choice again (a different offer altogether).
const addonNames = ref({}) // the names seen, to say an option the current plan does not offer
let reconciling = false

watch(selectedAddons, now => {
  if (reconciling || addonsLoading.value) return

  // ticked / unticked by the person : the offered part is the selection, the part this plan does not offer is kept
  wantedAddons.value = [...new Set([...now, ...wantedAddons.value.filter(k => !addons.value.some(a => a.key === k))])]
})

watch([selectedJobdomain, selectedMarket], (now, before) => {
  if (now.some((v, i) => before[i] && v !== before[i])) {
    wantedAddons.value = []
    selectedAddons.value = []
  }
})

watch([selectedJobdomain, selectedPlan, selectedMarket], ([jd, plan, mk]) => {
  if (jd && plan)
    fetchAddons(jd, plan, mk)
})

watch(markets, mks => {
  if (!mks.length) return
  if (!selectedMarket.value)
    selectedMarket.value = detectMarketFromBrowser(mks)
})

const emailManuallyEdited = ref(false)

watch(() => dynamicFieldValues.value.billing_email, email => {
  if (email && !emailManuallyEdited.value)
    form.value.email = email
})

// ─── Computed helpers ────────────────────────────────────
const addonsTotalPrice = computed(() => {
  return addons.value
    .filter(a => selectedAddons.value.includes(a.key))
    .reduce((sum, a) => sum + a.price, 0)
})

// ADR-950.2 : the convention recalled in the summary (IDCC · name), from the candidates the lookup returned
const summaryConvention = computed(() => {
  const c = (lookup.value?.candidates || []).find(x => x.id === effectiveConventionId.value)

  return c ? `IDCC ${String(c.idcc).padStart(4, '0')} · ${c.name}` : null
})

const selectedAddonLabels = computed(() => {
  return addons.value
    .filter(a => selectedAddons.value.includes(a.key))
    .map(a => moduleName(a.key, a.name)) // ADR-950.2 (G) : the same name as on the previous step
})

const selectedJobdomainLabel = computed(() => {
  const jd = jobdomains.value.find(j => j.key === selectedJobdomain.value)

  return jd?.label || selectedJobdomain.value || '—'
})

const selectedMarketLabel = computed(() => {
  const mk = markets.value.find(m => m.key === selectedMarket.value)

  return mk?.name || selectedMarket.value || '—'
})

const selectedMarketData = computed(() =>
  markets.value.find(m => m.key === selectedMarket.value),
)

const marketDialCode = computed(() => selectedMarketData.value?.dial_code || '+33')

const selectedPlanData = computed(() => plans.value.find(p => p.key === selectedPlan.value))

const selectedLegalStatusLabel = computed(() => {
  const ls = legalStatuses.value.find(l => l.key === legalStatusKey.value)

  return ls ? `${ls.name}` : '—'
})

const planPrice = computed(() => {
  const plan = selectedPlanData.value

  if (!plan)
    return 0

  return annualToggle.value ? Math.round(plan.price_yearly / 12 * 100) : plan.price_monthly * 100
})

const displayPrice = computed(() => formatMoney(planPrice.value))

const totalMonthlyPrice = computed(() => planPrice.value + addonsTotalPrice.value)

const hasCost = computed(() => totalMonthlyPrice.value > 0)

const hasTrial = computed(() => {
  const plan = selectedPlanData.value

  return plan?.trial_days > 0
})

// ADR-964.1 — a free trial is never charged before its end (the « immediate » trial charge was retired)
const trialChargeImmediate = computed(() => false)

// ADR-934.7 : during a deferred trial NOTHING is charged today — the add-ons are billed with the first post-trial
// renewal (server : AddonBillingListener, ADR-328 S5), never at signup
const immediatePaymentAmount = computed(() => {
  if (!hasTrial.value)
    return firstPeriod.value?.needed ? firstPeriod.value.quote.total : totalMonthlyPrice.value
  
  return 0
})

const needsImmediatePayment = computed(() => immediatePaymentAmount.value > 0)

const filledDynamicFields = computed(() => {
  return companyFields.value
    .filter(f => dynamicFieldValues.value[f.code])
    .map(f => ({ label: f.label, value: dynamicFieldValues.value[f.code] }))
})

// ─── Step validation ─────────────────────────────────────
// ADR-835 : company fields checked with the SAME rule as the server and the Platform wizard (required, length,
// format) — the sign-up never discovers a missing field only at the end.
const companyFieldMessages = computed(() => {
  const issues = companyFieldIssues(companyFields.value, dynamicFieldValues.value)
  const fmt = (key, list) => list.length ? [t(`register.companyFields.${key}`, { fields: list.join(', ') })] : []

  return [...fmt('requiredMissing', issues.missing), ...fmt('tooLong', issues.tooLong), ...fmt('invalidFormat', issues.invalid)]
})

const serverFieldErrors = computed(() => Object.entries(errors.value || {})
  .filter(([key]) => key.startsWith('dynamic_fields.'))
  .flatMap(([, list]) => [].concat(list)))

const canAdvance = computed(() => {
  switch (currentKey.value) {
  case 'company': return !!selectedJobdomain.value && !!form.value.company_name && !!selectedMarket.value && !fieldsLoading.value && companyFieldMessages.value.length === 0 && !lookupLoading.value
  case 'convention': return !!conventionChoice.value
  case 'scope': return !!scopeChoice.value
  case 'prepared': return !!selectedPlan.value && !previewLoading.value
  case 'account': return !!(form.value.first_name && form.value.last_name && form.value.email && form.value.password)
  default: return true
  }
})

// ── ADR-918 : official lookup, sub-sector probe and preview ──
const companyFieldCodes = computed(() => new Set(companyFields.value.map(f => f.code)))
async function runLookup() {
  if (!selectedJobdomain.value || !selectedMarket.value) return
  lookupLoading.value = true
  try {
    const digits = (siret.value || dynamicFieldValues.value.siret || '').replace(/\D/g, '')

    // ADR-950.2 (G) : the SIRET typed in the search box is the company's SIRET — never typed twice, registry or not
    if (digits && companyFieldCodes.value.has('siret') && !dynamicFieldValues.value.siret)
      dynamicFieldValues.value = { ...dynamicFieldValues.value, siret: digits }
    lookup.value = await $api('/register/lookup', { method: 'POST', body: { jobdomain_key: selectedJobdomain.value, market_key: selectedMarket.value, siret: digits || undefined,
      // ADR-959 : the activity code typed by hand refines the convention like the one the registry returns
      activity_code: (dynamicFieldValues.value.naf_code || '').trim() || undefined } })

    const id = lookup.value?.identity
    if (id) {
      if (!form.value.company_name) form.value.company_name = id.name || ''
      const fill = { siret: id.siret, legal_name: id.name, company_address: id.address, company_postal_code: id.postal_code, company_city: id.city, naf_code: lookup.value.activity_code }
      for (const [code, v] of Object.entries(fill))
        if (v && companyFieldCodes.value.has(code) && !dynamicFieldValues.value[code]) dynamicFieldValues.value = { ...dynamicFieldValues.value, [code]: v }
    }
    if (lookup.value?.suggested && !lookup.value.needs_choice) conventionChoice.value = null
  }
  catch { lookup.value = { registry: 'unavailable', candidates: [], suggested: null, needs_choice: false, establishments: [] } }
  finally { lookupLoading.value = false }
}

const previewBody = scope => ({ jobdomain_key: selectedJobdomain.value, market_key: selectedMarket.value, plan_key: selectedPlan.value || 'starter',
  convention_collective_id: effectiveConventionId.value || undefined, convention_scope: scope || undefined })

async function probeScope() {
  scopeProbe.value = effectiveConventionId.value ? await $api('/register/preview', { method: 'POST', body: previewBody(null) }).catch(() => null) : null
}
async function loadPreview() {
  previewLoading.value = true
  try { preview.value = await $api('/register/preview', { method: 'POST', body: previewBody(effectiveScope.value) }); preselectNeededFreeOptions() }
  catch { preview.value = null }
  finally { previewLoading.value = false }
}

// ADR-964.1 — a paid plan WITHOUT trial is paid today : its billing address is needed now (the server refuses it
// otherwise). Checked as soon as the offer is chosen, never discovered at the payment step ; the billing e-mail defaults
// to the account e-mail (server side), the address is prefilled by the official lookup when there is one.
const billingIdentityMissing = computed(() => {
  if (!hasCost.value || hasTrial.value) return []

  const prefix = billingIsSameAsCompany.value ? 'company' : 'billing'

  return ['address', 'postal_code', 'city'].map(f => `${prefix}_${f}`).filter(code => !String(dynamicFieldValues.value[code] || '').trim())
})

async function goNext() {
  const key = currentKey.value
  if (key === 'company') { errors.value = {}; errorMessage.value = ''; await runLookup(); await probeScope() }
  if (key === 'convention') await probeScope()
  if (key === 'prepared' && billingIdentityMissing.value.length) {
    errors.value = { 'dynamic_fields.billing_identity': [t('register.billingIdentityRequired')] } // one message for the address
    errorMessage.value = t('register.billingIdentityRequired')
    goToKey('company')

    return
  }
  currentStep.value++
  if (currentKey.value === 'prepared') await loadPreview()
}
watch([selectedPlan, effectiveScope], () => { if (currentKey.value === 'prepared') loadPreview() })

// ─── Submit ──────────────────────────────────────────────
const handleRegister = async () => {
  isLoading.value = true
  errorMessage.value = ''
  errors.value = {}

  try {
    const data = await auth.register({
      first_name: form.value.first_name,
      last_name: form.value.last_name,
      email: form.value.email,
      password: form.value.password,
      company_name: form.value.company_name,
      jobdomain_key: selectedJobdomain.value || undefined,
      plan_key: selectedPlan.value || undefined,

      // ADR-918 : only a CONFIRMED convention is recorded ; its sub-sector with it
      convention_collective_id: effectiveConventionId.value || undefined,
      convention_confirmed: effectiveConfirmed.value,
      convention_scope: effectiveConfirmed.value ? (effectiveScope.value || undefined) : undefined,
      billing_interval: annualToggle.value ? 'yearly' : 'monthly',
      market_key: selectedMarket.value || undefined,
      legal_status_key: legalStatusKey.value || undefined,
      dynamic_fields: dynamicFieldValues.value,
      addon_keys: selectedAddons.value.length > 0 ? selectedAddons.value : undefined,
      billing_same_as_company: billingIsSameAsCompany.value,
      coupon_code: summaryRef.value?.couponCode || undefined,
      'quote_hash': summaryRef.value?.quoteHash || undefined, // MF-3A : the terms shown and accepted
    }, funnel.journeyId()) // ADR-849 : journey id of the measured funnel

    funnel.finished()

    if (data.checkout?.mode === 'embedded' && data.checkout?.client_secret) {
      pendingCheckout.value = {
        client_secret: data.checkout.client_secret,
        publishable_key: data.checkout.publishable_key,
        subscription_id: data.checkout.subscription_id,
        trial_charge_timing: data.checkout.trial_charge_timing || null,
      }
      paymentPhase.value = true
      if (!hasTrial.value)
        firstPeriod.value = await $api('/billing/subscription/settlement').catch(() => null)
      isLoading.value = false
      await mountStripeCard()

      return
    }

    track('registration_completed', {
      plan: selectedPlan.value,
      interval: annualToggle.value ? 'yearly' : 'monthly',
      has_trial: hasTrial.value,
      addons_count: selectedAddons.value.length,
    })
    persistence.clear()
    runtime.teardown()
    await runtime.boot('company')
    toast(t('register.registrationSuccess'), 'success')

    // MF-3A — the account exists but the payment provider did not answer : nothing was charged, the payment is resumed
    // from the billing page (idempotent checkout)
    if (data.checkout_pending) {
      toast(t('register.checkoutPending'), 'warning')
      await router.replace({ name: 'company-billing-tab', params: { tab: 'plan' } })

      return
    }
    await router.replace('/home')
  }
  catch (error) {
    if (error?.data?.errors) {
      errors.value = error.data.errors

      // Navigate to the account step if field errors exist there
      if (errors.value.email || errors.value.password || errors.value.first_name || errors.value.last_name)
        goToKey('account')

      // ADR-835 : a refused company field brings back to the Company step, where it is explained
      if (Object.keys(errors.value).some(key => key.startsWith('dynamic_fields.') || key === 'company_name'))
        goToKey('company')

      // Show a friendly summary instead of Laravel's generic "(and N more errors)" — ADR-851 : a promo code refused by
      // the server keeps the person on the summary with the server's reason
      errorMessage.value = errors.value.coupon_code ? errors.value.coupon_code[0] : t('register.pleaseCorrectErrors')

      // MF-3A — refused terms (changed since shown, or an option that cannot be chosen) : said as such, the summary is
      // recomputed — nothing was created
      const termsError = errors.value.quote_hash?.[0] || errors.value.addon_keys?.[0]
      if (termsError) {
        errorMessage.value = termsError
        summaryRef.value?.refreshEstimate?.()
      }
    }
    else {
      errorMessage.value = error?.data?.message || t('auth.registrationFailed')
    }
  }
  finally {
    isLoading.value = false
  }
}

// ─── Stripe Payment (ADR-302) ───────────────────────────
const selectedPaymentMethod = ref('card')
let ibanElement = null
const sepaName = ref('')
const sepaEmail = ref('')
const summaryRef = ref(null)

const stripeElementStyle = computed(() => {
  const isDark = document.documentElement.classList.contains('dark') || window.matchMedia('(prefers-color-scheme: dark)').matches

  return {
    base: {
      fontSize: '16px',
      fontFamily: '"Public Sans", sans-serif',
      color: isDark ? '#e7e3fc' : '#424242',
      '::placeholder': { color: isDark ? '#6e6b7b' : '#aab7c4' },
      iconColor: isDark ? '#e7e3fc' : '#424242',
    },
    invalid: { color: '#ff4c51' },
  }
})

const mountStripeCard = async () => {
  if (!pendingCheckout.value?.publishable_key) return

  stripe = await loadStripe(pendingCheckout.value.publishable_key)

  const elements = stripe.elements()

  await nextTick()

  cardElement = elements.create('card', {
    hidePostalCode: true,
    style: stripeElementStyle.value,
  })

  cardElement.mount(summaryRef.value.cardElementRef)
}

const switchToSepa = async () => {
  track('payment_method_selected', { method: 'sepa_debit' })
  selectedPaymentMethod.value = 'sepa_debit'
  if (cardElement) {
    cardElement.unmount()
    cardElement = null
  }
  await nextTick()
  if (!stripe) return

  const elements = stripe.elements()

  ibanElement = elements.create('iban', {
    supportedCountries: ['SEPA'],
    style: stripeElementStyle.value,
  })
  ibanElement.mount(summaryRef.value.ibanElementRef)
}

const switchToCard = async () => {
  track('payment_method_selected', { method: 'card' })
  selectedPaymentMethod.value = 'card'
  if (ibanElement) {
    ibanElement.unmount()
    ibanElement = null
  }
  await nextTick()
  if (!stripe) return

  const elements = stripe.elements()

  cardElement = elements.create('card', {
    hidePostalCode: true,
    style: stripeElementStyle.value,
  })
  cardElement.mount(summaryRef.value.cardElementRef)
}

const handleSwitchPaymentMethod = method => {
  if (method === 'sepa_debit')
    switchToSepa()
  else
    switchToCard()
}

// Accept the canonical quote → the server creates the spend intent + PaymentIntent → the card is confirmed with Stripe
// (3-D Secure) → the server re-reads the payment and activates. A refusal keeps the subscription pending : the same
// quote can be paid again. Returns false when the payment did not go through (message shown).
const settleFirstPeriodByCard = async () => {
  let res
  try {
    // eslint-disable-next-line camelcase -- API field
    res = await $api('/billing/subscription/settle', { method: 'POST', body: { quote_hash: firstPeriod.value.quote_hash } })
  }
  catch (e) {
    cardError.value = e?.data?.message || t('register.paymentFailed')
    if (e?.data?.quote) firstPeriod.value = await $api('/billing/subscription/settlement').catch(() => firstPeriod.value)

    return false
  }
  const readState = async () => (await $api(`/billing/spend-intents/${res.intent.id}/confirm`, { method: 'POST' })).intent

  // eslint-disable-next-line camelcase -- Stripe field
  const { error } = await stripe.confirmCardPayment(res.client_secret, { payment_method: { card: cardElement } })
  if (error) {
    await readState().catch(() => {})
    cardError.value = error.message
    track('payment_failed', { error: error.code || error.message, method: 'card' })

    return false
  }
  for (let attempt = 0; attempt < 10; attempt++) {
    const intent = await readState().catch(() => null)
    if (intent?.status === 'fulfilled' || intent?.status === 'paid')
      return true // paid : activated now, or by the reconciliation — never charged again
    await new Promise(resolve => setTimeout(resolve, 1500))
  }

  return true // still processing : the server finishes it (webhook / task), the Billing page shows the state
}

const confirmPayment = async () => {
  if (!stripe || !pendingCheckout.value?.client_secret) return

  isConfirmingPayment.value = true
  cardError.value = ''

  track('payment_initiated', {
    amount: immediatePaymentAmount.value,
    method: selectedPaymentMethod.value,
    has_trial: hasTrial.value,
  })

  try {
    let result

    if (selectedPaymentMethod.value === 'sepa_debit') {
      if (!ibanElement || !sepaName.value.trim() || !sepaEmail.value.trim()) {
        cardError.value = t('register.sepaFieldsRequired')

        return
      }
      result = await stripe.confirmSepaDebitSetup(pendingCheckout.value.client_secret, {
        payment_method: {
          sepa_debit: ibanElement,
          billing_details: { name: sepaName.value, email: sepaEmail.value },
        },
      })
    } else if (!hasTrial.value && firstPeriod.value?.needed && !firstPeriod.value.decision?.allowed && !firstPeriod.value.immediate_available) {
      // an absolute block (e.g. billing identity missing) : its reason, never a payment that would bypass it
      cardError.value = firstPeriod.value.decision?.message || t('register.paymentFailed')

      return
    } else if (!hasTrial.value && firstPeriod.value?.needed && firstPeriod.value.immediate_available) {
      if (!cardElement) return
      if (!await settleFirstPeriodByCard()) return
    } else {
      if (!cardElement) return
      result = await stripe.confirmCardSetup(pendingCheckout.value.client_secret, {
        payment_method: { card: cardElement },
      })
    }

    if (result?.error) {
      cardError.value = result.error.message
      track('payment_failed', { error: result.error.code || result.error.message, method: selectedPaymentMethod.value })

      return
    }

    if (result)
      await auth.confirmRegistrationPayment(result.setupIntent.payment_method, pendingCheckout.value.subscription_id)

    paymentSuccess.value = true

    track('payment_succeeded', {
      amount: immediatePaymentAmount.value,
      method: selectedPaymentMethod.value,
      subscription_id: pendingCheckout.value.subscription_id,
    })
    track('registration_completed', {
      plan: selectedPlan.value,
      interval: annualToggle.value ? 'yearly' : 'monthly',
      has_trial: hasTrial.value,
      addons_count: selectedAddons.value.length,
    })
    persistence.clear()

    runtime.teardown()
    await runtime.boot('company')
    toast(t('register.registrationSuccess'), 'success')
    await router.replace('/home')
  }
  catch (e) {
    cardError.value = e?.data?.message || e?.message || t('register.paymentFailed')
    track('payment_failed', { error: e?.message || 'unknown', method: selectedPaymentMethod.value })
  }
  finally {
    isConfirmingPayment.value = false
  }
}

// ADR-951 (owner decision, revises ADR-918 « never pre-ticked » for FREE options only) : an option the trade's
// convention needs and that costs nothing today is preselected — with its conditions shown ; never a paid one, and
// never again once the person touched the options
const addonsTouched = ref(false)

const preselectNeededFreeOptions = () => {
  if (addonsTouched.value) return
  for (const o of preview.value?.needs_options || []) {
    const a = addons.value.find(x => x.key === o.key)
    if (a && !a.price && !selectedAddons.value.includes(a.key)) selectedAddons.value = [...selectedAddons.value, a.key]
  }
}

// MF-3B — the recommendation (team size + needs) is applied only on the person's click ; a plan change reloads the
// options (and clears the choice), so the recommended options are ticked once the new plan's options are loaded
const pendingRecommendation = ref(null)

const applyRecommendation = ({ plan, modules, size, needs }) => {
  addonsTouched.value = true
  track('recommendation_applied', { plan_key: plan, modules_count: modules.length, size, needs_count: needs.length })
  wantedAddons.value = [...new Set([...wantedAddons.value, ...modules])]
  if (selectedPlan.value === plan) {
    selectedAddons.value = [...new Set([...selectedAddons.value, ...modules])]

    return
  }
  pendingRecommendation.value = modules
  selectedPlan.value = plan
}

// the new plan's offer is loaded : the wish is re-applied to it (the server's offer decides price and availability ;
// the requirements come along through the watcher above, the same closure the quote applies)
watch([addons, addonsLoading], ([list, loading]) => {
  if (loading) return
  for (const a of list) addonNames.value[a.key] = a.name
  const offered = k => list.some(a => a.key === k)
  const wish = [...new Set([...wantedAddons.value, ...(pendingRecommendation.value || [])])]

  reconciling = true
  selectedAddons.value = wish.filter(offered)
  nextTick(() => { reconciling = false })
  pendingRecommendation.value = null
})

// asked for, not offered with the chosen plan : said (never removed silently), back with a plan that offers them ; a module
// the trade starts with on this plan is not missing, it is included (the public preview says so)
const unavailableAddons = computed(() => addonsLoading.value ? [] : wantedAddons.value
  .filter(k => !addons.value.some(a => a.key === k) && !previewModules.value.some(m => m.key === k))
  .map(k => ({ key: k, name: moduleName(k, addonNames.value[k] || k) })))

const onAddonToggled = ({ key, action, price }) => {
  addonsTouched.value = true
  track('addon_toggled', { addon_key: key, action, price })
}

const imageVariant = useGenerateImageVariant(authV2RegisterIllustrationLight, authV2RegisterIllustrationDark, authV2RegisterIllustrationBorderedLight, authV2RegisterIllustrationBorderedDark, true)
const authThemeMask = useGenerateImageVariant(authV2MaskLight, authV2MaskDark)
</script>

<template>
  <RouterLink to="/">
    <div class="auth-logo d-flex align-center gap-x-3">
      <VNodeRenderer :nodes="themeConfig.app.logo" />
    </div>
  </RouterLink>

  <VRow
    no-gutters
    class="auth-wrapper bg-surface auth-wrapper--split"
  >
    <VCol
      md="4"
      class="d-none d-md-flex auth-illustration-col"
    >
      <div class="position-relative bg-background w-100 me-0">
        <div
          class="d-flex flex-column align-center justify-center w-100 h-100 register-hero-col"
          style="padding-inline: 40px;"
        >
          <!-- Hero value proposition -->
          <div
            class="register-hero text-center mb-6"
            style="max-inline-size: 360px;"
          >
            <h4 class="text-h4 font-weight-bold mb-2">
              {{ t('register.hero.title') }}
            </h4>
            <p class="text-body-1 text-medium-emphasis mb-4">
              {{ t('register.hero.subtitle') }}
            </p>

            <!--
              MF-3B — the offer being built, always in view : plan, options, monthly total (the summary step stays the
              authority : tax, coupon and what is due today are computed there by the server) 
            -->
            <VCard
              v-if="selectedPlanData"
              class="text-start mt-2"
              data-test="register-live-offer"
            >
              <VCardItem class="pb-2">
                <VCardTitle class="text-body-1 font-weight-medium">
                  {{ t('register.liveOffer.title') }}
                </VCardTitle>
                <template #append>
                  <VBtn
                    v-if="currentKey !== 'prepared' && stepKeys.indexOf(currentKey) > stepKeys.indexOf('prepared')"
                    variant="text"
                    size="small"
                    @click="goToKey('prepared')"
                  >
                    {{ t('register.liveOffer.change') }}
                  </VBtn>
                </template>
              </VCardItem>
              <VCardText class="pt-0">
                <div class="d-flex justify-space-between text-body-2 mb-1">
                  <span class="font-weight-medium">{{ selectedPlanData.name }}</span>
                  <span>{{ displayPrice }}</span>
                </div>
                <div
                  v-for="a in addons.filter(x => selectedAddons.includes(x.key))"
                  :key="a.key"
                  class="d-flex justify-space-between text-body-2 text-medium-emphasis mb-1"
                >
                  <span>+ {{ moduleName(a.key, a.name) }}</span>
                  <span>{{ a.price ? formatMoney(a.price) : t('register.liveOffer.included') }}</span>
                </div>
                <VDivider class="my-2" />
                <div class="d-flex justify-space-between align-baseline">
                  <span class="text-body-2">{{ t('register.liveOffer.total') }}</span>
                  <span
                    class="text-h5 font-weight-bold text-primary"
                    data-test="register-live-offer-total"
                  >{{ formatMoney(totalMonthlyPrice) }}</span>
                </div>
                <div class="text-caption text-medium-emphasis text-end">
                  {{ t('register.liveOffer.perMonthExcl') }}
                </div>
                <VChip
                  v-if="hasTrial"
                  color="success"
                  size="small"
                  label
                  prepend-icon="tabler-gift"
                  class="mt-3"
                >
                  {{ t('register.liveOffer.trial', { n: selectedPlanData.trial_days }) }}
                </VChip>
              </VCardText>
            </VCard>
          </div>

          <VImg
            v-if="!selectedPlanData"
            max-width="320"
            :src="imageVariant"
            class="auth-illustration mb-2"
          />
        </div>

        <img
          class="auth-footer-mask flip-in-rtl"
          :src="authThemeMask"
          alt="auth-footer-mask"
          height="280"
          width="100"
        >
      </div>
    </VCol>

    <VCol
      cols="12"
      md="8"
      class="auth-card-v2 d-flex align-center justify-center pa-10 auth-form-col"
    >
      <VCard
        flat
        class="mt-12 mt-sm-10"
        :max-width="850"
      >
        <AppStepper
          v-model:current-step="currentStep"
          :items="stepItems"
          :direction="$vuetify.display.smAndUp ? 'horizontal' : 'vertical'"
          icon-size="22"
          class="stepper-icon-step-bg mb-8"
          :is-active-step-valid="canAdvance"
        />

        <VWindow
          :model-value="currentKey"
          class="disable-tab-transition"
        >
          <!-- Activity -->
          <!-- Trade + company (ADR-962.7 : one screen ; + ADR-918 official lookup by SIRET) -->
          <VWindowItem value="company">
            <RegisterStepIndustry
              v-model:selected-jobdomain="selectedJobdomain"
              :jobdomains="jobdomains"
              :loading="plansLoading"
            />
            <VDivider class="my-6" />
            <VCard
              variant="tonal"
              color="primary"
              class="mb-6"
              data-test="register-lookup"
            >
              <VCardText>
                <div class="text-h6 mb-1">
                  {{ t('register.intelligent.lookupTitle') }}
                </div>
                <p class="text-body-2 mb-3">
                  {{ t('register.intelligent.lookupIntro') }}
                </p>
                <div class="d-flex flex-wrap gap-3 align-start">
                  <AppTextField
                    v-model="siret"
                    :label="t('register.intelligent.siret')"
                    placeholder="123 456 789 00012"
                    class="flex-grow-1"
                    style="min-inline-size: 220px;"
                    data-test="register-siret"
                    @keyup.enter="runLookup"
                  />
                  <VBtn
                    :loading="lookupLoading"
                    :disabled="!selectedJobdomain || (siret || '').replace(/\D/g, '').length < 9"
                    class="mt-sm-6"
                    data-test="register-lookup-btn"
                    @click="runLookup"
                  >
                    {{ t('register.intelligent.lookupBtn') }}
                  </VBtn>
                </div>
                <VAlert
                  v-if="lookup && lookup.registry === 'found' && lookup.identity"
                  type="success"
                  variant="tonal"
                  density="compact"
                  class="mt-3"
                  data-test="register-lookup-found"
                >
                  {{ t('register.intelligent.lookupFound', { name: lookup.identity.name, city: lookup.identity.city || '' }) }}
                  <span v-if="lookup.candidates.length"> {{ t('register.intelligent.lookupConventions', { n: lookup.candidates.length }) }}</span>
                </VAlert>
                <VAlert
                  v-else-if="lookup && ['not_found', 'unavailable'].includes(lookup.registry)"
                  type="info"
                  variant="tonal"
                  density="compact"
                  class="mt-3"
                >
                  {{ t('register.intelligent.lookup_' + lookup.registry) }}
                </VAlert>
              </VCardText>
            </VCard>
            <RegisterStepCompany
              v-model:company-name="form.company_name"
              v-model:selected-market="selectedMarket"
              v-model:legal-status-key="legalStatusKey"
              v-model:dynamic-field-values="dynamicFieldValues"
              v-model:billing-is-same-as-company="billingIsSameAsCompany"
              fold-optional
              :company-fields="companyFields"
              :markets="markets"
              :legal-statuses="legalStatuses"
              :markets-loading="marketsLoading"
              :legal-statuses-loading="legalStatusesLoading"
              :fields-loading="fieldsLoading"
              :market-dial-code="marketDialCode"
              :errors="errors"
              :hidden-codes="['siret']"
            />
            <VAlert
              v-if="selectedJobdomain && !fieldsLoading && (companyFieldMessages.length || serverFieldErrors.length)"
              type="warning"
              variant="tonal"
              class="mt-4"
              data-testid="register-company-fields"
            >
              <div
                v-for="msg in [...companyFieldMessages, ...serverFieldErrors]"
                :key="msg"
              >
                {{ msg }}
              </div>
            </VAlert>
          </VWindowItem>

          <!-- ADR-918 : convention, only when a choice is needed -->
          <VWindowItem
            v-if="stepKeys.includes('convention')"
            value="convention"
          >
            <RegisterStepConvention
              v-model:choice="conventionChoice"
              :candidates="lookup?.candidates || []"
              :establishments="lookup?.establishments || []"
            />
          </VWindowItem>

          <!-- ADR-918 : sub-sector, only when validated provisions depend on it -->
          <VWindowItem
            v-if="stepKeys.includes('scope')"
            value="scope"
          >
            <RegisterStepScope
              v-model:scope="scopeChoice"
              :options="scopeProbe?.scope?.options || []"
              :convention-name="scopeProbe?.convention?.name || ''"
            />
          </VWindowItem>

          <!-- ADR-918 : what Leezr prepared, with the offer and its options (never pre-ticked) -->
          <VWindowItem value="prepared">
            <RegisterStepNeeds
              v-model:size="needsSize"
              v-model:needs="needsChosen"
              :plans="plans"
              :addons="addons"
              :selected-plan="selectedPlan"
              :selected-addons="selectedAddons"
              @apply="applyRecommendation"
            />
            <VDivider class="my-6" />
            <RegisterStepPrepared
              v-model:confirmed="conventionConfirmed"
              :preview="preview"
              :loading="previewLoading"
              :proposed="proposedConvention"
              :selected-addons="selectedAddons"
            />
            <VDivider class="my-6" />
            <RegisterStepPlan
              v-model:selected-plan="selectedPlan"
              v-model:annual-toggle="annualToggle"
              :plans="plans"
              :preview-modules="previewModules"
            />
            <VAlert
              v-if="unavailableAddons.length"
              type="warning"
              variant="tonal"
              class="mt-4"
              data-test="register-options-unavailable"
            >
              {{ t('register.optionsUnavailable', { plan: selectedPlanData?.name || '', list: unavailableAddons.map(a => a.name).join(', ') }) }}
            </VAlert>
            <template v-if="addons.length">
              <VDivider class="my-6" />
              <RegisterStepAddons
                v-model:selected-addons="selectedAddons"
                :addons="addons"
                :loading="addonsLoading"
                @addon-toggled="onAddonToggled"
              />
            </template>
          </VWindowItem>

          <!-- Account -->
          <VWindowItem value="account">
            <RegisterStepAccount
              v-model:first-name="form.first_name"
              v-model:last-name="form.last_name"
              v-model:email="form.email"
              v-model:password="form.password"
              :error-message="errorMessage"
              :errors="errors"
              @clear-error="errorMessage = ''"
              @email-edited="emailManuallyEdited = true"
            />
          </VWindowItem>

          <!-- Summary -->
          <VWindowItem value="summary">
            <RegisterStepSummary
              ref="summaryRef"
              :selected-jobdomain-label="selectedJobdomainLabel"
              :selected-plan-data="selectedPlanData"
              :annual-toggle="annualToggle"
              :display-price="displayPrice"
              :has-trial="hasTrial"
              :selected-addons="selectedAddons"
              :unavailable-addons="unavailableAddons"
              :addons="addons"
              :selected-jobdomain-key="selectedJobdomain"
              :selected-addon-labels="selectedAddonLabels"
              :convention-label="summaryConvention"
              :convention-confirmed="effectiveConfirmed"
              :addons-total-price="addonsTotalPrice"
              :form="form"
              :legal-status-key="legalStatusKey"
              :selected-legal-status-label="selectedLegalStatusLabel"
              :selected-market-label="selectedMarketLabel"
              :selected-market-key="selectedMarket"
              :filled-dynamic-fields="filledDynamicFields"
              :has-cost="hasCost"
              :plan-price="planPrice"
              :total-monthly-price="totalMonthlyPrice"
              :immediate-payment-amount="immediatePaymentAmount"
              :trial-charge-immediate="trialChargeImmediate"
              :needs-payment="needsPayment"
              :error-message="errorMessage"
              :payment-phase="paymentPhase"
              :card-error="cardError"
              :payment-success="paymentSuccess"
              :is-confirming-payment="isConfirmingPayment"
              :is-loading="isLoading"
              :selected-payment-method="selectedPaymentMethod"
              :sepa-name="sepaName"
              :sepa-email="sepaEmail"
              @go-to-step="goToKey(['company', 'prepared', 'prepared', 'company', 'account'][$event] || 'company')"
              @submit="handleRegister"
              @confirm-payment="confirmPayment"
              @clear-error="errorMessage = ''"
              @clear-card-error="cardError = ''"
              @retry-payment="cardError = ''"
              @switch-payment-method="handleSwitchPaymentMethod"
              @update:sepa-name="sepaName = $event"
              @update:sepa-email="sepaEmail = $event"
            />
          </VWindowItem>
        </VWindow>

        <!-- Navigation buttons -->
        <div class="d-flex flex-wrap justify-space-between gap-x-4 mt-6 register-nav">
          <VBtn
            color="secondary"
            :disabled="currentStep === 0"
            variant="tonal"
            @click="currentStep--"
          >
            <VIcon
              icon="tabler-arrow-left"
              start
              class="flip-in-rtl"
            />
            {{ t('register.previous') }}
          </VBtn>

          <VBtn
            v-if="currentStep < stepKeys.length - 1"
            :disabled="!canAdvance"
            :loading="lookupLoading"
            data-test="register-next"
            @click="goNext"
          >
            {{ t('register.next') }}
            <VIcon
              icon="tabler-arrow-right"
              end
              class="flip-in-rtl"
            />
          </VBtn>
        </div>
      </VCard>
    </VCol>
  </VRow>
</template>

<style lang="scss">
@use "@core-scss/template/pages/page-auth";

.auth-logo {
  position: fixed !important;
  z-index: 3;
}

// ADR-962.7 (H2) — on a phone the next step stays in reach at the bottom of long screens (« prepared » : 4 500 px)
@media (max-width: 599px) {
  .v-card:has(> .register-nav) {
    overflow: visible;
  }

  .register-nav {
    position: sticky;
    z-index: 2;
    padding-block: 12px;
    background: rgb(var(--v-theme-surface));
    box-shadow: 0 -4px 12px rgba(0, 0, 0, 6%);
    inset-block-end: 0;
  }
}

// ADR-962.7 (H2) — on a phone / tablet the fixed logo covered the stepper : it scrolls with the page instead
@media (max-width: 959px) {
  .auth-logo {
    position: static !important;
    padding: 1.25rem 1.5rem 0;
  }
}

// ADR-950.2 : the hero never slides under the fixed logo on a short window (it overlapped its title)
.register-hero-col {
  padding-block: 96px 40px;
}

.auth-wrapper--split {
  align-items: flex-start !important;
}

.auth-illustration-col {
  position: sticky !important;
  inset-block-start: 0;
  block-size: 100dvh;
  overflow: hidden;
}

.auth-form-col {
  min-block-size: 100dvh;
}

.plan-card {
  transition: border-color 0.2s ease;
}

.card-list {
  --v-card-list-gap: 0.5rem;
}

.register-hero-list {
  .v-list-item {
    min-block-size: 32px !important;
  }

  .v-list-item__prepend {
    .v-icon {
      margin-inline-end: 8px;
    }
  }

  .v-list-item-title {
    text-align: start;
  }
}

.stripe-card-element {
  background-color: rgb(var(--v-theme-surface));
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  min-block-size: 44px;
  transition: border-color 0.2s ease;

  &:hover {
    border-color: rgba(var(--v-border-color), 0.6) !important;
  }
}
</style>
