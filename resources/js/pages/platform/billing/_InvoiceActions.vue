<script setup>
// M-F record template — the actions on ONE invoice and their dialogs, shared by the invoices list (row menu) and the
// invoice record (primary action + menu) : same guards, same idempotency keys, same endpoints, one place.
import { usePlatformPaymentsStore } from '@/modules/platform-admin/billing/billing.store'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { useAppToast } from '@/composables/useAppToast'
import { formatMoney } from '@/utils/money'
import { formatDate } from '@/utils/datetime'

const emit = defineEmits(['changed'])
const { t } = useI18n()
const store = usePlatformPaymentsStore()
const authStore = usePlatformAuthStore()
const { toast } = useAppToast()
const canManage = computed(() => authStore.hasPermission('manage_billing'))

const statusLabel = status => {
  const map = { draft: 'statusDraft', open: 'statusOpen', overdue: 'statusOverdue', paid: 'statusPaid', void: 'statusVoided', uncollectible: 'statusUncollectible' }

  return map[status] ? t(`platformBilling.${map[status]}`) : status
}

// ── Idempotency key generator ──────────────────────────
const generateKey = action => {
  const now = new Date()
  const ts = now.toISOString().replace(/[-:T.Z]/g, '').slice(0, 14)
  const rand = Math.random().toString(36).slice(2, 8)

  return `ui-${action}-${ts}-${rand}`
}

// ── Can-act guards ─────────────────────────────────────
const canMarkPaid = invoice => ['open', 'overdue'].includes(invoice.status)
const canVoid = invoice => ['open', 'overdue'].includes(invoice.status)
const canEditNotes = invoice => !!invoice.finalized_at || !!invoice.number

// ADR-962.97 — paid invoices, and void ones that may have received a payment after the void (the dialog shows what is left)
const canRefund = invoice => ['paid', 'void', 'voided'].includes(invoice.status) && (invoice.refund_headroom == null || invoice.refund_headroom > 0)
const canRetryPayment = invoice => invoice.status === 'overdue'
const canWriteOff = invoice => invoice.status === 'overdue'

const canForceDunning = invoice => {
  return invoice.status === 'open' || invoice.status === 'overdue'
}

const dunningTarget = invoice => {
  if (invoice.status === 'open') return 'overdue'
  if (invoice.status === 'overdue') return 'uncollectible'

  return null
}

const canIssueCreditNote = invoice => {
  // BILL-010: the canonical voided status stored by the backend is 'void' (not 'voided').
  // Using the wrong literal here would wrongly allow a credit note against a voided invoice.
  return !!invoice.finalized_at && invoice.status !== 'void'
}


// ── Error handler ──────────────────────────────────────
const handleError = error => {
  const status = error?.status || error?.statusCode
  if (status === 401 || status === 403)
    toast(t('platformBilling.errorNotAuthorized'), 'error')
  else if (status === 409)
    toast(error?.data?.message || t('platformBilling.errorConflict'), 'error')
  else
    toast(error?.data?.message || t('platformBilling.errorGeneric'), 'error')
}

// ── Confirm dialog state (mark-paid / void / retry / writeoff) ──
const confirmDialog = ref(false)
const confirmAction = ref(null) // 'markPaid' | 'void' | 'retry' | 'writeOff'
const confirmInvoice = ref(null)
const confirmLoading = ref(false)

const confirmTitle = computed(() => {
  const map = {
    markPaid: t('platformBilling.confirmMarkPaidTitle'),
    void: t('platformBilling.confirmVoidTitle'),
    retry: t('platformBilling.dialogs.retry.title'),
    writeOff: t('platformBilling.dialogs.writeOff.title'),
  }

  return map[confirmAction.value] || ''
})

const confirmBody = computed(() => {
  const number = confirmInvoice.value?.number || '—'

  const map = {
    markPaid: t('platformBilling.confirmMarkPaidBody', { number }),
    void: t('platformBilling.confirmVoidBody', { number }),
    retry: t('platformBilling.dialogs.retry.body', { number }),
    writeOff: t('platformBilling.dialogs.writeOff.body', { number }),
  }

  return map[confirmAction.value] || ''
})

const confirmColor = computed(() => {
  if (confirmAction.value === 'void' || confirmAction.value === 'writeOff')
    return 'error'

  if (confirmAction.value === 'retry')
    return 'warning'

  return 'primary'
})

