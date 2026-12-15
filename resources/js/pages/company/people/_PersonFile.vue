<script setup>
import { useLiveRefresh } from '@/core/live/useLiveRefresh'
import { displayLocale } from '@/utils/datetime'

// ADR-753 (Phase 1) + ADR-768 (M7 LOT 2) — fiche Collaborateur UNIFIÉE et OPÉRATIONNELLE (Core).
// Un seul parcours pour gérer une personne : identité, accès & rôle, emploi, contrat, planning,
// temps, congés, documents, bulletins, historique. Aucun moteur reconstruit : chaque section
// réutilise le composant et l'endpoint sécurisé existants (Members / Workforce / DMS). Les
// sections et actions visibles viennent du serveur (`available_sections`, `can.*`).
import { useRoute, useRouter } from 'vue-router'
import AppSectionNavigation from '@/core/components/AppSectionNavigation.vue'
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import ErrorState from '@/core/components/ErrorState.vue'
import { usePersonStore } from '@/modules/company/people/person.store'
import { useEmployeesStore } from '@/modules/company/workforce/employees.store'
import { useCan } from '@/composables/useCan'
import { useAppToast } from '@/composables/useAppToast'
import PersonOverview from './_PersonOverview.vue'
import PersonIdentity from './_PersonIdentity.vue'
import PersonAccess from './_PersonAccess.vue'
import PersonPayslips from './_PersonPayslips.vue'
import PersonHrLinkDialog from './_PersonHrLinkDialog.vue'
import DepartureAssistant from './_DepartureAssistant.vue'
import EmployeeProfile from '@/pages/company/workforce/employees/_EmployeeProfile.vue'
import EmployeeFields from '@/pages/company/workforce/employees/_EmployeeFields.vue'
import EmployeeContract from '@/pages/company/workforce/employees/_EmployeeContract.vue'
import EmployeeAmendments from '@/pages/company/workforce/employees/_EmployeeAmendments.vue'
import EmploymentAtAGlance from './_EmploymentAtAGlance.vue'
import EmployeePlanningSection from '@/pages/company/workforce/employees/_EmployeePlanningSection.vue'
import EmployeeTimeSection from '@/pages/company/workforce/employees/_EmployeeTimeSection.vue'
import EmployeePresenceHistory from '@/pages/company/workforce/employees/_EmployeePresenceHistory.vue'
import EmployeeWorkIncidents from '@/pages/company/workforce/employees/_EmployeeWorkIncidents.vue'
import EmployeeTrackingPanel from '@/pages/company/workforce/employees/_EmployeeTrackingPanel.vue'
import EmployeeActsPanel from '@/pages/company/workforce/employees/_EmployeeActsPanel.vue'
import EmployeeFunctionsPanel from '@/pages/company/workforce/employees/_EmployeeFunctionsPanel.vue'
import EmployeeLeaveSection from '@/pages/company/workforce/employees/_EmployeeLeaveSection.vue'
import EmployeeDocumentsSection from '@/pages/company/workforce/employees/_EmployeeDocumentsSection.vue'
import EmployeeSignaturesSection from '@/pages/company/workforce/employees/_EmployeeSignaturesSection.vue'
import EmployeeAccessDialog from '@/pages/company/workforce/employees/_EmployeeAccessDialog.vue'
import GenerateContractDialog from '@/pages/company/workforce/employees/_GenerateContractDialog.vue'
import PersonGenerateDocument from './_PersonGenerateDocument.vue'
import MemberDocumentsWorkflowPanel from '@/views/pages/company-members/MemberDocumentsWorkflowPanel.vue'
import CreateDocumentTypeDrawer from '@/company/views/CreateDocumentTypeDrawer.vue'
import DocumentDepositDialog from '@/company/views/DocumentDepositDialog.vue'
import SignatureWizard from '@/pages/company/workforce/signature/_SignatureWizard.vue'
import { $api } from '@/utils/api'

// ADR-767 : même règle que l'API (`members.view` OU `workforce.view`).
// ADR-820 — sous-composant monté par /company/people/{ref} et /company/people/{ref}/{rubrique} : la rubrique
// est dans le CHEMIN (ADR-475) ; les anciens liens `?tab=` restent compris et sont réécrits en chemin.

const { t, te } = useI18n()
const route = useRoute()
const router = useRouter()
const store = usePersonStore()
const employeesStore = useEmployeesStore()
const { can } = useCan()
const { toast } = useAppToast()

const personRef = computed(() => String(route.params.personRef || ''))
const currentTab = ref('overview')
const accessDialogOpen = ref(false)
const contractDialogOpen = ref(false)
const generateDocOpen = ref(false) // MF-5 « Générer un document »
const hrLinkOpen = ref(false)
const hrLinkMode = ref('create')
const docTypeDrawerOpen = ref(false)
const editSignal = ref(0)

// L'objet Employee complet (édition RH / contrat) — endpoint Workforce scoppé (ADR-767).
const employee = ref(null)

// ADR-894 — documents area filter : everything, requested from the person, generated (contracts, amendments), signatures
const docFilter = ref('all')

const docFilters = computed(() => [
  { value: 'all', title: t('people.docFilter.all'), icon: 'tabler-files' },
  { value: 'requested', title: t('people.docFilter.requested'), icon: 'tabler-file-upload' },
  { value: 'generated', title: t('people.docFilter.generated'), icon: 'tabler-file-certificate' },
  { value: 'signatures', title: t('people.docFilter.signatures'), icon: 'tabler-writing-sign' },
])

const showDocs = k => docFilter.value === 'all' || docFilter.value === k

const loadEmployee = async () => {
  employee.value = null
  if (!store.employeeId || !store.can.view_hr) return
  try { employee.value = await employeesStore.fetchEmployee(store.employeeId) }
  catch { employee.value = null }
}

// ── Rubriques (ADR-777 / UX2) : le serveur décide toujours des SECTIONS visibles (`available_sections`,
// une par facette de droits) ; l'interface les range en CINQ rubriques compréhensibles. Une rubrique
// n'existe que si l'une de ses sections est autorisée ; chaque section garde SA garde — partager une
// rubrique ne fusionne aucune permission. « employment » se décline en Emploi + Contrat.
const SECTION_ORDER = ['overview', 'personal', 'access', 'employment', 'contract', 'planning', 'time', 'leave', 'documents', 'payslips', 'history']

const sectionKeys = computed(() => {
  const set = new Set(store.sections || [])
  if (set.has('employment')) set.add('contract')

  return SECTION_ORDER.filter(k => set.has(k))
})

const has = key => sectionKeys.value.includes(key)

const GROUPS = [
  { key: 'overview', icon: 'tabler-layout-dashboard', sections: ['overview', 'history'] },
  { key: 'profile', icon: 'tabler-user', sections: ['personal', 'employment'] },
  { key: 'documents', icon: 'tabler-file-certificate', sections: ['contract', 'documents', 'payslips'] },
  { key: 'time', icon: 'tabler-calendar-time', sections: ['planning', 'time', 'leave'] },
  { key: 'access', icon: 'tabler-key', sections: ['access'] },
]

const groups = computed(() => GROUPS
  .map(g => ({ ...g, sections: g.sections.filter(has) }))
  .filter(g => g.sections.length))

const tabKeys = computed(() => groups.value.map(g => g.key))
const tabSections = computed(() => groups.value.map(g => ({ value: g.key, label: t(`people.groups.${g.key}`), short: t(`people.groupsShort.${g.key}`), icon: g.icon }))) // ADR-862 : whole short labels on a phone
const currentGroup = computed(() => groups.value.find(g => g.key === currentTab.value) || null)
const titled = computed(() => (currentGroup.value?.sections.length || 0) > 1)

