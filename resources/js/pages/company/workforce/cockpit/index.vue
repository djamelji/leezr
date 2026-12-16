<script setup>
import PresenceDetectionAlert from '@/components/workforce/PresenceDetectionAlert.vue'

// ADR-874 → ADR-892 (Lot 2) — « Vue RH » : the operational HR workspace, from real records only, in the reader's
// perimeter. Header (date, freshness, team / site filters, primary actions) → one AppStatStrip that filters the day →
// « Planning du jour » (one line per person) beside the « Centre de travail » (the requests inbox, decided in place) →
// « À surveiller » (deadlines, paperwork, AI only when really configured).
// Data : useHrCockpit (live bus — polling today, Reverb later — plus one reload a minute while visible).
definePage({ meta: { pageWidth: 'full', surface: 'hr', module: 'workforce', permission: 'workforce.view' } }) // R2.2 : operational page, whole width

import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppStatStrip from '@/components/app/AppStatStrip.vue'
import LiveIndicator from '@/components/app/LiveIndicator.vue'
import DayBoard from './_DayBoard.vue'
import WorkDayDrawer from '@/components/workforce/WorkDayDrawer.vue'
import PresenceIncidentDrawer from '@/components/workforce/PresenceIncidentDrawer.vue'
import WorkCenter from './_WorkCenter.vue' // original « Centre de travail » (visual restore), fed by the single « À décider » store
import Watch from './_Watch.vue'
import { useCan } from '@/composables/useCan'
import { useHrCockpit } from '@/modules/company/workforce/useHrCockpit'
import { displayLocale, instantHm } from '@/utils/datetime'
import { useDisplay } from 'vuetify'
import { $api } from '@/utils/api'

const { t, locale } = useI18n()
const { can, canOpen } = useCan()
const { lgAndUp } = useDisplay()
const { data, inbox, inboxError, assistant, loading, failed, filters, focus, now, visibleRows, counts, load, loadAssistant } = useHrCockpit()

// ADR-892 — opened from the home band on one figure (?focus=late…) : the day is filtered on it
const route = useRoute()
if (['expected', 'present', 'late', 'presumed_absence', 'absent', 'anomalies'].includes(route.query.focus)) focus.value = route.query.focus
onMounted(() => { load(); loadAssistant() })

// ADR-953.2 (P1-8) — opened from the home « Échéances de contrat » row (#cockpit-watch) : once the day is loaded, the
// deadlines section is brought into view (it does not exist yet when the router scrolls)
const stopWatchScroll = watch(data, d => {
  if (!d || route.hash !== '#cockpit-watch')
    return
  stopWatchScroll()
  nextTick(() => document.getElementById('cockpit-watch')?.scrollIntoView({ behavior: 'smooth', block: 'start' }))
})

// C3.1 (ADR-907) — the detection health warning : <PresenceDetectionAlert /> (shared with Temps & pointages and Absences)

const todayLabel = computed(() => new Date(now.value).toLocaleDateString(displayLocale(locale.value), { weekday: 'long', day: 'numeric', month: 'long' }))
const atLabel = computed(() => (data.value?.at ? instantHm(data.value.at, data.value.timezone) : '')) // P0 présence : workplace zone
// ADR-904 — presence incident panel (opened from a row of the day)
const incidentOpen = ref(false)

// C3 (ADR-907) — the canonical day of a person (today, in the place's zone)
const dayOpen = ref(false)
const dayEmployee = ref(null)
const today = computed(() => new Date(now.value).toLocaleDateString('en-CA', { timeZone: data.value?.timezone || undefined })) // YYYY-MM-DD in the place's zone
const incidentId = ref(null)

const description = computed(() => data.value
  ? t('hrCockpitV2.header', { day: todayLabel.value, scope: t(`hrCockpitV2.scope.${data.value.scope}`), at: atLabel.value })
  : todayLabel.value)

// ── filters (inside the reader's perimeter, server side) ──
const departmentItems = computed(() => [{ title: t('hrCockpitV2.filters.allTeams'), value: null }, ...(data.value?.filters?.departments || []).map(d => ({ title: d.name, value: d.id }))])
const locationItems = computed(() => [{ title: t('hrCockpitV2.filters.allSites'), value: null }, ...(data.value?.filters?.locations || []).map(l => ({ title: l.name, value: l.id }))])
const filtered = computed(() => !!(filters.value?.department_id || filters.value?.location_id) || !!focus.value)
const setFilter = (k, v) => { filters.value = { ...(filters.value || {}), [k]: v } }
const clearFilters = () => { filters.value = { department_id: null, location_id: null }; focus.value = null }

// ── synthesis : AppStatStrip, each cell filters the day (« À traiter » opens the work centre) ──
const kpis = computed(() => {
  const c = counts.value

  return [
    { key: 'expected', icon: 'tabler-calendar-user', tone: 'primary', toneValue: false, label: t('hrCockpitV2.kpi.expected'), value: c.expected, sub: t('hrCockpitV2.kpi.of', { n: c.headcount }) },
    { key: 'present', icon: 'tabler-player-play', tone: 'success', toneValue: false, label: t('hrCockpitV2.kpi.present'), value: c.present },
    { key: 'late', icon: 'tabler-clock-exclamation', tone: c.late ? 'warning' : 'muted', label: t('hrCockpitV2.kpi.late'), value: c.late },

    // P1-4 — the same « presumed absence » as Temps & pointages (shift over without a punch, to be qualified)
    { key: 'presumed_absence', icon: 'tabler-user-off', tone: c.presumed_absence ? 'error' : 'muted', label: t('hrCockpitV2.kpi.presumed_absence'), value: c.presumed_absence },
    { key: 'absent', icon: 'tabler-beach', tone: 'info', toneValue: false, label: t('hrCockpitV2.kpi.absent'), value: c.absent },
    { key: 'anomalies', icon: 'tabler-alert-triangle', tone: c.anomalies ? 'error' : 'muted', label: t('hrCockpitV2.kpi.anomalies'), value: c.anomalies },
    { key: 'inbox', icon: 'tabler-inbox', tone: c.inbox ? 'primary' : 'muted', label: t('hrCockpitV2.kpi.inbox'), value: c.inbox },
  ].map(k => ({ ...k, active: focus.value === k.key, dataTest: `cockpit-kpi-${k.key}` }))
})