const openConfirm = (action, invoice) => {
  confirmAction.value = action
  confirmInvoice.value = invoice
  confirmDialog.value = true
}

const handleConfirm = async confirmed => {
  if (!confirmed || !confirmInvoice.value) {
    confirmDialog.value = false

    return
  }

  const invoice = confirmInvoice.value
  const action = confirmAction.value

  confirmLoading.value = true
  try {
    if (action === 'markPaid') {
      await store.markPaidOffline(invoice.id, generateKey('mark-paid'))
      toast(t('platformBilling.markPaidSuccess'), 'success')
      emit('changed')
    }
    else if (action === 'void') {
      await store.voidInvoice(invoice.id, generateKey('void'))
      toast(t('platformBilling.voidSuccess'), 'success')
      emit('changed')
    }
    else if (action === 'retry') {
      await store.retryInvoicePayment(invoice.id, { idempotency_key: generateKey('retry') })
      toast(t('platformBilling.toasts.retrySuccess'), 'success')
      emit('changed')
    }
    else if (action === 'writeOff') {
      await store.writeOffInvoice(invoice.id, { idempotency_key: generateKey('writeoff') })
      toast(t('platformBilling.toasts.writeOffSuccess'), 'success')
      emit('changed')
    }
  }
  catch (error) {
    handleError(error)
  }
  finally {
    confirmLoading.value = false
    confirmDialog.value = false
  }
}

// ── Notes dialog state ─────────────────────────────────
const notesDialog = ref(false)
const notesInvoice = ref(null)
const notesText = ref('')
const notesSaving = ref(false)

const openNotes = invoice => {
  notesInvoice.value = invoice
  notesText.value = invoice.notes || ''
  notesDialog.value = true
}

const saveNotes = async () => {
  if (!notesInvoice.value || notesSaving.value) return
  notesSaving.value = true

  try {
    await store.updateInvoiceNotes(notesInvoice.value.id, notesText.value || null)
    toast(t('platformBilling.notesSuccess'), 'success')
    emit('changed')
    notesDialog.value = false
  }
  catch (error) {
    handleError(error)
  }
  finally {
    notesSaving.value = false
  }
}

// ── Refund dialog state (ADR-962.97) ──────────────────
// The operator picks the PAYMENT to give back, its destination (bank through the provider, or the wallet), the amount in
// the invoice currency (≤ what is still refundable), an internal reason and the wording the company reads.
const refundDialog = ref(false)
const refundInvoice = ref(null)
const refundInfo = ref(null)
const refundLoading = ref(false)
const refundPaymentId = ref(null)
const refundDestination = ref('bank')
const refundAmount = ref(null)
const refundReason = ref('')
const refundPublicReason = ref('')
const refundSaving = ref(false)
const refundKey = ref('')

const refundPayment = computed(() => refundInfo.value?.payments?.find(p => p.id === refundPaymentId.value) || null)
const refundMax = computed(() => Math.min(refundPayment.value?.refundable ?? 0, refundInfo.value?.invoice_headroom ?? 0))
const refundCents = computed(() => Math.round(Number(refundAmount.value || 0) * 100))

const refundPaymentItems = computed(() => (refundInfo.value?.payments || []).map(p => ({
  value: p.id,
  title: t('platformBilling.dialogs.refund.paymentItem', {
    id: p.id,
    provider: p.provider,
    date: formatDate(p.created_at),
    refundable: formatMoney(p.refundable, { currency: p.currency }),
    collected: formatMoney(p.collected, { currency: p.currency }),
  }),
  props: { disabled: p.refundable <= 0 },
})))

const refundDestinations = computed(() => [
  { value: 'bank', title: t('platformBilling.dialogs.refund.destBank'), props: { disabled: !refundPayment.value?.bank_refundable } },
  { value: 'wallet', title: t('platformBilling.dialogs.refund.destWallet') },
])

const openRefund = async invoice => {
  refundInvoice.value = invoice
  refundInfo.value = null
  refundPaymentId.value = null
  refundAmount.value = null
  refundReason.value = ''
  refundPublicReason.value = ''
  refundKey.value = generateKey('refund') // one operation = one key, kept across a retry of the same submission
  refundDialog.value = true
  refundLoading.value = true
  try {
    refundInfo.value = await store.fetchRefundable(invoice.id)

    const refundable = refundInfo.value.payments.filter(p => p.refundable > 0)
    if (refundable.length === 1)
      refundPaymentId.value = refundable[0].id
  }
  catch (error) {
    handleError(error)
  }
  finally {
    refundLoading.value = false
  }
}