// Ouvre une rubrique, éventuellement sur une de ses sections (anciens liens `?tab=contract`, actions).
const openSection = (key, section = null) => {
  const group = groups.value.find(g => g.key === key) || groups.value.find(g => g.sections.includes(key))
  if (!group) return false
  const target = section || (group.key === key ? null : key)

  currentTab.value = group.key
  if (target && group.sections.includes(target)) {
    nextTick(() => setTimeout(() => document.getElementById(`person-section-${target}`)?.scrollIntoView({ behavior: 'smooth', block: 'start' }), 150))
  }

  return true
}

const accountMeta = computed(() => ({
  connected: { color: 'success', label: t('people.account.connected') },
  active: { color: 'success', label: t('people.account.active') },
  invited: { color: 'warning', label: t('people.account.invited') },
  pending_acceptance: { color: 'warning', label: t('people.account.pending_acceptance') },
  invitation_expired: { color: 'secondary', label: t('people.account.invitation_expired') },
  suspended: { color: 'error', label: t('people.account.suspended') },
  none: { color: 'secondary', label: t('people.account.none') },
}[store.account.state] || (store.account.state
  ? { color: 'secondary', label: store.account.state }

  // ADR-771 : sans la facette comptes, le serveur ne dit que ce que porte la fiche RH — un compte y
  // est lié, ou non (ni statut, ni rôle, ni e-mail de connexion).
  : store.account.has_account
    ? { color: 'info', label: t('people.account.linked') }
    : { color: 'secondary', label: t('people.account.none') })))

// ── Actions d'en-tête (déclaratives, filtrées par les capacités serveur) ──
const openHrLink = mode => { hrLinkMode.value = mode; hrLinkOpen.value = true }

const editPerson = async () => {
  if (store.can.edit_hr && store.employeeId) {
    openSection('profile', 'employment')

    // Clic avant la fin du chargement de la fiche RH : on l'attend plutôt que d'ouvrir autre chose.
    if (!employee.value) await loadEmployee()

    // La section se monte à l'ouverture de la rubrique : le signal d'édition part une fois montée.
    await nextTick()
    await nextTick()
    editSignal.value++
  }
  else openSection('profile', 'personal')
}

// ── Actions (ADR-777) : UNE action principale libellée + un menu « Actions » lisible. Chaque entrée
// vient d'une capacité calculée par le serveur (`can.*`) ; l'endpoint la revérifie de toute façon.
const accessIntent = ref(null)
// ADR-962.20 (C-024 P5) — ONE place for the access lifecycle : the Access section (resend, suspend, restore, remove).
// The dialog only GRANTS a first access (no account yet), or stands in when the section is not offered to this reader.
const manageAccess = () => {
  if (has('access') && store.account?.state && store.account.state !== 'none') openSection('access')
  else accessDialogOpen.value = true
}
const terminateOpen = ref(false)
const ownerSuccessors = computed(() => store.data?.owner_successors || null) // ADR-940 : the person owns the company
const departureMode = ref('schedule') // ADR-940 : schedule | correct
const situation = computed(() => store.data?.situation || null)
const departure = computed(() => store.data?.departure || null)
const fmtDate = d => (d ? new Date(`${d}T00:00:00`).toLocaleDateString(displayLocale()) : '')

const openDeparture = mode => {
  departureMode.value = mode
  terminateOpen.value = true
}


// ADR-940 : items other modules still hold after the end date — to regularise, nothing was removed
const impactLines = computed(() => {
  const pending = situation.value?.situation === 'departing'
    ? (departure.value?.validations || []).filter(v => !v.done).map(v => t('people.departure.pendingValidation', { what: t(`departureAssistant.validation.${v.key}`) }))
    : []

  // ADR-942 : the financial decisions still to take, said on the file (counts only)
  const xs = store.data?.exit_settlement

  const money = xs ? [
    xs.not_computable ? t('people.departure.settlement.notComputable', { n: xs.not_computable }) : null,
    xs.to_check ? t('people.departure.settlement.toCheck', { n: xs.to_check }) : null,
    xs.computed ? t('people.departure.settlement.toValidate', { n: xs.computed }) : null,
    xs.to_transmit ? t('people.departure.settlement.toTransmit', { n: xs.to_transmit }) : null,
  ].filter(Boolean) : []

  // ADR-943 : documents still to hand over — a follow-up obligation, never a condition of the departure
  const xd = store.data?.exit_documents
  const papers = xd && xd.total - xd.handed_over > 0 ? [t('people.departure.documentsToHand', { n: xd.total - xd.handed_over })] : []

  return [
    ...pending,
    ...money,
    ...papers,
    ...operationalLines.value,
  ].filter(Boolean)
})


// what other modules still hold after the end date (the journey's « follow-up », apart from the money and the papers)
const operationalLines = computed(() => {
  const i = store.data?.departure_impacts || {}

  return [
    i.shifts_after?.count && !departure.value?.cancel_future_shifts ? t('people.departure.impacts.shifts', { n: i.shifts_after.count }) : null,
    i.shifts_after?.count && departure.value?.cancel_future_shifts ? t('people.departure.impacts.shiftsWillCancel', { n: i.shifts_after.count }) : null,
    i.leave_after?.count ? t('people.departure.impacts.leave', { n: i.leave_after.count }) : null,
    i.timesheets_open ? t('people.departure.impacts.timesheets', { n: i.timesheets_open }) : null,
    i.open_punches ? t('people.departure.impacts.punches', { n: i.open_punches }) : null,
    i.time_after ? t('people.departure.impacts.timeAfter', { n: i.time_after }) : null, // ADR-945
  ].filter(Boolean)
})

const cancelDepartureOpen = ref(false)
const cancelDepartureReason = ref('')
const rehireOpen = ref(false)
const rehireForm = ref({ hire_date: '', contract_type: 'cdi', end_date: '' })
const departureBusy = ref(false)
const apiError = e => Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')

const cancelDeparture = async () => {
  departureBusy.value = true
  try {
    await $api(`/workforce/employees/${store.employeeId}/departure`, { method: 'DELETE', body: { reason: cancelDepartureReason.value } })
    cancelDepartureOpen.value = false
    toast(t('people.departure.cancelled'), 'success')
    await reload()
  }
  catch (e) { toast(apiError(e), 'error') }
  finally { departureBusy.value = false }
}

const rehire = async () => {
  departureBusy.value = true
  try {
    const f = rehireForm.value

    await $api(`/workforce/employees/${store.employeeId}/rehire`, { method: 'POST', body: { hire_date: f.hire_date, contract_type: f.contract_type, end_date: f.end_date || undefined } })
    rehireOpen.value = false
    toast(t('people.departure.rehired'), 'success')
    await reload()
  }
  catch (e) { toast(apiError(e), 'error') }
  finally { departureBusy.value = false }
}

const canDocuments = computed(() => has('documents') && can('documents.view'))

const primaryAction = computed(() => ((store.can.edit_hr && store.employeeId) || store.can.edit_identity
  ? { id: 'edit', label: store.can.edit_hr && store.employeeId ? t('people.actions.editEmployment') : t('common.edit'), icon: 'tabler-edit', handler: editPerson } : null)) // ADR-962.17

