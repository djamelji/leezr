<script setup>
// MF-2 (M-E J-09) — « Mes heures » : the person's OWN time, day by day, in « Mon espace ». A personal reading of
// existing data (GET /workforce/me/hours/history) — never the manager's timesheet page, no calculation here.
// Overtime and complementary hours are shown only when an engine has established them (approved timesheet,
// computed payroll run) ; otherwise nothing is said rather than an estimate. A day opens its canonical detail
// (WorkDayDrawer, self).
import WorkDayDrawer from '@/components/workforce/WorkDayDrawer.vue'
import { formatDate, instantHm, localIsoDate } from '@/utils/datetime'
import { formatMinutes } from '@/utils/workUnits'
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'

const { t } = useI18n()
const { can } = useCan()
const { toast } = useAppToast()
const submitting = ref(null)

const mode = ref('week') // week | month
const anchor = ref(localIsoDate())
const weekStartDay = ref(1)
const data = ref(null)
const loading = ref(false)
const failed = ref(false)
const drawer = ref(false)
const drawerDate = ref(null)

const iso = d => localIsoDate(d)
const parse = s => new Date(`${s}T00:00:00`)

const range = computed(() => {
  const d = parse(anchor.value)
  if (mode.value === 'month')
    return { from: iso(new Date(d.getFullYear(), d.getMonth(), 1)), to: iso(new Date(d.getFullYear(), d.getMonth() + 1, 0)) }
  const start = new Date(d)

  start.setDate(d.getDate() - ((d.getDay() - weekStartDay.value + 7) % 7))

  const end = new Date(start)

  end.setDate(start.getDate() + 6)

  return { from: iso(start), to: iso(end) }
})

const rangeLabel = computed(() => (mode.value === 'month'
  ? new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric' }).format(parse(range.value.from))
  : t('myHours.weekOf', { from: formatDate(range.value.from), to: formatDate(range.value.to) })))

const shift = step => {
  const d = parse(anchor.value)
  if (mode.value === 'month')
    d.setMonth(d.getMonth() + step, 1)
  else
    d.setDate(d.getDate() + 7 * step)
  anchor.value = iso(d)
}

const load = async () => {
  loading.value = true
  failed.value = false
  try { data.value = await $api(`/workforce/me/hours/history?from=${range.value.from}&to=${range.value.to}`) }
  catch { failed.value = true; data.value = null }
  finally { loading.value = false }
}

onMounted(async () => {
  try { weekStartDay.value = (await $api('/workforce/me/hours')).week_start_day ?? 1 }
  catch { /* the company week start stays Monday */ }
  load()
})
watch(range, load)

const VALIDATION = {
  none: { color: 'secondary', icon: 'tabler-circle-dashed' },
  draft: { color: 'secondary', icon: 'tabler-pencil' },
  submitted: { color: 'warning', icon: 'tabler-hourglass' },
  approved: { color: 'success', icon: 'tabler-circle-check' },
  locked: { color: 'success', icon: 'tabler-lock' },
  rejected: { color: 'error', icon: 'tabler-circle-x' },
}

const validation = s => VALIDATION[s] || VALIDATION.none

const visibleDays = computed(() => (data.value?.days || []).filter(d => d.planned_minutes || d.worked_minutes || d.clockings.length || d.absence || mode.value === 'week'))

const stats = computed(() => {
  const tt = data.value?.totals
  if (!tt) return []

  return [
    { key: 'planned', icon: 'tabler-calendar-time', label: t('myHours.planned'), value: formatMinutes(tt.planned_minutes) },
    { key: 'worked', icon: 'tabler-clock-check', label: t('myHours.worked'), value: formatMinutes(tt.worked_minutes) },
    { key: 'variance', icon: 'tabler-arrows-diff', label: t('myHours.variance'), value: signed(tt.variance_minutes), color: varianceColor(tt.variance_minutes) },
    { key: 'breaks', icon: 'tabler-coffee', label: t('myHours.breaks'), value: formatMinutes(tt.break_minutes) },
  ]
})

// MF-2 (vigilance J-09) — figures not yet validated are PROVISIONAL, and said so ; an absent result is never shown as 0
const provisionalDays = computed(() => (data.value?.days || []).filter(d => (d.worked_minutes || d.planned_minutes) && !['approved', 'locked'].includes(d.validation)).length)

const signed = m => (m > 0 ? `+${formatMinutes(m)}` : formatMinutes(m))
const varianceColor = m => (m === null || m === 0 ? undefined : (m > 0 ? 'info' : 'warning'))
const weekday = s => new Intl.DateTimeFormat(undefined, { weekday: 'short' }).format(parse(s))
const isToday = s => s === localIsoDate()

const clockingText = c => `${instantHm(c.clock_in, data.value?.timezone)} – ${c.running ? t('myHours.running') : instantHm(c.clock_out, data.value?.timezone)}`

