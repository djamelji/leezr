<script setup>
import { useAuthStore } from '@/core/stores/auth'
import { useCompanyDashboardStore } from '@/modules/company/dashboard/dashboard.store'
import { useCompanyComplianceStore } from '@/modules/company/dashboard/compliance.store'
import DashboardGrid from '@/components/dashboard/DashboardGrid.vue'
import DashboardHostContainer from '@/components/dashboard/DashboardHostContainer.vue'
import OnboardingWidget from '@/pages/company/dashboard/_OnboardingWidget.vue'
import { useCan } from '@/composables/useCan'
import { useWorkforceClockStore } from '@/core/stores/workforce-clock'
import AppEmptyState from '@/components/app/AppEmptyState.vue'
import HomeDayBand from '@/components/home/cockpit/HomeDayBand.vue'
import HomePriorityList from '@/components/home/cockpit/HomePriorityList.vue'
import HomeOfferPanel from '@/components/home/cockpit/HomeOfferPanel.vue'
import HomeActivity from '@/components/home/cockpit/HomeActivity.vue'
import { useHomeCockpit } from '@/composables/useHomeCockpit'
import { isQuiet, workspaceFocus } from '@/core/surface-engine/workspaceSituation'

const { t, te } = useI18n()
const auth = useAuthStore()
const dashboardStore = useCompanyDashboardStore()
const complianceStore = useCompanyComplianceStore()

const { can, canModule } = useCan()

// R2.3 LEEZR ONE (accueil-cockpit.svg) — the home is a cockpit of actionable priorities : a sober header, « Votre
// journée », « Vos priorités » (+ the offer when real), « Activité de l'entreprise » ; then the start-up card, the
// person's own block and the complementary widgets BELOW the cockpit (Q3). The everyday actions stay, compact (Q4).
const { actions: homeActions } = useHomeActions(6)
const customizing = ref(false)
const refreshing = ref(false)

const refresh = async () => {
  refreshing.value = true
  try {
    await Promise.allSettled([home.load(), dashboardStore.resolveWidgets().then(() => dashboardStore.fetchSummary())])
  }
  finally {
    refreshing.value = false
  }
}

// ADR-856 (L4) — back to the recommended layout of the role / JobDomain (confirmation, same engine)
const confirmReset = ref(false)
const resetting = ref(false)

const applyRecommended = async () => {
  resetting.value = true
  try {
    await dashboardStore.resetToRecommended()
  }
  catch {
    // saveError shown by the snackbar
  }
  finally {
    resetting.value = false
    confirmReset.value = false
  }
}

const stopCustomizing = async () => {
  if (dashboardStore.isDirty) await saveAndResolve()
  customizing.value = false
}

// ADR-751b : un administrateur Company PEUT aussi être salarié. Le WorkspaceResolver le
// route vers /dashboard (sa gestion) ; on lui donne ici un accès EXPLICITE à son espace
// opérationnel /home (pointage, planning, congés, docs, activités) sans quitter la gestion.
// Condition = posséder un enregistrement Employee actif (résolu self-service côté serveur),
// jamais un rôle codé en dur. Le store clock est déjà alimenté par le widget navbar.
const clock = useWorkforceClockStore()

// ADR-914 A (FA-23) — customising is personal (the layout is stored per user) and bounded by the permissioned widget
// catalogue ; it never depends on the « administrative » flag of the role.
const canEdit = computed(() => dashboardStore.catalog.length > 0)
const companyName = computed(() => auth.currentCompany?.name || '')
const userName = computed(() => auth.user?.first_name || auth.user?.name?.split(' ')?.[0] || auth.user?.display_name || companyName.value)

// E2.1 (ADR-691): la compliance documentaire lit /company/documents/compliance (module core.documents
// + documents.view). On NE l'émet que si le viewer détient réellement la capacité → plus de 403 inutile
// (pas de masquage frontend d'erreur : on évite la requête interdite).
const canCompliance = computed(() => canModule('core.documents') && can('documents.view'))

