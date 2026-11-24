<script setup>
// ADR-873 — Mon espace : annonces de l'entreprise (accusé technique de lecture si demandé — jamais « certifié ») et
// mes notes de frais (déclarer, suivre, annuler tant que non traitée). Données réelles, actualisées en direct.
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import AppDrawer from '@/components/app/AppDrawer.vue'
import { live } from '@/core/live/liveClient'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { displayLocale, localIsoDate } from '@/utils/datetime'

const { t, locale } = useI18n()
const { toast } = useAppToast()
const news = ref([])
const expenses = ref([])
const fmt = d => (d ? new Date(d).toLocaleDateString(displayLocale(locale.value), { day: 'numeric', month: 'short' }) : '')
const money = (a, c) => new Intl.NumberFormat(displayLocale(locale.value), { style: 'currency', currency: c || 'EUR' }).format(a)
const errorsOf = e => { const b = e?.data || e?.response?._data || {}; return Object.values(b.errors || {})[0]?.[0] || b.message || t('common.error') }

async function load() {
  const [n, x] = await Promise.all([$api('/workforce/me/announcements').catch(() => ({ announcements: [] })), $api('/workforce/me/expenses').catch(() => ({ expenses: [] }))])
  news.value = n.announcements || []
  expenses.value = x.expenses || []
}
onMounted(load)
const offs = ['announcement.', 'expense.'].map(p => live.on(p, () => load()))
onBeforeUnmount(() => offs.forEach(o => o()))

async function ack(a) {
  await $api(`/workforce/me/announcements/${a.id}/ack`, { method: 'POST' })
  await load()
}

const drawer = ref(false)
const form = ref({})
const open = () => { form.value = { spent_on: localIsoDate(), category: 'meal', amount: null, description: '' }; drawer.value = true }
async function submit() {
  try { await $api('/workforce/me/expenses', { method: 'POST', body: form.value }); drawer.value = false; toast(t('expenses.sent'), 'success'); await load() }
  catch (e) { toast(errorsOf(e), 'error') }
}
async function cancel(x) {
  try { await $api(`/workforce/me/expenses/${x.id}/cancel`, { method: 'POST', body: { expected_version: x.version } }); await load() }
  catch (e) { toast(errorsOf(e), 'error') }
}
// ADR-898 — receipt : analysed by the antivirus engine before being kept ; unavailable (and said so) without an engine
const receiptsAvailable = computed(() => expenses.value.some(x => x.receipts_available))
const uploading = ref(null)
const fileInputs = ref({})
async function attach(x, file) {
  if (!file) return
  uploading.value = x.id
  const body = new FormData(); body.append('file', file)
  try { await $api(`/workforce/me/expenses/${x.id}/receipt`, { method: 'POST', body }); toast(t('expenses.receiptDone'), 'success'); await load() }
  catch (e) { toast(e?.data?.message || Object.values(e?.data?.errors || {})[0]?.[0] || t('common.error'), 'error') }
  finally { uploading.value = null }
}
async function openReceipt(x) {
  const res = await $api.raw(`/workforce/me/expenses/${x.id}/receipt`, { responseType: 'blob' })
  window.open(URL.createObjectURL(res._data), '_blank', 'noopener')
}
const tone = s => ({ submitted: 'warning', approved: 'success', rejected: 'error', cancelled: 'secondary' })[s] || 'secondary'
</script>