const established = computed(() => [
  ...(data.value?.periods || []).filter(p => p.established_overtime_minutes !== null)
    .map(p => ({ key: `ts-${p.from}`, from: p.from, to: p.to, text: t('myHours.establishedTimesheet', { overtime: formatMinutes(p.established_overtime_minutes) }) })),
  ...(data.value?.payroll || []).map(p => ({
    key: `pay-${p.from}`,
    from: p.from,
    to: p.to,
    text: p.complementary_minutes !== null
      ? t('myHours.establishedPayrollC4', { overtime: formatMinutes(p.overtime_minutes), complementary: formatMinutes(p.complementary_minutes) })
      : t('myHours.establishedPayroll', { overtime: formatMinutes(p.overtime_minutes) }),
  })),
])

// The existing workflow : my own draft timesheet is sent for validation (server : ownership + timesheet_submit)
const submitPeriod = async p => {
  submitting.value = p.id
  try {
    await $api(`/workforce/timesheets/${p.id}/submit`, { method: 'POST' })
    toast(t('myHours.submitted'), 'success')
    await load()
  }
  catch (e) { toast(e?.data?.message || t('myHours.submitFailed'), 'error') }
  finally { submitting.value = null }
}

const openDay = d => {
  drawerDate.value = d.date
  drawer.value = true
}
</script>

