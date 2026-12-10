<script setup>
// ADR-873 → ADR-962.30 (C-039) — « Annonces » : two named views of the same screen — Annonces (publish to everyone, a
// department or a position ; read confirmations, never presented as certified) and Indicateurs RH (real figures, CSV,
// for people who see the whole company). Plain words : the qualified e-registered-mail notice (eIDAS) is gone — nothing
// here claims a legal value. Same functions, rights and history.
definePage({ meta: { surface: 'hr', module: 'workforce', permission: 'workforce.view', anyPermission: ['workforce.announcements_manage', 'workforce.view_all'] } }) // ADR-914 A (FA-06)
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppDrawer from '@/components/app/AppDrawer.vue'
import EmptyState from '@/core/components/EmptyState.vue'
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import { $api } from '@/utils/api'
import { displayLocale } from '@/utils/datetime'

const { t, locale } = useI18n()
const { toast } = useAppToast()
const { can } = useCan()
const tab = ref('announcements')
const list = ref([])
const report = ref(null)
const reportError = ref('')

// ADR-898 — period of the reporting (3 to 24 months, server-bounded) ; the CSV follows the same period
const months = ref(12)
const monthOptions = [3, 6, 12, 24].map(n => ({ value: n, title: t('reporting.months', { n }) }))
// ADR-910 R2 (GA-32) — the collective indicators are for people who see the whole company (server rule
// WorkforceAccess::hasViewAll('employee') = view AND (manage OR view_all)) : no tab, no call, no error toast otherwise
const { can: canDo, isOwner } = useCan()
const canReport = computed(() => isOwner.value || (canDo('workforce.view') && (canDo('workforce.manage') || canDo('workforce.view_all'))))
async function loadReport() {
  if (!canReport.value) return
  try { report.value = await $api('/workforce/reporting', { query: { months: months.value } }); reportError.value = '' }
  catch (e) { report.value = null; reportError.value = e?.data?.message || t('common.error') }
}
watch(months, loadReport)
// ADR-898 — audience : everyone, one department or one position of the company
const departments = ref([])
const jobRoles = ref([])
const audienceTargets = computed(() => (form.value.audience === 'department' ? departments.value : form.value.audience === 'job_role' ? jobRoles.value : []))
async function loadTargets() {
  const [d, j] = await Promise.all([$api('/workforce/departments').catch(() => ({})), $api('/workforce/job-roles').catch(() => ({}))])
  departments.value = (d.departments || d.data || d || []).map?.(x => ({ value: x.id, title: x.name })) || []
  jobRoles.value = (j.job_roles || j.data || j || []).map?.(x => ({ value: x.id, title: x.title || x.name })) || []
}
async function load() {
  list.value = (await $api('/workforce/announcements').catch(() => ({ announcements: [] }))).announcements || []
  if (!canReport.value) return
  try { report.value = await $api('/workforce/reporting', { query: { months: months.value } }); reportError.value = '' }
  catch (e) { report.value = null; reportError.value = e?.data?.message || t('common.error') }
}
onMounted(load)

const fmt = d => (d ? new Date(d).toLocaleDateString(displayLocale(locale.value), { day: 'numeric', month: 'short', year: 'numeric' }) : '')
const drawer = ref(false)
const form = ref({})
const open = () => { form.value = { title: '', body: '', audience: 'all', audience_id: null, ack_required: false }; drawer.value = true; if (!departments.value.length) loadTargets() }
async function publish() {
  try { await $api('/workforce/announcements', { method: 'POST', body: form.value }); drawer.value = false; toast(t('communications.published'), 'success'); await load() }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
}
async function csv() {
  const res = await $api.raw('/workforce/reporting', { query: { format: 'csv', months: months.value }, responseType: 'blob' })
  const a = document.createElement('a'); a.href = URL.createObjectURL(res._data); a.download = 'reporting-rh.csv'; a.click()
}
const monthLabel = m => new Date(`${m}-01`).toLocaleDateString(displayLocale(locale.value), { month: 'short' })
</script>

