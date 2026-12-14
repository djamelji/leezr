<script setup>
import { commercialStateColor } from '@/utils/billingLabels' // ADR-962.90
import AppAccessState from '@/components/app/AppAccessState.vue'
import AppPageHeader from '@/components/app/AppPageHeader.vue'

/**
 * ADR-268: Company 360° Admin View
 *
 * Follows the Vuexy User Detail preset pattern:
 * Left sidebar (bio panel) + right tabs (overview, billing, modules, members, activity)
 */
import { formatDate } from '@/utils/datetime'
import { formatMoney } from '@/utils/money'
import { $platformApi } from '@/utils/platformApi'
import CompanyModulesTab from '../_CompanyModulesTab.vue'
import CompanyModuleLifecycleDialog from '../_CompanyModuleLifecycleDialog.vue'
import { usePlatformCompaniesStore } from '@/modules/platform-admin/companies/companies.store'
import { useAppToast } from '@/composables/useAppToast'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import CompanyBioPanel from '../_CompanyBioPanel.vue'
import CompanyBillingTab from '../_CompanyBillingTab.vue'
import CompanyLifecycleCard from '../_CompanyLifecycleCard.vue'
import CompanyStatusChips from '../_CompanyStatusChips.vue'
import CompanyDisputesCard from '../_CompanyDisputesCard.vue'
import BillingLedgerTab from '../../billing/_BillingLedgerTab.vue'
import BillingGovernanceTab from '../../billing/_BillingGovernanceTab.vue'
import OwnerHandoverDialog from '@/modules/platform-admin/alerts/OwnerHandoverDialog.vue'
import CompanyLogsTab from '../_CompanyLogsTab.vue'
import CommunicationsSupport from '../../communications/_CommunicationsSupport.vue'
import CompanyJobdomainReport from '@/modules/platform-admin/jobdomains/CompanyJobdomainReport.vue'
import CompanyMembersTab from '../_CompanyMembersTab.vue'
import CompanyActivityTab from '../_CompanyActivityTab.vue'
import PlatformExtracts from '@/modules/platform/data/PlatformExtracts.vue'
import CompanyOnboardingTab from '../_CompanyOnboardingTab.vue'

definePage({
  name: 'platform-companies-id', // ADR-820 : onglet dans le chemin (/platform/companies/{id}/{billing|modules|members|activity})
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.companies',
    navActiveKey: 'platform-companies',

    // ADR-834 : the creation operator (create_companies) follows the start of service of the companies it creates
    // GET /companies/{id} : view_companies, or create_companies on a company the operator created (scope middleware)
    anyPermission: ['view_companies', 'create_companies'],
  },
})

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const companiesStore = usePlatformCompaniesStore()
const { toast } = useAppToast()

const isLoading = ref(true)
const accessDenied = ref(false) // ADR-839 (M3) — record outside the operator's rights : explicit state, no data
const actionLoading = ref(false)

// M-C.2 : read once for the header chips and the overview card (GET /companies/{id}/lifecycle = view_companies)
const lifecycle = ref(null)

const loadLifecycle = async () => {
  if (!canViewAll.value) return
  try { lifecycle.value = await $platformApi(`/companies/${route.params.id}/lifecycle`) }
  catch { lifecycle.value = null }
}

const platformAuth = usePlatformAuthStore()

// ADR-834 : each tab / action only for the permission its API requires (create_companies alone = overview + start of service)
const canManage = computed(() => platformAuth.hasPermission('manage_companies'))
const canViewAll = computed(() => platformAuth.hasPermission('view_companies'))
const canReadJobdomain = computed(() => (platformAuth.hasPermission('manage_jobdomains') || platformAuth.hasPermission('view_jobdomains')) && !platformAuth.isModuleInactive('platform.jobdomains'))
const canReadCompanyLog = computed(() => platformAuth.hasPermission('view_audit_logs') && !platformAuth.isModuleInactive('platform.audit'))
const logSource = ref('platform')
const canReadBilling = computed(() => platformAuth.hasPermission('view_billing') && !platformAuth.isModuleInactive('platform.billing'))
const TAB_PERMISSION = { configuration: 'manage_companies', billing: 'view_companies', modules: 'view_companies', activity: 'view_companies', extractions: 'view_companies', support: 'manage_support' }
const TAB_MODULE = { support: 'platform.support' } // M-C.2 : a tab fed by another module exists only while it is active
const tabAllowed = tab => (!TAB_PERMISSION[tab] || platformAuth.hasPermission(TAB_PERMISSION[tab])) && !(TAB_MODULE[tab] && platformAuth.isModuleInactive(TAB_MODULE[tab]))
const COMPANY_TABS = ['overview', 'configuration', 'billing', 'modules', 'members', 'support', 'extractions', 'activity'].filter(tabAllowed) // ADR-821 : configuration séparée de la synthèse
// ADR-820 : l'onglet vient du chemin ; les anciens liens `?tab=billing` (jusqu'ici ignorés) sont compris puis réécrits.
// M-C.2 : start of service is part of « Members & access » — an old /onboarding link opens it
const TAB_ALIAS = { onboarding: 'members' }
const askedTab = TAB_ALIAS[route.params.tab || route.query.tab] || route.params.tab || route.query.tab
const activeTab = ref(COMPANY_TABS.includes(askedTab) ? askedTab : 'overview')

// ─── Profile data ───────────────────────────────────
const company = ref(null)
const plan = ref(null)
const modules = ref([])
const addonSubscriptions = ref([])
const incompleteProfilesCount = ref(0)
const owner = ref(null)

// ─── Tab data (lazy loaded) ────────────────────────
const billingData = ref(null)
const billingLoading = ref(false)
const membersData = ref([])
const membersLoading = ref(false)
const activityData = ref([])
const activityLoading = ref(false)

// ─── Plan form ──────────────────────────────────────
const planForm = ref({ plan_key: '' })
const planPreview = ref(null)
const planPreviewLoading = ref(false)
const showPlanPreview = ref(false)
const pendingPlanKey = ref(null)

// ADR-964.1 (E) — the nature of the intervention and its reason (mandatory, journalled)
const planNature = ref('commercial')
const planReason = ref('')
const planReasonValid = computed(() => planReason.value.trim().length >= 5)

// a gesture or a derogation is a financial concession : manage_billing as well (as refunds and credit notes)
const planNatureItems = computed(() => ['commercial', 'gesture', 'derogation'].map(value => ({
  value,
  title: t(`platformCompanyDetail.planPreview.nature.${value}`),
  props: { disabled: value !== 'commercial' && !platformAuth.hasPermission('manage_billing') },
})))

// ─── Overview form ─────────────────────────────────
const overviewForm = ref({ name: '' })
const dynamicFields = ref([])
const dynamicForm = ref({})
const overviewSaving = ref(false)

// Group dynamic fields by section for structured display
const fieldByCode = code => dynamicFields.value.find(f => f.code === code)
const hasField = code => !!fieldByCode(code)

const fieldLabel = code => fieldByCode(code)?.label || code

const fiscalFields = computed(() =>
  ['siret', 'vat_number', 'legal_name', 'legal_form'].filter(hasField),
)

const companyAddressFields = computed(() =>
  ['company_address', 'company_complement', 'company_city', 'company_postal_code', 'company_region'].filter(hasField),
)

const contactFields = computed(() =>
  ['company_phone'].filter(hasField),
)

const billingAddressFields = computed(() =>
  ['billing_address', 'billing_complement', 'billing_city', 'billing_postal_code', 'billing_region', 'billing_email'].filter(hasField),
)

// ─── Wallet form ────────────────────────────────────
const walletDialog = ref(false)
const walletForm = ref({ type: 'credit', amount: '', reason: '' })
const walletLoading = ref(false)

