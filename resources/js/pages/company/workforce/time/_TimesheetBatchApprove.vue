<script setup>
// ADR-912 (U4) — « Valider les feuilles prêtes » : 1) the server checks every submitted sheet of the perimeter with
// the SAME rules as a single approval and answers what is ready and what is not (with the reason) — nothing approved ;
// 2) one confirmation approves the ready ones (sheet by sheet, each its own transaction and audit). A sheet with an
// error anomaly, a presence day to qualify or stale hours is never approved here : it stays, with its reason and a
// link to open it. Refusals are returned per sheet ; a sheet outside the perimeter reveals nothing.
import AppAdaptiveDialog from '@/core/components/AppAdaptiveDialog.vue'
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import { $api } from '@/utils/api'
import { displayLocale } from '@/utils/datetime'

const props = defineProps({
  periodStart: { type: String, default: null },
  periodEnd: { type: String, default: null },
})
const emit = defineEmits(['done'])

const { t, locale } = useI18n()
const { toast } = useAppToast()
const { can } = useCan()
const router = useRouter()

const canApprove = computed(() => can('workforce.timesheet_approve') || can('workforce.timesheet_approve_team'))
const open = ref(false)
const loading = ref(false)
const running = ref(false)
const preview = ref(null) // { ready: [], refused: [] }
const result = ref(null) // { approved: [], refused: [] }

const scope = () => ({ period_start: props.periodStart || undefined, period_end: props.periodEnd || undefined })
const fmt = d => (d ? new Date(`${d}T12:00:00`).toLocaleDateString(displayLocale(locale.value), { day: 'numeric', month: 'short' }) : '')
const reason = r => (r.code && t(`timesheets.batch.reasons.${r.code}`) !== `timesheets.batch.reasons.${r.code}` ? t(`timesheets.batch.reasons.${r.code}`) : r.message)

async function start() {
  open.value = true
  result.value = null
  preview.value = null
  loading.value = true
  try { preview.value = await $api('/workforce/timesheets/approve-batch', { method: 'POST', body: { ...scope(), dry_run: true } }) }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error'); open.value = false }
  finally { loading.value = false }
}

async function confirm() {
  running.value = true
  try {
    result.value = await $api('/workforce/timesheets/approve-batch', { method: 'POST', body: { ids: preview.value.ready.map(r => r.id) } })
    toast(t('timesheets.batch.done', { n: result.value.approved.length }, result.value.approved.length), 'success')
    emit('done')
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { running.value = false }
}

const leftovers = computed(() => (result.value ? result.value.refused : preview.value?.refused) || [])
const openSheet = id => { open.value = false; router.push({ name: 'company-workforce-time-id', params: { id } }) }
</script>

<template>
  <VBtn
    v-if="canApprove"
    color="primary"
    variant="tonal"
    prepend-icon="tabler-checks"
    data-test="ts-batch-open"
    @click="start"
  >
    {{ t('timesheets.batch.open') }}
  </VBtn>

  <AppAdaptiveDialog
    v-model="open"
    :title="t('timesheets.batch.title')"
    :max-width="560"
  >
    <VSkeletonLoader
      v-if="loading"
      type="list-item-two-line@3"
    />
    <template v-else-if="preview">
      <VAlert
        v-if="result"
        type="success"
        variant="tonal"
        class="mb-4"
        data-test="ts-batch-result"
      >
        {{ t('timesheets.batch.done', { n: result.approved.length }, result.approved.length) }}
      </VAlert>
      <p
        v-else
        class="text-body-1 mb-4"
        data-test="ts-batch-summary"
      >
        {{ preview.ready.length ? t('timesheets.batch.ready', { n: preview.ready.length }, preview.ready.length) : t('timesheets.batch.noneReady') }}
      </p>

      <template v-if="leftovers.length">
        <div class="text-subtitle-2 mb-1">
          {{ t('timesheets.batch.left', { n: leftovers.length }, leftovers.length) }}
        </div>
        <VList
          density="compact"
          data-test="ts-batch-refused"
        >
          <VListItem
            v-for="r in leftovers"
            :key="r.id"
            :data-test="`ts-batch-refused-${r.id}`"
          >
            <VListItemTitle>
              {{ r.employee?.name || t('timesheets.batch.hidden') }}<template v-if="r.period_start">
                · {{ fmt(r.period_start) }} – {{ fmt(r.period_end) }}
              </template>
            </VListItemTitle>
            <VListItemSubtitle class="text-wrap">
              {{ reason(r) }}
            </VListItemSubtitle>
            <template
              v-if="r.employee"
              #append
            >
              <VBtn
                size="small"
                variant="text"
                @click="openSheet(r.id)"
              >
                {{ t('requests.actions.open') }}
              </VBtn>
            </template>
          </VListItem>
        </VList>
      </template>
    </template>

    <template #actions="{ close }">
      <VSpacer />
      <VBtn
        variant="text"
        @click="close"
      >
        {{ result ? t('common.close') : t('common.cancel') }}
      </VBtn>
      <VBtn
        v-if="!result && preview?.ready?.length"
        color="primary"
        :loading="running"
        data-test="ts-batch-confirm"
        @click="confirm"
      >
        {{ t('timesheets.batch.confirm', { n: preview.ready.length }, preview.ready.length) }}
      </VBtn>
    </template>
  </AppAdaptiveDialog>
</template>