function onKpi(k) {
  if (k === 'inbox') { document.getElementById('cockpit-inbox')?.scrollIntoView({ behavior: 'smooth', block: 'start' }) 

    return }
  focus.value = focus.value === k ? null : k
}
const focusLabel = computed(() => (focus.value ? t(`hrCockpitV2.kpi.${focus.value}`) : ''))
</script>

<template>
  <div data-test="hr-cockpit">
    <AppPageHeader
      :title="t('hrCockpit.title')"
      :description="description"
      :eyebrow="t('hrCockpit.eyebrow')"
    >
      <template #actions>
        <LiveIndicator />
        <VBtn
          v-if="can('workforce.planning_manage')"
          variant="tonal"
          prepend-icon="tabler-calendar-plus"
          :to="{ name: 'company-workforce-planning' }"
          data-test="cockpit-plan"
        >
          {{ t('hrCockpitV2.actions.plan') }}
        </VBtn>
        <VBtn
          v-if="canOpen({ name: 'company-workforce-requests' })"
          color="primary"
          prepend-icon="tabler-inbox"
          :to="{ name: 'company-workforce-requests' }"
          data-test="cockpit-requests"
        >
          {{ t('hrCockpitV2.actions.requests') }}<template v-if="counts.inbox">
            · {{ counts.inbox }}
          </template>
        </VBtn>
      </template>
    </AppPageHeader>
    <PresenceDetectionAlert />

    <VAlert
      v-if="failed"
      :type="failed.pending ? 'info' : 'error'"
      variant="tonal"
      class="mb-4"
    >
      {{ failed.message || t('common.error') }}
      <template #append>
        <VBtn
          variant="text"
          size="small"
          @click="load"
        >
          {{ t('common.retry') }}
        </VBtn>
      </template>
    </VAlert>

    <template v-else>
      <!-- filters : team / site (server side, inside the perimeter) -->
      <div
        v-if="(data?.filters?.departments || []).length || (data?.filters?.locations || []).length"
        class="d-flex flex-wrap align-center gap-3 mb-4"
        data-test="cockpit-filters"
      >
        <AppSelect
          v-if="(data?.filters?.departments || []).length"
          :model-value="filters?.department_id ?? null"
          :items="departmentItems"
          density="compact"
          prepend-inner-icon="tabler-users-group"
          class="cockpit-filter"
          :aria-label="t('hrCockpitV2.filters.team')"
          data-test="cockpit-filter-team"
          @update:model-value="v => setFilter('department_id', v)"
        />
        <AppSelect
          v-if="(data?.filters?.locations || []).length"
          :model-value="filters?.location_id ?? null"
          :items="locationItems"
          density="compact"
          prepend-inner-icon="tabler-map-pin"
          class="cockpit-filter"
          :aria-label="t('hrCockpitV2.filters.site')"
          data-test="cockpit-filter-site"
          @update:model-value="v => setFilter('location_id', v)"
        />
        <VChip
          v-if="focus"
          closable
          size="small"
          color="primary"
          variant="tonal"
          @click:close="focus = null"
        >
          {{ focusLabel }}
        </VChip>
        <VBtn
          v-if="filtered"
          variant="text"
          size="small"
          @click="clearFilters"
        >
          {{ t('hrCockpitV2.filters.clear') }}
        </VBtn>
      </div>

      <AppStatStrip
        class="mb-6"
        selectable
        :columns="6"
        :loading="loading && !data"
        :items="kpis"
        :aria-label="t('hrCockpit.kpi.label')"
        @select="onKpi"
      />

      <VRow class="mb-2">
        <VCol
          cols="12"
          lg="7"
        >
          <DayBoard
            :rows="visibleRows"
            :now="now"
            :timezone="data?.timezone"
            :loading="loading"
            :filtered="filtered"
            @open-incident="id => { incidentId = id; incidentOpen = true }"
            @open-day="id => { dayEmployee = id; dayOpen = true }"
            @clear-filter="clearFilters"
          />
          <!-- ADR-892 — large screens : « À surveiller » under the day ; smaller : after the work centre (decisions first) -->
          <Watch
            v-if="data && lgAndUp"
            class="mt-6"
            :data="data"
            :assistant="assistant"
          />
        </VCol>
        <VCol
          cols="12"
          lg="5"
        >
          <WorkCenter
            id="cockpit-inbox"
            :items="inbox"
            :error="inboxError"
            :loading="loading"
            @changed="load"
          />
        </VCol>
      </VRow>
      <Watch
        v-if="data && !lgAndUp"
        class="mt-4"
        :data="data"
        :assistant="assistant"
      />
    </template>
    <WorkDayDrawer
      v-model="dayOpen"
      :employee-id="dayEmployee"
      :date="today"
      @changed="load"
    />
    <PresenceIncidentDrawer
      v-model="incidentOpen"
      :incident-id="incidentId"
      @changed="load"
    />
  </div>
</template>

<style scoped>
.cockpit-filter { max-inline-size: 260px; min-inline-size: 200px; }
</style>