onMounted(() => {
  // Fire-and-forget — grid mounts as soon as layout resolves (ADR-198)
  // Compliance widgets now come from backend catalog (ADR-327)
  dashboardStore.loadDashboard().catch(err => {
    console.error('[Dashboard] loadDashboard FAILED:', err)
  })
  if (canCompliance.value)
    complianceStore.fetchCompliance()

  // Résout « suis-je salarié ? » pour proposer l'accès à l'espace opérationnel (idempotent :
  // le widget navbar peut l'avoir déjà fait ; firstOrFail → 404 silencieux si non-salarié).
  // ADR-769 : le store décide (capacités serveur) — aucun appel Workforce sans module ni fiche liée.
  if (!clock.employee)
    clock.fetchProfile()
})

// ── Dashboard Engine ──
const showCatalogDrawer = ref(false)
const hasDashboardWidgets = computed(() => dashboardStore.layout.length > 0)

// ADR-892 — the team's day lives in ONE place on the home : the « Équipe aujourd'hui » band (entry to the Vue RH). The
// widgets showing the same live figures are not repeated below it while viewing ; « Personnaliser » shows the saved
// layout unchanged (nothing is removed from it).
const showTeamBand = computed(() => canModule('workforce') && can('workforce.view'))
const SUPERSEDED_BY_TEAM_BAND = ['workforce.headcount', 'workforce.clock_live', 'workforce.anomalies']


// display-only compaction (12 columns, saved order) so hidden widgets leave no hole ; the saved layout is untouched
const pack = items => {
  const heights = Array(12).fill(0)

  return [...items].sort((a, b) => a.y - b.y || a.x - b.x).map(i => {
    const w = Math.min(12, Math.max(1, i.w))
    let bestX = 0
    let bestY = Infinity
    for (let x = 0; x + w <= 12; x++) {
      const y = Math.max(...heights.slice(x, x + w))
      if (y < bestY) { bestY = y; bestX = x }
    }
    for (let x = bestX; x < bestX + w; x++) heights[x] = bestY + i.h

    return { ...i, x: bestX, y: bestY }
  })
}


// ADR-953.6 — while no document is required, the compliance cards have nothing to show : hidden outside customization
// (the setup line « Pièces exigées à définir » says what to do, once)
const NO_REQUIREMENT_CARDS = ['compliance.rate', 'compliance.roles', 'compliance.types', 'compliance.pending', 'compliance.overdue', 'documents.detail']
const noRequirement = computed(() => complianceStore._loaded && !complianceStore.hasData)

const displayLayout = computed(() => {
  if (customizing.value || (!showTeamBand.value && !noRequirement.value)) return dashboardStore.layout
  const kept = dashboardStore.layout.filter(i => !(showTeamBand.value && SUPERSEDED_BY_TEAM_BAND.includes(i.key)) && !(noRequirement.value && NO_REQUIREMENT_CARDS.includes(i.key)))

  return kept.length === dashboardStore.layout.length ? dashboardStore.layout : pack(kept)
})

const onLayoutUpdate = layout => { if (customizing.value || (!showTeamBand.value && !noRequirement.value)) dashboardStore.updateLayout(layout) }

const availableWidgets = computed(() => {
  const layoutKeys = new Set(dashboardStore.layout.map(i => i.key))

  return dashboardStore.catalog.filter(w => !layoutKeys.has(w.key))
})

const addWidgetFromCatalog = widget => {
  dashboardStore.addWidget(widget)
  showCatalogDrawer.value = false
}

const saveAndResolve = async () => {
  try {
    await dashboardStore.saveLayout()
    await dashboardStore.resolveWidgets()
  }
  catch {
    // saveError is set by the engine — UI shows snackbar
  }
}

// ── Suggestions ──
const pendingSuggestions = computed(() =>
  dashboardStore.suggestions.filter(s => s.status === 'pending'),
)

const acceptSuggestion = suggestion => {
  const catalogEntry = dashboardStore.catalog.find(w => w.key === suggestion.widget_key)
  if (catalogEntry) {
    dashboardStore.addWidget(catalogEntry)
  }
}

