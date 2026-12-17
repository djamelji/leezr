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
import RegisterRail from './_RegisterRail.vue'
import RegisterStepAddons from './_RegisterStepAddons.vue'
import RegisterStepCompany from './_RegisterStepCompany.vue'
import RegisterStepAccount from './_RegisterStepAccount.vue'
import RegisterStepSummary from './_RegisterStepSummary.vue'
import RegisterStepConvention from './_RegisterStepConvention.vue'
import RegisterStepScope from './_RegisterStepScope.vue'
import RegisterStepPrepared from './_RegisterStepPrepared.vue'
import { applyFieldDefaults, companyFieldIssues } from '@/core/fields/companyCreationFieldRules'
import { flowSteps, preparedRows, previewFailureMode, railFacts, stepLabel } from '@/core/registration/registrationFlow'
import { cookieRef } from '@layouts/stores/config'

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
const previewFailed = ref(false) // R2.5 (Q7, final) : blocks when a convention is at stake, informative otherwise

const effectiveConventionId = computed(() => lookup.value?.needs_choice
  ? (conventionChoice.value && conventionChoice.value !== 'none' ? Number(conventionChoice.value) : null)
  : (lookup.value?.suggested ?? null))

const previewFailure = computed(() => previewFailureMode({ failed: previewFailed.value && !preview.value, conventionId: effectiveConventionId.value }))

const effectiveConfirmed = computed(() => lookup.value?.needs_choice ? !!effectiveConventionId.value : (!!effectiveConventionId.value && conventionConfirmed.value))
const effectiveScope = computed(() => scopeChoice.value && scopeChoice.value !== 'other' ? scopeChoice.value : null)
const scopeNeeded = computed(() => !!effectiveConventionId.value && !!scopeProbe.value?.scope?.required && (scopeProbe.value?.scope?.options || []).length > 0)
const proposedConvention = computed(() => !lookup.value?.needs_choice && lookup.value?.suggested ? (lookup.value.candidates || []).find(c => c.id === lookup.value.suggested) : null)

// ADR-962.7 (H2) — the trade is chosen on the company screen ; R2.5 : the steps come from the pure flow rules
// (4 base steps, the convention / sub-sector steps only when needed) and « Étape n sur N » follows them
const stepKeys = computed(() => flowSteps({ lookup: lookup.value, scopeProbe: scopeProbe.value, conventionId: effectiveConventionId.value }))
const currentKey = computed(() => stepKeys.value[Math.min(currentStep.value, stepKeys.value.length - 1)])
const stepItems = computed(() => stepKeys.value.map(k => ({ key: k, title: t(`register.r25.steps.${k}`) })))
const stepNow = computed(() => stepLabel(t, Math.min(currentStep.value, stepKeys.value.length - 1), stepKeys.value))
const goToKey = key => { const i = stepKeys.value.indexOf(key); if (i >= 0) currentStep.value = i }

// ─── Public data ──────────────────────────────────────────
const { plans, jobdomains, billingPolicy, loading: plansLoading, previewModules, fetchPlans, fetchPreview } = usePublicPlans()
const { fields: companyFields, loading: fieldsLoading, fetchFields } = usePublicFields()
const { markets, legalStatuses, loading: marketsLoading, legalStatusesLoading, fetchMarkets, fetchLegalStatuses } = usePublicMarkets()
const { addons, currency: addonCurrency, loading: addonsLoading, fetchAddons } = usePublicAddons()

// ─── Locale detection ────────────────────────────────────
// R2.5 — a language the visitor already chose (the app's language cookie) is kept : neither the browser nor the market
// overrides it. Otherwise the browser's language (fr / ar / en), then the market's.
const languageCookie = cookieRef('language', null)
const explicitLanguage = !!languageCookie.value