const applyProfile = data => {
  company.value = data.company
  plan.value = data.plan
  modules.value = data.modules
  addonSubscriptions.value = data.addon_subscriptions || []
  owner.value = data.owner || null
  planForm.value.plan_key = data.company.plan_key || 'starter'
  incompleteProfilesCount.value = data.incomplete_profiles_count || 0

  // Overview form
  overviewForm.value.name = data.company.name || ''
  dynamicFields.value = data.dynamic_fields || []

  const df = {}
  for (const field of data.dynamic_fields || [])
    df[field.code] = field.value
  dynamicForm.value = df
}

onMounted(async () => {
  try {
    const [profileData] = await Promise.all([
      companiesStore.fetchCompanyProfile(route.params.id),

      // the plan list (GET /plans = manage_plans) only feeds the plan change, itself reserved to manage_companies
      canManage.value && platformAuth.hasPermission('manage_plans') ? companiesStore.fetchPlans().catch(() => null) : null,
      loadLifecycle(),
    ])

    applyProfile(profileData)

    // ADR-820 : arrivée directe sur /billing (ou ancien ?tab=billing) → données de facturation chargées
    // M-C.1 : an old `?tab=` link, or a tab the reader may not open (shared link) — the address says the tab shown
    if (route.query.tab || (route.params.tab && route.params.tab !== activeTab.value)) router.replace({ path: `/platform/companies/${route.params.id}${activeTab.value === 'overview' ? '' : `/${activeTab.value}`}` }) // by path : a named replace keeps an omitted param
    if (activeTab.value === 'billing' || (activeTab.value === 'overview' && tabAllowed('billing')))
      loadBilling() // ADR-962.38 : the overview reads the subscription (same endpoint, same right as the billing tab)
    // M-C.2 : a direct link to these tabs reads their data too (was : an empty list until the tab was changed and back)
    else if (activeTab.value === 'members') { loadMembers(); loadHandover() }
    else if (activeTab.value === 'activity') loadActivity()
  }
  catch (err) {
    const status = err?.status ?? err?.response?.status
    if (status === 403 || status === 404) {
      accessDenied.value = true

      return
    }
    toast(t('platformCompanyDetail.failedToLoad'), 'error')
    router.push('/platform/companies')
  }
  finally {
    isLoading.value = false
  }
})

// ─── Save overview ──────────────────────────────────
const saveOverview = async () => {
  overviewSaving.value = true
  try {
    const data = await companiesStore.updateCompanyProfile(route.params.id, {
      name: overviewForm.value.name,
      dynamic_fields: dynamicForm.value,
    })

    // Re-apply updated data
    company.value = data.company
    overviewForm.value.name = data.company.name
    dynamicFields.value = data.dynamic_fields || []

    const df = {}
    for (const field of data.dynamic_fields || [])
      df[field.code] = field.value
    dynamicForm.value = df

    toast(t('platformCompanyDetail.profileUpdated'), 'success')
  }
  catch (err) {
    toast(err?.data?.message || t('platformCompanyDetail.profileUpdateFailed'), 'error')
  }
  finally {
    overviewSaving.value = false
  }
}

// ─── Lazy tab loading ───────────────────────────────
const loadBilling = async () => {
  if (billingData.value) return
  billingLoading.value = true
  try {
    billingData.value = await companiesStore.fetchCompanyBilling(route.params.id)
  }
  catch {
    toast(t('platformCompanyDetail.failedToLoadBilling'), 'error')
  }
  finally {
    billingLoading.value = false
  }
}

const loadMembers = async () => {
  if (!canViewAll.value) return // M-C.2 : the member list (view_companies) ; start of service shows with any access
  if (membersData.value.length) return
  membersLoading.value = true
  try {
    const data = await companiesStore.fetchCompanyMembers(route.params.id)

    membersData.value = data.members
  }
  catch {
    toast(t('platformCompanyDetail.failedToLoadMembers'), 'error')
  }
  finally {
    membersLoading.value = false
  }
}

const loadActivity = async () => {
  if (activityData.value.length) return
  activityLoading.value = true
  try {
    const data = await companiesStore.fetchCompanyActivity(route.params.id)

    activityData.value = data.data || []
  }
  catch {
    toast(t('platformCompanyDetail.failedToLoadActivity'), 'error')
  }
  finally {
    activityLoading.value = false
  }
}

const refreshBilling = () => {
  billingData.value = null
  loadBilling()
}

const refreshMembers = () => {
  membersData.value = []
  loadMembers()
}

const refreshActivity = () => {
  activityData.value = []
  loadActivity()
}

watch(activeTab, tab => {
  const { tab: _, ...query } = route.query

  router.replace({ name: 'platform-companies-id', params: { id: route.params.id, tab: tab === 'overview' ? undefined : tab }, query })
  if (tab === 'billing' || (tab === 'overview' && tabAllowed('billing'))) loadBilling()
  else if (tab === 'members') { loadMembers(); loadHandover() }
  else if (tab === 'activity') loadActivity()
})

// M-C.2 — a blocked owner hand-over for this company (Operations › Alerts incident), settled from its record.
// Read only with every right the procedure requires : no refused request.
const canHandover = computed(() => ['view_alerts', 'manage_alerts', 'manage_companies'].every(p => platformAuth.hasPermission(p)) && !platformAuth.isModuleInactive('platform.alerts'))
const handoverAlert = ref(null)
const handoverOpen = ref(false)

const loadHandover = async () => {
  if (!canHandover.value) return
  try {
    const r = await $platformApi('/alerts', { params: { company_id: route.params.id, per_page: 100 } })

    handoverAlert.value = (r.alerts?.data || []).find(a => a.type === 'owner_transfer_blocked' && ['active', 'acknowledged'].includes(a.status)) || null
  }
  catch { handoverAlert.value = null }
}

const onHandoverDone = () => {
  handoverAlert.value = null
  loadMembers()
}

// ADR-982 (P2-b) : a link to another tab of the same sheet (the lifecycle card's « Extractions ») only changes the path —
// the tab follows it ; back and forward too. Same rules as on arrival : an unknown or forbidden tab is the overview.
watch(() => route.params.tab, tab => {
  const wanted = COMPANY_TABS.includes(TAB_ALIAS[tab] || tab) ? (TAB_ALIAS[tab] || tab) : 'overview'
  if (route.name === 'platform-companies-id' && wanted !== activeTab.value) activeTab.value = wanted
})

// ─── Plan change with preview ───────────────────────
const requestPlanChange = async planKey => {
  if (planKey === company.value.plan_key)
    return

  pendingPlanKey.value = planKey
  planPreviewLoading.value = true
  showPlanPreview.value = true

  try {
    planPreview.value = await companiesStore.fetchPlanChangePreview(company.value.id, planKey)
  }
  catch {
    planPreview.value = null
  }
  finally {
    planPreviewLoading.value = false
  }
}

const confirmPlanChange = async () => {
  actionLoading.value = true
  showPlanPreview.value = false

  try {
    // ADR-837 : interval kept by the server ; a change the billing policy defers is SCHEDULED, not applied now
    const res = await companiesStore.updateCompanyPlan(company.value.id, pendingPlanKey.value, null, {
      nature: planNature.value,
      reason: planReason.value.trim(),
    })

    const executed = res?.intent?.status === 'executed'

    company.value.plan_key = res?.company?.plan_key ?? company.value.plan_key
    planForm.value.plan_key = company.value.plan_key
    toast(executed ? t('companies.planUpdated') : t('companies.planChangeScheduled'), 'success')

    const profileData = await companiesStore.fetchCompanyProfile(route.params.id)

    applyProfile(profileData)

    if (billingData.value) {
      billingData.value = null
      loadBilling()
    }
  }
  catch (error) {
    planForm.value.plan_key = company.value.plan_key
    toast(error?.data?.message || t('companies.failedToUpdatePlan'), 'error')
  }
  finally {
    actionLoading.value = false
    pendingPlanKey.value = null
    planPreview.value = null
    planNature.value = 'commercial'
    planReason.value = ''
  }
}

