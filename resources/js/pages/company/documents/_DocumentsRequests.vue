<script setup>
import { useDisplay } from 'vuetify'
import { useCompanyDocumentsStore } from '@/modules/company/documents/documents.store'
import { useMembersStore } from '@/modules/company/members/members.store'
import { useAuthStore } from '@/core/stores/auth'
import { useRealtimeSubscription } from '@/core/realtime/useRealtimeSubscription'
import DocumentViewerDialog from '@/views/shared/documents/DocumentViewerDialog.vue'
import DocumentAiChip from '@/views/shared/documents/DocumentAiChip.vue'
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { useConfirm } from '@/composables/useConfirm'
import { useDocumentHelpers } from '@/composables/useDocumentHelpers'
import { formatDate } from '@/utils/datetime'

const { smAndDown } = useDisplay() // ADR-782 (UX6.1)
const { t } = useI18n()
const store = useCompanyDocumentsStore()
const membersStore = useMembersStore()
const auth = useAuthStore()
const { toast } = useAppToast()
const { confirm, ConfirmDialogComponent } = useConfirm()
const { formatFileSize } = useDocumentHelpers()

const canManage = computed(() => auth.hasPermission('documents.manage'))

// ADR-778 (UX3) : la file est réutilisée par « À traiter » (déjà filtrée, sans en-tête ni filtres) ;
// un lien `?new=request` ouvre directement la demande.
const props = defineProps({
  presetStatus: { type: String, default: null },
  compact: { type: Boolean, default: false },
})
const route = useRoute()

// ─── Filters ────────────────────────────────────────────
const searchQuery = ref('')
// ADR-776 : un lien « À traiter » ouvre la file déjà filtrée (?status=submitted).
const filterStatus = ref(props.presetStatus || (['requested', 'submitted'].includes(route.query.status) ? route.query.status : null))
watch(() => route.query.status, v => { if (!props.presetStatus) filterStatus.value = ['requested', 'submitted'].includes(v) ? v : null })
const filterDocType = ref(null)

const statusFilterItems = computed(() => [
  { title: t('companyDocuments.requests.sectionPending'), value: 'requested' },
  { title: t('companyDocuments.requests.sectionToReview'), value: 'submitted' },
])

const docTypeFilterItems = computed(() => {
  const types = new Map()

  store.requests.forEach(r => {
    if (r.document_type?.code && !types.has(r.document_type.code)) {
      types.set(r.document_type.code, {
        title: t(`documents.type.${r.document_type.code}`, r.document_type.label),
        value: r.document_type.code,
      })
    }
  })

  return [...types.values()]
})

const REVIEW_STATES = ['submitted', 'in_review']
const AWAITING_PERSON_STATES = ['requested', 'rejected', 'to_replace']

const filteredRequests = computed(() => {
  let items = store.requests

  if (searchQuery.value) {
    const q = searchQuery.value.toLowerCase()

    items = items.filter(r => {
      const name = `${r.user?.first_name || ''} ${r.user?.last_name || ''}`.toLowerCase()
      const email = (r.user?.email || '').toLowerCase()

      return name.includes(q) || email.includes(q)
    })
  }

  // ADR-810.1 : the two filters are the two groups (awaiting review / awaiting the person).
  if (filterStatus.value) {
    const group = filterStatus.value === 'submitted' ? REVIEW_STATES : AWAITING_PERSON_STATES
    items = items.filter(r => group.includes(r.status))
  }

  if (filterDocType.value) {
    items = items.filter(r => r.document_type?.code === filterDocType.value)
  }

  return items
})

// B1: Split into inbox sections.
// ADR-810.1 : every state the server returns is shown — awaiting review (transmis / en vérification) or
// awaiting the person (demandé / refusé / à remplacer). No row the backend authorises is dropped.
const submittedRequests = computed(() => filteredRequests.value.filter(r => REVIEW_STATES.includes(r.status)))
const pendingRequests = computed(() => filteredRequests.value.filter(r => AWAITING_PERSON_STATES.includes(r.status)))

// ADR-810.1 : one vocabulary for request states (same keys as the person's file and My space).
// The AI analysis keeps its own chip (DocumentAiChip) instead of replacing the « Transmis » state.
const unifiedStatus = item => item.status

const unifiedStatusColor = status => {
  switch (status) {
    case 'requested': return 'info'
    case 'submitted':
    case 'in_review':
    case 'to_replace': return 'warning'
    case 'approved': return 'success'
    case 'rejected': return 'error'
    default: return 'secondary'
  }
}

const unifiedStatusLabel = status => {
  return status === 'cancelled' ? t('companyDocuments.requests.status_cancelled') : t(`documents.${status}`)
}

// ─── Request queue table ────────────────────────────────
const headers = computed(() => [
  { title: t('companyDocuments.requests.member'), key: 'user', sortable: false },
  { title: t('companyDocuments.requests.role'), key: 'role', sortable: false },
  { title: t('companyDocuments.requests.documentType'), key: 'document_type', sortable: false },
  { title: t('companyDocuments.requests.status'), key: 'status', sortable: false },
  { title: t('companyDocuments.requests.requestedAt'), key: 'requested_at', sortable: false },
  { title: t('companyDocuments.requests.actions'), key: 'actions', sortable: false },
])