// ── R2.3 — the cockpit (sources : FRAMING.md §1) ──
const onboarding = ref(null) // { done, total, dismissed, shown, next } — owner only, from the EXISTING checklist
const showIndicators = ref(false) // a quiet company may still open its (empty) indicators
const focus = computed(() => workspaceFocus(dashboardStore.catalog.map(w => w.key)))
const quiet = computed(() => dashboardStore.summaryReady && isQuiet(dashboardStore.summary))

// ADR-962.7 — while the owner's start-up card is shown, the one-off setup lives THERE (one list, one count)
const setupInCard = computed(() => !!onboarding.value?.shown)
const home = useHomeCockpit({ setupElsewhere: () => setupInCard.value })
const priorityLabel = key => (te(`home.priorities.${key}`) ? t(`home.priorities.${key}`) : key)

// ADR-962.7 (H2) — the one-off setup decisions become steps of the owner's start-up card (same targets as the priorities)
const SETUP_DECISIONS = { absence_policy: 'tabler-beach', access: 'tabler-key' }

const setupSteps = computed(() => [
  ...Object.entries(SETUP_DECISIONS).filter(([type]) => (home.decisions.counts?.[type] || 0) > 0).map(([type, icon]) => ({
    key: `decide-${type}`, title: t(`requests.types.${type}`), count: home.decisions.counts[type], icon,
    to: { name: 'company-workforce-requests', query: { type } },
  })),
  ...(home.prio.items || []).filter(p => p.key === 'documents_requirements').map(p => ({
    key: p.key, title: priorityLabel(p.key), count: p.count, icon: p.icon || 'tabler-file-certificate', to: p.to,
  })),
])

const greeting = computed(() => t('home.cockpit.greeting', { name: userName.value }))
const sentence = computed(() => t('home.cockpit.sentence')) // the sketch's sentence : the company is already named in the rail and the trail

// « Votre journée » : one cell per active and permitted source, its state and its figures
const dayCells = computed(() => home.cells.value.map(({ key }) => {
  if (key === 'active') {
    const d = home.cockpit.data

    return { key, state: home.cockpit.state === 'error' ? 'error' : d ? 'ready' : 'loading', value: d?.present_count ?? 0,
      sub: d ? t('home.cockpit.day.active.sub', { n: d.headcount }, d.headcount) : '', to: { name: 'company-workforce-cockpit' } }
  }
  if (key === 'shipments') {
    const s = home.shipments

    return { key, state: s.state === 'error' ? 'error' : s.today === null ? 'loading' : 'ready', value: s.today ?? 0,
      sub: s.inTransit !== null ? t('home.cockpit.day.shipments.sub', { n: s.inTransit }) : '', to: { name: 'company-shipments' } }
  }
  if (key === 'todo') {
    const { total, urgent } = home.todo.value

    return { key, state: home.todoState.value, value: total, sub: urgent ? t('home.cockpit.day.todo.sub', { n: urgent }, urgent) : t('home.cockpit.day.todo.none') }
  }
  const c = home.coverage.today

  return { key, state: home.coverage.state === 'error' ? 'error' : c ? 'ready' : 'loading', value: c?.pct === null || !c ? '—' : `${c.pct} %`,
    sub: !c || c.pct === null ? t('home.cockpit.day.coverage.none') : c.gap ? t('home.cockpit.day.coverage.sub', { n: c.gap }, c.gap) : t('home.cockpit.day.coverage.full'),
    to: { name: 'company-workforce-planning' } }
}))

const prioState = computed(() => (home.prio.state === 'error' ? 'error' : home.prio.state === 'ready' && ['ready', 'error'].includes(home.decisions.state) ? 'ready' : 'loading'))
const showActivity = computed(() => home.cells.value.some(c => c.key === 'active'))

// a company with nothing yet : the onboarding checklist + first operations instead of a wall of zeros
const showFirstSteps = computed(() => quiet.value && !showIndicators.value && !customizing.value)

// ADR-856 — a widget's « Retry » re-resolves the dashboard data (same engine)
const onWidgetRetry = () => { dashboardStore.resolveWidgets() }

onMounted(() => window.addEventListener('lzr-dashboard-retry', onWidgetRetry))
onBeforeUnmount(() => window.removeEventListener('lzr-dashboard-retry', onWidgetRetry))
</script>