// ── Actions DIRECTES (ADR-778 / UX3) : l'action ouvre son formulaire, la personne déjà renseignée. ──
const depositOpen = ref(false)
const signOpen = ref(false)
const signDocumentId = ref(null)
const noDocumentToSign = ref(false)
const documentsPanel = ref(null)

const addDocument = () => { depositOpen.value = true }
const onDeposited = () => { openSection('documents', 'documents'); documentsPanel.value?.refresh?.() }

// « Demander un document » : la section s'ouvre sur le choix de la pièce (aucune autre saisie).
const requestDocument = async () => {
  openSection('documents', 'documents')
  for (let i = 0; i < 20 && !documentsPanel.value; i++) await new Promise(r => setTimeout(r, 100))
  await new Promise(r => setTimeout(r, 400))
  if (documentsPanel.value?.openRequest?.() === false) toast(t('people.actions.nothingToRequest'), 'info')
}

// « Faire signer » : le document le plus récent de la personne qui n'est ni signé ni en cours de
// signature est présélectionné ; l'assistant garde sa confirmation. Sans document : on guide.
const sign = async () => {
  let candidate = null
  try {
    const docs = (await $api(`/workforce/documents/by-employee/${store.employeeId}`)).documents || []

    candidate = docs.find(d => !['signed', 'pending', 'in_progress'].includes(d.signature_status)) || null
  }
  catch { candidate = null }
  if (!candidate) { noDocumentToSign.value = true

    return }
  signDocumentId.value = candidate.id
  signOpen.value = true
}

const canSign = computed(() => !!store.employeeId && store.can.view_signatures && can('workforce_signature.request') && can('workforce_documents.view'))

const menuActions = computed(() => [
  canDocuments.value && can('documents.manage')
    ? { id: 'add-document', label: t('people.actions.addDocument'), icon: 'tabler-file-upload', handler: addDocument } : null,
  canDocuments.value && can('documents.manage')
    ? { id: 'request-document', label: t('people.actions.requestDocument'), icon: 'tabler-file-import', handler: requestDocument } : null,
  store.can.generate_contract
    ? { id: 'generate-contract', label: t('generateContract.action'), icon: 'tabler-file-text', handler: () => { contractDialogOpen.value = true } } : null,
  store.employeeId && can('workforce_documents.generate')
    ? { id: 'generate-document', label: t('people.generateDoc.action'), icon: 'tabler-file-certificate', handler: () => { generateDocOpen.value = true } } : null,
  canSign.value
    ? { id: 'sign', label: t('people.actions.sign'), icon: 'tabler-signature', handler: sign } : null,
  store.can.manage_access && store.employeeId
    ? { id: 'manage-access', label: t('people.manageAccess'), icon: 'tabler-key', handler: () => manageAccess() } : null,
  store.can.create_hr_record
    ? { id: 'create-hr', label: t('people.hrLink.createTitle'), icon: 'tabler-id-badge-2', handler: () => openHrLink('create') } : null,
  store.can.link_account
    ? { id: 'link-account', label: t('people.hrLink.linkTitle'), icon: 'tabler-link', handler: () => openHrLink('link') } : null,
  store.can.view_history && has('history')
    ? { id: 'history', label: t('people.tabs.history'), icon: 'tabler-history', handler: () => openSection('overview', 'history') } : null,
  store.can.suspend_access && has('access') && store.account.state !== 'suspended' // ADR-962.14 : the action opens the Access section — offered only when it exists
    ? { id: 'suspend', label: t('people.actions.suspend'), icon: 'tabler-lock', danger: true, divider: true, handler: () => { accessIntent.value = 'suspend'; openSection('access') } } : null,

  // ADR-940 : the actions follow the dated situation AND the permission (computed by the server)
  store.can.rehire
    ? { id: 'rehire', label: t('people.departure.rehire'), icon: 'tabler-user-plus', divider: true, handler: () => { rehireForm.value = { hire_date: '', contract_type: 'cdi', end_date: '' }; rehireOpen.value = true } } : null,
  store.can.change_departure
    ? { id: 'change-departure', label: t('people.departure.change'), icon: 'tabler-calendar-event', divider: true, handler: () => openDeparture('correct') } : null,
  store.can.change_departure
    ? { id: 'cancel-departure', label: t('people.departure.cancel'), icon: 'tabler-arrow-back-up', handler: () => { cancelDepartureReason.value = ''; cancelDepartureOpen.value = true } } : null,
  store.can.open_settlement
    ? { id: 'settlement', label: t('exitSettlement.title'), icon: 'tabler-receipt', handler: () => openDeparture('settlement') } : null,
  store.can.prepare_departure
    ? { id: 'terminate', label: t('people.departure.prepare'), icon: 'tabler-user-off', danger: true, handler: () => openDeparture('schedule') } : null,
].filter(Boolean))

// ADR-943 : where the financial items stand, in one word for the journey button
const settlementState = computed(() => {
  const xs = store.data?.exit_settlement
  if (!xs) return t('people.departure.journey.toPrepare')
  const open = (xs.not_computable || 0) + (xs.to_check || 0) + (xs.computed || 0)

  return open ? t('people.departure.journey.open', { n: open }) : (xs.to_transmit ? t('people.departure.journey.toTransmit', { n: xs.to_transmit }) : t('people.departure.journey.done'))
})