const cancelPlanChange = () => {
  showPlanPreview.value = false
  planForm.value.plan_key = company.value.plan_key
  pendingPlanKey.value = null
  planPreview.value = null
  planNature.value = 'commercial'
  planReason.value = ''
}

// ─── Wallet adjustment ──────────────────────────────
const openWalletDialog = () => {
  // ADR-964.5 — one opened dialog = one adjustment : the key is kept across a retry of the same submission
  walletForm.value = { type: 'credit', amount: '', reason: '', key: `ui-wallet-${Date.now()}-${Math.random().toString(36).slice(2, 8)}` }
  walletDialog.value = true
}

const submitWalletAdjustment = async () => {
  if (!walletForm.value.amount || !walletForm.value.reason)
    return

  walletLoading.value = true

  try {
    const data = await companiesStore.adjustWallet(company.value.id, {
      type: walletForm.value.type,
      amount: Math.round(Number(walletForm.value.amount) * 100),
      reason: walletForm.value.reason,
      'idempotency_key': walletForm.value.key,
    })

    // ADR-964.5 — told in the operator's language, with the amount (the API message is technical English)
    toast(t(walletForm.value.type === 'credit' ? 'platformCompanyDetail.wallet.credited' : 'platformCompanyDetail.wallet.debited', {
      amount: formatMoney(Math.round(Number(walletForm.value.amount) * 100), { currency: company.value?.currency ?? 'EUR' }),
    }), 'success')
    walletDialog.value = false

    if (billingData.value) {
      billingData.value = null
      loadBilling()
    }
  }
  catch (error) {
    toast(error?.data?.message || t('platformCompanyDetail.walletAdjustFailed'), 'error')
  }
  finally {
    walletLoading.value = false
  }
}

// ─── Suspend / Reactivate ───────────────────────────
const suspendDialog = ref(false)

const openSuspendDialog = () => {
  suspendDialog.value = true
}

const confirmSuspend = async () => {
  suspendDialog.value = false
  actionLoading.value = true

  try {
    const data = await companiesStore.suspendCompany(company.value.id)

    company.value = data.company
    loadLifecycle()
    toast(t('companies.companySuspended'), 'success')
  }
  catch (error) {
    toast(error?.data?.message || t('companies.failedToSuspend'), 'error')
  }
  finally {
    actionLoading.value = false
  }
}

const reactivate = async () => {
  actionLoading.value = true

  try {
    const data = await companiesStore.reactivateCompany(company.value.id)

    company.value = data.company
    loadLifecycle()
    toast(t('companies.companyReactivated'), 'success')
  }
  catch (error) {
    toast(error?.data?.message || t('companies.failedToReactivate'), 'error')
  }
  finally {
    actionLoading.value = false
  }
}

// ─── Module toggle ──────────────────────────────────
const moduleToggleLoading = ref(null)

// P3-c — switching off (or on) goes through the lifecycle dialog : impact, confirmed cascade, now or a chosen date.
// Switching a module whose deactivation is scheduled back on keeps it (the server cancels the scheduling).
const lifecycleModule = ref(null)
const lifecycleAction = ref('deactivate')

const runModule = async (mod, call) => {
  moduleToggleLoading.value = mod.key
  try {
    const data = await call()

    if (data?.modules) modules.value = data.modules
    toast(data?.message || t('platformCompanyModules.lifecycle.done'), 'success')
    lifecycleModule.value = null
  }
  catch (error) {
    toast(error?.data?.message || t('platformCompanyDetail.failedToToggleModule'), 'error')
  }
  finally {
    moduleToggleLoading.value = null
  }
}

const toggleModule = mod => {
  if (mod.lifecycle?.action === 'deactivate')
    return runModule(mod, () => companiesStore.enableModule(company.value.id, mod.key))
  lifecycleAction.value = mod.is_enabled_for_company ? 'deactivate' : 'activate'
  lifecycleModule.value = mod
}

const confirmLifecycle = ({ cascade, effectiveAt }) => {
  const mod = lifecycleModule.value
  if (!mod) return
  if (lifecycleAction.value === 'deactivate')
    return runModule(mod, () => companiesStore.disableModule(company.value.id, mod.key, { cascade, effectiveAt }))

  return runModule(mod, () => (effectiveAt
    ? companiesStore.scheduleModuleActivation(company.value.id, mod.key, effectiveAt)
    : companiesStore.enableModule(company.value.id, mod.key)))
}

const cancelModuleLifecycle = mod => runModule(mod, () => companiesStore.cancelModuleLifecycle(company.value.id, mod.key))


// ─── ADR-821 : synthèse ─────────────────────────────
const { moduleName } = useCatalogText()
const { locale } = useI18n()
const activeModulesList = computed(() => (modules.value || []).filter(m => m.is_enabled_for_company && m.type !== 'core'))

const summaryStats = computed(() => [
  { key: 'status', icon: company.value?.status === 'active' ? 'tabler-circle-check' : 'tabler-player-pause', color: company.value?.status === 'active' ? 'success' : 'warning',
    value: t(`platformCompanySummary.status.${company.value?.status || 'active'}`), label: t('platformCompanyDetail.companyStatus') },
  { key: 'members', icon: 'tabler-users', color: 'primary', value: company.value?.memberships_count ?? 0, label: t('platformCompanySummary.members') },
  { key: 'modules', icon: 'tabler-puzzle', color: 'info', value: activeModulesList.value.length, label: t('platformCompanySummary.modules') },
  { key: 'plan', icon: 'tabler-crown', color: 'secondary', value: plan.value?.name || '—', label: t('l7.companies.plan') }, // ADR-861 : a full strip
])


// ADR-861 (L7.7) — the header names the company and its context ; one browser-tab title per company and tab
const headerContext = computed(() => [company.value?.slug, company.value?.jobdomain_label || company.value?.jobdomain_key, company.value?.market_key].filter(Boolean).join(' · '))

// ADR-842 (M5, UXP-06) — identity (activity, plan, owner, market, creation date) lives in the left panel only ;
// the overview shows the situation (status, team, modules) and leads to the tab where each thing is handled.

// ADR-962.38 (H5.1, P-011) — the overview answers : who is this client, where do its account and subscription stand,
// what does it really use, what needs an intervention. Read-only ; no amount ; every action stays in its tab and right.
const canSeeSubscription = computed(() => tabAllowed('billing')) // = GET /companies/{id}/billing (view_companies), as the billing tab
const subscription = computed(() => billingData.value?.subscription || null)
const daysUntil = d => (d ? Math.ceil((new Date(d) - new Date()) / 86400000) : null)

const subscriptionRows = computed(() => {
  const s = subscription.value
  if (!s) return []

  const rows = [
    { key: 'plan', label: t('l7.companies.plan'), value: plan.value?.name || s.plan_key || '—' },

    // ADR-962.90 : the commercial state (an ended trial reads « Essai terminé — paiement attendu », never « En essai »)
    s.commercial_state
      ? { key: 'status', label: t('common.status'), value: t(`subscriptionState.${s.commercial_state}`), tone: commercialStateColor(s.commercial_state) }
      : { key: 'status', label: t('common.status'), value: t(`billingStatus.${s.status}`, s.status), tone: { active: 'success', trialing: 'info', past_due: 'error', suspended: 'warning' }[s.status] },
  ]

  if (s.interval) rows.push({ key: 'interval', label: t('platformCompanyOverview.interval'), value: t(`platformCompanyOverview.intervals.${s.interval}`, s.interval) })
  if (s.status === 'trialing' && s.trial_ends_at) rows.push({ key: 'trial', label: t('platformCompanyOverview.trialEnds'), value: formatDate(s.trial_ends_at) })
  else if (s.current_period_end) rows.push({ key: 'renewal', label: s.cancel_at_period_end ? t('platformCompanyOverview.endsOn') : t('platformCompanyOverview.renewsOn'), value: formatDate(s.current_period_end) })

  return rows
})