<template>
  <div
    class="lz-ws lz-home"
    data-test="r23-home-root"
  >
    <!-- ═══ R2.3 : sober header (no hero, no halo) + the everyday actions, compact (Q4, ADR-775 : one home-action-<key>) ═══ -->
    <header
      class="lz-home__header"
      data-test="r23-home-header"
    >
      <h1 class="lz-home__greeting">
        {{ greeting }}
      </h1>
      <p class="lz-home__sentence">
        {{ sentence }}
      </p>
      <nav
        v-if="homeActions.length"
        class="lz-home__actions"
        :aria-label="t('home.cockpit.actions')"
        data-test="home-actions"
      >
        <VBtn
          v-for="action in homeActions"
          :key="action.key"
          :to="action.to"
          variant="tonal"
          size="small"
          :prepend-icon="action.icon"
          :data-test="`home-action-${action.key}`"
        >
          {{ t(action.label) }}
        </VBtn>
      </nav>
    </header>

    <!-- ═══ Votre journée ═══ -->
    <HomeDayBand
      v-if="dayCells.length"
      class="lz-home__block"
      :cells="dayCells"
      :live-status="home.liveStatus.value"
      :updated-at="home.updatedAt.value"
    />

    <!-- ═══ Vos priorités + Leezr vous accompagne (only a real offer, Q2) ═══ -->
    <div
      v-if="home.showPriorities.value || home.offer.value"
      class="lz-home__block lz-home__pair"
      :class="{ 'lz-home__pair--offer': !!home.offer.value && home.showPriorities.value }"
    >
      <HomePriorityList
        v-if="home.showPriorities.value"
        :rows="home.rows.value"
        :state="prioState"
        :partial="home.prio.unavailable.length > 0 || home.decisions.partial"
        :time-zone="home.timeZone.value"
        @retry="home.load()"
      />
      <HomeOfferPanel
        v-if="home.offer.value"
        :quota="home.offer.value"
      />
    </div>

    <!-- ═══ Activité de l'entreprise ═══ -->
    <HomeActivity
      v-if="showActivity"
      class="lz-home__block"
      :state="home.cockpit.state === 'error' ? 'error' : home.cockpit.data ? 'ready' : 'loading'"
      :data="home.cockpit.data"
      :departures="home.shipments.departures"
      @retry="home.loadCockpit()"
    />

    <!-- ═══ Onboarding (ADR-383 — the ONE checklist ; self-hides once done or dismissed) — below the cockpit ═══ -->
    <OnboardingWidget
      :extra-steps="setupSteps"
      @state="onboarding = $event"
    />

    <!-- ═══ MOI (ADR-818) : le gestionnaire aussi salarié retrouve ses propres actions ici ═══ -->
    <slot name="personal" />

    <!-- ═══ Dashboard Host (ADR-198 — stable grid position) ═══ -->
    <!-- ADR-897 : no empty « Vue d'ensemble » block for someone who has no indicator and can not add one -->
    <DashboardHostContainer v-if="canEdit || hasDashboardWidgets || dashboardStore.isLoading || showFirstSteps">
      <template #toolbar>
        <div class="d-flex align-center flex-wrap gap-2 mb-4">
          <h5 class="text-h5">
            {{ t('home.sections.overview') }}
          </h5>
          <IconBtn
            :loading="refreshing"
            size="small"
            :aria-label="t('common.refresh')"
            :title="t('common.refresh')"
            data-test="home-refresh"
            @click="refresh"
          >
            <VIcon
              icon="tabler-refresh"
              size="18"
            />
          </IconBtn>
          <VSpacer />
          <template v-if="canEdit && customizing">
            <VBtn
              variant="tonal"
              size="small"
              prepend-icon="tabler-plus"
              data-test="home-add-widget"
              @click="showCatalogDrawer = true"
            >
              {{ t('companyDashboard.addWidget') }}
            </VBtn>
            <VBtn
              variant="text"
              size="small"
              prepend-icon="tabler-layout-dashboard"
              data-test="home-recommended"
              @click="confirmReset = true"
            >
              {{ t('cockpit.grid.recommended') }}
            </VBtn>
            <VBtn
              color="primary"
              size="small"
              data-test="home-customize-done"
              @click="stopCustomizing"
            >
              {{ t('home.customizeDone') }}
            </VBtn>
          </template>
          <VBtn
            v-else-if="canEdit"
            variant="text"
            size="small"
            class="lzr-text-action"
            prepend-icon="tabler-adjustments"
            data-test="home-customize"
            @click="customizing = true"
          >
            {{ t('home.customize') }}
          </VBtn>
        </div>
        <VAlert
          v-if="customizing && pendingSuggestions.length"
          type="info"
          variant="tonal"
          density="compact"
          class="mb-4"
        >
          <div class="d-flex align-center flex-wrap gap-2">
            <span>{{ t('companyDashboard.suggestionsAvailable', { count: pendingSuggestions.length }) }}</span>
            <VBtn
              v-for="suggestion in pendingSuggestions"
              :key="suggestion.widget_key"
              variant="text"
              size="small"
              @click="acceptSuggestion(suggestion)"
            >
              {{ t('companyDashboard.suggestionsApprove') }} {{ suggestion.widget_key }}
            </VBtn>
          </div>
        </VAlert>
      </template>

      <!-- ═══ ADR-857 : quiet company → first operations (no wall of zeros) ═══ -->
      <VCard
        v-if="hasDashboardWidgets && showFirstSteps"
        class="lz-first pa-2"
        data-test="home-first-steps"
      >
        <AppEmptyState
          icon="tabler-sparkles"
          :title="t('l3.first.title')"
          :text="t(focus === 'logistics' ? 'l3.first.textLogistics' : 'l3.first.text')"
        />
        <div class="d-flex flex-wrap justify-center gap-2 pb-4">
          <VBtn
            v-for="a in (setupInCard ? [] : homeActions)"
            :key="a.key"
            :to="a.to"
            variant="tonal"
            :prepend-icon="a.icon"
          >
            {{ t(a.label) }}
          </VBtn>
          <VBtn
            variant="text"
            data-test="home-show-indicators"
            @click="showIndicators = true"
          >
            {{ t('l3.first.showIndicators') }}
          </VBtn>
        </div>
      </VCard>

      <!-- ═══ Dashboard Grid ═══ -->
      <DashboardGrid
        v-else-if="hasDashboardWidgets"
        :row-height="60"
        :layout="displayLayout"
        :widget-data="dashboardStore.widgetData"
        :widget-errors="dashboardStore.widgetErrors"
        :catalog="dashboardStore.catalog"
        :loading="dashboardStore.dataLoading"
        :editable="canEdit && customizing"
        premium
        @update:layout="onLayoutUpdate"
      />

      <!-- ═══ Empty State ═══ -->
      <VCard
        v-else-if="!hasDashboardWidgets && !dashboardStore.isLoading"
        variant="flat"
        class="lz-first"
        data-test="home-overview-empty"
      >
        <AppEmptyState
          compact
          icon="tabler-layout-dashboard"
          :title="canEdit ? t('home.overviewEmptyEditable') : t('home.overviewEmpty')"
        />
      </VCard>

      <!-- ═══ Loading State ═══ -->
      <div
        v-if="dashboardStore.isLoading"
        class="d-flex justify-center pa-8"
      >
        <VProgressCircular indeterminate />
      </div>
    </DashboardHostContainer>

    <!-- ═══ Save Error ═══ -->
    <VDialog
      v-model="confirmReset"
      max-width="460"
    >
      <VCard class="pa-6">
        <VAvatar
          color="primary"
          variant="tonal"
          size="48"
          class="mb-3"
        >
          <VIcon icon="tabler-layout-dashboard" />
        </VAvatar>
        <div class="text-h6 mb-1">
          {{ t('cockpit.reset.title') }}
        </div>
        <div class="text-body-2 text-medium-emphasis mb-5">
          {{ t('cockpit.reset.text') }}
        </div>
        <div class="d-flex gap-2 justify-end">
          <VBtn
            variant="text"
            @click="confirmReset = false"
          >
            {{ t('cockpit.reset.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="resetting"
            data-test="home-reset-confirm"
            @click="applyRecommended"
          >
            {{ t('cockpit.reset.confirm') }}
          </VBtn>
        </div>
      </VCard>
    </VDialog>
    <VSnackbar
      :model-value="!!dashboardStore.saveError"
      color="error"
      :timeout="5000"
    >
      {{ dashboardStore.saveError }}
    </VSnackbar>

    <!-- ═══ Catalog Drawer ═══ -->
    <VNavigationDrawer
      v-model="showCatalogDrawer"
      temporary
      location="end"
      width="360"
    >
      <VCardTitle class="pa-4">
        {{ t('companyDashboard.catalogTitle') }}
      </VCardTitle>
      <VDivider />
      <VList v-if="availableWidgets.length">
        <VListItem
          v-for="widget in availableWidgets"
          :key="widget.key"
          @click="addWidgetFromCatalog(widget)"
        >
          <VListItemTitle>{{ t(widget.label_key) }}</VListItemTitle>
          <VListItemSubtitle>{{ t(widget.description_key) }}</VListItemSubtitle>
        </VListItem>
      </VList>
      <VCardText
        v-else
        class="text-center text-disabled"
      >
        {{ t('companyDashboard.allWidgetsAdded') }}
      </VCardText>
    </VNavigationDrawer>
  </div>
</template>

<style scoped>
/* R2.3 LEEZR ONE — cockpit rhythm (design-system tokens ; sketch proportions : header, band, priorities | offer, activity) */
.lz-home__header { margin-block-end: 2rem; }
.lz-home__greeting { margin: 0; font-size: var(--lz-type-page-size); line-height: var(--lz-type-page-line); font-weight: 600; letter-spacing: -.025em; color: rgb(var(--v-theme-on-surface)); text-wrap: balance; overflow-wrap: anywhere; }
.lz-home__sentence { margin: .375rem 0 0; font-size: var(--lz-type-component-size); line-height: var(--lz-type-component-line); color: rgb(var(--v-theme-muted)); overflow-wrap: anywhere; }
.lz-home__actions { display: flex; flex-wrap: wrap; gap: .5rem; margin-block-start: 1.25rem; }
.lz-home__actions :deep(.v-btn) { max-inline-size: 100%; }
.lz-home__block { margin-block-end: 2.5rem; }
.lz-home__pair { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1.5rem; align-items: start; }
.lz-home__pair--offer { grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); }
.lz-home__pair--offer :deep(.lz-offer) { margin-block-start: calc(2.25rem + .75rem); } /* aligned on the priorities' box, under its title */
@media (max-width: 959px) {
  .lz-home__header { margin-block-end: 1.5rem; }
  .lz-home__block { margin-block-end: 2rem; }
  .lz-home__pair--offer { grid-template-columns: minmax(0, 1fr); }
  .lz-home__pair--offer :deep(.lz-offer) { margin-block-start: 0; }
}
@media (max-width: 599px) {
  /* phone : the actions on two columns, a long label wraps inside its button (never four stacked rows) */
  .lz-home__actions { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .lz-home__actions :deep(.v-btn) { block-size: auto; min-block-size: 36px; padding-block: 6px; justify-content: flex-start; }
  .lz-home__actions :deep(.v-btn__content) { white-space: normal; text-align: start; line-height: 1.25; }
}
/* ADR-857 (L3) — V22 entrance : cards rise in sequence once (transform only : content is never hidden) */
.lz-ws :deep(.dashboard-tile) { animation: lzr-enter .5s cubic-bezier(.22, 1, .36, 1) both; }
.lz-ws :deep(.dashboard-tile:nth-child(2)) { animation-delay: 40ms; }
.lz-ws :deep(.dashboard-tile:nth-child(3)) { animation-delay: 80ms; }
.lz-ws :deep(.dashboard-tile:nth-child(4)) { animation-delay: 120ms; }
.lz-ws :deep(.dashboard-tile:nth-child(n+5)) { animation-delay: 160ms; }
.lz-first { border: 1px dashed rgba(var(--v-border-color), .18); }
@media (prefers-reduced-motion: reduce) {
  .lz-ws :deep(.dashboard-tile) { animation: none; }
}
</style>
