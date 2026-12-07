<script setup>
// ADR-943 (ADR-937 P3) — « Documents de sortie » : work certificate, settlement receipt, France Travail certificate.
// Each document : its state (to prepare · missing information · ready to check · validated · handed over), what is missing,
// preview, authorised corrections (reasoned), generation by the existing document engine, download of every version,
// validation, hand-over record. A pay-carrying document shows only its state without the compensation permission.
// Sub-component — no definePage.
import { $api } from '@/utils/api'
import { displayLocale } from '@/utils/datetime'
import { downloadBlob, fetchPdfBlob } from '@/utils/pdf'
import { useAppToast } from '@/composables/useAppToast'

const props = defineProps({ employeeId: { type: Number, required: true } })
const emit = defineEmits(['changed'])
const { t, te } = useI18n()
const { toast } = useAppToast()

const data = ref(null)
const can = ref({})
const loading = ref(false)
const busy = ref('')
const preview = ref({ open: false, html: '', kind: '' })
const correction = ref({ open: false, kind: '', field: '', value: '', reason: '' })
const handover = ref({ open: false, kind: '', date: new Date().toISOString().slice(0, 10), method: 'hand', note: '' })
const official = ref({ open: false, file: null })
const manual = ref({ open: false, kind: '', checked: false }) // ADR-944 : no validated legal rule → explicit manual verification
const payment = ref({ open: false, reference: '', debitedOn: new Date().toISOString().slice(0, 10) })
const PAYMENT_COLOR = { not_exported: 'default', exported: 'secondary', declared: 'warning', confirmed: 'success' }

const STATE_COLOR = { to_prepare: 'default', missing_info: 'error', ready_to_check: 'warning', validated: 'info', handed_over: 'success' }
const label = (group, k) => (te(`exitDocuments.${group}.${k}`) ? t(`exitDocuments.${group}.${k}`) : k)
const missingLabel = m => (m.startsWith('rule:') ? t('exitDocuments.missing.rule') : label('missing', m))
const fmt = d => (d ? new Date(d.length === 10 ? `${d}T00:00:00` : d).toLocaleDateString(displayLocale()) : '')
const base = computed(() => `/workforce/employees/${props.employeeId}/exit-documents`)
const docs = computed(() => data.value?.documents || [])
const latest = d => d.versions?.[0] || null