watch(refundPayment, p => { refundDestination.value = p?.bank_refundable ? 'bank' : 'wallet' })

const refundValid = computed(() => !!refundPayment.value && refundCents.value > 0 && refundCents.value <= refundMax.value
  && refundReason.value.trim().length > 0)

const submitRefund = async () => {
  if (!refundInvoice.value || refundSaving.value || !refundValid.value) return
  refundSaving.value = true

  try {
    const res = await store.refundInvoice(refundInvoice.value.id, {
      'payment_id': refundPaymentId.value,
      'destination': refundDestination.value,
      'amount': refundCents.value,
      'reason': refundReason.value.trim(),
      'public_reason': refundPublicReason.value.trim() || null,
      'idempotency_key': refundKey.value,
    })

    const status = res?.refund?.status

    toast(t(`platformBilling.toasts.refund_${status}`, t('platformBilling.toasts.refundSuccess')), status === 'succeeded' ? 'success' : 'info')
    refundDialog.value = false
  }
  catch (error) {
    handleError(error)
  }
  finally {
    refundSaving.value = false
  }
}

// ── Dunning transition dialog state ────────────────────
const dunningDialog = ref(false)
const dunningInvoice = ref(null)
const dunningSaving = ref(false)

const openDunning = invoice => {
  dunningInvoice.value = invoice
  dunningDialog.value = true
}

const submitDunning = async () => {
  if (!dunningInvoice.value || dunningSaving.value) return
  const target = dunningTarget(dunningInvoice.value)
  if (!target) return

  dunningSaving.value = true

  try {
    await store.forceDunningTransition(dunningInvoice.value.id, {
      target_status: target,
      idempotency_key: generateKey('dunning'),
    })

    toast(t('platformBilling.toasts.dunningSuccess'), 'success')

    emit('changed')
    dunningDialog.value = false
  }
  catch (error) {
    handleError(error)
  }
  finally {
    dunningSaving.value = false
  }
}

// ── Credit note dialog state ───────────────────────────
const creditNoteDialog = ref(false)
const creditNoteInvoice = ref(null)
const creditNoteAmount = ref(null) // in currency units (euros), like the refund dialog — sent in cents (ADR-964.5)
const creditNoteCents = computed(() => Math.round(Number(creditNoteAmount.value || 0) * 100))
const creditNoteReason = ref('')
const creditNoteApplyWallet = ref(false)
const creditNoteSaving = ref(false)
const creditNoteKey = ref('') // one credit note = one key, kept across a retry of the same submission (ADR-964.5)

const openCreditNote = invoice => {
  creditNoteInvoice.value = invoice
  creditNoteAmount.value = null
  creditNoteReason.value = ''
  creditNoteApplyWallet.value = false
  creditNoteKey.value = generateKey('credit-note')
  creditNoteDialog.value = true
}

const creditNoteValid = computed(() => {
  return creditNoteCents.value > 0 && creditNoteCents.value <= (creditNoteInvoice.value?.amount ?? 0) && creditNoteReason.value.trim().length > 0
})

const submitCreditNote = async () => {
  if (!creditNoteInvoice.value || creditNoteSaving.value || !creditNoteValid.value) return
  creditNoteSaving.value = true

  try {
    await store.issueManualCreditNote(creditNoteInvoice.value.id, {
      amount: creditNoteCents.value,
      reason: creditNoteReason.value.trim(),
      apply_to_wallet: creditNoteApplyWallet.value,
      idempotency_key: creditNoteKey.value,
    })

    toast(t('platformBilling.toasts.creditNoteSuccess'), 'success')

    emit('changed')
    creditNoteDialog.value = false
  }
  catch (error) {
    handleError(error)
  }
  finally {
    creditNoteSaving.value = false
  }
}


const downloadPdf = invoice => {
  window.open(`/api/platform/billing/invoices/${invoice.id}/pdf`, '_blank')
}

