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

// MF-6 — the signup's one visual moment : the company file assembling itself while the visitor answers. Only what the
// visitor typed or the official lookup returned ; an empty line says « à compléter », never an invented value.
const formatSiret = v => {
  const d = String(v || '').replace(/\D/g, '').slice(0, 14)

  return [d.slice(0, 3), d.slice(3, 6), d.slice(6, 9), d.slice(9)].filter(Boolean).join(' ')
}

const preparedModules = computed(() => (preview.value?.modules || []).filter(m => m.offer === 'included' && m.presentable))

const dossier = computed(() => {
  const f = dynamicFieldValues.value
  const city = [f.company_postal_code, f.company_city].filter(Boolean).join(' ')
  const mods = preparedModules.value.map(m => moduleName(m.key, m.name))

  return [
    { key: 'trade', label: t('register.dossier.trade'), value: selectedJobdomain.value ? selectedJobdomainLabel.value : '' },
    { key: 'siret', label: 'SIRET', value: formatSiret(siret.value), num: true, note: lookup.value?.registry === 'found' ? t('register.dossier.found') : '' },
    { key: 'address', label: t('register.dossier.address'), value: [f.company_address, city].filter(Boolean).join(', ') || lookup.value?.identity?.city || '' },
    { key: 'convention', label: t('register.dossier.convention'), value: summaryConvention.value || proposedConvention.value?.name || '' },
    { key: 'modules', label: t('register.dossier.modules'), value: mods.length ? (mods.slice(0, 3).join(', ') + (mods.length > 3 ? ` +${mods.length - 3}` : '')) : '' },
  ]
})
</script>