async function load() {
  loading.value = true
  try {
    const r = await $api(base.value)

    data.value = r.documents
    can.value = r.can || {}
  }
  finally { loading.value = false }
}
async function act(name, fn) {
  busy.value = name
  try {
    const r = await fn()

    data.value = r.documents
    can.value = r.can || can.value
    toast(t(`exitDocuments.done.${name.split(':')[0]}`), 'success')
    emit('changed')

    return r
  }
  catch (e) { toast(Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = '' }
}
const generate = k => act(`generate:${k}`, () => $api(`${base.value}/${k}/generate`, { method: 'POST' }))
const postValidate = (k, confirmed) => act(`validate:${k}`, () => $api(`${base.value}/${k}/validate`, { method: 'POST', body: confirmed ? { manual_check_confirmed: true } : {} }))

const validate = k => {
  if (docs.value.find(d => d.kind === k)?.legal?.manual_check) { manual.value = { open: true, kind: k, checked: false } 

    return }
  postValidate(k, false)
}

async function confirmManual() {
  if (await postValidate(manual.value.kind, true)) manual.value.open = false
}
async function submitPayment() {
  const p = payment.value
  if (await act('payment', () => $api(`${base.value}/settlement_receipt/payment-confirmation`, { method: 'POST', body: { reference: p.reference, debited_on: p.debitedOn } }))) p.open = false
}
async function openPreview(k) {
  busy.value = `preview:${k}`
  try {
    const r = await $api(`${base.value}/${k}/preview`)

    preview.value = { open: true, html: r.html, kind: k }
  }
  catch (e) { toast(Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = '' }
}
async function download(k, v) {
  try { downloadBlob(await fetchPdfBlob(`${base.value}/${k}/versions/${v.generated_document_id}/download`), `${label('kind', k)} v${v.version}.pdf`) }
  catch (e) { toast(e?.message || t('common.error'), 'error') }
}

const openCorrection = (k, field) => {
  const cur = docs.value.find(d => d.kind === k)?.corrections?.[field]?.value

  correction.value = { open: true, kind: k, field, value: field === 'net_paid' && cur != null ? String(cur / 100) : (cur ?? ''), reason: '' }
}

async function submitCorrection() {
  const c = correction.value
  const value = c.field === 'net_paid' ? Math.round(parseFloat(String(c.value).replace(',', '.')) * 100) : c.value
  if (await act('correct', () => $api(`${base.value}/${c.kind}/corrections`, { method: 'POST', body: { field: c.field, value, reason: c.reason } }))) c.open = false
}
async function submitHandover() {
  const h = handover.value
  if (await act('handover', () => $api(`${base.value}/${h.kind}/hand-over`, { method: 'POST', body: { date: h.date, method: h.method, note: h.note || undefined } }))) h.open = false
}
async function submitOfficial() {
  const f = Array.isArray(official.value.file) ? official.value.file[0] : official.value.file
  if (!f) return
  const body = new FormData()

  body.append('file', f)
  if (await act('official', () => $api(`${base.value}/unemployment_certificate/official`, { method: 'POST', body }))) official.value = { open: false, file: null }
}
const canValidate = d => d.state === 'ready_to_check' && !d.requires?.length && (!['settlement_receipt', 'unemployment_certificate'].includes(d.kind) || can.value.validate_pay_documents)

onMounted(load)
watch(() => props.employeeId, load)
defineExpose({ reload: load })
</script>

<template>
  <div data-test="exit-documents">
    <VAlert
      type="info"
      variant="tonal"
      density="compact"
      class="mb-3"
    >
      {{ t('exitDocuments.intro') }}
    </VAlert>
    <VProgressLinear
      v-if="loading"
      indeterminate
      class="mb-2"
    />
    <VCard
      v-for="d in docs"
      :key="d.kind"
      variant="outlined"
      class="mb-3"
      :data-test="`exit-doc-${d.kind}`"
    >
      <VCardItem class="pb-1">
        <div class="d-flex align-start gap-2">
          <div class="flex-grow-1 text-wrap">
            <div class="text-body-1 font-weight-medium">
              {{ label('kind', d.kind) }}
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ label('kindHint', d.kind) }}
            </div>
          </div>
          <VChip
            class="flex-shrink-0"
            size="small"
            :color="STATE_COLOR[d.state]"
            variant="tonal"
            :data-test="`exit-doc-state-${d.kind}`"
          >
            {{ label('state', d.state) }}
          </VChip>
        </div>
      </VCardItem>
      <VCardText class="pt-1 pb-2 text-body-2">
        <div
          v-if="d.restricted"
          class="text-medium-emphasis"
          data-test="exit-doc-restricted"
        >
          {{ t('exitDocuments.restricted') }}
        </div>
        <ul
          v-if="d.missing?.length"
          class="text-error ps-4 mb-1"
          :data-test="`exit-doc-missing-${d.kind}`"
        >
          <li
            v-for="m in d.missing"
            :key="m"
          >
            {{ missingLabel(m) }}
          </li>
        </ul>
        <div
          v-if="d.requires?.includes('official_document')"
          class="text-warning"
        >
          {{ t('exitDocuments.requiresOfficial') }}
        </div>
        <div
          v-if="d.outdated"
          class="text-warning"
        >
          {{ t('exitDocuments.outdated') }}
        </div>
        <div v-if="d.official">
          {{ t('exitDocuments.officialLine', { name: d.official.file_name, date: fmt(d.official.at) }) }}
        </div>
        <div
          v-if="d.handover"
          :data-test="`exit-doc-handover-${d.kind}`"
        >
          {{ d.state === 'handed_over' ? t('exitDocuments.handedLine', { date: fmt(d.handover.date), method: label('method', d.handover.method) }) : t('exitDocuments.previousHanded', { n: d.handover.version, date: fmt(d.handover.date) }) }}<span v-if="d.handover.note && d.state === 'handed_over'"> — {{ d.handover.note }}</span>
        </div>
        <div
          v-if="d.kind === 'unemployment_certificate'"
          class="text-caption text-medium-emphasis"
        >
          {{ t('exitDocuments.noTransmission') }}
        </div>
        <VAlert
          v-if="d.legal?.manual_check"
          type="warning"
          variant="tonal"
          density="compact"
          class="my-2 text-body-2"
          :data-test="`exit-doc-manual-check-${d.kind}`"
        >
          {{ t('exitDocuments.manualCheck') }}
        </VAlert>
        <div
          v-if="d.payment"
          class="d-flex flex-wrap align-center gap-2 my-1"
          data-test="exit-doc-payment"
        >
          <VChip
            size="small"
            label
            :color="PAYMENT_COLOR[d.payment.status]"
            data-test="exit-doc-payment-status"
          >
            {{ label('payment', d.payment.status) }}
          </VChip>
          <span class="text-caption text-medium-emphasis text-wrap">
            {{ d.payment.status === 'confirmed'
              ? t('exitDocuments.paymentConfirmedLine', { reference: d.payment.confirmation.reference, date: fmt(d.payment.confirmation.debited_on) })
              : t(`exitDocuments.paymentHint.${d.payment.status}`, { date: fmt(d.payment.declared_date) }) }}
          </span>
        </div>
        <div class="text-caption text-medium-emphasis">
          {{ (d.legal?.reference || '').replace(/\s*\(LEGIARTI[^)]*\)/g, '') }}
          <VChip
            v-if="d.legal?.demo"
            size="x-small"
            color="warning"
            variant="tonal"
            data-test="exit-doc-demo-rule"
          >
            {{ t('exitSettlement.demo') }}
          </VChip>
        </div>
        <div
          v-if="d.versions?.length && !d.restricted"
          class="mt-1"
        >
          <span
            v-for="v in d.versions"
            :key="v.generated_document_id"
            class="me-3 text-no-wrap"
          >
            <a
              href="#"
              :data-test="`exit-doc-download-${d.kind}-${v.version}`"
              @click.prevent="download(d.kind, v)"
            >{{ t('exitDocuments.version', { n: v.version, date: fmt(v.at) }) }}</a>
            <span class="text-caption text-medium-emphasis"> {{ v.released ? t('exitDocuments.released') : t('exitDocuments.draft') }}</span>
          </span>
        </div>
      </VCardText>
      <VCardActions
        v-if="!d.restricted"
        class="flex-wrap gap-1 pt-0"
      >
        <VBtn
          v-if="!d.missing?.length"
          size="small"
          variant="text"
          :loading="busy === `preview:${d.kind}`"
          :data-test="`exit-doc-preview-${d.kind}`"
          @click="openPreview(d.kind)"
        >
          {{ t('exitDocuments.preview') }}
        </VBtn>
        <VMenu>
          <template #activator="{ props: p }">
            <VBtn
              v-bind="p"
              size="small"
              variant="text"
              :data-test="`exit-doc-correct-${d.kind}`"
            >
              {{ t('exitDocuments.correct') }}
            </VBtn>
          </template>
          <VList density="compact">
            <VListItem
              v-for="f in d.allowed_corrections"
              :key="f"
              :data-test="`exit-doc-field-${d.kind}-${f}`"
              @click="openCorrection(d.kind, f)"
            >
              <VListItemTitle>{{ label('field', f) }}</VListItemTitle>
            </VListItem>
          </VList>
        </VMenu>
        <VBtn
          v-if="d.kind === 'unemployment_certificate'"
          size="small"
          variant="text"
          data-test="exit-doc-official"
          @click="official = { open: true, file: null }"
        >
          {{ t('exitDocuments.attachOfficial') }}
        </VBtn>
        <VBtn
          v-if="d.payment && ['declared', 'confirmed'].includes(d.payment.status) && can.validate_pay_documents"
          size="small"
          variant="text"
          data-test="exit-doc-payment-confirm"
          @click="payment = { open: true, reference: d.payment.confirmation?.reference || '', debitedOn: d.payment.confirmation?.debited_on || new Date().toISOString().slice(0, 10) }"
        >
          {{ t('exitDocuments.confirmPayment') }}
        </VBtn>
        <VSpacer />
        <VBtn
          v-if="d.state === 'to_prepare'"
          size="small"
          color="primary"
          variant="tonal"
          :loading="busy === `generate:${d.kind}`"
          :data-test="`exit-doc-generate-${d.kind}`"
          @click="generate(d.kind)"
        >
          {{ t('exitDocuments.generate') }}
        </VBtn>
        <VBtn
          v-if="canValidate(d)"
          size="small"
          color="success"
          variant="tonal"
          :loading="busy === `validate:${d.kind}`"
          :data-test="`exit-doc-validate-${d.kind}`"
          @click="validate(d.kind)"
        >
          {{ t('exitDocuments.validate') }}
        </VBtn>
        <VBtn
          v-if="d.state === 'validated'"
          size="small"
          color="success"
          variant="tonal"
          :data-test="`exit-doc-handover-btn-${d.kind}`"
          @click="handover = { open: true, kind: d.kind, date: new Date().toISOString().slice(0, 10), method: 'hand', note: '' }"
        >
          {{ t('exitDocuments.handOver') }}
        </VBtn>
      </VCardActions>
    </VCard>
    <p class="text-caption text-medium-emphasis">
      {{ t('exitDocuments.others') }}
    </p>

    <!-- preview : the exact HTML the engine renders, sandboxed (no script) -->
    <VDialog
      v-model="preview.open"
      max-width="860"
    >
      <VCard :title="label('kind', preview.kind)">
        <VCardText>
          <iframe
            :srcdoc="preview.html"
            sandbox=""
            :title="label('kind', preview.kind)"
            class="w-100 border rounded"
            style="block-size: 65vh;"
            data-test="exit-doc-preview-frame"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn @click="preview.open = false">
            {{ t('common.close') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- authorised correction : value + reason, kept with its history -->
    <VDialog
      v-model="correction.open"
      max-width="460"
    >
      <VCard :title="label('field', correction.field)">
        <VCardText>
          <p class="text-body-2 text-medium-emphasis">
            {{ label('fieldHint', correction.field) }}
          </p>
          <AppTextField
            v-if="correction.field === 'payment_date'"
            v-model="correction.value"
            type="date"
            :label="label('field', correction.field)"
            data-test="exit-doc-correction-value"
          />
          <AppTextField
            v-else-if="correction.field === 'net_paid'"
            v-model="correction.value"
            type="number"
            :label="t('exitSettlement.amountEuros')"
            data-test="exit-doc-correction-value"
          />
          <AppTextarea
            v-else
            v-model="correction.value"
            rows="2"
            :label="label('field', correction.field)"
            data-test="exit-doc-correction-value"
          />
          <AppTextarea
            v-model="correction.reason"
            class="mt-3"
            rows="2"
            :label="t('exitSettlement.inputReason') + ' *'"
            data-test="exit-doc-correction-reason"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="correction.open = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :disabled="correction.reason.trim().length < 5 || correction.value === ''"
            :loading="busy === 'correct'"
            data-test="exit-doc-correction-save"
            @click="submitCorrection"
          >
            {{ t('common.save') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <VDialog
      v-model="manual.open"
      max-width="460"
    >
      <VCard :title="t('exitDocuments.manualCheckTitle')">
        <VCardText>
          <p class="text-body-2">
            {{ t('exitDocuments.manualCheck') }}
          </p>
          <VCheckbox
            v-model="manual.checked"
            :label="t('exitDocuments.manualCheckConfirm')"
            data-test="exit-doc-manual-confirm"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="manual.open = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="success"
            :disabled="!manual.checked"
            :loading="busy === `validate:${manual.kind}`"
            data-test="exit-doc-manual-validate"
            @click="confirmManual"
          >
            {{ t('exitDocuments.validate') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- ADR-944 : payment confirmed by a bank reconciliation the employer records (Leezr holds no bank proof) -->
    <VDialog
      v-model="payment.open"
      max-width="460"
    >
      <VCard :title="t('exitDocuments.confirmPayment')">
        <VCardText>
          <p class="text-body-2 text-medium-emphasis">
            {{ t('exitDocuments.confirmPaymentHint') }}
          </p>
          <AppTextField
            v-model="payment.reference"
            :label="t('exitDocuments.paymentReference') + ' *'"
            data-test="exit-doc-payment-reference"
          />
          <AppTextField
            v-model="payment.debitedOn"
            class="mt-3"
            type="date"
            :label="t('exitDocuments.paymentDebitedOn')"
            data-test="exit-doc-payment-date"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="payment.open = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :disabled="payment.reference.trim().length < 3 || !payment.debitedOn"
            :loading="busy === 'payment'"
            data-test="exit-doc-payment-save"
            @click="submitPayment"
          >
            {{ t('common.save') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- hand-over : date + method ; the person's signature is never required -->
    <VDialog
      v-model="handover.open"
      max-width="440"
    >
      <VCard :title="t('exitDocuments.handOver')">
        <VCardText>
          <AppTextField
            v-model="handover.date"
            type="date"
            :label="t('exitDocuments.handoverDate')"
            data-test="exit-doc-handover-date"
          />
          <AppSelect
            v-model="handover.method"
            class="mt-3"
            :items="['hand', 'post', 'email', 'portal'].map(m => ({ value: m, title: label('method', m) }))"
            :label="t('exitDocuments.handoverMethod')"
            data-test="exit-doc-handover-method"
          />
          <AppTextField
            v-model="handover.note"
            class="mt-3"
            :label="t('exitDocuments.handoverNote')"
          />
          <p class="text-caption text-medium-emphasis mt-2">
            {{ t('exitDocuments.noSignature') }}
          </p>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="handover.open = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="success"
            :disabled="!handover.date"
            :loading="busy === 'handover'"
            data-test="exit-doc-handover-save"
            @click="submitHandover"
          >
            {{ t('common.save') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- France Travail : the official certificate made in the DSN / the employer space -->
    <VDialog
      v-model="official.open"
      max-width="460"
    >
      <VCard :title="t('exitDocuments.attachOfficial')">
        <VCardText>
          <p class="text-body-2 text-medium-emphasis">
            {{ t('exitDocuments.officialHint') }}
          </p>
          <VFileInput
            v-model="official.file"
            accept="application/pdf"
            :label="t('exitDocuments.officialFile')"
            data-test="exit-doc-official-file"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="official.open = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :disabled="!official.file"
            :loading="busy === 'official'"
            data-test="exit-doc-official-save"
            @click="submitOfficial"
          >
            {{ t('common.save') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>