// the actions on one invoice, in order — `primary` is the one the record puts forward for the invoice's state
const actionsFor = invoice => {
  if (!invoice || !canManage.value)
    return invoice?.finalized_at ? [{ key: 'pdf', icon: 'tabler-download', label: t('platformBilling.downloadPdf'), enabled: true }] : []

  const primary = canRetryPayment(invoice) ? 'retry' : canMarkPaid(invoice) ? 'markPaid' : canRefund(invoice) ? 'refund' : null

  return [
    { key: 'markPaid', icon: 'tabler-cash', label: t('platformBilling.actionMarkPaid'), enabled: canMarkPaid(invoice) },
    { key: 'retry', icon: 'tabler-refresh', label: t('platformBilling.advancedActions.retryPayment'), enabled: canRetryPayment(invoice) },
    { key: 'refund', icon: 'tabler-receipt-refund', label: t('platformBilling.advancedActions.refund'), enabled: canRefund(invoice) },
    { key: 'creditNote', icon: 'tabler-credit-card-refund', label: t('platformBilling.advancedActions.creditNote'), enabled: canIssueCreditNote(invoice) },
    { key: 'dunning', icon: 'tabler-arrow-right', label: t('platformBilling.advancedActions.forceDunning'), enabled: canForceDunning(invoice), divider: true },
    { key: 'notes', icon: 'tabler-notes', label: t('platformBilling.actionEditNotes'), enabled: canEditNotes(invoice) },
    { key: 'pdf', icon: 'tabler-download', label: t('platformBilling.downloadPdf'), enabled: !!invoice.finalized_at },
    { key: 'void', icon: 'tabler-file-off', label: t('platformBilling.actionVoid'), enabled: canVoid(invoice), danger: true, divider: true },
    { key: 'writeOff', icon: 'tabler-file-x', label: t('platformBilling.advancedActions.writeOff'), enabled: canWriteOff(invoice), danger: true },
  ].map(a => ({ ...a, primary: a.key === primary }))
}

const run = (key, invoice) => {
  if (['markPaid', 'void', 'retry', 'writeOff'].includes(key)) openConfirm(key, invoice)
  else if (key === 'notes') openNotes(invoice)
  else if (key === 'refund') openRefund(invoice)
  else if (key === 'dunning') openDunning(invoice)
  else if (key === 'creditNote') openCreditNote(invoice)
  else if (key === 'pdf') downloadPdf(invoice)
}

defineExpose({ actionsFor, run })
</script>