<template>
  <div class="lzr-register">

    <main class="lzr-flow">
      <header class="lzr-flow__bar">
        <RouterLink
          to="/"
          class="lzr-flow__logo"
          :aria-label="t('register.dossier.home')"
        >
          <BrandLogo size="sm" />
        </RouterLink>
        <span class="lzr-flow__login">
          {{ t('register.dossier.already') }}
          <RouterLink :to="{ name: 'login' }">{{ t('register.dossier.login') }}</RouterLink>
        </span>
      </header>

      <div class="lzr-flow__inner">
        <!-- the route : one stop per step, the Leezr dot ; a step already done can be reopened -->
        <nav
          class="lzr-route"
          :aria-label="t('register.dossier.progress')"
        >
          <ol>
            <li
              v-for="(s, i) in stepItems"
              :key="s.title"
              :class="{ 'is-done': i < currentStep, 'is-current': i === currentStep }"
            >
              <button
                type="button"
                :disabled="i >= currentStep"
                :aria-current="i === currentStep ? 'step' : undefined"
                @click="currentStep = i"
              >
                <span
                  class="lzr-route__dot"
                  aria-hidden="true"
                />
                <span class="lzr-route__label">{{ s.title }}</span>
              </button>
            </li>
          </ol>
          <p class="lzr-route__now">
            {{ t('register.dossier.stepOf', { n: currentStep + 1, total: stepItems.length }) }} · {{ stepItems[currentStep]?.title }}
          </p>
        </nav>

        <!-- on a phone the file is summed up in one line (the full file needs the wide screen) -->
        <p
          v-if="form.company_name"
          class="lzr-strip"
        >
          <span
            class="lzr-dot is-on"
            aria-hidden="true"
          />
          <span class="lzr-strip__name">{{ form.company_name }}</span>
          <span
            v-if="selectedPlanData"
            class="lzr-strip__offer is-num"
          >{{ selectedPlanData.name }} · {{ formatMoney(totalMonthlyPrice) }}</span>
        </p>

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
            <section
              class="lzr-lookup"
              data-test="register-lookup"
            >
              <div>
                <h3 class="lzr-lookup__title">
                  {{ t('register.intelligent.lookupTitle') }}
                </h3>
                <p class="lzr-lookup__intro">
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
                <p
                  v-if="lookup && lookup.registry === 'found' && lookup.identity"
                  class="lzr-note is-ok"
                  role="status"
                  data-test="register-lookup-found"
                >
                  <span
                    class="lzr-dot is-on"
                    aria-hidden="true"
                  />
                  <span>
                    {{ t('register.intelligent.lookupFound', { name: lookup.identity.name, city: lookup.identity.city || '' }) }}
                    <span v-if="lookup.candidates.length"> {{ t('register.intelligent.lookupConventions', { n: lookup.candidates.length }) }}</span>
                  </span>
                </p>
                <p
                  v-else-if="lookup && ['not_found', 'unavailable'].includes(lookup.registry)"
                  class="lzr-note"
                  role="status"
                >
                  <span
                    class="lzr-dot"
                    aria-hidden="true"
                  />
                  <span>{{ t('register.intelligent.lookup_' + lookup.registry) }}</span>
                </p>
              </div>
            </section>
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
        <div class="lzr-nav register-nav">
          <VBtn
            v-if="currentStep > 0"
            color="secondary"
            variant="text"
            @click="currentStep--"
          >
            <VIcon
              icon="tabler-arrow-left"
              start
              class="flip-in-rtl"
            />
            {{ t('register.previous') }}
          </VBtn>
          <span v-else />

          <VBtn
            v-if="currentStep < stepKeys.length - 1"
            :disabled="!canAdvance"
            :loading="lookupLoading"
            size="large"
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
      </div>
    </main>

    <!-- MF-6 — the company file, assembling itself while the visitor answers (after the form in reading order ; shown on the left) -->
    <aside
      class="lzr-dossier"
      aria-labelledby="lzr-dossier-title"
    >
      <RouterLink
        to="/"
        class="lzr-dossier__logo"
        :aria-label="t('register.dossier.home')"
      >
        <BrandLogo size="sm" />
      </RouterLink>

      <div class="lzr-dossier__body">
        <h2
          id="lzr-dossier-title"
          class="lzr-dossier__title"
        >
          {{ t('register.dossier.title') }}
        </h2>
        <p class="lzr-dossier__lead">
          {{ t('register.dossier.lead') }}
        </p>

        <article
          class="lzr-sheet"
          data-test="register-dossier"
        >
          <header class="lzr-sheet__head">
            <span
              class="lzr-sheet__name"
              :class="{ 'is-empty': !form.company_name }"
            >{{ form.company_name || t('register.dossier.companyPlaceholder') }}</span>
            <span
              v-if="lookup?.registry === 'found' && lookup.identity?.name && lookup.identity.name !== form.company_name"
              class="lzr-sheet__official"
            >{{ lookup.identity.name }}</span>
          </header>

          <dl class="lzr-sheet__rows">
            <div
              v-for="row in dossier"
              :key="row.key"
              class="lzr-sheet__row"
              :class="{ 'is-set': !!row.value }"
              :data-test="`register-dossier-${row.key}`"
            >
              <dt>
                <span
                  class="lzr-dot"
                  aria-hidden="true"
                />{{ row.label }}
              </dt>
              <dd :class="{ 'is-num': row.num }">
                <span :key="row.value">{{ row.value || t('register.dossier.pending') }}</span>
                <span
                  v-if="row.note"
                  class="lzr-sheet__note"
                >{{ row.note }}</span>
              </dd>
            </div>
          </dl>

          <!--
            MF-3B — the offer being built, always in view (the summary step stays the authority : tax, coupon and what is
            due today are computed there by the server)
          -->
          <section
            v-if="selectedPlanData"
            class="lzr-sheet__offer"
            data-test="register-live-offer"
          >
            <div class="lzr-sheet__offer-head">
              <span>{{ t('register.liveOffer.title') }}</span>
              <button
                v-if="currentKey !== 'prepared' && stepKeys.indexOf(currentKey) > stepKeys.indexOf('prepared')"
                type="button"
                class="lzr-link"
                @click="goToKey('prepared')"
              >
                {{ t('register.liveOffer.change') }}
              </button>
            </div>
            <div
              v-if="selectedAddons.length"
              class="lzr-sheet__line"
            >
              <span>{{ selectedPlanData.name }}</span>
              <span class="is-num">{{ displayPrice }}</span>
            </div>
            <div
              v-for="a in addons.filter(x => selectedAddons.includes(x.key))"
              :key="a.key"
              class="lzr-sheet__line is-muted"
            >
              <span>+ {{ moduleName(a.key, a.name) }}</span>
              <span class="is-num">{{ a.price ? formatMoney(a.price) : t('register.liveOffer.included') }}</span>
            </div>
            <div class="lzr-sheet__total">
              <span>{{ selectedAddons.length ? t('register.liveOffer.total') : selectedPlanData.name }}<small>{{ t('register.liveOffer.perMonthExcl') }}</small></span>
              <span
                class="is-num"
                data-test="register-live-offer-total"
              >{{ formatMoney(totalMonthlyPrice) }}</span>
            </div>
            <p
              v-if="hasTrial"
              class="lzr-sheet__trial"
            >
              <span
                class="lzr-dot is-on"
                aria-hidden="true"
              />{{ t('register.liveOffer.trial', { n: selectedPlanData.trial_days }) }}
            </p>
          </section>
        </article>
      </div>
    </aside>
  </div>
