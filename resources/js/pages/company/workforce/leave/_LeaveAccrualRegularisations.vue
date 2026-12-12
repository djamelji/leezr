<script setup>
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { displayLocale } from '@/utils/datetime'

// ADR-965.3 — leave-accrual months missed while the leave module was off. Nothing was credited by itself and no right is
// lost : HR previews a month (the real computation, nothing written), then credits it or acknowledges it without credit
// (already handled outside Leezr), with a mandatory reason. People already regularised outside Leezr are excluded one by
// one (never a collective credit then manual fixes) ; the server recomputes at confirmation and refuses a stale preview.

const { t } = useI18n()
const { toast } = useAppToast()
const months = ref([])
const open = ref(false)
const current = ref(null)
const preview = ref(null)
const reason = ref('')
const busy = ref(false)
const excluded = ref([])

const load = async () => { months.value = (await $api('/workforce/leaves/accrual-regularisations').catch(() => ({ months: [] }))).months || [] }

onMounted(load)

const pending = computed(() => months.value.filter(m => m.status === 'pending'))
const monthLabel = p => new Date(`${p}-01T12:00:00`).toLocaleDateString(displayLocale(), { month: 'long', year: 'numeric' })
const days = v => (v / 100).toLocaleString(displayLocale(), { maximumFractionDigits: 2 })
const statusColor = s => ({ pending: 'warning', credited: 'success', acknowledged: 'secondary' }[s] || 'secondary')
const reasonOk = computed(() => reason.value.trim().length >= 5)

const people = computed(() => [...new Set((preview.value?.lines || []).filter(l => !l.already).map(l => l.employee_id))])
const toCredit = computed(() => people.value.filter(id => !excluded.value.includes(id)).length)

const loadPreview = async () => {
  preview.value = null
  excluded.value = []
  preview.value = await $api(`/workforce/leaves/accrual-regularisations/${current.value.period_key}`).catch(() => null)
}

const examine = async m => {
  current.value = m
  reason.value = ''
  open.value = true
  await loadPreview()
}

const decide = async decision => {
  if (!reasonOk.value || busy.value) return
  busy.value = true
  try {
    const r = await $api(`/workforce/leaves/accrual-regularisations/${current.value.period_key}`, {
      method: 'POST',
      body: { decision, reason: reason.value.trim(), 'plan_hash': preview.value?.plan_hash, 'excluded_employee_ids': decision === 'credit' ? excluded.value : [] },
    })

    toast(t(r.status === 'credited' ? 'leaveRegularisation.doneCredited' : 'leaveRegularisation.doneAcknowledged', { month: monthLabel(r.period_key), n: r.employees_credited }), 'success')
    open.value = false
    await load()
  }
  catch (e) {
    const data = e?.data || e?.response?._data

    toast(data?.message || t('common.error'), 'error')
    if (data?.preview_changed) await loadPreview() // nothing was credited : the new figures are shown before any new decision
  }
  finally {
    busy.value = false
  }
}
</script>