<template>
  <!-- ═══ Confirm Dialog (mark-paid / void / retry / writeoff) ═══ -->
  <VDialog
    v-model="confirmDialog"
    max-width="480"
    :persistent="confirmLoading"
  >
    <VCard>
      <VCardTitle class="text-h6 pa-6 pb-2">
        {{ confirmTitle }}
      </VCardTitle>
      <VCardText class="pa-6 pt-2">
        <p class="text-body-1 mb-0">
          {{ confirmBody }}
        </p>
      </VCardText>
      <VCardActions class="pa-6 pt-0">
        <VSpacer />
        <VBtn
          variant="tonal"
          color="secondary"
          :disabled="confirmLoading"
          @click="handleConfirm(false)"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          :color="confirmColor"
          :loading="confirmLoading"
          @click="handleConfirm(true)"
        >
          {{ t('common.confirm') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- ═══ Notes Dialog ═══ -->
  <VDialog
    v-model="notesDialog"
    max-width="500"
  >
    <VCard>
      <VCardTitle class="pa-6 pb-2">
        {{ t('platformBilling.notesDialogTitle') }}
      </VCardTitle>
      <VCardSubtitle class="px-6">
        {{ t('platformBilling.notesDialogSubtitle', { number: notesInvoice?.number || '—' }) }}
      </VCardSubtitle>
      <VCardText class="pa-6">
        <AppTextarea
          v-model="notesText"
          :placeholder="t('platformBilling.notesPlaceholder')"
          rows="4"
          counter="2000"
          maxlength="2000"
        />
      </VCardText>
      <VCardActions class="pa-6 pt-0">
        <VSpacer />
        <VBtn
          variant="tonal"
          color="secondary"
          @click="notesDialog = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :loading="notesSaving"
          @click="saveNotes"
        >
          {{ t('common.save') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- ═══ Refund Dialog (D4a, ADR-962.97) ═══ -->
  <VDialog
    v-model="refundDialog"
    max-width="620"
  >
    <VCard data-test="refund-dialog">
      <VCardTitle class="pa-6 pb-2">
        {{ t('platformBilling.dialogs.refund.title') }}
      </VCardTitle>
      <VCardSubtitle class="px-6">
        {{ t('platformBilling.dialogs.refund.subtitle', { number: refundInvoice?.number || '—' }) }}
      </VCardSubtitle>
      <VCardText class="pa-6">
        <VProgressLinear
          v-if="refundLoading"
          indeterminate
        />
        <VAlert
          v-else-if="refundInfo && !refundInfo.payments.some(p => p.refundable > 0)"
          type="info"
          variant="tonal"
        >
          {{ t('platformBilling.dialogs.refund.nothing') }}
        </VAlert>
        <VRow v-else-if="refundInfo">
          <VCol
            v-if="['void', 'voided'].includes(refundInfo.invoice_status)"
            cols="12"
          >
            <VAlert
              type="warning"
              variant="tonal"
              density="compact"
            >
              {{ t('platformBilling.dialogs.refund.afterVoid') }}
            </VAlert>
          </VCol>
          <VCol cols="12">
            <AppSelect
              v-model="refundPaymentId"
              :items="refundPaymentItems"
              :label="t('platformBilling.dialogs.refund.payment')"
            />
          </VCol>
          <VCol
            cols="12"
            sm="6"
          >
            <AppSelect
              v-model="refundDestination"
              :items="refundDestinations"
              :disabled="!refundPayment"
              :label="t('platformBilling.dialogs.refund.destination')"
            />
          </VCol>
          <VCol
            cols="12"
            sm="6"
          >
            <AppTextField
              v-model="refundAmount"
              :label="t('platformBilling.dialogs.refund.amountMajor', { currency: refundPayment?.currency || 'EUR' })"
              type="number"
              min="0.01"
              step="0.01"
              :disabled="!refundPayment"
              :hint="refundPayment ? t('platformBilling.dialogs.refund.max', { max: formatMoney(refundMax, { currency: refundPayment.currency }) }) : ''"
              persistent-hint
              :rules="[v => (Math.round(Number(v || 0) * 100) > 0 && Math.round(Number(v || 0) * 100) <= refundMax) || t('platformBilling.dialogs.refund.amountRange')]"
            />
          </VCol>
          <VCol cols="12">
            <AppTextarea
              v-model="refundReason"
              :label="t('platformBilling.dialogs.refund.reason')"
              :hint="t('platformBilling.dialogs.refund.reasonHint')"
              persistent-hint
              rows="2"
              counter="500"
              maxlength="500"
              :rules="[v => !!v?.trim() || t('platformBilling.dialogs.refund.reasonRequired')]"
            />
          </VCol>
          <VCol cols="12">
            <AppTextField
              v-model="refundPublicReason"
              :label="t('platformBilling.dialogs.refund.publicReason')"
              :hint="t('platformBilling.dialogs.refund.publicReasonHint')"
              persistent-hint
              maxlength="255"
            />
          </VCol>
          <VCol
            v-if="refundPayment && refundCents > 0"
            cols="12"
          >
            <VAlert
              type="info"
              variant="tonal"
              density="compact"
              data-test="refund-preview"
            >
              {{ t(`platformBilling.dialogs.refund.preview_${refundDestination}`, { amount: formatMoney(refundCents, { currency: refundPayment.currency }) }) }}
            </VAlert>
          </VCol>
          <VCol
            v-if="refundInfo.refunds.length"
            cols="12"
          >
            <div class="text-overline">
              {{ t('platformBilling.dialogs.refund.previous') }}
            </div>
            <VTable density="compact">
              <tbody>
                <tr
                  v-for="r in refundInfo.refunds"
                  :key="r.id"
                >
                  <td>{{ formatDate(r.created_at) }}</td>
                  <td>{{ formatMoney(r.amount, { currency: r.currency }) }}</td>
                  <td>{{ t(`platformBilling.dialogs.refund.dest_${r.destination}`) }}</td>
                  <td>
                    <VChip
                      size="x-small"
                      label
                      :color="{ succeeded: 'success', failed: 'error', canceled: 'secondary' }[r.status] || 'warning'"
                    >
                      {{ t(`platformBilling.dialogs.refund.status_${r.status}`) }}
                    </VChip>
                  </td>
                  <td class="text-caption">
                    {{ r.reason_internal }}
                  </td>
                </tr>
              </tbody>
            </VTable>
          </VCol>
        </VRow>
      </VCardText>
      <VCardActions class="pa-6 pt-0">
        <VSpacer />
        <VBtn
          variant="tonal"
          color="secondary"
          @click="refundDialog = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="warning"
          :loading="refundSaving"
          :disabled="!refundValid"
          @click="submitRefund"
        >
          {{ t('platformBilling.dialogs.refund.confirm') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- ═══ Dunning Transition Dialog (D4a) ═══ -->
  <VDialog
    v-model="dunningDialog"
    max-width="480"
  >
    <VCard>
      <VCardTitle class="pa-6 pb-2">
        {{ t('platformBilling.dialogs.dunning.title') }}
      </VCardTitle>
      <VCardText class="pa-6 pt-2">
        <p class="text-body-1 mb-4">
          {{ t('platformBilling.dialogs.dunning.body', { number: dunningInvoice?.number || '—' }) }}
        </p>
        <StatusChip
          :status="dunningInvoice?.status || 'open'"
          domain="invoice"
          class="me-2"
        >
          {{ statusLabel(dunningInvoice?.status) }}
        </StatusChip>
        <VIcon icon="tabler-arrow-right" />
        <StatusChip
          :status="dunningTarget(dunningInvoice)"
          domain="invoice"
          class="ms-2"
        >
          {{ statusLabel(dunningTarget(dunningInvoice)) }}
        </StatusChip>
      </VCardText>
      <VCardActions class="pa-6 pt-0">
        <VSpacer />
        <VBtn
          variant="tonal"
          color="secondary"
          @click="dunningDialog = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          :color="dunningTarget(dunningInvoice) === 'uncollectible' ? 'error' : 'warning'"
          :loading="dunningSaving"
          @click="submitDunning"
        >
          {{ t('platformBilling.dialogs.dunning.confirm') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- ═══ Credit Note Dialog (D4a) ═══ -->
  <VDialog
    v-model="creditNoteDialog"
    max-width="500"
  >
    <VCard>
      <VCardTitle class="pa-6 pb-2">
        {{ t('platformBilling.dialogs.creditNote.title') }}
      </VCardTitle>
      <VCardSubtitle class="px-6">
        {{ t('platformBilling.dialogs.creditNote.subtitle', { number: creditNoteInvoice?.number || '—' }) }}
      </VCardSubtitle>
      <VCardText class="pa-6">
        <VRow>
          <VCol cols="12">
            <AppTextField
              v-model="creditNoteAmount"
              :label="t('platformBilling.dialogs.creditNote.amountMajor', { currency: creditNoteInvoice?.currency || 'EUR' })"
              type="number"
              min="0.01"
              step="0.01"
              :hint="creditNoteInvoice ? t('platformBilling.dialogs.refund.max', { max: formatMoney(creditNoteInvoice.amount, { currency: creditNoteInvoice.currency }) }) : ''"
              persistent-hint
              :rules="[v => (Math.round(Number(v || 0) * 100) > 0 && Math.round(Number(v || 0) * 100) <= (creditNoteInvoice?.amount ?? 0)) || t('platformBilling.dialogs.creditNote.amountRange')]"
            />
          </VCol>
          <VCol cols="12">
            <AppTextarea
              v-model="creditNoteReason"
              :label="t('platformBilling.dialogs.creditNote.reason')"
              rows="3"
              counter="500"
              maxlength="500"
              :rules="[v => !!v?.trim() || t('platformBilling.dialogs.creditNote.reasonRequired')]"
            />
          </VCol>
          <VCol cols="12">
            <VSwitch
              v-model="creditNoteApplyWallet"
              :label="t('platformBilling.dialogs.creditNote.applyToWallet')"
              color="primary"
              density="compact"
            />
          </VCol>
        </VRow>
      </VCardText>
      <VCardActions class="pa-6 pt-0">
        <VSpacer />
        <VBtn
          variant="tonal"
          color="secondary"
          @click="creditNoteDialog = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :loading="creditNoteSaving"
          :disabled="!creditNoteValid"
          @click="submitCreditNote"
        >
          {{ t('platformBilling.dialogs.creditNote.confirm') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