</template>

<style lang="scss">
// ─────────────────────────────────────────────────────────────────────────────
// MF-6 — /register, the entry into Leezr. Direction contract : docs/bmad/M-F/MF6-REGISTER-DIRECTION.md
//   world     : the company file being opened — the theme's contrasted panel as the desk, the surface as the sheet
//               that fills itself, the Leezr dot as the stops of a route. Every colour is a theme token (Platform ›
//               Paramètres › Thème, light and dark palettes) : nothing decorative is decided here.
//   moment    : the sheet (the only rich surface) ; everything around it stays quiet
// ─────────────────────────────────────────────────────────────────────────────
.lzr-register {
  --lzr-ink: rgb(var(--v-theme-contrast));
  --lzr-on-ink: rgb(var(--v-theme-on-contrast));
  --lzr-on-ink-2: rgba(var(--v-theme-on-contrast), 0.76);
  --lzr-paper: rgb(var(--v-theme-surface));
  --lzr-text: rgb(var(--v-theme-on-surface));
  --lzr-text-2: rgba(var(--v-theme-on-surface), 0.7);
  --lzr-text-3: rgba(var(--v-theme-on-surface), 0.66);
  --lzr-rule: rgba(var(--v-theme-on-surface), 0.1);
  --lzr-ease: cubic-bezier(0.16, 1, 0.3, 1);

  display: grid;
  background: rgb(var(--v-theme-surface));
  grid-template-columns: minmax(380px, 5fr) 7fr;
  min-block-size: 100dvh;

  // the desk runs the full height of the page ; the sheet stays in view (sticky) above it
  &::before {
    background: var(--lzr-ink);
    content: "";
    grid-column: 1;
    grid-row: 1;
  }

  > .lzr-dossier { align-self: start; grid-column: 1; grid-row: 1; }
  > .lzr-flow { grid-column: 2; grid-row: 1; }
}

// the desk's edge : a hairline in its own text colour (visible when the panel is close to the surface, as in dark)
.lzr-dossier { border-inline-end: 1px solid rgba(var(--v-theme-on-contrast), 0.08); }

// ── the desk and its sheet ──────────────────────────────────────────────────
.lzr-dossier {
  position: sticky;
  display: flex;
  flex-direction: column;
  padding: 28px 48px 40px;
  background: var(--lzr-ink);
  block-size: 100dvh;
  color: var(--lzr-on-ink);
  inset-block-start: 0;
  overflow-y: auto;

  .brand-text { color: var(--lzr-on-ink) !important; }
}

.lzr-dossier__logo { align-self: flex-start; text-decoration: none; }

.lzr-dossier__body {
  inline-size: 100%;
  max-inline-size: 460px;
  margin-block: auto;
  margin-inline: auto;
  padding-block: 32px;
}

.lzr-dossier__title {
  margin-block-end: 8px;
  color: var(--lzr-on-ink);
  font-size: 1.75rem;
  font-weight: 600;
  letter-spacing: -0.02em;
  line-height: 1.2;
  text-wrap: balance;
}