// ─── Bulk selection (ADR-423) ───────────────────────────
const selectedItems = ref([])
const isBulkLoading = ref(false)

// Only submitted items can be bulk-actioned
const selectableItemFilter = item => item.status === 'submitted'

const selectedSubmittedCount = computed(() => selectedItems.value.length)

const handleBulkApprove = async () => {
  if (!selectedItems.value.length) return
  const ids = selectedItems.value.map(item => item.id)

  isBulkLoading.value = true
  try {
    const result = await store.bulkAction(ids, 'approved')

    // ADR-810 : le résultat réel — une demande sans pièce n'est jamais approuvée (elle reste à traiter)
    if (result.skipped > 0) toast(t('companyDocuments.requests.bulkApprovePartial', { count: result.processed, skipped: result.skipped }), 'warning')
    else toast(t('companyDocuments.requests.bulkApproveSuccess', { count: result.processed }), 'success')
    selectedItems.value = []
  }
  catch (error) {
    toast(error.message || t('common.error'), 'error')
  }
  finally {
    isBulkLoading.value = false
  }
}

const isBulkRejectDialogVisible = ref(false)
const bulkRejectNote = ref('')

const openBulkRejectDialog = () => {
  bulkRejectNote.value = ''
  isBulkRejectDialogVisible.value = true
}

const handleBulkReject = async () => {
  if (!selectedItems.value.length) return
  const ids = selectedItems.value.map(item => item.id)

  isBulkLoading.value = true
  try {
    const result = await store.bulkAction(ids, 'rejected', bulkRejectNote.value || null)

    toast(t('companyDocuments.requests.bulkRejectSuccess', { count: result.processed }), 'success')
    selectedItems.value = []
    isBulkRejectDialogVisible.value = false
  }
  catch (error) {
    toast(error.message || t('common.error'), 'error')
  }
  finally {
    isBulkLoading.value = false
  }
}

// ─── Review actions (S1.2) ──────────────────────────────
const handleApprove = async request => {
  const ok = await confirm({
    question: t('companyDocuments.requests.confirmApprove'),
    confirmTitle: t('common.actionConfirmed'),
    confirmMsg: t('companyDocuments.requests.approvedSuccess'),
    cancelTitle: t('common.actionCancelled'),
    cancelMsg: t('common.operationCancelled'),
  })

  if (!ok) return
  await handleReview(request, 'approved')
}

const isRejectDialogVisible = ref(false)
const rejectRequest = ref(null)
const rejectNote = ref('')

const openRejectDialog = request => {
  rejectRequest.value = request
  rejectNote.value = ''
  isRejectDialogVisible.value = true
}

const submitReject = async () => {
  if (!rejectRequest.value) return
  await handleReview(rejectRequest.value, 'rejected', rejectNote.value || null)
  isRejectDialogVisible.value = false
  rejectRequest.value = null
  rejectNote.value = ''
}

const handleReview = async (request, status, note = null) => {
  try {
    const membershipId = request.user?.membership_id

    if (!membershipId) {
      toast(t('companyDocuments.requests.noMembership'), 'error')

      return
    }

    await $api(`/company/members/${membershipId}/documents/${request.document_type.code}/review`, {
      method: 'PUT',
      body: { status, review_note: note },
    })

    toast(t(`companyDocuments.requests.${status}Success`), 'success')
    await store.fetchRequests()
  }
  catch (error) {
    toast(error.message || t('companyDocuments.requests.reviewFailed'), 'error')
  }
}

// ─── Cancel request (S1.3) ──────────────────────────────
const handleCancel = async request => {
  const ok = await confirm({
    question: t('companyDocuments.requests.cancelConfirm'),
    confirmTitle: t('common.actionConfirmed'),
    confirmMsg: t('companyDocuments.requests.cancelSuccess'),
    cancelTitle: t('common.actionCancelled'),
    cancelMsg: t('common.operationCancelled'),
  })

  if (!ok) return

  try {
    await store.cancelRequest(request.id)
    toast(t('companyDocuments.requests.cancelSuccess'), 'success')
  }
  catch (error) {
    toast(error.message || t('common.error'), 'error')
  }
}

// ─── Remind request (S1.4) ──────────────────────────────
const handleRemind = async request => {
  try {
    await store.remindRequest(request.id)
    toast(t('companyDocuments.requests.remindSuccess'), 'success')
  }
  catch (error) {
    toast(error.message || t('common.error'), 'error')
  }
}


// ─── Document preview (ADR-406 S2) ──────────────────────
const isViewerOpen = ref(false)
const viewerRequest = ref(null)

const viewerDocument = computed(() => {
  const r = viewerRequest.value
  if (!r?.upload) return null

  return {
    label: t(`documents.type.${r.document_type?.code}`, r.document_type?.label),
    file_name: r.upload.file_name,
    file_size_bytes: r.upload.file_size_bytes,
    mime_type: r.upload.mime_type,
    ocr_text: r.upload.ocr_text,
    ai_analysis: r.upload.ai_analysis,
    ai_insights: r.upload.ai_insights,
    ai_suggestions: r.upload.ai_suggestions,
    ai_status: r.upload.ai_status,
  }
})