<template>
  <div>
    <AppPageHeader
      :title="t('communications.title')"
      :description="t('communications.subtitle')"
      :eyebrow="t('communications.eyebrow')"
    />
    <VTabs
      v-model="tab"
      class="mb-4"
    >
      <VTab value="announcements">
        {{ t('communications.tabs.announcements') }}
      </VTab>
      <VTab
        v-if="canReport"
        value="reporting"
      >
        {{ t('communications.tabs.reporting') }}
      </VTab>
    </VTabs>
    <VWindow v-model="tab">
      <VWindowItem value="announcements">
        <VCard class="lzr-card lzr-card--flat">
          <VCardItem>
            <VCardTitle>{{ t('communications.listTitle') }}</VCardTitle>
            <VCardSubtitle>{{ t('communications.levels') }}</VCardSubtitle>
            <template #append>
              <VBtn
                v-if="can('workforce.announcements_manage')"
                prepend-icon="tabler-speakerphone"
                data-test="announcement-new"
                @click="open"
              >
                {{ t('communications.new') }}
              </VBtn>
            </template>
          </VCardItem>
          <EmptyState
            v-if="!list.length"
            icon="tabler-speakerphone"
            :title="t('communications.none')"
            :description="t('communications.noneHint')"
            data-test="announcements-empty"
          />
          <VList
            v-else
            lines="two"
          >
            <VListItem
              v-for="a in list"
              :key="a.id"
              :title="a.title"
              :subtitle="`${fmt(a.published_at)} · ${t(`communications.audiences.${a.audience}`)}`"
              :data-test="`announcement-${a.id}`"
            >
              <template #append>
                <span
                  v-if="a.ack_required"
                  class="text-body-2"
                >{{ t('communications.acks', { n: a.acknowledged, total: a.targeted }) }}</span>
                <span
                  v-else
                  class="text-caption text-medium-emphasis"
                >{{ t('communications.targeted', { total: a.targeted }) }}</span>
              </template>
            </VListItem>
          </VList>
        </VCard>
      </VWindowItem>

      <VWindowItem value="reporting">
        <VAlert
          v-if="reportError"
          type="info"
          variant="tonal"
        >
          {{ reportError }}
        </VAlert>
        <VCard
          v-else-if="report"
          class="lzr-card lzr-card--flat"
          data-test="hr-reporting"
        >
          <VCardItem>
            <VCardTitle>{{ t('reporting.title') }}</VCardTitle>
            <VCardSubtitle>{{ t('reporting.headcount', { n: report.headcount.active }) }}</VCardSubtitle>
            <template #append>
              <AppSelect
                v-model="months"
                :items="monthOptions"
                density="compact"
                class="me-2"
                style="min-inline-size: 9rem;"
                data-test="hr-reporting-months"
              />
              <VBtn
                variant="tonal"
                prepend-icon="tabler-file-export"
                data-test="hr-reporting-csv"
                @click="csv"
              >
                CSV
              </VBtn>
            </template>
          </VCardItem>
          <div class="overflow-x-auto">
            <VTable density="compact">
              <thead>
                <tr>
                  <th>{{ t('reporting.indicator') }}</th>
                  <th
                    v-for="m in report.period.months"
                    :key="m"
                    class="text-end"
                  >
                    {{ monthLabel(m) }}
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="row in [['hires', report.hires], ['exits', report.exits], ['presence_days', report.presence_days], ['worked_hours', report.worked_hours], ['overtime_hours', report.overtime_hours], ['night_hours', report.night_hours], ['sunday_hours', report.sunday_hours], ['holiday_hours', report.holiday_hours], ['late_arrivals', report.late_arrivals], ['presence_unjustified', report.presence_incidents?.unjustified_absences], ['presence_justified', report.presence_incidents?.justified_absences], ['presence_to_qualify', report.presence_incidents?.to_qualify], ['expenses', report.expenses]].filter(r => r[1])"
                  :key="row[0]"
                >
                  <td>
                    {{ t(`reporting.rows.${row[0]}`) }}
                    <!-- P1-8 — no public-holiday calendar for the company's market : said, never guessed -->
                    <span
                      v-if="row[0] === 'night_hours' && report.night_window === false"
                      class="text-caption text-warning"
                      data-test="report-night-no-window"
                    > · {{ t('reporting.nightNoWindow') }}</span>
                    <span
                      v-if="row[0] === 'holiday_hours' && report.holiday_calendar === false"
                      class="text-caption text-warning"
                      data-test="report-holiday-no-calendar"
                    > · {{ t('reporting.holidayNoCalendar') }}</span>
                  </td>
                  <td
                    v-for="m in report.period.months"
                    :key="m"
                    class="text-end"
                  >
                    <!-- ADR-962.77 — one late line (the incidents) ; its detail in the cell's tooltip -->
                    <span v-if="row[0] === 'late_arrivals' && row[1][m] && report.late_detail">
                      {{ row[1][m] }}
                      <VTooltip activator="parent">
                        <span :data-test="`report-late-detail-${m}`">{{ t('reporting.lateDetail', { justified: report.late_detail.justified[m] || 0, unjustified: report.late_detail.unjustified[m] || 0, pending: report.late_detail.pending[m] || 0, none: report.late_detail.no_follow_up[m] || 0, minutes: report.late_detail.minutes[m] || 0 }) }}</span>
                      </VTooltip>
                    </span>
                    <template v-else>{{ row[1][m] || '·' }}</template>
                  </td>
                </tr>
                <tr
                  v-for="(vals, type) in report.absence_days"
                  :key="type"
                >
                  <td>{{ t('reporting.rows.absence', { type }) }}</td>
                  <td
                    v-for="m in report.period.months"
                    :key="m"
                    class="text-end"
                  >
                    {{ vals[m] || '·' }}
                  </td>
                </tr>
              </tbody>
            </VTable>
          </div>
          <!-- ADR-898 — where each figure comes from (canonical sources only) -->
          <VCardText
            class="text-caption text-medium-emphasis"
            data-test="hr-reporting-sources"
          >
            {{ t('reporting.sources') }}
          </VCardText>
        </VCard>
      </VWindowItem>
    </VWindow>

    <AppDrawer
      v-model="drawer"
      :title="t('communications.new')"
    >
      <div class="d-flex flex-column gap-4">
        <AppTextField
          v-model="form.title"
          :label="t('communications.titleField')"
          data-test="announcement-title"
        />
        <AppTextarea
          v-model="form.body"
          rows="5"
          :label="t('communications.body')"
          data-test="announcement-body"
        />
        <AppSelect
          v-model="form.audience"
          :items="['all', 'department', 'job_role'].map(v => ({ value: v, title: t(`communications.audiences.${v}`) }))"
          :label="t('communications.audience')"
          data-test="announcement-audience"
          @update:model-value="form.audience_id = null"
        />
        <AppSelect
          v-if="form.audience !== 'all'"
          v-model="form.audience_id"
          :items="audienceTargets"
          :label="t(`communications.audienceTarget.${form.audience}`)"
          data-test="announcement-audience-target"
        />
        <VCheckbox
          v-model="form.ack_required"
          :label="t('communications.ackRequired')"
          :hint="t('communications.ackHint')"
          persistent-hint
          data-test="announcement-ack"
        />
        <VBtn
          color="primary"
          :disabled="!form.title || !form.body"
          data-test="announcement-publish"
          @click="publish"
        >
          {{ t('communications.publish') }}
        </VBtn>
      </div>
    </AppDrawer>
  </div>
</template>