const attentionItems = computed(() => {
  const items = []
  const s = subscription.value
  if (company.value?.status === 'suspended') items.push({ key: 'suspended', icon: 'tabler-player-pause', color: 'warning', text: t('platformCompanyOverview.attention.suspended') })
  if (s?.status === 'past_due') items.push({ key: 'past_due', icon: 'tabler-alert-triangle', color: 'error', text: t('platformCompanyOverview.attention.pastDue'), tab: 'billing' })
  if (billingData.value?.dunning_invoices?.length) items.push({ key: 'dunning', icon: 'tabler-receipt-off', color: 'error', text: t('platformCompanyOverview.attention.dunning', { n: billingData.value.dunning_invoices.length }), tab: 'billing' })
  if (s?.cancel_at_period_end) items.push({ key: 'ending', icon: 'tabler-calendar-x', color: 'warning', text: t('platformCompanyOverview.attention.ending', { date: formatDate(s.current_period_end) }), tab: 'billing' })
  if (s?.commercial_state === 'trial_ended_payment_due') items.push({ key: 'trial_ended', icon: 'tabler-hourglass-off', color: 'error', text: t('subscriptionState.trial_ended_payment_due'), tab: 'billing' }) // ADR-962.90
  const trialDays = s?.status === 'trialing' && s?.commercial_state !== 'trial_ended_payment_due' ? daysUntil(s.trial_ends_at) : null
  if (trialDays !== null && trialDays <= 7) items.push({ key: 'trial', icon: 'tabler-hourglass', color: 'info', text: t('platformCompanyOverview.attention.trial', { n: Math.max(trialDays, 0) }), tab: 'billing' })
  if (incompleteProfilesCount.value > 0) items.push({ key: 'profiles', icon: 'tabler-user-exclamation', color: 'warning', text: t('platformCompanyDetail.incompleteProfiles', { count: incompleteProfilesCount.value }), tab: tabAllowed('members') ? 'members' : null })
  if (!activeModulesList.value.length) items.push({ key: 'modules', icon: 'tabler-puzzle-off', color: 'warning', text: t('platformCompanyOverview.attention.noModule'), tab: tabAllowed('modules') ? 'modules' : null })

  return items
})

// ─── Tabs definition ────────────────────────────────
const tabs = computed(() => [
  { value: 'overview', icon: 'tabler-layout-dashboard', title: t('platformCompanyDetail.overview') },
  { value: 'configuration', icon: 'tabler-settings', title: t('platformCompanySummary.configuration') },
  { value: 'billing', icon: 'tabler-receipt', title: t('platformCompanyDetail.billing.tab') },
  { value: 'modules', icon: 'tabler-puzzle', title: t('platformCompanyDetail.modules') },
  { value: 'members', icon: 'tabler-users', title: t('platformCompanyDetail.membersAccessTab') }, // M-C.2 : + start of service, owner hand-over
  { value: 'support', icon: 'tabler-lifebuoy', title: t('platformCompanyDetail.supportTab') }, // M-C.2 : this company's tickets
  { value: 'extractions', icon: 'tabler-database-export', title: t('platformExtracts.tab') }, // ADR-982 (P2-b)
  { value: 'activity', icon: 'tabler-history', title: t('platformCompanyDetail.activity.tab') },
].filter(tab => tabAllowed(tab.value)))

watchEffect(() => {
  if (company.value) document.title = [company.value.name, tabs.value.find(x => x.value === activeTab.value)?.title, t('l7.companies.family'), 'Leezr'].filter(Boolean).join(' · ')
})
</script>