const viewerDownloadUrl = computed(() => {
  const r = viewerRequest.value
  if (!r?.user?.membership_id || !r?.document_type?.code) return ''

  return `/company/members/${r.user.membership_id}/documents/${r.document_type.code}/download`
})

const openViewer = request => {
  viewerRequest.value = request
  isViewerOpen.value = true
}

const handleViewerApprove = () => {
  isViewerOpen.value = false
  if (viewerRequest.value) handleApprove(viewerRequest.value)
}

const handleViewerReject = () => {
  isViewerOpen.value = false
  if (viewerRequest.value) openRejectDialog(viewerRequest.value)
}

const handleViewerDownload = async () => {
  const r = viewerRequest.value
  if (!r?.user?.membership_id || !r?.document_type?.code || !r?.upload) return

  try {
    const blob = await $api(viewerDownloadUrl.value, { responseType: 'blob' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')

    a.href = url
    a.download = r.upload.file_name
    a.click()
    URL.revokeObjectURL(url)
  }
  catch {
    toast(t('common.error'), 'error')
  }
}

// ─── ADR-426: Apply AI suggestions ───────
const viewerRef = ref(null)

const handleApplySuggestions = async fields => {
  const r = viewerRequest.value
  if (!r?.user?.membership_id || !r?.document_type?.code) return

  try {
    const res = await $api(`/company/members/${r.user.membership_id}/documents/${r.document_type.code}/apply-suggestions`, {
      method: 'POST',
      body: { fields },
    })

    // Only what the server really wrote is marked applied
    const applied = (res?.applied || []).map(a => a.field)

    viewerRef.value?.markApplied(applied)
    if (!applied.length) {
      toast(t('documents.suggestionsNotApplicable'), 'warning')

      return
    }

    if (applied.length === 1) {
      toast(t('documents.suggestionApplied'), 'success')
    }
    else {
      toast(t('documents.suggestionsApplied'), 'success')
    }
  }
  catch {
    toast(t('common.error'), 'error')
  }
}

// ─── ADR-422: Retry AI analysis ───────
const handleRetryAi = async () => {
  const r = viewerRequest.value
  if (!r?.user?.membership_id || !r?.document_type?.code) return

  try {
    await $api(`/company/members/${r.user.membership_id}/documents/${r.document_type.code}/retry-ai`, {
      method: 'POST',
    })
    toast(t('documents.retryAiSuccess'), 'success')
    isViewerOpen.value = false
    await store.fetchRequests()
  }
  catch {
    toast(t('common.error'), 'error')
  }
}

// ─── Admin upload on behalf of member (ADR-408 C) ───────
const isAdminUploadOpen = ref(false)
const adminUploadRequest = ref(null)
const adminUploadFiles = ref([])
const adminUploadExpiresAt = ref(null)
const isAdminUploading = ref(false)

const adminFileInputRef = ref(null)
const isDragOver = ref(false)

const openAdminUpload = request => {
  adminUploadRequest.value = request
  adminUploadFiles.value = []
  adminUploadExpiresAt.value = null
  isAdminUploading.value = false
  isDragOver.value = false
  isAdminUploadOpen.value = true
}

const handleAdminFileSelect = event => {
  if (!event.target.files?.length) return
  adminUploadFiles.value = [...event.target.files]
}

const handleDrop = event => {
  isDragOver.value = false

  const files = [...(event.dataTransfer?.files || [])]
  if (!files.length) return

  // Filter by accepted types
  const accept = adminAcceptTypes.value
  if (accept) {
    const extensions = accept.split(',').map(e => e.trim().toLowerCase())
    const filtered = files.filter(f => {
      const ext = `.${f.name.split('.').pop().toLowerCase()}`

      return extensions.includes(ext)
    })

    adminUploadFiles.value = filtered
  }
  else {
    adminUploadFiles.value = files
  }
}

const adminAcceptTypes = computed(() => {
  const types = adminUploadRequest.value?.document_type?.accepted_types || ['pdf', 'jpg', 'jpeg', 'png']

  return types.map(t => `.${t}`).join(',')
})

const canSubmitAdminUpload = computed(() => {
  if (!adminUploadFiles.value.length) return false
  if (adminUploadRequest.value?.document_type?.requires_expiration && !adminUploadExpiresAt.value) return false

  return true
})

const confirmAdminUpload = async () => {
  if (!canSubmitAdminUpload.value) return
  isAdminUploading.value = true

  try {
    const formData = new FormData()

    adminUploadFiles.value.forEach(f => formData.append('files[]', f))
    if (adminUploadExpiresAt.value) {
      formData.append('expires_at', adminUploadExpiresAt.value)
    }

    const membershipId = adminUploadRequest.value.user?.membership_id
    const code = adminUploadRequest.value.document_type?.code

    await $api(`/company/members/${membershipId}/documents/${code}`, {
      method: 'POST',
      body: formData,
    })

    toast(t('documents.uploadForMemberSuccess'), 'success')
    toast(t('documents.aiProcessingToast'), 'info')
    trackUploadTimestamp(adminUploadRequest.value.id)
    isAdminUploadOpen.value = false
    await store.fetchRequests()
  }
  catch (error) {
    toast(error?.data?.message || error.message || t('common.error'), 'error')
  }
  finally {
    isAdminUploading.value = false
  }
}

// ─── ADR-427: Realtime SSE listener for document events ─────────
// Replaces destructive polling (setInterval + full fetchRequests every 3s)
// with targeted per-row updates via SSE domain events.
useRealtimeSubscription('document.updated', envelope => {
  const payload = envelope?.payload
  if (!payload) return

  const type = payload.type

  if (type === 'ai.completed' || type === 'ai.failed') {
    // Targeted: patch only the affected row's AI data
    store.handleRealtimeEvent(payload)

    // Toast notification for completed AI analysis
    if (type === 'ai.completed' && payload.confidence != null) {
      const pct = Math.round((payload.confidence ?? 0) * 100)
      toast(t('documents.aiAnalysisComplete', { confidence: pct }), 'success')
    }
    else if (type === 'ai.failed') {
      toast(t('documents.aiAnalysisFailed'), 'warning')
    }
  }
  else if (type === 'ai.retried') {
    // Patch row to show processing state
    store.handleRealtimeEvent({ ...payload, type: 'ai.completed', ai_status: 'pending' })
  }
  else {
    // uploaded, reviewed, deleted, etc. → soft refresh
    store.handleRealtimeEvent(payload)
  }
})

// ─── ADR-431b: Polling fallback for AI status ────────────
// Poll every 5s while any document has pending/processing AI (SSE double-safety)
// Uses silent mode → no skeleton, no blink
let aiPollTimer = null
const hasProcessingAi = computed(() =>
  store.requests.some(r => r.upload && ['pending', 'processing'].includes(r.upload.ai_status)),
)

watch(hasProcessingAi, active => {
  if (active && !aiPollTimer) {
    aiPollTimer = setInterval(() => store.fetchRequests({ silent: true }), 5000)
  }
  else if (!active && aiPollTimer) {
    clearInterval(aiPollTimer)
    aiPollTimer = null
  }
}, { immediate: true })

onBeforeUnmount(() => {
  if (aiPollTimer) clearInterval(aiPollTimer)
})

// ─── ADR-431b: Track upload timestamps for AI timeout UX ─────
// Stores local timestamp when admin uploads a document (for timeout message in DocumentAiChip)
const uploadTimestamps = ref({})

const trackUploadTimestamp = requestId => {
  uploadTimestamps.value[requestId] = Date.now()
}

const getUploadedAt = request => {
  return uploadTimestamps.value[request.id] || null
}

// ─── Batch request dialog ───────────────────────────────
const isRequestDialogVisible = ref(false)
const isRequestLoading = ref(false)

const requestForm = ref({
  scope: 'all',
  company_role_ids: [],
  user_ids: [],
  document_type_code: null,
})

const batchRoles = ref([])

const roleItems = computed(() => {
  return batchRoles.value.map(r => ({ title: r.name, value: r.id }))
})

const memberItems = computed(() => {
  return membersStore.members.map(m => ({
    title: `${m.user.first_name} ${m.user.last_name}`,
    value: m.user.id,
    subtitle: m.company_role?.name || '',
  }))
})

const docTypeItems = computed(() => {
  return (store.documentActivations.company_user_documents || [])
    .filter(d => d.enabled)
    .map(d => ({ title: t(`documents.type.${d.code}`, d.label), value: d.code }))
})

const canSubmit = computed(() => {
  if (!requestForm.value.document_type_code) return false
  if (requestForm.value.scope === 'role' && requestForm.value.company_role_ids.length === 0) return false
  if (requestForm.value.scope === 'member' && requestForm.value.user_ids.length === 0) return false

  return true
})

watch(() => requestForm.value.scope, () => {
  requestForm.value.company_role_ids = []
  requestForm.value.user_ids = []
})

const openRequestDialog = async () => {
  requestForm.value = { scope: 'all', company_role_ids: [], user_ids: [], document_type_code: null }

  await Promise.allSettled([
    $api('/company/document-requests/roles').then(data => { batchRoles.value = data.roles }),
    membersStore.members.length === 0 ? membersStore.fetchMembers() : Promise.resolve(),
  ])

  isRequestDialogVisible.value = true
}

// Lien direct « Demander un document » (menu Nouveau, accueil) : le formulaire s'ouvre tout de suite.
const router = useRouter()
watch(() => route.query.new, v => {
  if (v !== 'request' || props.compact || !canManage.value) return
  openRequestDialog()
  const { new: _, ...query } = route.query

  router.replace({ query })
}, { immediate: true })

const submitRequest = async () => {
  isRequestLoading.value = true
  try {
    const result = await $api('/company/document-requests/batch', {
      method: 'POST',
      body: requestForm.value,
    })

    // ADR-950.1 : a request recorded in the file of an employee without account is never presented as sent
    toast(result.recorded
      ? t('companyDocuments.requests.batchSuccessWithFile', { created: result.created, recorded: result.recorded, skipped: result.skipped })
      : t('companyDocuments.requests.batchSuccess', { created: result.created, skipped: result.skipped }), 'success')
    isRequestDialogVisible.value = false
    await store.fetchRequests()
  }
  catch (error) {
    toast(error.message || t('companyDocuments.requests.batchFailed'), 'error')
  }
  finally {
    isRequestLoading.value = false
  }
}
</script>

<template>
  <VSkeletonLoader
    v-if="store.loading.requests"
    type="table"
  />
  <VCard v-else>
    <VCardItem v-if="!compact">
      <template #prepend>
        <VAvatar
          color="warning"
          variant="tonal"
          rounded
        >
          <VIcon icon="tabler-file-text" />
        </VAvatar>
      </template>
      <VCardTitle>{{ t('companyDocuments.requests.title') }}</VCardTitle>
      <VCardSubtitle>{{ t('companyDocuments.requests.hint') }}</VCardSubtitle>

      <template
        v-if="canManage"
        #append
      >
        <VBtn
          v-can="'documents.manage'"
          variant="tonal"
          color="primary"
          prepend-icon="tabler-send"
          @click="openRequestDialog"
        >
          {{ t('companyDocuments.requests.batchRequest') }}
        </VBtn>
      </template>
    </VCardItem>

    <!-- Filters -->
    <VCardText v-if="!compact">
      <VRow>
        <VCol
          cols="12"
          sm="4"
        >
          <AppTextField
            v-model="searchQuery"
            :placeholder="t('companyDocuments.requests.searchPlaceholder')"
            prepend-inner-icon="tabler-search"
            clearable
            density="compact"
          />
        </VCol>
        <VCol
          cols="12"
          sm="4"
        >
          <AppSelect
            v-model="filterStatus"
            :placeholder="t('companyDocuments.requests.filterStatus')"
            :items="statusFilterItems"
            clearable
            density="compact"
          />
        </VCol>
        <VCol
          cols="12"
          sm="4"
        >
          <AppSelect
            v-model="filterDocType"
            :placeholder="t('companyDocuments.requests.filterDocType')"
            :items="docTypeFilterItems"
            clearable
            density="compact"
          />
        </VCol>
      </VRow>
    </VCardText>

    <VDivider v-if="!compact" />

    <!-- B1: Section "À traiter" (submitted documents) -->
    <template v-if="submittedRequests.length">
      <div class="d-flex align-center gap-2 px-4 pt-4 pb-2">
        <VIcon icon="tabler-urgent" size="20" color="warning" />
        <span class="text-body-1 font-weight-medium">{{ t('companyDocuments.requests.sectionToReview') }}</span>
        <VChip size="x-small" variant="tonal" color="warning">{{ submittedRequests.length }}</VChip>
      </div>
      <!-- ADR-782 (UX6.1) : sur smartphone, des lignes lisibles (personne, pièce, état, actions) au lieu
           d'un tableau à défilement horizontal. Mêmes actions, mêmes permissions. -->
      <div
        v-if="smAndDown"
        class="docs-todo-list"
        data-test="docs-todo-mobile"
      >
        <div
          v-for="item in submittedRequests"
          :key="item.id"
          class="docs-todo-row"
        >
          <div class="d-flex align-center gap-3 min-w-0">
            <VAvatar size="32" color="primary" variant="tonal">
              <span class="text-body-2">{{ item.user?.first_name?.[0] }}{{ item.user?.last_name?.[0] }}</span>
            </VAvatar>
            <div class="min-w-0 flex-grow-1">
              <div class="text-body-1 font-weight-medium text-truncate">{{ item.user?.first_name }} {{ item.user?.last_name }}</div>
              <div class="text-body-2 text-medium-emphasis text-truncate">{{ t(`documents.type.${item.document_type?.code}`, item.document_type?.label) }} · {{ formatDate(item.requested_at) }}</div>
            </div>
          </div>
          <div class="d-flex align-center justify-space-between mt-2">
            <VChip size="small" :color="unifiedStatusColor(unifiedStatus(item))">
              {{ unifiedStatusLabel(unifiedStatus(item)) }}
            </VChip>
            <div class="d-flex gap-1">
              <VBtn v-if="item.upload && canManage" icon variant="text" size="small" color="primary" :aria-label="t('documents.preview')" @click="openViewer(item)">
                <VIcon icon="tabler-eye" />
              </VBtn>
              <VBtn v-if="canManage" v-can="'documents.manage'" icon variant="text" size="small" color="success" :aria-label="t('documents.approve')" @click="handleApprove(item)">
                <VIcon icon="tabler-check" />
              </VBtn>
              <VBtn v-if="canManage" v-can="'documents.manage'" icon variant="text" size="small" color="error" :aria-label="t('documents.reject')" @click="openRejectDialog(item)">
                <VIcon icon="tabler-x" />
              </VBtn>
            </div>
          </div>
        </div>
      </div>
      <VDataTable
        v-else
        v-model="selectedItems"
        :headers="headers"
        :items="submittedRequests"
        :items-per-page="10"
        class="text-no-wrap"
        show-select
        return-object
        item-value="id"
        :item-selectable="selectableItemFilter"
      >
        <template #item.user="{ item }">
          <div class="d-flex align-center gap-2 py-2">
            <VAvatar size="32" color="primary" variant="tonal">
              <span class="text-body-2">{{ item.user?.first_name?.[0] }}{{ item.user?.last_name?.[0] }}</span>
            </VAvatar>
            <div>
              <div class="text-body-1">{{ item.user?.first_name }} {{ item.user?.last_name }}</div>
              <div class="text-body-2 text-medium-emphasis">{{ item.user?.email }}</div>
            </div>
          </div>
        </template>
        <template #item.role="{ item }">
          <VChip v-if="item.role" size="small" variant="tonal">{{ item.role.name }}</VChip>
          <span v-else class="text-disabled">—</span>
        </template>
        <template #item.document_type="{ item }">
          {{ t(`documents.type.${item.document_type?.code}`, item.document_type?.label) }}
        </template>
        <template #item.status="{ item }">
          <div class="d-flex align-center gap-2">
            <VChip size="small" :color="unifiedStatusColor(unifiedStatus(item))">
              {{ unifiedStatusLabel(unifiedStatus(item)) }}
            </VChip>
            <DocumentAiChip v-if="item.upload" :analysis="item.upload.ai_analysis" :ai-status="item.upload.ai_status" :uploaded-at="getUploadedAt(item)" />
          </div>
        </template>
        <template #item.requested_at="{ item }">
          {{ formatDate(item.requested_at) }}
        </template>
        <template #item.actions="{ item }">
          <div class="d-flex gap-1">
            <VBtn v-if="item.upload && canManage" icon variant="text" size="small" color="primary" :title="t('documents.preview')" @click="openViewer(item)">
              <VIcon icon="tabler-eye" />
            </VBtn>
            <VBtn v-if="canManage" v-can="'documents.manage'" icon variant="text" size="small" color="success" :title="t('documents.approve')" @click="handleApprove(item)">
              <VIcon icon="tabler-check" />
            </VBtn>
            <VBtn v-if="canManage" v-can="'documents.manage'" icon variant="text" size="small" color="error" :title="t('documents.reject')" @click="openRejectDialog(item)">
              <VIcon icon="tabler-x" />
            </VBtn>
          </div>
        </template>
      </VDataTable>

      <!-- Bulk action floating bar (ADR-423) -->
      <VExpandTransition>
        <div v-if="selectedSubmittedCount > 0 && canManage" class="d-flex align-center justify-space-between pa-4 bg-surface border-t">
          <span class="text-body-1 font-weight-medium">{{ t('companyDocuments.requests.bulkSelected', { count: selectedSubmittedCount }) }}</span>
          <div class="d-flex gap-2">
            <VBtn v-can="'documents.manage'" color="success" variant="tonal" prepend-icon="tabler-checks" :loading="isBulkLoading" @click="handleBulkApprove">
              {{ t('companyDocuments.requests.bulkApprove') }}
            </VBtn>
            <VBtn v-can="'documents.manage'" color="error" variant="tonal" prepend-icon="tabler-x" :loading="isBulkLoading" @click="openBulkRejectDialog">
              {{ t('companyDocuments.requests.bulkReject') }}
            </VBtn>
          </div>
        </div>
      </VExpandTransition>
    </template>

    <VDivider v-if="submittedRequests.length && pendingRequests.length" />

    <!-- B1: Section "En attente" (requested — waiting for member upload) -->
    <template v-if="pendingRequests.length">
      <div class="d-flex align-center gap-2 px-4 pt-4 pb-2">
        <VIcon icon="tabler-hourglass" size="20" color="info" />
        <span class="text-body-1 font-weight-medium">{{ t('companyDocuments.requests.sectionPending') }}</span>
        <VChip size="x-small" variant="tonal" color="info">{{ pendingRequests.length }}</VChip>
      </div>
      <VDataTable
        :headers="headers"
        :items="pendingRequests"
        :items-per-page="10"
        class="text-no-wrap"
      >
        <template #item.user="{ item }">
          <div class="d-flex align-center gap-2 py-2">
            <VAvatar size="32" color="primary" variant="tonal">
              <span class="text-body-2">{{ item.user?.first_name?.[0] }}{{ item.user?.last_name?.[0] }}</span>
            </VAvatar>
            <div>
              <div class="text-body-1">{{ item.user?.first_name }} {{ item.user?.last_name }}</div>
              <div class="text-body-2 text-medium-emphasis">{{ item.user?.email }}</div>
            </div>
          </div>
        </template>
        <template #item.role="{ item }">
          <VChip v-if="item.role" size="small" variant="tonal">{{ item.role.name }}</VChip>
          <span v-else class="text-disabled">—</span>
        </template>
        <template #item.document_type="{ item }">
          {{ t(`documents.type.${item.document_type?.code}`, item.document_type?.label) }}
        </template>
        <template #item.status="{ item }">
          <VChip size="small" :color="unifiedStatusColor(unifiedStatus(item))">
            {{ unifiedStatusLabel(unifiedStatus(item)) }}
          </VChip>
        </template>
        <template #item.requested_at="{ item }">
          {{ formatDate(item.requested_at) }}
        </template>
        <template #item.actions="{ item }">
          <div class="d-flex gap-1">
            <VBtn v-if="canManage" v-can="'documents.manage'" icon variant="text" size="small" color="success" :title="t('documents.uploadForMember')" @click="openAdminUpload(item)">
              <VIcon icon="tabler-upload" />
            </VBtn>
            <VBtn v-if="canManage && item.status === 'requested'" v-can="'documents.manage'" icon variant="text" size="small" color="warning" :title="t('companyDocuments.requests.remind')" @click="handleRemind(item)">
              <VIcon icon="tabler-bell-ringing" />
            </VBtn>
            <VBtn v-if="canManage" v-can="'documents.manage'" icon variant="text" size="small" color="secondary" :title="t('companyDocuments.requests.cancelRequest')" @click="handleCancel(item)">
              <VIcon icon="tabler-trash" />
            </VBtn>
          </div>
        </template>
      </VDataTable>
    </template>

    <!-- Empty state when both sections empty -->
    <div v-if="!submittedRequests.length && !pendingRequests.length && !store.loading.requests" class="text-center pa-8">
      <VIcon icon="tabler-file-text" :size="64" color="disabled" class="mb-4" />
      <h6 class="text-h6 mb-1">{{ t('companyDocuments.emptyState.requestsTitle') }}</h6>
      <p class="text-body-2 text-medium-emphasis">{{ t('companyDocuments.emptyState.requestsSubtitle') }}</p>
    </div>
  </VCard>

  <!-- Admin Upload Dialog (ADR-408 C) -->
  <VDialog
    v-model="isAdminUploadOpen"
    max-width="500"
  >
    <VCard>
      <VCardItem>
        <template #prepend>
          <VAvatar
            color="success"
            variant="tonal"
            rounded
          >
            <VIcon icon="tabler-upload" />
          </VAvatar>
        </template>
        <VCardTitle>{{ t('documents.uploadForMember') }}</VCardTitle>
        <VCardSubtitle>
          {{ adminUploadRequest?.user?.first_name }} {{ adminUploadRequest?.user?.last_name }}
          — {{ t(`documents.type.${adminUploadRequest?.document_type?.code}`, adminUploadRequest?.document_type?.label) }}
        </VCardSubtitle>
      </VCardItem>
      <VCardText>
        <!-- Drag & Drop Zone -->
        <div
          class="border-dashed rounded-lg pa-8 text-center cursor-pointer transition-swing"
          :class="[
            isDragOver ? 'border-primary border-opacity-100 bg-primary-lighten-5' : 'border-opacity-100',
          ]"
          @dragover.prevent="isDragOver = true"
          @dragenter.prevent="isDragOver = true"
          @dragleave.prevent="isDragOver = false"
          @drop.prevent="handleDrop"
          @click="adminFileInputRef?.click()"
        >
          <VIcon
            icon="tabler-cloud-upload"
            :size="48"
            :color="isDragOver ? 'primary' : 'secondary'"
            class="mb-2"
          />
          <div class="text-body-1 font-weight-medium">
            {{ t('documents.dropzoneText') }}
          </div>
          <div class="text-body-2 text-medium-emphasis mt-1">
            {{ t('documents.dropzoneHint') }}
          </div>
        </div>
        <input
          ref="adminFileInputRef"
          type="file"
          :accept="adminAcceptTypes"
          hidden
          multiple
          @change="handleAdminFileSelect"
        >

        <!-- Selected files list -->
        <div v-if="adminUploadFiles.length" class="mt-3 mb-4">
          <div
            v-for="(f, idx) in adminUploadFiles"
            :key="idx"
            class="d-flex align-center gap-2 mb-1"
          >
            <VIcon icon="tabler-file" size="20" />
            <span class="text-body-1">{{ f.name }}</span>
            <span class="text-body-2 text-disabled">{{ formatFileSize(f.size) }}</span>
            <VBtn
              :aria-label="$t('common.close')"
              icon
              variant="text"
              size="x-small"
              color="error"
              @click="adminUploadFiles.splice(idx, 1)"
            >
              <VIcon icon="tabler-x" size="14" />
            </VBtn>
          </div>
          <div class="text-body-2 text-disabled mt-2">
            {{ t('documents.totalFiles', { count: adminUploadFiles.length }) }}
          </div>
        </div>

        <VAlert
          type="info"
          variant="tonal"
          density="compact"
          class="mt-3"
        >
          {{ t('documents.autoMergeHint') }}
        </VAlert>

        <template v-if="adminUploadRequest?.document_type?.requires_expiration">
          <AppDateField
            v-model="adminUploadExpiresAt"
            :label="t('documents.expiresAt')"
            class="mt-4"
          />
          <VAlert
            v-if="!adminUploadExpiresAt"
            type="warning"
            variant="tonal"
            density="compact"
            class="mt-2"
          >
            {{ t('documents.expirationRequired') }}
          </VAlert>
        </template>
      </VCardText>
      <VCardActions class="justify-end">
        <VBtn
          variant="tonal"
          @click="isAdminUploadOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="success"
          :loading="isAdminUploading"
          :disabled="!canSubmitAdminUpload"
          @click="confirmAdminUpload"
        >
          {{ t('documents.upload') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- Reject Dialog (S1.2) -->
  <VDialog
    v-model="isRejectDialogVisible"
    max-width="500"
  >
    <VCard>
      <VCardItem>
        <template #prepend>
          <VAvatar
            color="error"
            variant="tonal"
            rounded
          >
            <VIcon icon="tabler-x" />
          </VAvatar>
        </template>
        <VCardTitle>{{ t('companyDocuments.requests.rejectDialogTitle') }}</VCardTitle>
        <VCardSubtitle>
          {{ rejectRequest?.user?.first_name }} {{ rejectRequest?.user?.last_name }}
          — {{ t(`documents.type.${rejectRequest?.document_type?.code}`, rejectRequest?.document_type?.label) }}
        </VCardSubtitle>
      </VCardItem>
      <VCardText>
        <AppTextarea
          v-model="rejectNote"
          :label="t('companyDocuments.requests.rejectNoteLabel')"
          :placeholder="t('companyDocuments.requests.rejectNotePlaceholder')"
          rows="3"
        />
      </VCardText>
      <VCardActions class="justify-end">
        <VBtn
          variant="tonal"
          @click="isRejectDialogVisible = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="error"
          @click="submitReject"
        >
          {{ t('companyDocuments.requests.rejectConfirmBtn') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- Batch Request Dialog — ADR-783 (UX6.2) : dialogue commun ; d'abord QUOI, puis À QUI -->
  <AppDialog
    v-model="isRequestDialogVisible"
    :title="t('companyDocuments.requests.batchRequest')"
    :subtitle="t('companyDocuments.requests.batchHint')"
    :max-width="600"
  >
        <VRow>
          <VCol cols="12">
            <AppSelect
              v-model="requestForm.document_type_code"
              :label="t('companyDocuments.requests.selectDocType')"
              :items="docTypeItems"
            />
          </VCol>
          <VCol cols="12">
            <VRadioGroup
              v-model="requestForm.scope"
              :label="t('companyDocuments.requests.scopeLabel')"
              inline
            >
              <VRadio
                :label="t('companyDocuments.requests.scopeAll')"
                value="all"
              />
              <VRadio
                :label="t('companyDocuments.requests.scopeRole')"
                value="role"
              />
              <VRadio
                :label="t('companyDocuments.requests.scopeMember')"
                value="member"
              />
            </VRadioGroup>
          </VCol>
          <VCol
            v-if="requestForm.scope === 'role'"
            cols="12"
          >
            <AppSelect
              v-model="requestForm.company_role_ids"
              :label="t('companyDocuments.requests.selectRoles')"
              :items="roleItems"
              multiple
              chips
              closable-chips
            />
          </VCol>
          <VCol
            v-if="requestForm.scope === 'member'"
            cols="12"
          >
            <AppAutocomplete
              v-model="requestForm.user_ids"
              :label="t('companyDocuments.requests.selectMembers')"
              :items="memberItems"
              multiple
              chips
              closable-chips
            />
          </VCol>
        </VRow>
    <template #actions>
        <VBtn
          variant="outlined"
          color="secondary"
          @click="isRequestDialogVisible = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :loading="isRequestLoading"
          :disabled="!canSubmit"
          @click="submitRequest"
        >
          {{ t('companyDocuments.requests.sendBatch') }}
        </VBtn>
    </template>
  </AppDialog>

  <!-- Document preview (ADR-406 S2) -->
  <DocumentViewerDialog
    ref="viewerRef"
    v-model:is-dialog-visible="isViewerOpen"
    :document="viewerDocument"
    :download-url="viewerDownloadUrl"
    :can-review="canManage && viewerRequest?.status === 'submitted'"
    :review-status="viewerRequest?.status"
    :review-note="viewerRequest?.review_note"
    @approve="handleViewerApprove"
    @reject="handleViewerReject"
    @download="handleViewerDownload"
    @retry-ai="handleRetryAi"
    @apply-suggestions="handleApplySuggestions"
  />

  <!-- Bulk Reject Dialog (ADR-423) -->
  <VDialog
    v-model="isBulkRejectDialogVisible"
    max-width="500"
  >
    <VCard>
      <VCardItem>
        <template #prepend>
          <VAvatar
            color="error"
            variant="tonal"
            rounded
          >
            <VIcon icon="tabler-x" />
          </VAvatar>
        </template>
        <VCardTitle>{{ t('companyDocuments.requests.bulkRejectTitle') }}</VCardTitle>
        <VCardSubtitle>
          {{ t('companyDocuments.requests.bulkSelected', { count: selectedSubmittedCount }) }}
        </VCardSubtitle>
      </VCardItem>
      <VCardText>
        <AppTextarea
          v-model="bulkRejectNote"
          :label="t('companyDocuments.requests.rejectNoteLabel')"
          :placeholder="t('companyDocuments.requests.rejectNotePlaceholder')"
          rows="3"
        />
      </VCardText>
      <VCardActions class="justify-end">
        <VBtn
          variant="tonal"
          @click="isBulkRejectDialogVisible = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="error"
          :loading="isBulkLoading"
          @click="handleBulkReject"
        >
          {{ t('companyDocuments.requests.bulkRejectConfirm') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- Confirm dialog -->
  <ConfirmDialogComponent />
</template>

<style scoped>
.docs-todo-row { padding: 12px 16px; }
.docs-todo-row + .docs-todo-row { border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); }
</style>