<template>
  <div>
    <VCard
      v-if="news.length"
      variant="outlined"
      class="me-block mb-4"
      data-test="my-news"
    >
      <VCardItem>
        <VCardTitle>{{ t('communications.myTitle') }}</VCardTitle>
      </VCardItem>
      <VCardText class="d-flex flex-column gap-3">
        <div
          v-for="a in news"
          :key="a.id"
          :data-test="`my-news-${a.id}`"
        >
          <div class="d-flex align-center gap-2">
            <strong>{{ a.title }}</strong>
            <span class="text-caption text-medium-emphasis">{{ fmt(a.published_at) }}</span>
          </div>
          <div
            class="text-body-2"
            style="white-space: pre-line;"
          >
            {{ a.body }}
          </div>
          <div
            v-if="a.ack_required"
            class="mt-1"
          >
            <span
              v-if="a.read_at"
              class="text-caption text-success"
            >{{ t('communications.ackDone', { date: fmt(a.read_at) }) }}</span>
            <VBtn
              v-else
              size="small"
              variant="tonal"
              :data-test="`my-news-ack-${a.id}`"
              @click="ack(a)"
            >
              {{ t('communications.ack') }}
            </VBtn>
          </div>
        </div>
      </VCardText>
    </VCard>

    <VCard
      id="my-expenses"
      variant="outlined"
      class="me-block mb-4"
      data-test="my-expenses"
    >
      <VAlert
        v-if="expenses.length && !receiptsAvailable"
        type="info"
        variant="tonal"
        density="compact"
        class="ma-3 mb-0"
        data-test="my-expense-receipts-unavailable"
      >
        {{ t('expenses.receiptsUnavailable') }}
      </VAlert>
      <div class="d-flex flex-wrap align-center justify-space-between gap-2 px-5 pt-4 pb-2">
        <h6 class="text-h6">
          {{ t('expenses.myTitle') }}
        </h6>
        <VBtn
          size="small"
          prepend-icon="tabler-plus"
          data-test="my-expense-new"
          @click="open"
        >
          {{ t('expenses.new') }}
        </VBtn>
      </div>
      <VList density="compact">
        <VListItem
          v-if="!expenses.length"
          :title="t('expenses.none')"
        />
        <VListItem
          v-for="x in expenses"
          :key="x.id"
          :title="`${money(x.amount, x.currency)} · ${t(`expenses.categories.${x.category}`)}`"
          :subtitle="`${fmt(x.spent_on)} · ${x.description}`"
          lines="two"
          :data-test="`my-expense-${x.id}`"
        >
          <div class="d-flex align-center flex-wrap gap-2 mt-1 text-body-2">
            <template v-if="x.receipt?.status === 'clean'">
              <VBtn
                size="x-small"
                variant="text"
                prepend-icon="tabler-paperclip"
                :data-test="`my-expense-receipt-open-${x.id}`"
                @click="openReceipt(x)"
              >
                {{ x.receipt.name || t('expenses.receipt') }}
              </VBtn>
            </template>
            <template v-else-if="x.status === 'submitted' && x.receipts_available">
              <VBtn
                size="x-small"
                variant="tonal"
                prepend-icon="tabler-upload"
                :loading="uploading === x.id"
                :data-test="`my-expense-receipt-add-${x.id}`"
                @click="fileInputs[x.id]?.click()"
              >
                {{ t('expenses.addReceipt') }}
              </VBtn>
              <input
                :ref="el => { if (el) fileInputs[x.id] = el }"
                type="file"
                hidden
                accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"
                :data-test="`my-expense-receipt-input-${x.id}`"
                @change="attach(x, $event.target.files?.[0]); $event.target.value = ''"
              >
              <span
                v-if="x.receipt?.status === 'refused' || x.receipt?.status === 'scan_failed'"
                class="text-error"
              >{{ t(`expenses.receiptState.${x.receipt.status}`) }}</span>
            </template>
          </div>
          <template #append>
            <AppStatusChip
              :tone="tone(x.status)"
              :label="t(`expenses.status.${x.status}`)"
            />
            <VBtn
              v-if="x.status === 'submitted'"
              size="x-small"
              variant="text"
              @click="cancel(x)"
            >
              {{ t('common.cancel') }}
            </VBtn>
          </template>
        </VListItem>
      </VList>
    </VCard>

    <AppDrawer
      v-model="drawer"
      :title="t('expenses.new')"
    >
      <div class="d-flex flex-column gap-4">
        <AppTextField
          v-model="form.spent_on"
          type="date"
          :label="t('expenses.date')"
        />
        <AppSelect
          v-model="form.category"
          :items="['meal', 'transport', 'lodging', 'mileage', 'supplies', 'other'].map(c => ({ value: c, title: t(`expenses.categories.${c}`) }))"
          :label="t('expenses.category')"
        />
        <AppTextField
          v-model="form.amount"
          type="number"
          step="0.01"
          :label="t('expenses.amount')"
          data-test="my-expense-amount"
        />
        <AppTextField
          v-model="form.description"
          :label="t('expenses.description')"
          data-test="my-expense-description"
        />
        <p class="text-caption text-medium-emphasis mb-0">
          {{ t('expenses.noReceipt') }}
        </p>
        <VBtn
          color="primary"
          :disabled="!form.amount || !form.description"
          data-test="my-expense-send"
          @click="submit"
        >
          {{ t('expenses.send') }}
        </VBtn>
      </div>
    </AppDrawer>
  </div>
</template>