<template>
  <div>
    <!-- Loading -->
    <VCard
      v-if="isLoading"
      class="pa-8 text-center"
    >
      <VProgressCircular indeterminate />
    </VCard>

    <AppAccessState
      v-else-if="accessDenied"
      :title="t('platformForbidden.recordTitle')"
      :message="t('platformForbidden.recordMessage')"
      :hint="t('platformForbidden.hint')"
      :actions="[{ label: t('platformForbidden.home'), to: '/platform', testid: 'access-state-home' }]"
      testid="platform-record-forbidden"
    />

    <template v-else-if="company">
      <AppPageHeader
        :back="{ to: '/platform/companies', label: t('l7.companies.family') }"
        :eyebrow="t('l7.companies.detail')"
        :title="company.name"
        :description="headerContext"
        data-test="company-detail-header"
      >
        <!-- M-C.2 : where the company stands (lifecycle, view_companies), and its administrative actions in one place -->
        <template
          v-if="lifecycle"
          #meta
        >
          <CompanyStatusChips :life="lifecycle" />
        </template>
        <template
          v-if="canManage"
          #actions
        >
          <VMenu location="bottom end">
            <template #activator="{ props: menu }">
              <VBtn
                v-bind="menu"
                variant="tonal"
                append-icon="tabler-chevron-down"
                :loading="actionLoading"
                data-test="company-actions"
              >
                {{ t('common.actions') }}
              </VBtn>
            </template>
            <VList density="compact">
              <VListItem
                v-if="company.status === 'active'"
                prepend-icon="tabler-ban"
                base-color="warning"
                data-test="company-action-suspend"
                @click="openSuspendDialog"
              >
                <VListItemTitle>{{ t('companies.suspend') }}</VListItemTitle>
              </VListItem>
              <VListItem
                v-else
                prepend-icon="tabler-check"
                base-color="success"
                data-test="company-action-reactivate"
                @click="reactivate"
              >
                <VListItemTitle>{{ t('companies.reactivate') }}</VListItemTitle>
              </VListItem>
            </VList>
          </VMenu>
        </template>
      </AppPageHeader>

      <!-- ADR-861 : tabs span the page (7 tabs no longer squeezed into the right column) -->
      <VTabs
        v-model="activeTab"
        class="v-tabs-pill mb-6"
        show-arrows
        data-test="company-detail-tabs"
      >
        <VTab
          v-for="tab in tabs"
          :key="tab.value"
          :value="tab.value"
        >
          {{ tab.title }}
        </VTab>
      </VTabs>

      <!-- 360° Layout: Bio Panel (left) + Tabs (right) -->
      <VRow>
        <!-- Left: Bio Panel -->
        <VCol
          cols="12"
          md="5"
          lg="4"
        >
          <CompanyBioPanel
            :company="company"
            :plan="plan"
            :billing="billingData"
            :owner="owner"
            :members-count="company.memberships_count ?? 0"
            :incomplete-profiles-count="incompleteProfilesCount"
          />
        </VCol>

        <!-- Right: Tabbed Content -->
        <VCol
          cols="12"
          md="7"
          lg="8"
        >
          <VWindow
            v-model="activeTab"
            class="disable-tab-transition"
            :touch="false"
          >
            <!-- ─── Synthèse (ADR-821) ──────────────── -->
            <VWindowItem value="overview">
              <AppStatStrip
                :items="summaryStats.map(k => ({ key: k.key, label: k.label, value: k.value, icon: k.icon, tone: k.key === 'status' ? k.color : 'muted', testid: `pc-stat-${k.key}` }))"
                class="mb-6"
                data-test="pc-stats"
              />
              <!-- M-C.2 : the end of relationship (obligations, retention, extractions) is part of the company's synthesis -->
              <CompanyLifecycleCard
                v-if="canViewAll"
                :company-id="company.id"
                :lifecycle="lifecycle"
              />
              <VRow class="mb-2">
                <VCol
                  cols="12"
                  :md="canSeeSubscription ? 6 : 12"
                >
                  <VCard
                    class="h-100"
                    data-test="pc-attention"
                  >
                    <VCardItem>
                      <VCardTitle>{{ t('platformCompanyOverview.attention.title') }}</VCardTitle>
                    </VCardItem>
                    <VCardText
                      v-if="billingLoading && canSeeSubscription"
                      class="text-disabled"
                    >
                      {{ t('common.loading') }}
                    </VCardText>
                    <VCardText
                      v-else-if="!attentionItems.length"
                      class="d-flex align-center gap-2 text-success"
                      data-test="pc-attention-none"
                    >
                      <VIcon icon="tabler-circle-check" />
                      {{ t('platformCompanyOverview.attention.none') }}
                    </VCardText>
                    <VList
                      v-else
                      density="compact"
                    >
                      <VListItem
                        v-for="item in attentionItems"
                        :key="item.key"
                        :data-test="`pc-attention-${item.key}`"
                        @click="item.tab ? activeTab = item.tab : null"
                      >
                        <template #prepend>
                          <VIcon
                            :icon="item.icon"
                            :color="item.color"
                            size="20"
                          />
                        </template>
                        <VListItemTitle class="text-wrap">
                          {{ item.text }}
                        </VListItemTitle>
                        <template
                          v-if="item.tab"
                          #append
                        >
                          <VIcon
                            icon="tabler-chevron-right"
                            size="18"
                          />
                        </template>
                      </VListItem>
                    </VList>
                  </VCard>
                </VCol>
                <VCol
                  v-if="canSeeSubscription"
                  cols="12"
                  md="6"
                >
                  <VCard
                    class="h-100"
                    data-test="pc-subscription"
                  >
                    <VCardItem>
                      <VCardTitle>{{ t('platformCompanySummary.subscription') }}</VCardTitle>
                      <template #append>
                        <VBtn
                          size="small"
                          variant="text"
                          data-test="pc-subscription-open"
                          @click="activeTab = 'billing'"
                        >
                          {{ t('platformCompanySummary.open') }}
                        </VBtn>
                      </template>
                    </VCardItem>
                    <VCardText
                      v-if="!subscription"
                      class="text-disabled"
                    >
                      {{ billingLoading ? t('common.loading') : t('platformCompanyOverview.noSubscription') }}
                    </VCardText>
                    <VList
                      v-else
                      density="compact"
                    >
                      <VListItem
                        v-for="row in subscriptionRows"
                        :key="row.key"
                        :data-test="`pc-subscription-${row.key}`"
                      >
                        <VListItemSubtitle>{{ row.label }}</VListItemSubtitle>
                        <VListItemTitle :class="row.tone ? `text-${row.tone}` : ''">
                          {{ row.value }}
                        </VListItemTitle>
                      </VListItem>
                    </VList>
                  </VCard>
                </VCol>
              </VRow>
              <VCard data-test="pc-active-modules">
                <VCardItem>
                  <VCardTitle>{{ t('platformCompanySummary.activeModules', { n: activeModulesList.length }) }}</VCardTitle>
                  <template
                    v-if="canViewAll"
                    #append
                  >
                    <VBtn
                      size="small"
                      variant="text"
                      @click="activeTab = 'modules'"
                    >
                      {{ t('platformCompanySummary.manage') }}
                    </VBtn>
                  </template>
                </VCardItem>
                <VCardText class="d-flex flex-wrap gap-2">
                  <VChip
                    v-for="m in activeModulesList"
                    :key="m.key"
                    size="small"
                    label
                    variant="tonal"
                    color="primary"
                  >
                    {{ moduleName(m.key, m.name) }}
                  </VChip>
                  <span
                    v-if="!activeModulesList.length"
                    class="text-disabled"
                  >—</span>
                </VCardText>
              </VCard>
            </VWindowItem>

            <!-- ─── Configuration (identité légale, adresses) ── -->
            <VWindowItem value="configuration">
              <!-- General info -->
              <VCard
                flat
                border
              >
                <VCardTitle class="text-subtitle-1 font-weight-medium">
                  {{ t('platformCompanyDetail.generalInfo') }}
                </VCardTitle>
                <VCardText>
                  <VRow>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <AppTextField
                        v-model="overviewForm.name"
                        :label="t('platformCompanyDetail.companyName')"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <AppTextField
                        :model-value="company.slug"
                        :label="t('common.slug')"
                        disabled
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <AppTextField
                        :model-value="company.market_key || '—'"
                        :label="t('platformCompanyDetail.bio.market')"
                        disabled
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <AppTextField
                        :model-value="company.legal_status_key || '—'"
                        :label="t('platformCompanyDetail.legalStatus')"
                        disabled
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <AppTextField
                        :model-value="formatDate(company.created_at)"
                        :label="t('common.created')"
                        disabled
                      />
                    </VCol>
                  </VRow>
                </VCardText>
              </VCard>

              <!-- Fiscal info -->
              <VCard
                v-if="fiscalFields.length"
                flat
                border
                class="mt-4"
              >
                <VCardTitle class="text-subtitle-1 font-weight-medium">
                  {{ t('platformCompanyDetail.fiscalInfo') }}
                </VCardTitle>
                <VCardText>
                  <VRow>
                    <VCol
                      v-for="code in fiscalFields"
                      :key="code"
                      cols="12"
                      md="6"
                    >
                      <AppTextField
                        :model-value="dynamicForm[code]"
                        :label="fieldLabel(code)"
                        @update:model-value="dynamicForm[code] = $event"
                      />
                    </VCol>
                  </VRow>
                </VCardText>
              </VCard>

              <!-- Contact -->
              <VCard
                v-if="contactFields.length"
                flat
                border
                class="mt-4"
              >
                <VCardTitle class="text-subtitle-1 font-weight-medium">
                  {{ t('platformCompanyDetail.contactInfo') }}
                </VCardTitle>
                <VCardText>
                  <VRow>
                    <VCol
                      v-for="code in contactFields"
                      :key="code"
                      cols="12"
                      md="6"
                    >
                      <AppTextField
                        :model-value="dynamicForm[code]"
                        :label="fieldLabel(code)"
                        @update:model-value="dynamicForm[code] = $event"
                      />
                    </VCol>
                  </VRow>
                </VCardText>
              </VCard>

              <!-- Company address -->
              <VCard
                v-if="companyAddressFields.length"
                flat
                border
                class="mt-4"
              >
                <VCardTitle class="text-subtitle-1 font-weight-medium">
                  {{ t('platformCompanyDetail.companyAddress') }}
                </VCardTitle>
                <VCardText>
                  <VRow>
                    <VCol
                      v-for="code in companyAddressFields"
                      :key="code"
                      cols="12"
                      md="6"
                    >
                      <AppTextField
                        :model-value="dynamicForm[code]"
                        :label="fieldLabel(code)"
                        @update:model-value="dynamicForm[code] = $event"
                      />
                    </VCol>
                    <VCol
                      v-if="company?.market_key"
                      cols="12"
                      md="6"
                    >
                      <AppTextField
                        :model-value="company.market_key"
                        :label="t('platformCompanyDetail.country')"
                        disabled
                      />
                    </VCol>
                  </VRow>
                </VCardText>
              </VCard>

              <!-- Billing address -->
              <VCard
                v-if="billingAddressFields.length"
                flat
                border
                class="mt-4"
              >
                <VCardTitle class="text-subtitle-1 font-weight-medium">
                  {{ t('platformCompanyDetail.billingAddress') }}
                </VCardTitle>
                <VCardText>
                  <VRow>
                    <VCol
                      v-for="code in billingAddressFields"
                      :key="code"
                      cols="12"
                      md="6"
                    >
                      <AppTextField
                        :model-value="dynamicForm[code]"
                        :label="fieldLabel(code)"
                        @update:model-value="dynamicForm[code] = $event"
                      />
                    </VCol>
                    <VCol
                      v-if="company?.market_key"
                      cols="12"
                      md="6"
                    >
                      <AppTextField
                        :model-value="company.market_key"
                        :label="t('platformCompanyDetail.country')"
                        disabled
                      />
                    </VCol>
                  </VRow>
                </VCardText>
              </VCard>

              <!-- Save -->
              <div class="d-flex justify-end mt-4">
                <VBtn
                  color="primary"
                  :loading="overviewSaving"
                  @click="saveOverview"
                >
                  {{ t('common.save') }}
                </VBtn>
              </div>
              <!-- M-C.2 : this company against its job domain (read only) — was reached by picking it in the job domain page -->
              <VCard
                v-if="canReadJobdomain"
                class="mt-6"
                data-test="company-jobdomain-card"
              >
                <VCardItem
                  :title="t('platformCompanyDetail.jobdomainReport.title')"
                  :subtitle="t('platformCompanyDetail.jobdomainReport.hint')"
                />
                <VCardText>
                  <CompanyJobdomainReport :company-id="company.id" />
                </VCardText>
              </VCard>
            </VWindowItem>

            <!-- ─── Billing ───────────────────────── -->
            <VWindowItem value="billing">
              <!-- ADR-842 (M5) — the commercial decision sits next to the subscription it changes (was in « Configuration ») -->
              <VCard
                v-if="canManage"
                flat
                border
                class="mb-6"
                data-testid="company-plan-change"
              >
                <VCardItem>
                  <VCardTitle class="text-subtitle-1 font-weight-medium">
                    {{ t('platformCompanyDetail.planChange.title') }}
                  </VCardTitle>
                  <VCardSubtitle class="text-wrap">
                    {{ t('platformCompanyDetail.planChange.hint') }}
                  </VCardSubtitle>
                </VCardItem>
                <VCardText>
                  <AppSelect
                    v-model="planForm.plan_key"
                    :items="companiesStore.plans"
                    item-title="name"
                    item-value="key"
                    :label="t('companies.plan')"
                    :loading="actionLoading"
                    style="max-inline-size: 320px;"
                    @update:model-value="requestPlanChange"
                  />
                </VCardText>
              </VCard>
              <CompanyBillingTab
                :billing="billingData"
                :loading="billingLoading"
                :company-id="company.id"
                @adjust-wallet="openWalletDialog"
                @refresh="refreshBilling"
              />
              <!--
                M-C.2 : this company's ledger, periods, freeze and drifts (view_billing) — read here, never by a typed
                identifier ; each panel loads only when opened
              -->
              <VCard
                v-if="canReadBilling"
                class="mt-6"
                data-test="company-financial-control"
              >
                <VCardItem>
                  <VCardTitle>{{ t('platformCompanyDetail.financialControl.title') }}</VCardTitle>
                  <VCardSubtitle class="text-wrap">
                    {{ t('platformCompanyDetail.financialControl.hint') }}
                  </VCardSubtitle>
                </VCardItem>
                <VExpansionPanels
                  variant="accordion"
                  class="px-4 pb-4"
                >
                  <VExpansionPanel data-test="company-ledger">
                    <VExpansionPanelTitle>{{ t('platformCompanyDetail.financialControl.ledger') }}</VExpansionPanelTitle>
                    <VExpansionPanelText>
                      <BillingLedgerTab :company-id="company.id" />
                    </VExpansionPanelText>
                  </VExpansionPanel>
                  <VExpansionPanel data-test="company-disputes-panel">
                    <VExpansionPanelTitle>{{ t('platformCompanyDetail.disputes.panel') }}</VExpansionPanelTitle>
                    <VExpansionPanelText>
                      <CompanyDisputesCard :company-id="company.id" />
                    </VExpansionPanelText>
                  </VExpansionPanel>
                  <VExpansionPanel data-test="company-governance">
                    <VExpansionPanelTitle>{{ t('platformCompanyDetail.financialControl.governance') }}</VExpansionPanelTitle>
                    <VExpansionPanelText>
                      <BillingGovernanceTab :company-id="company.id" />
                    </VExpansionPanelText>
                  </VExpansionPanel>
                </VExpansionPanels>
              </VCard>
            </VWindowItem>

            <!-- ─── Modules ───────────────────────── -->
            <VWindowItem value="modules">
              <CompanyModulesTab
                :modules="modules"
                :can-manage="canManage"
                :can-see-amounts="tabAllowed('billing')"
                :loading-key="moduleToggleLoading"
                @toggle="toggleModule"
                @cancel-lifecycle="cancelModuleLifecycle"
              />
              <CompanyModuleLifecycleDialog
                :company-id="company.id"
                :module="lifecycleModule"
                :action="lifecycleAction"
                :busy="!!moduleToggleLoading"
                @close="lifecycleModule = null"
                @confirm="confirmLifecycle"
              />
            </VWindowItem>

            <!-- ─── Members ───────────────────────── -->
            <VWindowItem value="members">
              <!-- M-C.2 : a blocked owner hand-over is settled here, on the company (same dialog as Operations › Alerts) -->
              <VAlert
                v-if="handoverAlert"
                type="error"
                variant="tonal"
                class="mb-6"
                data-test="company-owner-handover"
              >
                <div class="d-flex flex-wrap align-center gap-4">
                  <div class="flex-grow-1">
                    {{ t('alerts.ownerHandover.title') }}
                  </div>
                  <VBtn
                    color="error"
                    variant="flat"
                    data-test="company-owner-handover-open"
                    @click="handoverOpen = true"
                  >
                    {{ t('alerts.ownerHandover.action') }}
                  </VBtn>
                </div>
              </VAlert>
              <OwnerHandoverDialog
                v-if="handoverAlert"
                v-model="handoverOpen"
                :alert-id="handoverAlert.id"
                @done="onHandoverDone"
              />
              <!-- ADR-834 : start of service (any access to the record) -->
              <CompanyOnboardingTab
                v-if="activeTab === 'members'"
                :company-id="route.params.id"
                @go-tab="tab => activeTab = tab"
              />
              <CompanyMembersTab
                v-if="canViewAll"
                class="mt-6"
                :members="membersData"
                :loading="membersLoading"
                @refresh="refreshMembers"
              />
            </VWindowItem>

            <!-- ─── Extractions (ADR-982, P2-b) : the same view as Companies › Extractions, for this company ─── -->
            <VWindowItem value="support">
              <CommunicationsSupport
                v-if="activeTab === 'support'"
                :company-id="company.id"
              />
            </VWindowItem>

            <VWindowItem value="extractions">
              <PlatformExtracts
                v-if="activeTab === 'extractions'"
                :company-id="Number(route.params.id)"
              />
            </VWindowItem>

            <!-- ─── Activity ──────────────────────── -->
            <VWindowItem value="activity">
              <!--
                M-C.2 : one Log tab, two sources kept apart (no physical merge) — what Platform did to this company, and the
                company's own log read through the M-C.1 projection (view_audit_logs : HR details stay the company's)
              -->
              <VBtnToggle
                v-if="canReadCompanyLog"
                v-model="logSource"
                mandatory
                density="compact"
                color="primary"
                variant="outlined"
                class="mb-4"
                data-test="company-log-source"
              >
                <VBtn
                  value="platform"
                  data-test="company-log-source-platform"
                >
                  {{ t('platformCompanyDetail.logSource.platform') }}
                </VBtn>
                <VBtn
                  value="company"
                  data-test="company-log-source-company"
                >
                  {{ t('platformCompanyDetail.logSource.company') }}
                </VBtn>
              </VBtnToggle>
              <CompanyLogsTab
                v-if="canReadCompanyLog && logSource === 'company'"
                :company-id="company.id"
                embedded
              />
              <CompanyActivityTab
                v-else
                :logs="activityData"
                :loading="activityLoading"
                @refresh="refreshActivity"
              />
            </VWindowItem>
          </VWindow>
        </VCol>
      </VRow>
    </template>

    <!-- Plan Change Preview Dialog -->
    <VDialog
      v-model="showPlanPreview"
      max-width="600"
      persistent
    >
      <VCard>
        <VCardTitle>
          <VIcon
            icon="tabler-exchange"
            class="me-2"
          />
          {{ t('platformCompanyDetail.planPreview.title') }}
        </VCardTitle>

        <VCardText
          v-if="planPreviewLoading"
          class="text-center pa-6"
        >
          <VProgressCircular indeterminate />
        </VCardText>

        <VCardText v-else-if="planPreview">
          <!-- Plan comparison -->
          <div
            class="d-flex align-center justify-space-between pa-3 rounded"
            style="background: rgb(var(--v-theme-surface));"
          >
            <div class="text-center">
              <div class="text-caption text-medium-emphasis">
                {{ t('platformCompanyDetail.planPreview.currentPlan') }}
              </div>
              <div class="text-h6">
                {{ planPreview.from_plan?.name }}
              </div>
              <div class="text-body-2">
                {{ formatMoney(planPreview.from_plan?.price, { currency: planPreview.currency }) }}/{{ planPreview.from_plan?.interval === 'yearly' ? t('common.year') : t('common.month') }}
              </div>
            </div>
            <VIcon
              icon="tabler-arrow-right"
              size="24"
            />
            <div class="text-center">
              <div class="text-caption text-medium-emphasis">
                {{ t('platformCompanyDetail.planPreview.newPlan') }}
              </div>
              <div class="text-h6">
                {{ planPreview.to_plan?.name }}
              </div>
              <div class="text-body-2">
                {{ formatMoney(planPreview.to_plan?.price, { currency: planPreview.currency }) }}/{{ planPreview.to_plan?.interval === 'yearly' ? t('common.year') : t('common.month') }}
              </div>
            </div>
          </div>

          <!-- Timing badge -->
          <div class="mt-3 mb-4">
            <VChip
              :color="planPreview.is_upgrade ? 'success' : 'warning'"
              size="small"
            >
              {{ planPreview.is_upgrade ? t('platformCompanyDetail.planPreview.upgrade') : t('platformCompanyDetail.planPreview.downgrade') }}
            </VChip>
            <VChip
              size="small"
              variant="tonal"
              class="ms-2"
            >
              {{ planPreview.timing === 'immediate' ? t('platformCompanyDetail.planPreview.timingImmediate') : t('platformCompanyDetail.planPreview.timingEndOfPeriod') }}
            </VChip>
          </div>

          <!-- Downgrade warning -->
          <VAlert
            v-if="!planPreview.is_upgrade"
            type="warning"
            variant="tonal"
            density="compact"
            class="mb-4"
          >
            <template #title>
              {{ t('platformCompanyDetail.planPreview.downgradeWarningTitle') }}
            </template>
            {{ t('platformCompanyDetail.planPreview.downgradeWarningText') }}
          </VAlert>

          <!-- Wallet deduction highlight -->
          <VAlert
            v-if="planPreview.immediate?.wallet_deduction > 0"
            type="info"
            variant="tonal"
            density="compact"
            icon="tabler-wallet"
            class="mb-4"
          >
            {{ t('platformCompanyDetail.planPreview.walletDeductionAlert', { amount: formatMoney(planPreview.immediate.wallet_deduction, { currency: planPreview.currency }), balance: formatMoney(planPreview.wallet_balance, { currency: planPreview.currency }) }) }}
          </VAlert>

          <!-- Immediate billing details -->
          <template v-if="planPreview.immediate && planPreview.timing === 'immediate'">
            <h6 class="text-h6 mb-2">
              {{ t('platformCompanyDetail.planPreview.immediateBilling') }}
            </h6>

            <!-- Proration lines -->
            <template v-if="planPreview.proration">
              <div class="d-flex justify-space-between text-body-2 mb-1">
                <span class="text-success">
                  {{ t('platformCompanyDetail.planPreview.credit') }}
                  <span class="text-medium-emphasis">({{ planPreview.proration.days_remaining }}/{{ planPreview.proration.total_days }} {{ t('platformCompanyDetail.planPreview.days') }})</span>
                </span>
                <span class="text-success">
                  -{{ formatMoney(planPreview.proration.credit_old_plan, { currency: planPreview.currency }) }}
                </span>
              </div>
              <div class="d-flex justify-space-between text-body-2 mb-1">
                <span>{{ t('platformCompanyDetail.planPreview.charge') }}</span>
                <span>{{ formatMoney(planPreview.proration.charge_new_plan, { currency: planPreview.currency }) }}</span>
              </div>
            </template>

            <VDivider class="my-2" />

            <!-- Subtotal -->
            <div class="d-flex justify-space-between text-body-2 mb-1">
              <span>{{ t('platformCompanyDetail.planPreview.subtotal') }}</span>
              <span>{{ formatMoney(planPreview.immediate.subtotal, { currency: planPreview.currency }) }}</span>
            </div>

            <!-- Tax -->
            <div
              v-if="planPreview.immediate.tax_amount > 0"
              class="d-flex justify-space-between text-body-2 mb-1"
            >
              <span>{{ t('platformCompanyDetail.planPreview.tax') }} ({{ (planPreview.immediate.tax_rate_bps / 100).toFixed(1) }}%)</span>
              <span>{{ formatMoney(planPreview.immediate.tax_amount, { currency: planPreview.currency }) }}</span>
            </div>

            <VDivider class="my-2" />

            <!-- Total -->
            <div class="d-flex justify-space-between text-body-1 font-weight-bold mb-1">
              <span>{{ t('platformCompanyDetail.planPreview.total') }}</span>
              <span>{{ formatMoney(planPreview.immediate.total, { currency: planPreview.currency }) }}</span>
            </div>

            <!-- Wallet deduction -->
            <div
              v-if="planPreview.immediate.wallet_deduction > 0"
              class="d-flex justify-space-between text-body-2 text-success mb-1"
            >
              <span>{{ t('platformCompanyDetail.planPreview.walletDeduction') }}</span>
              <span>-{{ formatMoney(planPreview.immediate.wallet_deduction, { currency: planPreview.currency }) }}</span>
            </div>

            <!-- Wallet credit added (downgrade) -->
            <div
              v-if="planPreview.immediate.wallet_credit_added > 0"
              class="d-flex justify-space-between text-body-2 text-info mb-1"
            >
              <span>{{ t('platformCompanyDetail.planPreview.walletCreditAdded') }}</span>
              <span>+{{ formatMoney(planPreview.immediate.wallet_credit_added, { currency: planPreview.currency }) }}</span>
            </div>

            <!-- Amount due after wallet -->
            <div
              v-if="planPreview.immediate.estimated_amount_due !== planPreview.immediate.total"
              class="d-flex justify-space-between text-body-1 font-weight-bold mt-2"
            >
              <span>{{ t('platformCompanyDetail.planPreview.amountDue') }}</span>
              <span :class="planPreview.immediate.estimated_amount_due > 0 ? 'text-error' : 'text-success'">
                {{ formatMoney(Math.abs(planPreview.immediate.estimated_amount_due), { currency: planPreview.currency }) }}
              </span>
            </div>
          </template>

          <!-- End of period (deferred change) -->
          <template v-else>
            <VAlert
              type="info"
              variant="tonal"
              density="compact"
            >
              {{ t('platformCompanyDetail.planPreview.noImmediateImpact') }}
            </VAlert>
          </template>

          <!-- Wallet balance -->
          <div
            v-if="planPreview.wallet_balance != null"
            class="d-flex justify-space-between text-body-2 pa-3 rounded mt-4"
            style="background: rgb(var(--v-theme-surface));"
          >
            <span class="text-medium-emphasis">
              <VIcon
                icon="tabler-wallet"
                size="16"
                class="me-1"
              />
              {{ t('platformCompanyDetail.planPreview.walletBalance') }}
            </span>
            <span class="font-weight-medium">
              {{ formatMoney(planPreview.wallet_balance, { currency: planPreview.currency }) }}
            </span>
          </div>

          <!-- Addons impact -->
          <template v-if="planPreview.addons?.length">
            <VDivider class="my-4" />
            <h6 class="text-h6 mb-2">
              {{ t('platformCompanyDetail.planPreview.addonsImpact') }}
            </h6>
            <div
              v-for="addon in planPreview.addons"
              :key="addon.module_key"
              class="d-flex justify-space-between text-body-2 mb-1"
            >
              <span>{{ addon.name }}</span>
              <span>
                {{ formatMoney(addon.current_amount, { currency: planPreview.currency }) }}
                → {{ formatMoney(addon.new_amount, { currency: planPreview.currency }) }}
                <VChip
                  v-if="addon.difference !== 0"
                  :color="addon.difference > 0 ? 'error' : 'success'"
                  size="x-small"
                  class="ms-1"
                >
                  {{ addon.difference > 0 ? '+' : '' }}{{ formatMoney(addon.difference, { currency: planPreview.currency }) }}
                </VChip>
              </span>
            </div>
          </template>

          <!-- Next period preview -->
          <template v-if="planPreview.next_period">
            <VDivider class="my-4" />
            <h6 class="text-h6 mb-2">
              {{ t('platformCompanyDetail.planPreview.nextPeriod') }}
              <span class="text-body-2 text-medium-emphasis font-weight-regular">
                ({{ planPreview.next_period.interval === 'yearly' ? t('platformCompanyDetail.planPreview.perYear') : t('platformCompanyDetail.planPreview.perMonth') }})
              </span>
            </h6>
            <div class="d-flex justify-space-between text-body-2 mb-1">
              <span>{{ planPreview.to_plan?.name }}</span>
              <span>{{ formatMoney(planPreview.next_period.plan_price, { currency: planPreview.currency }) }}</span>
            </div>
            <div
              v-if="planPreview.next_period.addons_total > 0"
              class="d-flex justify-space-between text-body-2 mb-1"
            >
              <span>{{ t('platformCompanyDetail.planPreview.addons') }}</span>
              <span>{{ formatMoney(planPreview.next_period.addons_total, { currency: planPreview.currency }) }}</span>
            </div>
            <div
              v-if="planPreview.next_period.tax_amount > 0"
              class="d-flex justify-space-between text-body-2 mb-1"
            >
              <span>{{ t('platformCompanyDetail.planPreview.tax') }} ({{ (planPreview.next_period.tax_rate_bps / 100).toFixed(1) }}%)</span>
              <span>{{ formatMoney(planPreview.next_period.tax_amount, { currency: planPreview.currency }) }}</span>
            </div>
            <VDivider class="my-2" />
            <div class="d-flex justify-space-between text-body-1 font-weight-bold">
              <span>{{ t('platformCompanyDetail.planPreview.total') }}</span>
              <span>{{ formatMoney(planPreview.next_period.total, { currency: planPreview.currency }) }}</span>
            </div>
          </template>

          <!-- ADR-964.1 (E) — nature of the intervention + reason, journalled -->
          <VDivider class="my-4" />
          <AppSelect
            v-model="planNature"
            :items="planNatureItems"
            :label="t('platformCompanyDetail.planPreview.nature.label')"
            :hint="t(`platformCompanyDetail.planPreview.nature.hint.${planNature}`)"
            persistent-hint
            data-test="plan-change-nature"
            class="mb-4"
          />
          <AppTextarea
            v-model="planReason"
            :label="t('platformCompanyDetail.planPreview.reason.label')"
            :placeholder="t('platformCompanyDetail.planPreview.reason.placeholder')"
            :rules="[v => (v ?? '').trim().length >= 5 || t('platformCompanyDetail.planPreview.reason.required')]"
            rows="2"
            auto-grow
            counter="500"
            maxlength="500"
            required
            data-test="plan-change-reason"
          />
        </VCardText>

        <VCardText v-else>
          <VAlert
            type="warning"
            variant="tonal"
            density="compact"
          >
            {{ t('platformCompanyDetail.planPreview.noSubscription') }}
          </VAlert>
        </VCardText>

        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="cancelPlanChange"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            :color="planPreview?.is_upgrade ? 'primary' : 'warning'"
            :loading="actionLoading"
            :disabled="!planReasonValid"
            data-test="plan-change-confirm"
            @click="confirmPlanChange"
          >
            <VIcon
              icon="tabler-check"
              class="me-1"
            />
            {{ planPreview?.is_upgrade ? t('platformCompanyDetail.planPreview.confirm') : t('platformCompanyDetail.planPreview.confirmDowngrade') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Wallet Adjustment Dialog -->
    <VDialog
      v-model="walletDialog"
      max-width="450"
    >
      <VCard>
        <VCardTitle>
          <VIcon
            icon="tabler-wallet"
            class="me-2"
          />
          {{ t('platformCompanyDetail.wallet.title') }}
        </VCardTitle>

        <VCardText>
          <VRow>
            <VCol cols="12">
              <AppSelect
                v-model="walletForm.type"
                :items="[
                  { title: t('platformCompanyDetail.wallet.credit'), value: 'credit' },
                  { title: t('platformCompanyDetail.wallet.debit'), value: 'debit' },
                ]"
                :label="t('platformCompanyDetail.wallet.type')"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="walletForm.amount"
                :label="t('platformCompanyDetail.wallet.amount')"
                type="number"
                min="0.01"
                step="0.01"
                prefix="€"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="walletForm.reason"
                :label="t('platformCompanyDetail.wallet.reason')"
              />
            </VCol>
          </VRow>
        </VCardText>

        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="walletDialog = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="walletLoading"
            :disabled="!walletForm.amount || !walletForm.reason"
            @click="submitWalletAdjustment"
          >
            {{ t('platformCompanyDetail.wallet.apply') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Suspend Confirmation Dialog -->
    <VDialog
      v-model="suspendDialog"
      max-width="500"
    >
      <VCard>
        <VCardTitle class="text-warning">
          <VIcon
            icon="tabler-alert-triangle"
            class="me-2"
          />
          {{ t('platformCompanyDetail.suspend.title') }}
        </VCardTitle>
        <VCardText>
          <p class="text-body-1 mb-3">
            {{ t('platformCompanyDetail.suspend.message', { name: company?.name }) }}
          </p>
          <VList
            density="compact"
            class="pa-0"
          >
            <VListItem v-if="billingData?.subscription">
              <template #prepend>
                <VIcon
                  icon="tabler-credit-card"
                  size="20"
                  class="me-2"
                  color="warning"
                />
              </template>
              <VListItemTitle class="text-body-2">
                {{ t('platformCompanyDetail.suspend.activeSubscription', { status: billingData.subscription.status }) }}
              </VListItemTitle>
            </VListItem>
            <VListItem v-if="billingData?.dunning_invoices?.length">
              <template #prepend>
                <VIcon
                  icon="tabler-file-invoice"
                  size="20"
                  class="me-2"
                  color="error"
                />
              </template>
              <VListItemTitle class="text-body-2">
                {{ t('platformCompanyDetail.suspend.unpaidInvoices', { count: billingData.dunning_invoices.length }) }}
              </VListItemTitle>
            </VListItem>
            <VListItem>
              <template #prepend>
                <VIcon
                  icon="tabler-users-minus"
                  size="20"
                  class="me-2"
                  color="error"
                />
              </template>
              <VListItemTitle class="text-body-2">
                {{ t('platformCompanyDetail.suspend.membersBlocked') }}
              </VListItemTitle>
            </VListItem>
          </VList>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="suspendDialog = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="warning"
            :loading="actionLoading"
            @click="confirmSuspend"
          >
            {{ t('companies.suspend') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>