.lzr-dossier__lead {
  margin-block-end: 28px;
  color: var(--lzr-on-ink-2);
  font-size: 0.9375rem;
  line-height: 1.55;
}

.lzr-sheet {
  padding: 24px 24px 20px;
  border-radius: 14px;
  background: var(--lzr-paper);
  box-shadow: 0 28px 56px -16px rgba(0, 0, 0, 55%), 0 2px 6px rgba(0, 0, 0, 25%);
  color: var(--lzr-text);
}

.lzr-sheet__head {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding-block-end: 16px;
  border-block-end: 1px solid var(--lzr-rule);
}

.lzr-sheet__name {
  font-size: 1.375rem;
  font-weight: 600;
  letter-spacing: -0.01em;
  line-height: 1.25;
  overflow-wrap: anywhere;

  &.is-empty { color: var(--lzr-text-3); }
}

.lzr-sheet__official { color: var(--lzr-text-2); font-size: 0.8125rem; }

.lzr-sheet__rows { margin: 0; }

.lzr-sheet__row {
  display: grid;
  align-items: baseline;
  padding-block: 11px;
  border-block-end: 1px dashed var(--lzr-rule);
  font-size: 0.875rem;
  gap: 12px;
  grid-template-columns: 120px 1fr;

  dt {
    display: flex;
    align-items: center;
    color: var(--lzr-text-2);
    gap: 10px;
  }

  dd {
    margin: 0;
    color: var(--lzr-text-3);
    overflow-wrap: anywhere;
  }

  &.is-set dd { color: var(--lzr-text); }

  // the one authored moment : a line that fills writes itself in
  &.is-set dd > span:first-child { animation: lzr-write 0.5s var(--lzr-ease) both; }

  &.is-set .lzr-dot {
    border-color: rgb(var(--v-theme-primary));
    background: rgb(var(--v-theme-primary));
  }
}

.lzr-sheet__note {
  display: block;
  margin-block-start: 2px;
  color: rgb(var(--v-theme-success));
  font-size: 0.75rem;
}

.lzr-sheet__offer {
  padding: 16px;
  border-radius: 10px;
  margin-block-start: 16px;
  background: color-mix(in oklab, rgb(var(--v-theme-primary)) 7%, rgb(var(--v-theme-surface)));
}

.lzr-sheet__offer-head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  margin-block-end: 8px;
  font-size: 0.8125rem;
  font-weight: 500;
}

.lzr-sheet__line {
  display: flex;
  justify-content: space-between;
  font-size: 0.875rem;
  gap: 12px;
  padding-block: 2px;

  &.is-muted { color: var(--lzr-text-2); }
}

.lzr-sheet__total {
  display: flex;
  align-items: baseline;
  justify-content: space-between;

  .lzr-sheet__line + & {
    padding-block-start: 10px;
    border-block-start: 1px solid var(--lzr-rule);
    margin-block-start: 8px;
  }

  small {
    display: block;
    color: var(--lzr-text-2);
    font-size: 0.75rem;
  }

  > span:last-child {
    color: rgb(var(--v-theme-primary));
    font-size: 1.5rem;
    font-weight: 600;
  }
}

.lzr-sheet__trial {
  display: flex;
  align-items: center;
  margin: 10px 0 0;
  color: var(--lzr-text-2);
  font-size: 0.8125rem;
  gap: 8px;
}

.lzr-link {
  padding: 0;
  border: 0;
  background: none;
  color: rgb(var(--v-theme-primary));
  cursor: pointer;
  font: inherit;
  text-decoration: underline;
  text-underline-offset: 3px;
}

// the Leezr dot : a ring while empty, filled once true
.lzr-dot {
  flex: none;
  border: 1.5px solid currentcolor;
  border-radius: 50%;
  block-size: 8px;
  inline-size: 8px;
  opacity: 0.55;

  &.is-on {
    border-color: rgb(var(--v-theme-primary));
    background: rgb(var(--v-theme-primary));
    opacity: 1;
  }
}