function detectLocaleFromBrowser() {
  const lang = navigator.language || navigator.userLanguage || 'fr'

  return lang.startsWith('fr') ? 'fr' : lang.startsWith('ar') ? 'ar' : 'en'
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
  if (!explicitLanguage) {
    const browserLocale = detectLocaleFromBrowser()

    locale.value = browserLocale
    languageCookie.value = browserLocale
  }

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

  // R2.5 — a base step can be opened directly (?step=prepared|account|summary) : nothing is skipped server-side, the
  // creation re-checks every field and the terms, and a refused field brings back to its step
  if (typeof query.step === 'string' && ['company', 'prepared', 'account', 'summary'].includes(query.step))
    goToKey(query.step)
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

// Retour propriétaire — the options the person asked for, kept across plan changes (R2.5 Q3 : no team-size question)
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
watch([selectedJobdomain, selectedMarket], async ([jd, mk]) => {
  if (jd) {
    if (!explicitLanguage) {
      const market = markets.value.find(m => m.key === mk)
      const marketLocale = market?.locale?.substring(0, 2) || 'fr'

      locale.value = marketLocale
      languageCookie.value = marketLocale
    }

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
  case 'prepared': return !!selectedPlan.value && !previewLoading.value && previewFailure.value !== 'blocking'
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
  if (!selectedJobdomain.value || !selectedMarket.value) return // loaded once the trade and market are known
  previewLoading.value = true
  previewFailed.value = false
  try { preview.value = await $api('/register/preview', { method: 'POST', body: previewBody(effectiveScope.value) }); preselectNeededFreeOptions() }
  catch { preview.value = null; previewFailed.value = true }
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
}
watch([selectedPlan, effectiveScope], () => { if (currentKey.value === 'prepared') loadPreview() })

// the preview is loaded on reaching « Votre configuration » (also when opened directly, once trade and market are known)
watch([currentKey, selectedJobdomain, selectedMarket], ([key], [before]) => {
  if (key === 'prepared' && (key !== before || !preview.value) && !previewLoading.value) loadPreview()
}, { immediate: true })

const goBack = () => { if (currentStep.value > 0) currentStep.value-- }

// ─── Submit ──────────────────────────────────────────────
// R2.5 — the terms are re-checked by the server at creation (quote_hash) : changed (409 quote_changed, or 422 on
// quote_hash) → the estimate is recomputed, the new total shown, and nothing is created until accepted again
const quoteChanged = ref(false)
const quoteReconsent = ref(false)

const markQuoteChanged = () => {
  quoteChanged.value = true
  quoteReconsent.value = false
  summaryRef.value?.refreshEstimate?.()
}

const handleRegister = async () => {
  if (quoteChanged.value && !quoteReconsent.value) return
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

    quoteChanged.value = false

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
    if (error?.status === 409 || error?.statusCode === 409 || error?.data?.code === 'quote_changed') {
      markQuoteChanged()
      errorMessage.value = error?.data?.message || ''
    }
    else if (error?.data?.errors) {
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
      if (errors.value.quote_hash?.[0]) {
        errorMessage.value = termsError
        markQuoteChanged()
      }
      else if (termsError) {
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

// the new plan's offer is loaded : the wish is re-applied to it (the server's offer decides price and availability ;
// the requirements come along through the watcher above, the same closure the quote applies)
watch([addons, addonsLoading], ([list, loading]) => {
  if (loading) return
  for (const a of list) addonNames.value[a.key] = a.name
  const offered = k => list.some(a => a.key === k)
  const wish = [...new Set(wantedAddons.value)]

  reconciling = true
  selectedAddons.value = wish.filter(offered)
  nextTick(() => { reconciling = false })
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

// MF-6 / R2.5 — the company file (rail) : only what the visitor typed or the server returned
const facts = computed(() => railFacts({ jobdomain: selectedJobdomain.value, lookup: lookup.value, conventionConfirmed: effectiveConfirmed.value,
  conventionChoice: conventionChoice.value, siret: siret.value }))

const preparedFacts = computed(() => preview.value ? preparedRows(preview.value, { contractsIncluded: selectedAddons.value.includes('workforce_contract') }) : null)
const reached = key => stepKeys.value.indexOf(currentKey.value) >= stepKeys.value.indexOf(key)
const planLabel = computed(() => selectedPlanData.value && reached('account') ? `${selectedPlanData.value.name} · ${t(annualToggle.value ? 'register.r25.summary.yearly' : 'register.r25.summary.monthly')}` : '')
const adminName = computed(() => reached('summary') ? [form.value.first_name, form.value.last_name].filter(Boolean).join(' ') : '')
const companyLine = computed(() => [form.value.company_name, legalStatusKey.value ? selectedLegalStatusLabel.value : null, selectedMarketLabel.value].filter(v => v && v !== '—').join(' · '))
const singleTrade = computed(() => jobdomains.value.length === 1)
</script>

<template>
  <div
    class="lzr-register"
    :class="`is-step-${currentKey}`"
  >
    <!-- R2.5 — the company file (rail) : on the inline-start side (left in LTR, right in RTL) ; folded on a phone -->
    <aside
      class="lzr-rail"
      :aria-label="t('register.dossier.title')"
      data-test="r25-rail"
    >
      <RouterLink
        to="/"
        class="lzr-rail__logo"
        :aria-label="t('register.dossier.home')"
      >
        <BrandLogo
          size="md"
          on="contrast"
        />
      </RouterLink>
      <div class="lzr-rail__body">
        <RegisterRail
          :facts="facts"
          :company-name="form.company_name"
          :jobdomain-label="selectedJobdomain ? selectedJobdomainLabel : ''"
          :prepared="preparedFacts"
          :plan-label="planLabel"
          :admin-name="adminName"
        />
        <p class="lzr-rail__note">
          <template v-if="facts.siret.status === 'found'">
            {{ t('register.r25.rail.sourceRegistry') }}
          </template>
          {{ t('register.r25.rail.nothingCreated') }}
        </p>
      </div>
    </aside>

    <main
      class="lzr-flow"
      data-test="r25-form"
    >
      <header class="lzr-flow__bar">
        <RouterLink
          to="/"
          class="lzr-flow__logo"
          :aria-label="t('register.dossier.home')"
        >
          <BrandLogo size="sm" />
        </RouterLink>
        <span class="lzr-flow__login">
          {{ t('register.r25.already') }}
          <RouterLink :to="{ name: 'login' }">{{ t('register.dossier.login') }}</RouterLink>
        </span>
      </header>

      <div class="lzr-flow__inner">
        <!-- the steps : one bar per step (done / current / to come) ; a done step can be reopened -->
        <nav
          class="lzr-steps"
          :aria-label="t('register.dossier.progress')"
        >
          <ol>
            <li
              v-for="(s, i) in stepItems"
              :key="s.key"
              :class="{ 'is-done': i < currentStep, 'is-current': i === currentStep }"
              data-test="r25-step"
              :data-key="s.key"
            >
              <button
                type="button"
                :disabled="i >= currentStep"
                :aria-current="i === currentStep ? 'step' : undefined"
                :aria-label="s.title"
                @click="currentStep = i"
              >
                <span
                  class="lzr-steps__bar"
                  aria-hidden="true"
                />
                <span class="lzr-steps__label">{{ s.title }}</span>
              </button>
            </li>
          </ol>
          <p
            class="lzr-steps__now"
            data-test="r25-step-label"
          >
            {{ stepNow }} · {{ stepItems[currentStep]?.title }}
          </p>
        </nav>

        <!-- on a phone the file is folded into one line, opened on demand -->
        <details
          class="lzr-mini"
          data-test="r25-rail-mini"
        >
          <summary>
            <span class="lzr-mini__name">{{ form.company_name || t('register.dossier.companyPlaceholder') }}</span>
            <span class="lzr-mini__more">{{ t('register.r25.rail.show') }}</span>
          </summary>
          <RegisterRail
            compact
            :facts="facts"
            :company-name="form.company_name"
            :jobdomain-label="selectedJobdomain ? selectedJobdomainLabel : ''"
            :prepared="preparedFacts"
            :plan-label="planLabel"
            :admin-name="adminName"
          />
        </details>

        <VWindow
          :model-value="currentKey"
          class="disable-tab-transition"
        >
          <!-- Trade + company (ADR-962.7 : one screen ; ADR-918 official lookup by SIRET) -->
          <VWindowItem
            value="company"
            data-test="r25-step-company"
          >
            <h1 class="lzr-step-title">
              {{ t('register.r25.company.title') }}
            </h1>
            <p class="lzr-step-lead">
              {{ t('register.r25.company.lead') }}
            </p>

            <h2 class="lzr-label">
              {{ t('register.r25.company.trade') }}
            </h2>
            <RegisterStepIndustry
              v-model:selected-jobdomain="selectedJobdomain"
              bare
              :jobdomains="jobdomains"
              :loading="plansLoading"
            />
            <p
              v-if="singleTrade"
              class="lzr-hint"
            >
              {{ t('register.r25.company.singleTrade') }}
            </p>

            <section
              class="lzr-siret"
              data-test="register-lookup"
            >
              <div class="lzr-siret__row">
                <AppTextField
                  v-model="siret"
                  :label="companyFields.find(f => f.code === 'siret')?.required ? t('register.r25.company.siret') : t('register.r25.company.siretOptional')"
                  inputmode="numeric"
                  autocomplete="off"
                  dir="ltr"
                  class="lzr-siret__field"
                  data-test="r25-siret"
                  @keyup.enter="runLookup"
                />
                <VBtn
                  variant="outlined"
                  color="secondary"
                  class="lzr-siret__btn"
                  :loading="lookupLoading"
                  :disabled="!selectedJobdomain || (siret || '').replace(/\D/g, '').length < 9"
                  data-test="r25-siret-search"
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
                <span>{{ t('register.r25.company.found', { name: lookup.identity.name }) }}</span>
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
            </section>

            <RegisterStepCompany
              v-model:company-name="form.company_name"
              v-model:selected-market="selectedMarket"
              v-model:legal-status-key="legalStatusKey"
              v-model:dynamic-field-values="dynamicFieldValues"
              v-model:billing-is-same-as-company="billingIsSameAsCompany"
              bare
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
            data-test="r25-step-convention"
          >
            <RegisterStepConvention
              v-model:choice="conventionChoice"
              :lookup="lookup"
            />
          </VWindowItem>

          <!-- ADR-918 : sub-sector, only when validated provisions depend on it -->
          <VWindowItem
            v-if="stepKeys.includes('scope')"
            value="scope"
            data-test="r25-step-scope"
          >
            <RegisterStepScope
              v-model:scope="scopeChoice"
              :options="scopeProbe?.scope?.options || []"
              :convention-name="scopeProbe?.convention?.name || ''"
            />
          </VWindowItem>

          <!-- « Votre configuration » : what Leezr prepared, the offer and its options (never pre-ticked) -->
          <VWindowItem
            value="prepared"
            data-test="r25-step-prepared"
          >
            <RegisterStepPrepared
              v-model:confirmed="conventionConfirmed"
              v-model:selected-plan="selectedPlan"
              v-model:annual-toggle="annualToggle"
              :preview="preview"
              :loading="previewLoading"
              :failure="previewFailure"
              :proposed="proposedConvention"
              :selected-addons="selectedAddons"
              :plans="plans"
              :plans-loading="plansLoading"
              @retry="loadPreview"
            >
              <template #options>
                <p
                  v-if="unavailableAddons.length"
                  class="lzr-hint"
                  data-test="register-options-unavailable"
                >
                  {{ t('register.optionsUnavailable', { plan: selectedPlanData?.name || '', list: unavailableAddons.map(a => a.name).join(', ') }) }}
                </p>
                <div
                  v-if="addons.length || addonsLoading"
                  class="lzr-options-block"
                >
                  <RegisterStepAddons
                    v-model:selected-addons="selectedAddons"
                    bare
                    :addons="addons"
                    :loading="addonsLoading"
                    @addon-toggled="onAddonToggled"
                  />
                </div>
              </template>
            </RegisterStepPrepared>
          </VWindowItem>

          <!-- Account -->
          <VWindowItem
            value="account"
            data-test="r25-step-account"
          >
            <RegisterStepAccount
              v-model:first-name="form.first_name"
              v-model:last-name="form.last_name"
              v-model:email="form.email"
              v-model:password="form.password"
              :company-name="form.company_name"
              :error-message="errorMessage"
              :errors="errors"
              @clear-error="errorMessage = ''"
              @email-edited="emailManuallyEdited = true"
            />
          </VWindowItem>

          <!-- Summary -->
          <VWindowItem
            value="summary"
            data-test="r25-step-summary"
          >
            <RegisterStepSummary
              ref="summaryRef"
              v-model:reconsent="quoteReconsent"
              :quote-changed="quoteChanged"
              :company-line="companyLine"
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
              @go-to-step="goToKey($event)"
              @back="goBack"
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

        <!-- one main action ; « Retour » beside it -->
        <div
          v-if="currentKey !== 'summary'"
          class="lzr-nav register-nav"
        >
          <VBtn
            :disabled="!canAdvance"
            :loading="lookupLoading"
            size="large"
            data-test="r25-continue"
            @click="goNext"
          >
            {{ t('register.r25.continue') }}
            <VIcon
              icon="tabler-arrow-right"
              end
              class="flip-in-rtl"
            />
          </VBtn>
          <VBtn
            v-if="currentStep > 0"
            size="large"
            variant="outlined"
            color="secondary"
            @click="goBack"
          >
            {{ t('register.r25.back') }}
          </VBtn>
          <span
            v-else
            class="lzr-nav__hint"
          >{{ t('register.r25.duration') }}</span>
        </div>
      </div>
    </main>
  </div>
</template>

<style lang="scss">
// ─────────────────────────────────────────────────────────────────────────────
// R2.5 LEEZR ONE — /register. Mockups inscription-{,convention-,configuration-,compte-,recapitulatif-}light : the company
// file on the theme's contrasted panel (rail, inline-start), the flow on the page background, white surfaces for the
// fields and panels, one bar per step. Every colour is a theme token (Platform › Paramètres › Thème, light and dark).
// ─────────────────────────────────────────────────────────────────────────────
.lzr-register {
  --lzr-ink: rgb(var(--v-theme-contrast));
  --lzr-on-ink: rgb(var(--v-theme-on-contrast));
  --lzr-on-ink-2: rgba(var(--v-theme-on-contrast), 0.72);
  --lzr-text: rgb(var(--v-theme-on-surface));
  --lzr-text-2: rgb(var(--v-theme-muted));
  --lzr-rule: rgba(var(--v-theme-on-surface), 0.1);
  --lzr-ease: cubic-bezier(0.16, 1, 0.3, 1);

  display: grid;
  background: rgb(var(--v-theme-background));
  grid-template-columns: clamp(340px, 36vw, 560px) minmax(0, 1fr);
  min-block-size: 100dvh;

  // the rail's panel runs the full height of the page ; the file stays in view (sticky) above it
  &::before {
    background: var(--lzr-ink);
    content: "";
    grid-column: 1;
    grid-row: 1;
  }

  > .lzr-rail { align-self: start; grid-column: 1; grid-row: 1; }
  > .lzr-flow { grid-column: 2; grid-row: 1; }
}

.lzr-sr {
  position: absolute;
  overflow: hidden;
  block-size: 1px;
  clip-path: inset(50%);
  inline-size: 1px;
  white-space: nowrap;
}

// ── the rail ────────────────────────────────────────────────────────────────
.lzr-rail {
  position: sticky;
  display: flex;
  flex-direction: column;
  padding: 40px 48px;
  background: var(--lzr-ink);
  block-size: 100dvh;
  color: var(--lzr-on-ink);
  inset-block-start: 0;
  overflow-y: auto;
}

.lzr-rail__logo { align-self: flex-start; text-decoration: none; }

.lzr-rail__body {
  inline-size: 100%;
  max-inline-size: 440px;
  margin-block: auto;
  padding-block: 32px;
}

.lzr-rail__note {
  margin: 20px 0 0;
  color: var(--lzr-on-ink-2);
  font-size: 0.8125rem;
  line-height: 1.6;
}

.lzr-file {
  padding: 24px 24px 8px;
  border: 1px solid rgba(var(--v-theme-on-contrast), 0.12);
  border-radius: 16px;
  background: rgba(var(--v-theme-on-contrast), 0.05);
  color: var(--lzr-on-ink);

  &.is-compact {
    padding: 16px 16px 4px;
    border-color: var(--lzr-rule);
    margin-block-start: 12px;
    background: rgb(var(--v-theme-surface));
    color: var(--lzr-text);
  }
}

.lzr-file__head {
  display: flex;
  align-items: center;
  padding-block-end: 20px;
  border-block-end: 1px solid rgba(var(--v-theme-on-contrast), 0.12);
  gap: 14px;

  .is-compact & { padding-block-end: 12px; border-color: var(--lzr-rule); }
}

.lzr-file__mark {
  display: grid;
  flex: none;
  border-radius: 50%;
  background: rgb(var(--v-theme-primary));
  block-size: 48px;
  color: rgb(var(--v-theme-on-primary));
  font-size: 1rem;
  font-weight: 600;
  inline-size: 48px;
  place-items: center;

  &.is-empty { border: 1.5px dashed rgba(var(--v-theme-on-contrast), 0.4); background: transparent; }
  .is-compact & { block-size: 36px; font-size: 0.875rem; inline-size: 36px; }
  .is-compact &.is-empty { border-color: var(--lzr-rule); }
}

.lzr-file__id { display: flex; flex-direction: column; min-inline-size: 0; gap: 2px; }

.lzr-file__name {
  font-size: 1.1875rem;
  font-weight: 600;
  line-height: 1.3;
  overflow-wrap: anywhere;

  &.is-empty { opacity: 0.7; }
}

.lzr-file__sub {
  color: var(--lzr-on-ink-2);
  font-size: 0.875rem;
  overflow-wrap: anywhere;

  .is-compact & { color: var(--lzr-text-2); }
}

.lzr-file__facts { padding: 0; margin: 0; list-style: none; }

.lzr-fact {
  position: relative;
  display: flex;
  flex-direction: column;
  padding-block: 14px;
  padding-inline-start: 30px;
  gap: 4px;

  & + & { border-block-start: 1px solid rgba(var(--v-theme-on-contrast), 0.12); }
  .is-compact & + & { border-color: var(--lzr-rule); }

  // the Leezr dot : a ring while to come, filled once true
  &::before {
    position: absolute;
    border: 2px solid currentcolor;
    border-radius: 50%;
    block-size: 10px;
    content: "";
    inline-size: 10px;
    inset-block-start: 19px;
    inset-inline-start: 4px;
  }

  &.is-set::before { background: currentcolor; }
}

.lzr-fact__label {
  color: var(--lzr-on-ink-2);
  font-size: 0.8125rem;

  .is-compact & { color: var(--lzr-text-2); }
}

.lzr-fact__value {
  font-size: 0.9375rem;
  font-weight: 500;
  line-height: 1.45;
  overflow-wrap: anywhere;

  &.is-muted { color: var(--lzr-on-ink-2); font-weight: 400; }
  .is-compact &.is-muted { color: var(--lzr-text-2); }
}

.lzr-fact__aside { color: var(--lzr-on-ink-2); font-weight: 400; }
.is-compact .lzr-fact__aside { color: var(--lzr-text-2); }

.is-num { font-variant-numeric: tabular-nums; }

// ── the flow ────────────────────────────────────────────────────────────────
.lzr-flow {
  display: flex;
  flex-direction: column;
  min-inline-size: 0;
}

.lzr-flow__bar {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  padding: 40px 64px 0;
  color: var(--lzr-text-2);
  font-size: 0.9375rem;
  gap: 16px;

  a:not(.lzr-flow__logo) {
    color: rgb(var(--v-theme-primary));
    font-weight: 500;
    text-decoration: none;

    &:hover { text-decoration: underline; text-underline-offset: 3px; }
  }
}

.lzr-flow__logo { display: none; text-decoration: none; }

.lzr-flow__inner {
  inline-size: 100%;
  max-inline-size: 920px;
  padding: 36px 64px 72px;
}

// the steps : one bar per step
.lzr-steps {
  margin-block-end: 56px;

  ol {
    display: flex;
    padding: 0;
    margin: 0;
    gap: 8px;
    list-style: none;
  }

  li { flex: 1; min-inline-size: 0; }

  button {
    display: flex;
    flex-direction: column;
    align-items: stretch;
    padding: 0;
    border: 0;
    background: none;
    color: var(--lzr-text-2);
    cursor: pointer;
    font: inherit;
    gap: 12px;
    inline-size: 100%;
    text-align: start;

    &:disabled { cursor: default; }

    &:focus-visible {
      border-radius: 4px;
      outline: 2px solid rgb(var(--v-theme-primary));
      outline-offset: 4px;
    }
  }

  .lzr-steps__bar {
    border-radius: 2px;
    background: rgba(var(--v-theme-on-surface), 0.1);
    block-size: 4px;
  }

  .lzr-steps__label {
    font-size: 0.875rem;
    line-height: 1.35;
    overflow-wrap: anywhere;
  }

  .is-done .lzr-steps__bar { background: rgb(var(--v-theme-on-surface)); }
  .is-done button:hover .lzr-steps__label { color: var(--lzr-text); text-decoration: underline; text-underline-offset: 3px; }
  .is-current .lzr-steps__bar { background: rgb(var(--v-theme-primary)); }
  .is-current .lzr-steps__label { color: var(--lzr-text); font-weight: 600; }
}

.lzr-steps__now { display: none; }
.lzr-mini { display: none; }

.lzr-step-title {
  margin-block-end: 8px;
  color: var(--lzr-text);
  font-size: clamp(1.75rem, 1.3rem + 1.2vw, 2.375rem);
  font-weight: 600;
  letter-spacing: -0.025em;
  line-height: 1.15;
  text-wrap: balance;
}

.lzr-step-lead {
  max-inline-size: 60ch;
  margin-block-end: 36px;
  color: var(--lzr-text-2);
  font-size: 1.0625rem;
  line-height: 1.5;
}

.lzr-label {
  margin-block-end: 12px;
  color: var(--lzr-text);
  font-size: 0.9375rem;
  font-weight: 500;
}

.lzr-hint {
  max-inline-size: 62ch;
  margin-block: 12px 0;
  color: var(--lzr-text-2);
  font-size: 0.875rem;
  line-height: 1.5;
}

.lzr-flow .v-window-item {
  max-inline-size: 560px;
}

// the trade cards, the convention options, the plans : white surfaces on the page background
.lzr-flow {
  .lzr-choices { grid-template-columns: 1fr; }
  .lzr-choice, .lzr-option, .lzr-plan { background: rgb(var(--v-theme-surface)); }
  .lzr-choice.is-selected { box-shadow: 0 0 0 1px rgb(var(--v-theme-primary)); }

  .v-field--variant-outlined { background: rgb(var(--v-theme-surface)); }

  // alerts : a quiet ground, the meaning kept by the coloured icon (never a shouted band)
  .v-alert.v-alert--variant-tonal {
    border-radius: 12px;
    background: rgb(var(--v-theme-surface)) !important;
    color: var(--lzr-text) !important;

    .v-alert__underlay { display: none; }
  }

  @each $tone in (info, success, warning, error) {
    .v-alert--variant-tonal.text-#{$tone} .v-alert__prepend { color: rgb(var(--v-theme-#{$tone})); }
  }
}

// the SIRET lookup : field + search on one line, the result below
.lzr-siret {
  margin-block: 28px;
}

.lzr-siret__row {
  display: grid;
  align-items: end;
  gap: 12px;
  grid-template-columns: minmax(0, 1fr) auto;
}

.lzr-note {
  display: flex;
  align-items: baseline;
  margin: 10px 0 0;
  color: var(--lzr-text-2);
  font-size: 0.875rem;
  gap: 10px;

  &.is-ok { color: rgb(var(--v-theme-success)); }
  .lzr-dot { transform: translateY(-1px); }
}

.lzr-dot {
  flex: none;
  border: 1.5px solid currentcolor;
  border-radius: 50%;
  block-size: 8px;
  inline-size: 8px;

  &.is-on { background: currentcolor; }
}

// panels (prepared rows, proposed convention, the bill)
.lzr-panel {
  padding: 20px 22px;
  border: 1px solid var(--lzr-rule);
  border-radius: 14px;
  margin-block-end: 20px;
  background: rgb(var(--v-theme-surface));
}

.lzr-panel__kicker { margin: 0 0 4px; color: var(--lzr-text-2); font-size: 0.8125rem; }

.lzr-proposed__name { margin: 0 0 12px; font-size: 1rem; font-weight: 600; line-height: 1.4; }

.lzr-proposed__confirm {
  display: flex;
  flex-direction: column;
  gap: 2px;

  small { color: var(--lzr-text-2); font-size: 0.8125rem; line-height: 1.45; }
}

.lzr-rows { padding-block: 4px; }

.lzr-row {
  display: flex;
  align-items: center;
  padding-block: 14px;
  gap: 14px;

  & + & { border-block-start: 1px solid var(--lzr-rule); }
}

.lzr-row__icon {
  display: grid;
  flex: none;
  border-radius: 10px;
  background: rgba(var(--v-theme-on-surface), 0.05);
  block-size: 40px;
  color: var(--lzr-text-2);
  inline-size: 40px;
  place-items: center;
}

.lzr-row__text { display: flex; flex: 1; flex-direction: column; min-inline-size: 0; gap: 2px; }
.lzr-row__title { font-weight: 600; }
.lzr-row__detail { color: var(--lzr-text-2); font-size: 0.875rem; overflow-wrap: anywhere; }

.lzr-status {
  display: inline-flex;
  flex: none;
  align-items: center;
  color: rgb(var(--v-theme-success));
  font-size: 0.875rem;
  font-weight: 500;
  gap: 8px;
  max-inline-size: 40%;
  text-align: end;

  &::before {
    flex: none;
    border-radius: 50%;
    background: currentcolor;
    block-size: 8px;
    content: "";
    inline-size: 8px;
  }

  &.is-to_verify { color: rgb(var(--v-theme-warning)); }
  &.is-to_verify::before { border: 2px solid currentcolor; background: transparent; }
  &.is-with_option { color: var(--lzr-text-2); }
  &.is-with_option::before { border: 2px solid currentcolor; background: transparent; }
}

.lzr-skel {
  display: block;
  border-radius: 6px;
  animation: lzr-pulse 1.4s ease-in-out infinite;
  background: rgba(var(--v-theme-on-surface), 0.08);
  block-size: 12px;
  inline-size: 60%;

  & + & { margin-block-start: 8px; }
  &.is-short { inline-size: 35%; }
  &.is-amount { display: inline-block; inline-size: 64px; }
}

.lzr-row.is-skeleton .lzr-row__icon { animation: lzr-pulse 1.4s ease-in-out infinite; }

@keyframes lzr-pulse { 50% { opacity: 0.5; } }

// options (convention choice)
.lzr-options { display: grid; gap: 12px; }

.lzr-option {
  display: flex;
  align-items: center;
  padding: 16px 18px;
  border: 1px solid var(--lzr-rule);
  border-radius: 12px;
  cursor: pointer;
  gap: 14px;

  &:hover { border-color: rgba(var(--v-theme-on-surface), 0.3); }
  &.is-selected { border-color: rgb(var(--v-theme-primary)); box-shadow: 0 0 0 1px rgb(var(--v-theme-primary)); }

  &:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
  }
}

.lzr-option__mark {
  flex: none;
  border: 1.5px solid rgba(var(--v-theme-on-surface), 0.4);
  border-radius: 50%;
  block-size: 18px;
  inline-size: 18px;

  .is-selected & { border: 5px solid rgb(var(--v-theme-primary)); }
}

.lzr-option__text { display: flex; flex: 1; flex-direction: column; min-inline-size: 0; gap: 2px; }
.lzr-option__title { font-weight: 600; line-height: 1.4; overflow-wrap: anywhere; }
.lzr-option__aside { color: var(--lzr-text-2); font-size: 0.875rem; font-weight: 400; }
.lzr-option__desc { color: var(--lzr-text-2); font-size: 0.875rem; }

.lzr-tag {
  flex: none;
  padding: 4px 10px;
  border-radius: 999px;
  background: rgba(var(--v-theme-on-surface), 0.07);
  font-size: 0.8125rem;
  font-weight: 500;
}

// the offer
.lzr-offer { margin-block-start: 32px; }

.lzr-offer__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-block-end: 14px;

  .lzr-label { margin: 0; }
}

.lzr-seg {
  display: inline-flex;
  padding: 3px;
  border: 1px solid var(--lzr-rule);
  border-radius: 10px;
  background: rgba(var(--v-theme-on-surface), 0.04);

  label {
    position: relative;
    padding: 6px 14px;
    border-radius: 8px;
    cursor: pointer;
    font-size: 0.875rem;

    &.is-on { background: rgb(var(--v-theme-surface)); box-shadow: 0 1px 2px rgba(0, 0, 0, 10%); font-weight: 600; }
    &:has(input:focus-visible) { outline: 2px solid rgb(var(--v-theme-primary)); }
  }

  input { position: absolute; opacity: 0; pointer-events: none; }
}

.lzr-plans {
  display: grid;
  gap: 12px;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
}

.lzr-plan {
  position: relative;
  display: flex;
  flex-direction: column;
  padding: 18px;
  border: 1px solid var(--lzr-rule);
  border-radius: 12px;
  cursor: pointer;
  gap: 4px;

  &:hover { border-color: rgba(var(--v-theme-on-surface), 0.3); }
  &.is-selected { border-color: rgb(var(--v-theme-primary)); box-shadow: 0 0 0 1px rgb(var(--v-theme-primary)); }
  &:has(.lzr-choice__input:focus-visible) { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: 2px; }
  &.is-skeleton { min-block-size: 132px; cursor: default; }
}

.lzr-plan__top { display: flex; align-items: center; gap: 10px; margin-block-end: 6px; }
.lzr-plan__name { font-weight: 600; }
.lzr-plan__price { font-size: 1.0625rem; font-weight: 600; }
.lzr-plan__per { color: var(--lzr-text-2); font-size: 0.8125rem; }
.lzr-plan__desc { margin-block-start: 6px; color: var(--lzr-text-2); font-size: 0.8125rem; line-height: 1.45; overflow-wrap: anywhere; }
.lzr-plan__trial { margin-block-start: 4px; color: rgb(var(--v-theme-success)); font-size: 0.8125rem; }

.lzr-options-block {
  margin-block-start: 20px;

  .v-expansion-panel { border: 1px solid var(--lzr-rule); border-radius: 12px !important; background: rgb(var(--v-theme-surface)); }
  .v-expansion-panel::after { display: none; }
}

// account
.lzr-grid-2 {
  display: grid;
  gap: 16px;
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.lzr-checks {
  display: grid;
  padding: 0;
  margin: 12px 0 0;
  color: var(--lzr-text-2);
  font-size: 0.875rem;
  gap: 8px 24px;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  list-style: none;

  li { display: flex; align-items: flex-start; gap: 8px; }
  li .v-icon { flex: none; margin-block-start: 2px; }
  li.is-ok { color: rgb(var(--v-theme-success)); }
}

// summary
.lzr-bill { padding-block: 6px; }

.lzr-bill__line {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  padding-block: 14px;
  gap: 16px;

  & + & { border-block-start: 1px solid var(--lzr-rule); }
  > span:last-child { flex: none; font-weight: 600; text-align: end; }
  &.is-muted { color: var(--lzr-text-2); }
  &.is-muted > span:last-child { font-weight: 400; }

  &.is-total { font-size: 1.125rem; font-weight: 600; }
}

.lzr-bill__strong { font-weight: 600; }

.lzr-bill__note {
  display: block;
  margin: 0 0 10px;
  color: var(--lzr-text-2);
  font-size: 0.8125rem;

  &.is-error { color: rgb(var(--v-theme-error)); }
}

.lzr-bill__trial {
  display: flex;
  align-items: flex-start;
  margin: 4px 0 12px;
  color: rgb(var(--v-theme-success));
  font-size: 0.875rem;
  gap: 8px;

  .v-icon { flex: none; margin-block-start: 2px; }
}

.lzr-changed {
  border-color: rgb(var(--v-theme-warning));

  .lzr-changed__title { margin: 0 0 4px; font-weight: 600; }
  .lzr-changed__text { margin: 0 0 8px; color: var(--lzr-text-2); }
}

.lzr-recap {
  margin: 0 0 20px;
  font-size: 0.875rem;

  > div {
    display: grid;
    align-items: baseline;
    padding-block: 8px;
    gap: 4px 16px;
    grid-template-columns: 140px minmax(0, 1fr) auto;
  }

  dt { color: var(--lzr-text-2); }
  dd { margin: 0; overflow-wrap: anywhere; }
}

.lzr-promo { margin-block: 4px 16px; }

.lzr-promo__toggle {
  display: inline-flex;
  align-items: center;
  padding: 0;
  border: 0;
  background: none;
  color: var(--lzr-text);
  cursor: pointer;
  font: inherit;
  font-weight: 500;
  gap: 10px;

  &:hover span { text-decoration: underline; text-underline-offset: 3px; }
}

.lzr-promo__field {
  display: grid;
  align-items: end;
  gap: 12px;
  grid-template-columns: minmax(0, 1fr) auto;
}

.lzr-promo__applied { display: flex; align-items: center; margin: 0; gap: 10px; }

.lzr-badges { margin-block: 8px 24px; }

.lzr-link {
  padding: 0;
  border: 0;
  background: none;
  color: rgb(var(--v-theme-primary));
  cursor: pointer;
  font: inherit;
  font-size: 0.875rem;
  text-decoration: underline;
  text-underline-offset: 3px;
}

// actions : the main one first, « Retour » beside it
.lzr-nav, .lzr-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  margin-block-start: 40px;
  gap: 16px;

  .v-btn { min-inline-size: 180px; }
}

.lzr-actions { margin-block-start: 8px; }
.lzr-nav__hint { color: var(--lzr-text-2); font-size: 0.875rem; }

@media (prefers-reduced-motion: reduce) {
  .lzr-skel, .lzr-row.is-skeleton .lzr-row__icon { animation: none; }
}

// ── 1280 : same grid, a narrower rail ─────────────────────────────────────────
@media (max-width: 1365px) {
  .lzr-rail { padding: 32px 36px; }
  .lzr-flow__bar { padding-inline: 48px; }
  .lzr-flow__inner { padding-inline: 48px; }
}

// ── tablet and phone : one column, the file folded into one line ──────────────
@media (max-width: 959px) {
  .lzr-register { grid-template-columns: minmax(0, 1fr); }
  .lzr-register::before { display: none; }
  .lzr-register > .lzr-flow { grid-column: 1; }
  .lzr-rail { display: none; }
  .lzr-flow__logo { display: inline-flex; }
  .lzr-flow__bar { justify-content: space-between; padding: 16px 20px 0; font-size: 0.875rem; }
  .lzr-flow__inner { padding: 20px 20px 32px; }
  .lzr-flow .v-window-item { max-inline-size: none; }

  .lzr-steps {
    margin-block-end: 16px;

    ol { gap: 6px; }
    .lzr-steps__label { display: none; } // the button keeps the step name as its accessible name ; the current one is said below
    button { gap: 0; }
  }

  .lzr-steps__now {
    display: block;
    margin: 12px 0 0;
    color: var(--lzr-text-2);
    font-size: 0.8125rem;
  }

  .lzr-mini {
    display: block;
    margin-block-end: 24px;

    > summary {
      display: flex;
      align-items: center;
      padding: 12px 14px;
      border: 1px solid var(--lzr-rule);
      border-radius: 12px;
      background: rgb(var(--v-theme-surface));
      cursor: pointer;
      gap: 12px;
      list-style: none;

      &::-webkit-details-marker { display: none; }
    }
  }

  .lzr-mini__name { flex: 1; min-inline-size: 0; font-weight: 600; overflow-wrap: anywhere; }
  .lzr-mini__more { flex: none; color: rgb(var(--v-theme-primary)); font-size: 0.875rem; }
  .lzr-mini[open] .lzr-mini__more { opacity: 0.7; }

  .lzr-step-lead { margin-block-end: 24px; font-size: 1rem; }
}

@media (max-width: 599px) {
  .lzr-grid-2, .lzr-checks { grid-template-columns: minmax(0, 1fr); }
  .lzr-recap > div { grid-template-columns: minmax(0, 1fr) auto; }
  .lzr-recap dt { grid-column: 1 / -1; }
  .lzr-nav .v-btn, .lzr-actions .v-btn { flex: 1 1 100%; }

  // the next step stays in reach at the bottom of long screens, never over the last field
  .register-nav {
    position: sticky;
    z-index: 2;
    padding-block: 12px;
    background: rgb(var(--v-theme-background));
    box-shadow: 0 -1px 0 var(--lzr-rule);
    inset-block-end: 0;
    margin-inline: -20px;
    padding-inline: 20px;
  }

  .lzr-nav__hint { display: none; }
}

// kept for the payment element
.stripe-card-element {
  background-color: rgb(var(--v-theme-surface));
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  min-block-size: 44px;
  transition: border-color 0.2s ease;

  &:hover { border-color: rgba(var(--v-border-color), 0.6) !important; }
}
</style>