const openHistory = async () => {
  currentTab.value = 'overview'
  historyOpened.value = ['history']
  await nextTick()
  document.getElementById('person-section-history')?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

const onDepartureSaved = async mode => {
  toast(t(mode === 'correct' ? 'people.departure.corrected' : 'people.departure.scheduled'), 'success')
  await reload()
}

// MF-5 — the generated document is announced and shown where it lives (the file's documents area)
async function onDocumentGenerated(doc) {
  toast(t('people.generateDoc.done', { name: doc?.name || doc?.title || '' }), 'success')
  await reload()
  openSection('documents')
}

async function reload() {
  await store.load(personRef.value)
  if (!store.data) return

  // Référence canonique (la fiche RH prime) : l'URL suit, sans perdre l'onglet demandé.
  if (store.personRef && store.personRef !== personRef.value) {
    router.replace({ name: route.name, params: { ...route.params, personRef: store.personRef }, query: route.query })

    return
  }

  // Ancien lien (`?tab=contract`, `?tab=payslips`…) ou rubrique indisponible : rubrique équivalente, sinon la première.
  if (requestedTab.value) { openSection(requestedTab.value); requestedTab.value = null }

  // ADR-778 : lien direct vers une action (`?do=deposit|request|sign`) — fonctionne après rechargement ;
  // l'action n'est exécutée que si elle figure dans le menu (capacités serveur), puis retirée de l'adresse.
  // ADR-950.1 (B) : `?do=add-contract` (a refused shift, the integration step) opens the contract entry
  if (route.query.do === 'add-contract') {
    const { do: _, ...query } = route.query

    router.replace({ query })
    nextTick(() => openContractEntry())
  }
  const wanted = { deposit: 'add-document', request: 'request-document', sign: 'sign' }[route.query.do]
  if (wanted) {
    const { do: _, ...query } = route.query

    router.replace({ query })
    nextTick(() => menuActions.value.find(a => a.id === wanted)?.handler())
  }
  if (!tabKeys.value.includes(currentTab.value)) currentTab.value = tabKeys.value[0] || 'overview'
  await loadEmployee()
}

watch(personRef, reload)


// La rubrique demandée par l'adresse n'est appliquée qu'une fois les sections connues : `currentTab`
// ne porte jamais une valeur absente de la navigation (elle la réinitialisait, et l'adresse avec).
const requestedTab = ref(null)

onMounted(async () => {
  // ADR-820 : un ancien lien `?tab=` est d'abord réécrit en chemin, puis traité comme tel.
  if (typeof route.query.tab === 'string' && !route.params.tab) {
    const { tab, ...query } = route.query

    await router.replace({ name: 'company-people-person-ref', params: { personRef: personRef.value, tab }, query })
  }
  if (typeof route.params.tab === 'string') requestedTab.value = route.params.tab
  await reload()
})
onBeforeUnmount(() => employeesStore.clearCurrentEmployee())

// Deep-link (ADR-820) : la rubrique courante vit dans le CHEMIN (retour navigateur et partage de lien).
// Un ancien `?tab=` (section ou rubrique) est compris à l'ouverture puis réécrit en chemin.
const tabRoute = tab => ({ name: 'company-people-person-ref', params: { personRef: personRef.value, tab: tab === 'overview' ? undefined : tab } })

watch(currentTab, tab => {
  // `do` is a one-shot action (already being handled) : never written back, or the next reload would run it again
  // (a saved draft contract reopened the form — parity recipe, case 7)
  const { tab: _, do: __, ...query } = route.query

  // Une SECTION de la rubrique affichée (`/contract`, `/payslips`…) reste dans l'adresse : lien partagé intact.
  if (route.query.tab === undefined && groups.value.find(g => g.key === tab)?.sections.includes(route.params.tab)) return
  const sameTab = (route.params.tab || 'overview') === tab
  if (!sameTab || route.query.tab !== undefined) router.replace({ ...tabRoute(tab), query })
})

// Un lien interne vers la même fiche avec une autre rubrique change bien de rubrique (ADR-774, constat).
watch(() => route.params.tab || route.query.tab, tab => {
  if (typeof tab === 'string' && tab !== currentTab.value && store.data) openSection(tab)
})


// Historique en libellés métier (ADR-778) ; ADR-962.14 : un code sans libellé dit « Modification enregistrée »
// (était : le code technique mis en forme, « Shift updated »).
const historyLabel = action => {
  const key = `people.history.${String(action).replace(/\./g, '__')}`

  return te(key) ? t(key) : t('people.history.unknown')
}

const historyOpened = ref([])

watch(historyOpened, v => { if (v.length && !store.history.length) store.loadHistory(personRef.value) })

const hrEditableCodes = ref([]) // ADR-823 : champs modifiables dans l'éditeur RH (fiche salarié)

// ADR-950.1 (B) — the contract ENTRY (not the document generation) : the Documents & contracts section, drawer open
const contractEntryOpen = ref(false)
const openContractEntry = () => { openSection('contract'); contractEntryOpen.value = true }
// ADR-962.67 — a promotion under an active contract is a dated amendment : the amendment drawer opens on « position »
const positionAmendmentSignal = ref(0)
const openPositionAmendment = async () => { openSection('contract'); await nextTick(); await nextTick(); positionAmendmentSignal.value++ }
// ADR-959 — opened from the hiring assistant when no template exists for the function : the contract is entered directly
watch(() => route.query.addContract, v => { if (v === '1') openContractEntry() }, { immediate: true })

const go = target => {
  if (target === 'create-hr') openHrLink('create')
  else openSection(target)
}


// ADR-862 — activities declared on the PERSON (the occasional driver) : explicit business declaration, same right as
// editing the employment ; the position's own activities are shown, not editable here.
const ACTIVITIES = ['driving', 'dispatching', 'management']
const personActivities = computed(() => employee.value?.metadata?.activities || [])
const savingActivity = ref(null)

const togglePersonActivity = async (key, on) => {
  savingActivity.value = key
  try {
    const next = on ? [...new Set([...personActivities.value, key])] : personActivities.value.filter(a => a !== key)

    await $api(`/workforce/employees/${employee.value.id}`, { method: 'PUT', body: { activities: next } })
    employee.value = { ...employee.value, metadata: { ...(employee.value.metadata || {}), activities: next } }
    toast(t('l7.activity.personSaved'), 'success')
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { savingActivity.value = null }
}

watchEffect(() => { if (store.data) document.title = `${store.identity.display_name} · ${t(`people.groups.${currentTab.value}`, '')} · ${t('peopleList.title')} · Leezr`.replace(' ·  ·', ' ·') }) // ADR-862

const goBack = () => (window.history.state?.back ? router.back() : router.push({ name: 'company-people' }))
// ADR-962.22 (G-3) — removing an access never removes the person : with an HR record still readable, stay on it
const onRemoved = () => (store.employeeId && store.can.view_hr
  ? router.replace(`/company/people/employee-${store.employeeId}/access`).then(() => reload())
  : router.push({ name: 'company-people' }))
const onHrLinked = newRef => { if (newRef) router.replace({ name: route.name, params: { ...route.params, personRef: newRef } }); else reload() }
const initials = computed(() => `${(store.identity.first_name || '?').charAt(0)}${(store.identity.last_name || '').charAt(0)}`.toUpperCase())

// ADR-818 (chantier C) — « Demander les pièces manquantes » : demandes créées par une action explicite.
const requestingMissing = ref(false)

const requestMissing = async () => {
  requestingMissing.value = true
  try {
    const res = await $api(`/company/people/${store.personRef}/documents/request-missing`, { method: 'POST' })

    toast(res.requested?.length ? t('people.requestMissingDone', { n: res.requested.length }) : t('people.requestMissingNone'), 'success')
    documentsPanel.value?.refresh?.()
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { requestingMissing.value = false }
}

// ADR-878 — the file refreshes when an amendment is signed / applied or the HR record changes elsewhere (only for this person).
useLiveRefresh(['contract.amendment', 'employee.updated', 'leave', 'time.'], () => reload(), {
  filter: evt => {
    const id = Number(store.employeeId)
    if (!id || !evt) return false
    if (evt.resource?.type === 'employee') return Number(evt.resource.id) === id

    return Number(evt.payload?.employee_id) === id
  },
})
</script>

<template>
  <div class="lz27 lz27-person">
    <!-- loading / error : the way back stays reachable (the header below carries it once the file is loaded) -->
    <VBtn
      v-if="!store.data"
      variant="text"
      size="small"
      prepend-icon="tabler-arrow-left"
      class="mb-3"
      data-test="person-back"
      @click="goBack"
    >
      {{ t('peopleList.title') }}
    </VBtn>

    <template v-if="store.loading && !store.data">
      <VCard class="mb-5">
        <VCardText><VSkeletonLoader type="list-item-avatar-two-line" /></VCardText>
      </VCard>
      <VCard>
        <VCardText><VSkeletonLoader type="article, table-row@3" /></VCardText>
      </VCard>
    </template>

    <VCard v-else-if="store.error || !store.data">
      <!-- ADR-812 (ADR-811 F1) : 403/404 = hors périmètre ou inexistante ; « Réessayer » n'y changerait rien. -->
      <ErrorState
        v-if="[403, 404].includes(store.errorStatus)"
        icon="tabler-user-off"
        color="warning"
        :title="t('people.notAvailableTitle')"
        :message="t('people.notAvailableMessage')"
        :show-retry="false"
        data-test="person-not-available"
      />
      <ErrorState
        v-else
        :message="t('people.loadError')"
        @retry="reload"
      />
    </VCard>

    <template v-else>
      <!--
        ═══ EN-TÊTE ═══ ADR-862 : the V22 page header (as Personnes) — name as the page title, way back in the
        eyebrow, state and role under it, actions on the right ; was a card with a large avatar. 
      -->
      <div data-test="person-header">
        <AppPageHeader
          :title="store.identity.display_name"
          :eyebrow="t('people.file.eyebrow')"
          :back="{ to: { name: 'company-people' }, label: t('peopleList.title') }"
        >
          <template #meta>
            <div class="d-flex align-center gap-2 flex-wrap">
              <VAvatar
                color="primary"
                variant="tonal"
                size="40"
                class="lz27-person__avatar"
              >
                <VImg
                  v-if="store.identity.avatar"
                  :src="store.identity.avatar"
                  :alt="store.identity.display_name"
                />
                <span
                  v-else
                  class="text-caption font-weight-medium"
                  aria-hidden="true"
                >{{ initials }}</span>
              </VAvatar>
              <span
                class="lz27-dot"
                :class="`lz27-dot--${{ success: 'done', warning: 'todo', error: 'alert' }[accountMeta.color] || 'off'}`"
                data-test="person-account-state"
              >{{ accountMeta.label }}</span>
              <VChip
                v-if="store.employment?.worker_status && store.employment.worker_status.effective !== 'employee'"
                :color="store.employment.worker_status.effective === 'to_confirm' ? 'error' : 'info'"
                size="small"
                variant="tonal"
                label
                :title="store.employment.worker_status.effective === 'to_confirm' ? t('acts.statusToConfirmHint') : undefined"
                data-test="person-worker-status"
              >
                {{ t(`acts.workerStatus.${store.employment.worker_status.effective}`) }}
              </VChip>
              <span
                v-if="store.account.is_owner"
                class="lz27-tag"
              >{{ t('people.owner') }}</span>
              <span
                v-else-if="store.account.role"
                class="lz27-tag"
              >{{ store.account.role.name }}</span>
            </div>
            <div class="lz27-meta lz27-person__facts mt-2 d-flex flex-wrap gap-x-5 gap-y-1">
              <span v-if="store.identity.login_email"><VIcon
                icon="tabler-mail"
                size="14"
              /> {{ store.identity.login_email }}</span>
              <span><VIcon
                icon="tabler-briefcase"
                size="14"
              /> {{ store.employment?.position?.job_role || t('people.file.noPosition') }}</span>
              <span v-if="store.employment?.position?.department"><VIcon
                icon="tabler-building"
                size="14"
              /> {{ store.employment.position.department }}</span>
              <span v-if="store.employment?.position?.manager"><VIcon
                icon="tabler-users"
                size="14"
              /> {{ store.employment.position.manager }}</span>
              <span v-if="store.employment?.identity?.status"><VIcon
                icon="tabler-id-badge"
                size="14"
              /> {{ t(`people.empStatus.${store.employment.identity.status}`, store.employment.identity.status) }}</span>
            </div>
          </template>
          <template #actions>
            <div
              v-if="primaryAction || menuActions.length"
              class="d-flex align-center gap-2 flex-wrap"
              data-test="person-actions"
            >
              <VBtn
                v-if="primaryAction"
                color="primary"
                :prepend-icon="primaryAction.icon"
                data-test="person-edit"
                @click="primaryAction.handler"
              >
                {{ primaryAction.label }}
              </VBtn>
              <VBtn
                v-if="menuActions.length"
                variant="outlined"
                color="secondary"
                append-icon="tabler-chevron-down"
                data-test="person-actions-menu"
              >
                {{ t('people.actions.menu') }}
                <VMenu
                  activator="parent"
                  location="bottom end"
                >
                  <VList
                    density="comfortable"
                    min-width="240"
                  >
                    <template
                      v-for="action in menuActions"
                      :key="action.id"
                    >
                      <VDivider
                        v-if="action.divider"
                        class="my-1"
                      />
                      <VListItem
                        :prepend-icon="action.icon"
                        :base-color="action.danger ? 'error' : undefined"
                        :data-test="`person-action-${action.id}`"
                        @click="action.handler"
                      >
                        <VListItemTitle>{{ action.label }}</VListItemTitle>
                      </VListItem>
                    </template>
                  </VList>
                </VMenu>
              </VBtn>
            </div>
          </template>
        </AppPageHeader>
      </div>

      <!-- ADR-940 : the dated situation, said once (departure planned / former employee / arrival) -->
      <VAlert
        v-if="situation && ['departing', 'former', 'arriving'].includes(situation.situation) && situation.date"
        :type="situation.situation === 'former' ? 'info' : 'warning'"
        variant="tonal"
        density="compact"
        class="mb-4"
        data-test="person-situation-banner"
      >
        <template v-if="situation.contract_active_since">
          <!-- ADR-959 : contract active, hiring not finalised — the payroll already expects the person -->
          <span data-test="person-hiring-to-finalise">{{ t('people.hiringToFinalise', { date: fmtDate(situation.contract_active_since) }) }}</span>
          <div class="mt-2">
            <VBtn
              size="small"
              variant="tonal"
              to="/company/workforce/hiring"
              data-test="person-finalise-hiring"
            >
              {{ t('people.finaliseHiring') }}
            </VBtn>
          </div>
        </template>
        <template v-else>
          {{ t(`people.departure.banner.${situation.situation}`, { date: fmtDate(situation.date) }) }}
        </template>
        <span
          v-if="situation.situation === 'departing' && departure?.access_policy === 'keep_until'"
          class="d-block text-body-2"
        >{{ t('people.departure.accessUntil', { date: fmtDate(departure.access_until) }) }}</span>
        <!-- ADR-943 : one exit journey — departure → financial items → documents → finalisation (+ history) -->
        <div
          v-if="store.can.open_settlement"
          class="d-flex flex-wrap gap-2 mt-2"
          data-test="person-exit-journey"
        >
          <VBtn
            size="small"
            variant="tonal"
            prepend-icon="tabler-receipt"
            data-test="person-open-settlement"
            @click="openDeparture('settlement')"
          >
            {{ t('people.departure.journey.settlement', { state: settlementState }) }}
          </VBtn>
          <VBtn
            size="small"
            variant="tonal"
            prepend-icon="tabler-file-certificate"
            data-test="person-open-documents"
            @click="openDeparture('documents')"
          >
            {{ t('people.departure.journey.documents', { handed: store.data?.exit_documents?.handed_over || 0, total: store.data?.exit_documents?.total || 3 }) }}
          </VBtn>
          <VBtn
            size="small"
            variant="tonal"
            prepend-icon="tabler-flag-check"
            data-test="person-open-finalize"
            @click="openDeparture('finalize')"
          >
            {{ t('people.departure.journey.finalize') }}
          </VBtn>
          <VBtn
            v-if="has('history')"
            size="small"
            variant="text"
            prepend-icon="tabler-history"
            data-test="person-open-history"
            @click="openHistory"
          >
            {{ t('people.departure.journey.history') }}
          </VBtn>
        </div>
        <!-- ADR-945 : a former employee — her history, what is left to settle, and the rehire when allowed ; nothing is removed -->
        <div
          v-if="situation.situation === 'former'"
          class="d-flex flex-wrap align-center gap-2 mt-2"
          data-test="person-former-actions"
        >
          <span
            v-if="!store.can.open_settlement && store.can.edit_hr"
            class="text-body-2"
            data-test="person-former-legacy"
          >{{ t('people.departure.formerLegacy') }}</span>
          <VBtn
            v-if="!store.can.open_settlement && has('history')"
            size="small"
            variant="text"
            prepend-icon="tabler-history"
            data-test="person-former-history"
            @click="openHistory"
          >
            {{ t('people.departure.journey.history') }}
          </VBtn>
          <VSpacer />
          <VBtn
            v-if="store.can.rehire"
            size="small"
            color="primary"
            variant="tonal"
            prepend-icon="tabler-user-plus"
            data-test="person-rehire-btn"
            @click="rehireForm = { hire_date: '', contract_type: 'cdi', end_date: '' }; rehireOpen = true"
          >
            {{ t('people.departure.rehire') }}
          </VBtn>
        </div>
        <div
          v-if="impactLines.length"
          class="text-body-2 font-weight-medium mt-2"
        >
          {{ t('people.departure.remaining') }}
        </div>
        <ul
          v-if="impactLines.length"
          class="text-body-2 mt-1 ps-4"
          data-test="person-departure-impacts"
        >
          <li
            v-for="line in impactLines"
            :key="line"
          >
            {{ line }}
          </li>
        </ul>
      </VAlert>

      <!-- ═══ NAVIGATION : cinq rubriques au plus (onglets desktop / barre mobile) ═══ -->
      <AppSectionNavigation
        v-model="currentTab"
        :sections="tabSections"
        class="mb-2 mb-md-5"
      />
      <div
        v-if="currentGroup"
        class="d-md-none text-subtitle-1 font-weight-medium mb-3"
        data-test="person-group-label"
      >
        {{ t(`people.groups.${currentGroup.key}`) }}
      </div>
      <div :class="currentTab === 'overview' ? 'lz27-person__overview' : 'lz27-panel pa-4 pa-md-6'">
        <div>
          <VWindow
            v-model="currentTab"
            class="disable-tab-transition"
          >
            <!-- ── Vue d'ensemble (+ historique, à la demande) ── -->
            <VWindowItem value="overview">
              <PersonOverview
                :account-meta="accountMeta"
                @go="go"
                @generate-contract="contractDialogOpen = true"
                @add-contract="openContractEntry"
                @manage-access="manageAccess()"
              />
              <VExpansionPanels
                v-if="has('history')"
                flat
                id="person-section-history"
                v-model="historyOpened"
                multiple
                class="mt-6"
                data-test="person-history"
              >
                <VExpansionPanel
                  value="history"
                  :title="t('people.tabs.history')"
                >
                  <VExpansionPanelText>
                    <VProgressLinear
                      v-if="store.historyLoading"
                      indeterminate
                      color="primary"
                    />
                    <VTimeline
                      v-else-if="store.history.length"
                      density="compact"
                      side="end"
                      truncate-line="both"
                      class="mt-2"
                    >
                      <VTimelineItem
                        v-for="e in store.history"
                        :key="e.id"
                        :dot-color="e.severity === 'warning' ? 'warning' : e.severity === 'critical' ? 'error' : 'primary'"
                        size="x-small"
                      >
                        <div class="d-flex justify-space-between gap-2 flex-wrap">
                          <span class="text-body-2 font-weight-medium">{{ historyLabel(e.action) }}</span>
                          <span class="text-caption text-medium-emphasis">{{ new Date(e.created_at).toLocaleString(displayLocale()) }}</span>
                        </div>
                        <div class="text-caption text-medium-emphasis">
                          {{ te(`people.historyBy.${e.actor_type}`) ? t(`people.historyBy.${e.actor_type}`) : e.actor_type }}
                        </div>
                      </VTimelineItem>
                    </VTimeline>
                    <div
                      v-else
                      class="text-body-2 text-medium-emphasis py-4 text-center"
                    >
                      {{ t('people.noHistory') }}
                    </div>
                  </VExpansionPanelText>
                </VExpansionPanel>
              </VExpansionPanels>
            </VWindowItem>

            <!-- ── Informations & emploi ── -->
            <VWindowItem value="profile">
              <template v-if="currentTab === 'profile'">
                <section
                  v-if="has('personal')"
                  data-test="person-section-personal"
                >
                  <h6
                    v-if="titled"
                    id="person-section-personal"
                    class="text-h6 mb-4 person-section-title"
                  >
                    {{ t('people.tabs.personal') }}
                  </h6>
                  <PersonIdentity
                    :membership-id="store.membershipId"
                    :identity="store.identity"
                    :employee-number="store.employment?.identity?.employee_number || null"
                    :can-view-access="!!store.can.view_access"
                    :can-edit="!!store.can.edit_identity"
                    :lock-name="!store.can.edit_global_name"
                    :shared="!!store.data.identity_shared"
                    :hidden-codes="has('employment') ? hrEditableCodes : []"
                    @updated="reload"
                  />
                </section>
                <VDivider
                  v-if="has('personal') && has('employment')"
                  class="my-6"
                />
                <!-- Emploi : informations RH (département, poste, responsable, matricule, dates, statut) -->
                <section
                  v-if="has('employment')"
                  data-test="person-section-employment"
                >
                  <h6
                    v-if="titled"
                    id="person-section-employment"
                    class="text-h6 mb-4 person-section-title"
                  >
                    {{ t('people.tabs.employment') }}
                  </h6>
                  <EmployeeProfile
                    v-if="employee"
                    :employee="employee"
                    :can-edit="!!store.can.edit_hr"
                    :with-identity="!(store.membershipId && store.can.view_access)"
                    :edit-signal="editSignal"
                    :can-correct-position="!!store.can.manage_contracts"
                    @change-position="openPositionAmendment"
                    @updated="reload().then(() => toast(t('employees.updated'), 'success'))"
                  />
                  <VSkeletonLoader
                    v-else
                    type="article"
                  />
                  <!-- ADR-862 : activités déclarées sur la personne (conducteur occasionnel) -->
                  <div
                    v-if="employee && store.can.edit_hr"
                    class="mt-6"
                    data-test="person-activities"
                  >
                    <div class="text-body-1 font-weight-medium mb-1">
                      {{ t('l7.activity.personTitle') }}
                    </div>
                    <p class="text-body-2 text-medium-emphasis mb-2">
                      {{ t('l7.activity.personHint') }}
                    </p>
                    <VSwitch
                      v-for="a in ACTIVITIES"
                      :key="a"
                      :model-value="personActivities.includes(a)"
                      :label="t(`l7.activity.${a}`)"
                      :loading="savingActivity === a"
                      :disabled="!!savingActivity"
                      density="compact"
                      hide-details
                      :data-test="`person-activity-${a}`"
                      @update:model-value="v => togglePersonActivity(a, v)"
                    />
                  </div>
                  <!-- Lot 2 : poste principal + fonctions complémentaires datées (une seule fiche) -->
                  <EmployeeFunctionsPanel
                    v-if="store.employeeId"
                    :employee-id="store.employeeId"
                  />
                  <!-- ADR-795 : informations complémentaires, avec ou sans compte -->
                  <EmployeeFields
                    v-if="store.employeeId"
                    :employee-id="store.employeeId"
                    :can-edit="!!store.can.edit_hr"
                    @editable-codes="codes => (hrEditableCodes = codes)"
                  />
                </section>
                <!-- ADR-962.79 (D4) — professional incidents and the facts registry, apart from presence ; the server
                     applies the perimeter (declarer : his own declarations, never oneself) -->
                <section
                  v-if="store.employeeId && (can('workforce_incidents.declare') || can('workforce_incidents.review') || can('workforce_incidents.view'))"
                  class="mt-6"
                  data-test="person-section-work-incidents"
                >
                  <VDivider class="mb-6" />
                  <EmployeeWorkIncidents
                    :employee-id="store.employeeId"
                    :employee-name="store.identity?.display_name || ''"
                  />
                </section>
              </template>
            </VWindowItem>

            <!-- ── Documents & contrats (contrat · pièces, documents générés, signatures · bulletins) ── -->
            <VWindowItem value="documents">
              <template v-if="currentTab === 'documents'">
                <!-- Contrat : consultation, création, activation, rémunération (permissions séparées) -->
                <section
                  v-if="has('contract')"
                  data-test="person-section-contract"
                >
                  <h6
                    v-if="titled"
                    id="person-section-contract"
                    class="text-h6 mb-4 person-section-title"
                  >
                    {{ t('people.tabs.contract') }}
                  </h6>
                  <EmployeeContract
                    v-if="employee"
                    v-model:add-open="contractEntryOpen"
                    :employee="employee"
                    :can-manage="!!store.can.manage_contracts"
                    @updated="reload"
                  />
                  <!-- ADR-867 : avenants du contrat principal + situation à une date -->
                  <EmployeeAmendments
                    v-if="employee"
                    :employee="employee"
                    :position-signal="positionAmendmentSignal"
                    @updated="reload"
                  />
                  <VSkeletonLoader
                    v-else
                    type="article"
                  />
                </section>
                <VDivider
                  v-if="has('contract') && has('documents')"
                  class="my-6"
                />
                <!-- Documents : coffre DMS de la personne + documents RH générés + signatures -->
                <section
                  v-if="has('documents')"
                  data-test="person-section-documents"
                >
                  <h6
                    v-if="titled"
                    id="person-section-documents"
                    class="text-h6 mb-4 person-section-title"
                  >
                    {{ t('people.tabs.documents') }}
                  </h6>
                  <!-- ADR-894 — one documents area, filtered (no new system : same DMS, generated documents, signatures, payslips) -->
                  <VChipGroup
                    v-model="docFilter"
                    mandatory
                    selected-class="text-primary"
                    class="mb-4"
                    data-test="person-doc-filter"
                  >
                    <VChip
                      v-for="f in docFilters"
                      :key="f.value"
                      :value="f.value"
                      variant="tonal"
                      size="small"
                      :prepend-icon="f.icon"
                      :data-test="`person-doc-filter-${f.value}`"
                    >
                      {{ f.title }}
                    </VChip>
                  </VChipGroup>
                  <!-- ADR-810.1 : deux catégories distinctes, chacune titrée (jamais deux « Aucun document » anonymes). -->
                  <div
                    v-if="can('documents.view') && store.personRef && showDocs('requested')"
                    class="mb-3"
                    data-test="person-documents-requested-title"
                  >
                    <div class="text-subtitle-1 font-weight-medium">
                      {{ t('people.documentsRequestedTitle') }}
                    </div>
                    <div class="text-body-2 text-medium-emphasis">
                      {{ t('people.documentsRequestedHint') }}
                    </div>
                    <!-- ADR-818 : création EXPLICITE des demandes des pièces exigées (jamais lors d'une lecture) -->
                    <VBtn
                      v-if="can('documents.manage')"
                      size="small"
                      variant="tonal"
                      class="mt-2"
                      prepend-icon="tabler-mail-question"
                      :loading="requestingMissing"
                      data-test="person-request-missing"
                      @click="requestMissing"
                    >
                      {{ t('people.requestMissing') }}
                    </VBtn>
                  </div>
                  <MemberDocumentsWorkflowPanel
                    v-if="can('documents.view') && store.personRef && showDocs('requested')"
                    ref="documentsPanel"
                    :resource-base="`/company/people/${store.personRef}`"
                    :supports-requests="!!store.userId"
                    :can-edit="can('documents.manage')"
                    :can-create-type="can('documents.configure')"
                    @create-custom-type="docTypeDrawerOpen = true"
                  />
                  <template v-if="store.employeeId && store.employment?.documents && can('workforce_documents.view') && showDocs('generated')">
                    <div
                      class="mt-6 mb-3"
                      data-test="person-documents-generated-title"
                    >
                      <div class="text-subtitle-1 font-weight-medium">
                        {{ t('people.documentsGeneratedTitle') }}
                      </div>
                      <div class="text-body-2 text-medium-emphasis">
                        {{ t('people.documentsGeneratedHint') }}
                      </div>
                    </div>
                    <EmployeeDocumentsSection :employee-id="store.employeeId" />
                  </template>
                  <EmployeeSignaturesSection
                    v-if="store.employeeId && store.can.view_signatures && showDocs('signatures')"
                    :employee-id="store.employeeId"
                    class="mt-6"
                  />
                </section>
                <!-- Bulletins : autorité paie uniquement (section servie par le serveur à ce seul titre) -->
                <VDivider
                  v-if="has('payslips') && (has('contract') || has('documents'))"
                  class="my-6"
                />
                <section
                  v-if="has('payslips')"
                  data-test="person-section-payslips"
                >
                  <h6
                    v-if="titled"
                    id="person-section-payslips"
                    class="text-h6 mb-4 person-section-title"
                  >
                    {{ t('people.tabs.payslips') }}
                  </h6>
                  <VLazy
                    :min-height="80"
                    transition="none"
                  >
                    <PersonPayslips
                      v-if="store.personRef"
                      :person-ref="store.personRef"
                    />
                  </VLazy>
                </section>
              </template>
            </VWindowItem>

            <!-- ── Temps & absences (planning · pointage · congés), chargés à l'affichage ── -->
            <VWindowItem value="time">
              <!-- ADR-962.19 (C-024 P4) — what a manager comes for first : absences, then planning, punches, working time -->
              <template v-if="currentTab === 'time' && store.employeeId">
                <section
                  v-if="has('leave')"
                  data-test="person-section-leave"
                >
                  <h6
                    v-if="titled"
                    id="person-section-leave"
                    class="text-h6 mb-4 person-section-title"
                  >
                    {{ t('people.tabs.leave') }}
                  </h6>
                  <EmployeeLeaveSection :employee-id="store.employeeId" />
                </section>
                <VDivider
                  v-if="has('leave') && (has('planning') || has('time'))"
                  class="my-6"
                />
                <section
                  v-if="has('planning')"
                  data-test="person-section-planning"
                >
                  <h6
                    v-if="titled"
                    id="person-section-planning"
                    class="text-h6 mb-4 person-section-title"
                  >
                    {{ t('people.tabs.planning') }}
                  </h6>
                  <VLazy
                    :min-height="80"
                    transition="none"
                  >
                    <EmployeePlanningSection
                      :employee-id="store.employeeId"
                      :can-manage="can('workforce.planning_manage')"
                      :employee-name="store.identity.display_name"
                    />
                  </VLazy>
                </section>
                <template v-if="has('time')">
                  <VDivider
                    v-if="has('leave') || has('planning')"
                    class="my-6"
                  />
                  <section data-test="person-section-time">
                    <h6
                      v-if="titled"
                      id="person-section-time"
                      class="text-h6 mb-4 person-section-title"
                    >
                      {{ t('people.zones.punches') }}
                    </h6>
                    <VLazy
                      :min-height="80"
                      transition="none"
                    >
                      <EmployeeTimeSection :employee-id="store.employeeId" />
                    </VLazy>
                    <!-- ADR-962.74 (D1) — presence incidents, read only, for those who already see them in the time cockpit -->
                    <VLazy
                      v-if="can('workforce.time_manage') || can('workforce.timesheet_approve') || can('workforce.timesheet_approve_team') || can('workforce.presence_qualify')"
                      :min-height="80"
                      transition="none"
                      class="mt-6"
                    >
                      <EmployeePresenceHistory :employee-id="store.employeeId" />
                    </VLazy>
                  </section>
                  <VDivider class="my-6" />
                  <section data-test="person-section-work-time">
                    <h6
                      id="person-section-work-time"
                      class="text-h6 mb-4 person-section-title"
                    >
                      {{ t('people.zones.workTime') }}
                    </h6>
                    <VLazy
                      :min-height="80"
                      transition="none"
                    >
                      <!-- ONE root : VLazy's transition renders a single child -->
                      <div>
                        <EmploymentAtAGlance
                          v-if="employee"
                          :key="`glance-tm-${employee.id}`"
                          :employee="employee"
                          :person-ref="personRef"
                        />
                        <EmployeeTrackingPanel :employee-id="store.employeeId" />
                        <EmployeeActsPanel :employee-id="store.employeeId" />
                      </div>
                    </VLazy>
                  </section>
                </template>
              </template>
            </VWindowItem>

            <!-- ── Accès & autorisations ── -->
            <VWindowItem value="access">
              <PersonAccess
                v-if="currentTab === 'access'"
                :account-meta="accountMeta"
                :intent="accessIntent"
                @changed="reload"
                @removed="onRemoved"
                @grant="accessDialogOpen = true"
                @intent-handled="accessIntent = null"
              />
            </VWindowItem>
          </VWindow>
        </div>
      </div>

      <!-- ADR-941 : « Préparer le départ » — assistant en quatre étapes sur le moteur ADR-940 -->
      <DepartureAssistant
        v-model:is-dialog-visible="terminateOpen"
        :employee-id="store.employeeId"
        :mode="departureMode"
        :departure="departure"
        :owner-successors="ownerSuccessors"
        :progress="{ situation, settlement: store.data?.exit_settlement, documents: store.data?.exit_documents, followUps: operationalLines, canChange: store.can.change_departure }"
        @saved="onDepartureSaved"
        @settlement-changed="reload"
        @change-departure="openDeparture('correct')"
      />

      <!-- ADR-940 : cancel a planned departure (reason kept in the history) -->
      <VDialog
        v-model="cancelDepartureOpen"
        max-width="440"
      >
        <VCard :title="t('people.departure.cancel')">
          <VCardText>
            <p class="text-body-2 text-medium-emphasis">
              {{ t('people.departure.cancelHint') }}
            </p>
            <AppTextarea
              v-model="cancelDepartureReason"
              :label="t('people.actions.terminateReason') + ' *'"
              rows="2"
              data-test="person-cancel-departure-reason"
            />
          </VCardText>
          <VCardActions>
            <VSpacer />
            <VBtn
              variant="text"
              @click="cancelDepartureOpen = false"
            >
              {{ t('common.close') }}
            </VBtn>
            <VBtn
              color="primary"
              :disabled="!cancelDepartureReason.trim()"
              :loading="departureBusy"
              data-test="person-cancel-departure-confirm"
              @click="cancelDeparture"
            >
              {{ t('people.departure.cancel') }}
            </VBtn>
          </VCardActions>
        </VCard>
      </VDialog>

      <!-- ADR-940 : rehire on the same file (history kept, new contract as a draft to complete) -->
      <VDialog
        v-model="rehireOpen"
        max-width="440"
      >
        <VCard :title="t('people.departure.rehire')">
          <VCardText>
            <p class="text-body-2 text-medium-emphasis">
              {{ t('people.departure.rehireHint') }}
            </p>
            <AppTextField
              v-model="rehireForm.hire_date"
              type="date"
              :label="t('people.departure.hireDate') + ' *'"
              data-test="person-rehire-date"
            />
            <AppSelect
              v-model="rehireForm.contract_type"
              class="mt-3"
              :items="['cdi', 'cdd'].map(k => ({ value: k, title: k.toUpperCase() }))"
              :label="t('people.departure.contractType')"
              data-test="person-rehire-type"
            />
            <AppTextField
              v-if="rehireForm.contract_type === 'cdd'"
              v-model="rehireForm.end_date"
              class="mt-3"
              type="date"
              :label="t('people.departure.contractEnd')"
            />
          </VCardText>
          <VCardActions>
            <VSpacer />
            <VBtn
              variant="text"
              @click="rehireOpen = false"
            >
              {{ t('common.cancel') }}
            </VBtn>
            <VBtn
              color="primary"
              :disabled="!rehireForm.hire_date"
              :loading="departureBusy"
              data-test="person-rehire-confirm"
              @click="rehire"
            >
              {{ t('people.departure.rehire') }}
            </VBtn>
          </VCardActions>
        </VCard>
      </VDialog>

      <!-- Dialogues RÉUTILISÉS (Workforce) -->
      <EmployeeAccessDialog
        v-if="store.employeeId"
        v-model="accessDialogOpen"
        :employee-id="store.employeeId"
        :employee-email="store.identity.contact_email || store.identity.login_email || ''"
        @granted="reload"
      />
      <PersonGenerateDocument
        v-if="store.employeeId && can('workforce_documents.generate')"
        v-model="generateDocOpen"
        :employee-id="store.employeeId"
        @generated="onDocumentGenerated"
      />
      <GenerateContractDialog
        v-if="store.employeeId && store.can.generate_contract"
        v-model="contractDialogOpen"
        :employee-id="store.employeeId"
        @generated="reload"
      />
      <PersonHrLinkDialog
        v-model="hrLinkOpen"
        :mode="hrLinkMode"
        @done="onHrLinked"
      />
      <CreateDocumentTypeDrawer
        v-model:is-drawer-open="docTypeDrawerOpen"
        @created="documentsPanel?.refresh()"
      />
      <DocumentDepositDialog
        v-model="depositOpen"
        :subject="store.personRef"
        :subject-name="store.identity.display_name"
        @deposited="onDeposited"
      />
      <SignatureWizard
        v-if="canSign"
        v-model:is-dialog-visible="signOpen"
        :preselected-document-id="signDocumentId"
        @created="openSection('documents', 'documents')"
      />
      <!-- Rien à faire signer : on guide vers la génération, on ne lance rien. -->
      <VDialog
        v-model="noDocumentToSign"
        max-width="440"
      >
        <VCard
          :title="t('people.actions.noDocumentToSignTitle')"
          data-test="person-sign-guide"
        >
          <VCardText class="text-body-1">
            {{ t('people.actions.noDocumentToSign') }}
          </VCardText>
          <VCardActions>
            <VSpacer />
            <VBtn
              variant="text"
              @click="noDocumentToSign = false"
            >
              {{ t('common.close') }}
            </VBtn>
            <VBtn
              v-if="store.can.generate_contract"
              color="primary"
              data-test="person-sign-guide-generate"
              @click="noDocumentToSign = false; contractDialogOpen = true"
            >
              {{ t('generateContract.action') }}
            </VBtn>
          </VCardActions>
        </VCard>
      </VDialog>
    </template>
  </div>
</template>

<style scoped>
.lz27-person__facts :deep(.v-icon) { opacity: 0.7; }
.lz27-person :deep(#person-section-history) { border: 1px solid var(--lz27-line); border-radius: var(--lz27-radius); overflow: hidden; }
</style>