<template>
  <VCard
    v-if="months.length"
    class="mb-4"
    data-test="leave-accrual-regularisations"
  >
    <VCardItem>
      <VCardTitle>{{ t('leaveRegularisation.title') }}</VCardTitle>
    </VCardItem>
    <VCardText>
      <VAlert
        v-if="pending.length"
        type="warning"
        variant="tonal"
        density="compact"
        class="mb-3"
      >
        {{ t('leaveRegularisation.intro', { n: pending.length }) }}
      </VAlert>
      <VTable density="compact">
        <thead>
          <tr>
            <th>{{ t('leaveRegularisation.month') }}</th>
            <th>{{ t('leaveRegularisation.status') }}</th>
            <th class="text-end">
              {{ t('leaveRegularisation.action') }}
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="m in months"
            :key="m.period_key"
            :data-test="`leave-regularisation-${m.period_key}`"
          >
            <td class="text-capitalize">
              {{ monthLabel(m.period_key) }}
            </td>
            <td>
              <VChip
                :color="statusColor(m.status)"
                size="small"
                variant="tonal"
              >
                {{ t(`leaveRegularisation.statuses.${m.status}`) }}
              </VChip>
              <span
                v-if="m.reason"
                class="text-body-2 text-medium-emphasis ms-2"
              >{{ m.reason }}</span>
            </td>
            <td class="text-end">
              <VBtn
                v-if="m.status === 'pending'"
                size="small"
                variant="tonal"
                :data-test="`leave-regularisation-examine-${m.period_key}`"
                @click="examine(m)"
              >
                {{ t('leaveRegularisation.examine') }}
              </VBtn>
            </td>
          </tr>
        </tbody>
      </VTable>
    </VCardText>
  </VCard>

  <VDialog
    v-model="open"
    max-width="640"
  >
    <VCard
      v-if="current"
      data-test="leave-regularisation-dialog"
    >
      <VCardItem>
        <VCardTitle class="text-capitalize">
          {{ monthLabel(current.period_key) }}
        </VCardTitle>
        <VCardSubtitle>{{ t('leaveRegularisation.dialogSubtitle') }}</VCardSubtitle>
      </VCardItem>
      <VCardText>
        <VProgressLinear
          v-if="!preview"
          indeterminate
        />
        <template v-else>
          <VAlert
            v-if="preview.period_closed"
            type="warning"
            variant="tonal"
            density="compact"
            class="mb-3"
          >
            {{ t('leaveRegularisation.closed') }}
          </VAlert>
          <p
            v-else
            class="text-body-2 mb-2"
          >
            {{ t('leaveRegularisation.previewHint') }}
          </p>
          <p
            v-if="!preview.period_closed && preview.lines.length"
            class="text-body-2 text-medium-emphasis mb-2"
          >
            {{ t('leaveRegularisation.excludeHint') }}
          </p>
          <VTable
            v-if="preview.lines.length"
            density="compact"
            class="mb-4"
            data-test="leave-regularisation-preview"
          >
            <thead>
              <tr>
                <th>{{ t('leaveRegularisation.person') }}</th>
                <th>{{ t('leaveRegularisation.type') }}</th>
                <th class="text-end">
                  {{ t('leaveRegularisation.credit') }}
                </th>
                <th class="text-center">
                  {{ t('leaveRegularisation.exclude') }}
                </th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="l in preview.lines"
                :key="`${l.employee_id}-${l.type}`"
              >
                <td>{{ l.name }}</td>
                <td>{{ l.type }}</td>
                <td
                  class="text-end"
                  :class="l.already || excluded.includes(l.employee_id) ? 'text-disabled text-decoration-line-through' : ''"
                >
                  {{ days(l.credit) }}
                </td>
                <td class="text-center">
                  <span
                    v-if="l.already"
                    class="text-body-2 text-medium-emphasis"
                  >{{ t('leaveRegularisation.already') }}</span>
                  <VCheckbox
                    v-else
                    v-model="excluded"
                    :value="l.employee_id"
                    :aria-label="t('leaveRegularisation.excludeOne', { name: l.name })"
                    density="compact"
                    hide-details
                    class="d-inline-flex"
                    :data-test="`leave-regularisation-exclude-${l.employee_id}`"
                  />
                </td>
              </tr>
            </tbody>
          </VTable>
          <p
            v-else-if="!preview.period_closed"
            class="text-body-2 text-medium-emphasis mb-4"
          >
            {{ t('leaveRegularisation.nothingToCredit') }}
          </p>
          <AppTextarea
            v-model="reason"
            :label="t('leaveRegularisation.reason')"
            :hint="t('leaveRegularisation.reasonHint')"
            persistent-hint
            rows="2"
            auto-grow
            data-test="leave-regularisation-reason"
          />
        </template>
      </VCardText>
      <VCardText class="d-flex justify-end flex-wrap gap-3 pt-0">
        <VBtn
          variant="outlined"
          color="secondary"
          @click="open = false"
        >
          {{ t('common.close') }}
        </VBtn>
        <VBtn
          variant="tonal"
          :disabled="!preview || !reasonOk || busy"
          data-test="leave-regularisation-acknowledge"
          @click="decide('acknowledge')"
        >
          {{ t('leaveRegularisation.acknowledge') }}
        </VBtn>
        <VBtn
          color="primary"
          :disabled="!preview || preview.period_closed || !toCredit || !reasonOk || busy"
          :loading="busy"
          data-test="leave-regularisation-credit"
          @click="decide('credit')"
        >
          {{ t('leaveRegularisation.credit_action', { n: toCredit }) }}
        </VBtn>
      </VCardText>
    </VCard>
  </VDialog>
</template>