<template>
  <div
    class="d-flex flex-column gap-4"
    data-test="my-hours"
  >
    <VCard>
      <VCardText class="d-flex flex-wrap align-center gap-3">
        <VBtnToggle
          v-model="mode"
          mandatory
          density="comfortable"
          color="primary"
          variant="outlined"
          divided
          :aria-label="t('myHours.rangeKind')"
        >
          <VBtn
            value="week"
            data-test="my-hours-week"
          >
            {{ t('myHours.week') }}
          </VBtn>
          <VBtn
            value="month"
            data-test="my-hours-month"
          >
            {{ t('myHours.month') }}
          </VBtn>
        </VBtnToggle>
        <div class="d-flex align-center gap-1">
          <IconBtn
            :aria-label="t('myHours.previous')"
            data-test="my-hours-prev"
            @click="shift(-1)"
          >
            <VIcon icon="tabler-chevron-left" />
          </IconBtn>
          <span
            class="text-body-1 font-weight-medium text-no-wrap"
            data-test="my-hours-range"
          >{{ rangeLabel }}</span>
          <IconBtn
            :aria-label="t('myHours.next')"
            data-test="my-hours-next"
            @click="shift(1)"
          >
            <VIcon icon="tabler-chevron-right" />
          </IconBtn>
        </div>
        <VBtn
          variant="text"
          size="small"
          @click="anchor = localIsoDate()"
        >
          {{ t('myHours.today') }}
        </VBtn>
      </VCardText>
    </VCard>

    <VAlert
      v-if="failed"
      type="error"
      variant="tonal"
    >
      {{ t('myHours.loadError') }}
      <template #append>
        <VBtn
          size="small"
          variant="text"
          @click="load"
        >
          {{ t('common.retry') }}
        </VBtn>
      </template>
    </VAlert>

    <VSkeletonLoader
      v-else-if="loading && !data"
      type="card, list-item-two-line@5"
    />

    <template v-else-if="data">
      <VRow>
        <VCol
          v-for="s in stats"
          :key="s.key"
          cols="6"
          md="3"
        >
          <VCard :data-test="`my-hours-stat-${s.key}`">
            <VCardText class="d-flex align-center gap-3">
              <VAvatar
                :color="s.color || 'primary'"
                variant="tonal"
                rounded
              >
                <VIcon :icon="s.icon" />
              </VAvatar>
              <div>
                <div class="text-body-2 text-medium-emphasis">
                  {{ s.label }}
                </div>
                <div class="text-h6">
                  {{ s.value }}
                </div>
              </div>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>
      <p
        v-if="provisionalDays"
        class="text-body-2 text-medium-emphasis mb-0"
        data-test="my-hours-provisional"
      >
        <VIcon
          icon="tabler-info-circle"
          size="16"
          class="me-1"
        />
        {{ t('myHours.provisional', provisionalDays) }}
      </p>

      <VCard>
        <VCardItem>
          <VCardTitle>{{ t('myHours.daysTitle') }}</VCardTitle>
          <VCardSubtitle>{{ t('myHours.daysHint') }}</VCardSubtitle>
        </VCardItem>
        <div
          v-if="!visibleDays.length"
          class="text-center text-medium-emphasis pa-8"
          data-test="my-hours-empty"
        >
          {{ t('myHours.empty') }}
        </div>
        <VList
          v-else
          lines="two"
          class="py-0"
        >
          <template
            v-for="(d, i) in visibleDays"
            :key="d.date"
          >
            <VDivider v-if="i" />
            <VListItem
              :data-test="`my-hours-day-${d.date}`"
              :active="isToday(d.date)"
              color="primary"
              @click="openDay(d)"
            >
              <template #prepend>
                <div
                  class="text-center me-4"
                  style="min-inline-size: 3rem;"
                >
                  <div class="text-caption text-medium-emphasis text-uppercase">
                    {{ weekday(d.date) }}
                  </div>
                  <div class="text-h6">
                    {{ parse(d.date).getDate() }}
                  </div>
                </div>
              </template>
              <VListItemTitle class="d-flex flex-wrap align-center gap-2">
                <span>{{ t('myHours.workedOfPlanned', { worked: formatMinutes(d.worked_minutes), planned: formatMinutes(d.planned_minutes) }) }}</span>
                <VChip
                  v-if="d.variance_minutes"
                  size="x-small"
                  label
                  :color="varianceColor(d.variance_minutes)"
                >
                  {{ signed(d.variance_minutes) }}
                </VChip>
                <VChip
                  v-if="d.absence"
                  size="x-small"
                  label
                  color="info"
                  prepend-icon="tabler-beach"
                >
                  {{ d.absence.type || t('myHours.absence') }}
                </VChip>
                <VChip
                  v-if="d.established_overtime_minutes"
                  size="x-small"
                  label
                  color="primary"
                >
                  {{ t('myHours.overtimeShort', { overtime: formatMinutes(d.established_overtime_minutes) }) }}
                </VChip>
              </VListItemTitle>
              <VListItemSubtitle>
                <template v-if="d.clockings.length">
                  {{ d.clockings.map(clockingText).join(' · ') }}
                  <template v-if="d.break_minutes">
                    · {{ t('myHours.breakOf', { breaks: formatMinutes(d.break_minutes) }) }}
                  </template>
                </template>
                <template v-else>
                  {{ d.planned_minutes ? t('myHours.noClocking') : t('myHours.nothingPlanned') }}
                </template>
              </VListItemSubtitle>
              <template #append>
                <VChip
                  size="small"
                  label
                  variant="tonal"
                  :color="validation(d.validation).color"
                  :prepend-icon="validation(d.validation).icon"
                  :data-test="`my-hours-status-${d.date}`"
                >
                  {{ t(`myHours.validation.${d.validation}`) }}
                </VChip>
              </template>
            </VListItem>
          </template>
        </VList>
      </VCard>

      <VCard v-if="data.periods.length || established.length">
        <VCardItem>
          <VCardTitle>{{ t('myHours.periodsTitle') }}</VCardTitle>
          <VCardSubtitle>{{ t('myHours.periodsHint') }}</VCardSubtitle>
        </VCardItem>
        <VList class="py-0">
          <VListItem
            v-for="p in data.periods"
            :key="`p-${p.from}`"
            :data-test="`my-hours-period-${p.from}`"
          >
            <VListItemTitle>
              {{ t('myHours.periodRange', { from: formatDate(p.from), to: formatDate(p.to) }) }}
              · {{ t('myHours.periodWorked', { worked: formatMinutes(p.worked_minutes) }) }}
            </VListItemTitle>
            <VListItemSubtitle v-if="p.rejection_reason">
              {{ t('myHours.rejectedBecause', { reason: p.rejection_reason }) }}
            </VListItemSubtitle>
            <template #append>
              <div class="d-flex align-center gap-2">
                <VBtn
                  v-if="p.submittable && can('workforce.timesheet_submit')"
                  size="small"
                  variant="tonal"
                  color="primary"
                  prepend-icon="tabler-send"
                  :loading="submitting === p.id"
                  :data-test="`my-hours-submit-${p.from}`"
                  @click="submitPeriod(p)"
                >
                  {{ t('myHours.submit') }}
                </VBtn>
                <span
                  v-if="p.status === 'draft' && !p.submittable"
                  class="text-caption text-medium-emphasis"
                  :data-test="`my-hours-not-ready-${p.from}`"
                >{{ t('myHours.notReady') }}</span>
                <VChip
                  size="small"
                  label
                  variant="tonal"
                  :color="validation(p.status).color"
                  :prepend-icon="validation(p.status).icon"
                >
                  {{ t(`myHours.validation.${p.status}`) }}
                </VChip>
              </div>
            </template>
          </VListItem>
          <VListItem
            v-for="e in established"
            :key="e.key"
            prepend-icon="tabler-certificate"
          >
            <VListItemTitle>{{ e.text }}</VListItemTitle>
            <VListItemSubtitle>{{ t('myHours.periodRange', { from: formatDate(e.from), to: formatDate(e.to) }) }}</VListItemSubtitle>
          </VListItem>
          <!-- nothing established yet : said as such, never « 0 h » -->
          <VListItem
            v-if="!established.length"
            prepend-icon="tabler-hourglass"
            data-test="my-hours-not-established"
          >
            <VListItemTitle class="text-wrap">
              {{ t('myHours.notEstablished') }}
            </VListItemTitle>
          </VListItem>
        </VList>
      </VCard>
    </template>

    <WorkDayDrawer
      v-model="drawer"
      :date="drawerDate"
      self
    />
  </div>
</template>