.is-num { font-variant-numeric: tabular-nums; }

@keyframes lzr-write {
  from { opacity: 0; transform: translateY(3px); }
  to { opacity: 1; transform: none; }
}

// ── the flow ────────────────────────────────────────────────────────────────
.lzr-flow {
  display: flex;
  flex-direction: column;
  min-inline-size: 0;
}

.lzr-flow__bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 24px 48px 0;
  color: rgba(var(--v-theme-on-surface), 0.7);
  font-size: 0.875rem;
  gap: 16px;

  // sign-in : a quiet text link in the text colour, underlined (never the brand colour on a dark surface)
  a:not(.lzr-flow__logo) {
    color: rgb(var(--v-theme-on-surface));
    font-weight: 500;
    text-decoration: underline;
    text-underline-offset: 3px;
  }
}

.lzr-flow__logo { visibility: hidden; text-decoration: none; }

.lzr-flow__inner {
  inline-size: 100%;
  max-inline-size: 780px;
  margin-inline: auto;
  padding: 40px 48px 64px;
}

.lzr-route {
  margin-block-end: 48px;

  ol {
    display: flex;
    padding: 0;
    margin: 0;
    list-style: none;
  }

  li {
    position: relative;
    flex: 1;

    &:not(:last-child)::after {
      position: absolute;
      background: rgba(var(--v-theme-on-surface), 0.12);
      block-size: 2px;
      content: "";
      inset-block-start: 5px;
      inset-inline: 18px 6px;
    }

    &.is-done::after { background: rgb(var(--v-theme-primary)); }
  }

  button {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    padding: 0;
    border: 0;
    background: none;
    color: inherit;
    cursor: pointer;
    font: inherit;
    gap: 10px;

    &:disabled { cursor: default; }

    &:focus-visible {
      border-radius: 4px;
      outline: 2px solid rgb(var(--v-theme-primary));
      outline-offset: 4px;
    }
  }

  .lzr-route__dot {
    position: relative;
    z-index: 1;
    border: 2px solid rgba(var(--v-theme-on-surface), 0.28);
    border-radius: 50%;
    background: rgb(var(--v-theme-surface));
    block-size: 12px;
    inline-size: 12px;
    transition: background-color 0.3s var(--lzr-ease), border-color 0.3s var(--lzr-ease), box-shadow 0.3s var(--lzr-ease);
  }

  .lzr-route__label {
    max-inline-size: 13ch;
    color: rgba(var(--v-theme-on-surface), 0.62);
    font-size: 0.8125rem;
    line-height: 1.3;
    padding-inline-end: 8px;
  }

  .is-done .lzr-route__dot {
    border-color: rgb(var(--v-theme-primary));
    background: rgb(var(--v-theme-primary));
  }

  .is-done button:hover .lzr-route__label { color: rgb(var(--v-theme-on-surface)); text-decoration: underline; text-underline-offset: 3px; }

  .is-current .lzr-route__dot {
    border-color: rgb(var(--v-theme-primary));
    box-shadow: 0 0 0 4px rgba(var(--v-theme-primary), 0.16);
  }

  .is-current .lzr-route__label { color: rgb(var(--v-theme-on-surface)); font-weight: 500; }
}

.lzr-route__now { display: none; }

.lzr-strip { display: none; }

// the SIRET lookup : an open section between two rules
.lzr-lookup {
  padding-block: 28px;
  border-block: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  margin-block: 36px;
}

.lzr-lookup__title { margin-block-end: 4px; font-size: 1.125rem; font-weight: 600; }

.lzr-lookup__intro {
  max-inline-size: 62ch;
  margin-block-end: 16px;
  color: rgba(var(--v-theme-on-surface), 0.7);
  font-size: 0.875rem;
}

.lzr-note {
  display: flex;
  align-items: baseline;
  margin: 12px 0 0;
  color: rgba(var(--v-theme-on-surface), 0.75);
  font-size: 0.875rem;
  gap: 10px;

  .lzr-dot { transform: translateY(-1px); }

  &.is-ok .lzr-dot { border-color: rgb(var(--v-theme-success)); background: rgb(var(--v-theme-success)); opacity: 1; }
}

.lzr-nav {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding-block-start: 24px;
  border-block-start: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  gap: 16px;
  margin-block-start: 40px;
}

@media (prefers-reduced-motion: reduce) {
  .lzr-sheet__row.is-set dd > span:first-child { animation: none; }
  .lzr-route .lzr-route__dot { transition: none; }
}

// ── tablet and phone : one column, the file summed up in one line ─────────────
@media (max-width: 959px) {
  .lzr-register { grid-template-columns: 1fr; }
  .lzr-register::before { display: none; }
  .lzr-register > .lzr-flow { grid-column: 1; }
  .lzr-dossier { display: none; }
  .lzr-flow__logo { visibility: visible; }
  .lzr-flow__bar { padding: 16px 20px 0; }
  .lzr-flow__inner { padding: 24px 20px 32px; }

  .lzr-route {
    margin-block-end: 24px;

    // the step names stay readable by a screen reader (the current one is said below the route)
    .lzr-route__label {
      position: absolute;
      overflow: hidden;
      block-size: 1px;
      clip-path: inset(50%);
      inline-size: 1px;
      white-space: nowrap;
    }
    li:not(:last-child)::after { inset-inline-end: 4px; }
  }

  .lzr-route__now {
    display: block;
    margin: 12px 0 0;
    color: rgba(var(--v-theme-on-surface), 0.7);
    font-size: 0.8125rem;
  }

  .lzr-strip {
    display: flex;
    align-items: center;
    padding: 10px 14px;
    border-radius: 10px;
    margin-block: -8px 24px;
    background: rgba(var(--v-theme-primary), 0.07);
    font-size: 0.875rem;
    gap: 10px;
  }

  .lzr-strip__name { overflow: hidden; font-weight: 500; text-overflow: ellipsis; white-space: nowrap; }
  .lzr-strip__offer { margin-inline-start: auto; color: rgba(var(--v-theme-on-surface), 0.7); white-space: nowrap; }
}

// ADR-962.7 (H2) — on a phone the next step stays in reach at the bottom of long screens (« prepared » : 4 500 px)
@media (max-width: 599px) {
  .register-nav {
    position: sticky;
    z-index: 2;
    padding-block: 12px;
    background: rgb(var(--v-theme-surface));
    box-shadow: 0 -4px 12px rgba(0, 0, 0, 6%);
    inset-block-end: 0;
    margin-inline: -20px;
    padding-inline: 20px;
  }
}

// ── the steps' own components, in the same language (scoped to the signup ; no global change) ─────────────
.lzr-flow .v-window-item {
  h4.text-h4 {
    margin-block-end: 6px !important;
    font-size: 1.5rem !important;
    font-weight: 600 !important;
    letter-spacing: -0.02em !important;
    line-height: 1.25 !important;
    text-wrap: balance;
  }

  h4.text-h4 + p.text-body-1 {
    max-inline-size: 62ch;
    color: rgba(var(--v-theme-on-surface), 0.7) !important;
  }

  .v-card {
    border-radius: 10px !important;
    box-shadow: none !important;
  }

  .v-card--variant-outlined:not(.text-primary) { border-color: rgba(var(--v-theme-on-surface), 0.14); }

  // alerts : a quiet ground, the meaning kept by the coloured icon (never a shouted band)
  .v-alert.v-alert--variant-tonal {
    border-radius: 10px;
    background: rgba(var(--v-theme-on-surface), 0.04) !important;
    color: rgb(var(--v-theme-on-surface)) !important;

    .v-alert__underlay { display: none; }
  }

  @each $tone in (info, success, warning, error) {
    .v-alert--variant-tonal.text-#{$tone} .v-alert__prepend { color: rgb(var(--v-theme-#{$tone})); }
  }

  .v-chip { border-radius: 8px; }
}

// kept for the step components (offer cards, lists, payment element)
.plan-card {
  transition: border-color 0.2s ease;
}

.card-list {
  --v-card-list-gap: 0.5rem;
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
