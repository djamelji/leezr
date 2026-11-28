<script setup>
// ADR-639 (W-B) — centre de paramètres RH : point d'entrée unique, sections conditionnées par les
// modules actifs + permissions. Agrégateur (réutilise les endpoints existants), ne duplique aucune donnée.
definePage({
  meta: { surface: 'structure', module: 'workforce', navActiveLink: 'company-workforce-settings-tab', permission: 'workforce.view', anyPermission: ['workforce.admin', 'workforce.manage', 'settings.manage', 'workforce_contract.view', 'workforce_signature.admin'] }, // ADR-914 A (DP-4) = WorkforceSettingsAccess
})

import WorkforceRulesSection from './_WorkforceRulesSection.vue'
import WorkingTimeSetup from '../_WorkingTimeSetup.vue'
import ContractSettingsSection from './_ContractSettingsSection.vue'
import SignatureSettingsSection from './_SignatureSettingsSection.vue'
import TimeTrackingSection from './_TimeTrackingSection.vue'
import ActsSection from './_ActsSection.vue'
import ConventionChangesSection from './_ConventionChangesSection.vue'
import ConventionCompliance from './_ConventionCompliance.vue'
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { toast } = useAppToast()
const { can } = useCan()

// ADR-840 (M3.1, UXC-07) — the page opens with workforce.view ; without workforce.manage it is a READING page :
// explicit banner, fields locked, no write command. Permissions of the role are not changed.
const canManage = computed(() => can('workforce.manage'))

const data = ref(null)
const loading = ref(true)

// ── W-G4B : préférence de premier jour de semaine (Company) ──
const weekStart = ref(null) // null = auto (Market/locale), 1 = lundi, 0 = dimanche
const weekStartSaving = ref(false)
const weekStartOptions = computed(() => [
  { title: t('workforceSettings.weekStart.auto'), value: null },
  { title: t('workforceSettings.weekStart.monday'), value: 1 },
  { title: t('workforceSettings.weekStart.sunday'), value: 0 },
])
const loadWeekStart = async () => {
  try {
    const r = await $api('/workforce/config/week-start')
    weekStart.value = r.source === 'company' ? r.week_start_day : null
  } catch { /* ignore */ }
}
const saveWeekStart = async () => {
  weekStartSaving.value = true
  try {
    await $api('/workforce/config/week-start', { method: 'PUT', body: { week_start_day: weekStart.value } })
    toast(t('workforceSettings.weekStart.saved'), 'success')
  } catch (e) {
    toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error')
  } finally { weekStartSaving.value = false }
}

const SECTION_ICON = {
  general: 'tabler-info-circle', worktime: 'tabler-clock', convention: 'tabler-scale', timetracking: 'tabler-fingerprint',
  contract: 'tabler-file-text', signature: 'tabler-signature',
}

// PRODUCT-UX-3 (P2-B) — legacy launcher tabs removed: redirect old deep-links to the
// business space where the setting now lives (no broken links, no launcher pages).
// Done SYNCHRONOUSLY in setup so it wins over VTabs auto-correcting to the first tab.
const LEGACY_TAB_REDIRECT = {
  organization: '/company/workforce/organization/departments',
  leave: '/company/workforce/leave',
  planning: '/company/workforce/planning', // ADR-729 (M6.A) — Planning = page autonome
  documents: '/company/documents/templates', // ADR-802 : destination directe
  rules: '/company/workforce/settings/worktime', // merged into "worktime"
}
// ADR-729 (M6.A) — tant qu'une redirection legacy est en cours, on NEUTRALISE l'auto-correction d'onglet
// (VTabs corrige le modèle vers la 1re section → son setter relancerait un replace params qui ANNULE la
// redirection, d'où un atterrissage sur « general »). `redirecting` fige l'intention de quitter la page.
const redirecting = ref(!!LEGACY_TAB_REDIRECT[route.params.tab])
if (redirecting.value) {
  router.replace(LEGACY_TAB_REDIRECT[route.params.tab])
}

const sections = computed(() => data.value?.sections || [])
const ctx = computed(() => data.value?.context || {})
const setupKeys = ref(null) // ADR-802 : clés gérées par le formulaire Temps de travail
const currentTab = computed({
  get: () => route.params.tab || sections.value[0]?.key || 'general',
  set: v => { if (!redirecting.value) router.replace({ params: { tab: v } }) },
})

const load = async () => {
  loading.value = true
  try {
    data.value = await $api('/workforce/settings')
    // Legacy deep-link handling: a removed launcher tab → its business space;
    // any unknown tab → first available section.
    const tab = route.params.tab
    const keys = sections.value.map(s => s.key)
    if (tab && !keys.includes(tab)) {
      if (Object.prototype.hasOwnProperty.call(LEGACY_TAB_REDIRECT, tab) && LEGACY_TAB_REDIRECT[tab]) {
        router.replace(LEGACY_TAB_REDIRECT[tab])
      } else {
        router.replace({ params: { tab: keys[0] || 'general' } })
      }
    }
  }
  finally { loading.value = false }
}

const go = p => router.push(p)

// ADR-886 — état réel de chaque réglage (lectures existantes, aucune donnée dupliquée)
const overviewData = ref({ policies: null, signature: null })
async function loadOverview() {
  // ADR-914 A — read only what the viewer may read : the signature state needs its own right (was a 403 for 6 profiles)
  const [tp, sig] = await Promise.allSettled([$api('/workforce/time-policies'), can('workforce_signature.view') && sections.value.some(x => x.key === 'signature') ? $api('/workforce/signature/options') : Promise.reject(new Error('no right'))])
  overviewData.value = { policies: tp.status === 'fulfilled' ? tp.value : null, signature: sig.status === 'fulfilled' ? sig.value : null }
}
const contextChips = computed(() => [
  { key: 'company', icon: 'tabler-building', value: ctx.value.company_name },
  { key: 'market', icon: 'tabler-world', value: ctx.value.market_label || ctx.value.market_key },
  { key: 'jobdomain', icon: 'tabler-briefcase', value: ctx.value.jobdomain_label || ctx.value.jobdomain_key },
  { key: 'profile', icon: 'tabler-hierarchy-2', value: ctx.value.org_profile_label || t('hrSettings.noProfile') },
].filter(c => c.value))
const overview = computed(() => {
  const keys = sections.value.map(x => x.key)
  const tp = overviewData.value.policies
  const sig = overviewData.value.signature
  const missing = ctx.value.employer_identity?.missing || []
  const def = tp?.policies?.find(p => p.is_default)
  const own = (tp?.positions || []).filter(r => (r.assignments || []).length).length
  const rows = [
    { key: 'worktime', tone: 'primary', status: t('hrSettings.overview.worktime'), hint: t('hrSettings.overview.worktimeHint') },
    { key: 'timetracking', tone: 'info', status: tp ? (def?.name || t('timePolicy.builtinName')) : '—', hint: tp ? t('hrSettings.overview.timetrackingHint', { own, total: (tp.positions || []).length, ex: (tp.exceptions || []).length }) : '' },
    { key: 'contract', tone: missing.length ? 'warning' : 'success', status: missing.length ? t('hrSettings.overview.identityMissing', { n: missing.length }) : t('hrSettings.overview.identityOk'), hint: t('hrSettings.overview.contractHint') },
    { key: 'signature', tone: sig && !sig.provider_dev_only ? 'success' : 'warning', status: sig ? (sig.provider_dev_only ? t('hrSettings.overview.signatureTest') : t('hrSettings.overview.signatureReady', { p: sig.provider })) : '—', hint: sig ? t(sig.provider_certified ? 'hrSettings.overview.certified' : 'hrSettings.overview.notCertified') : '' },
  ]

  return rows.filter(r => keys.includes(r.key))
})

onMounted(() => { load(); loadWeekStart(); loadOverview() })
</script>

<template>
  <div>
    <SettingsReturnLink /> <!-- ADR-781 -->
    <AppPageHeader
      :title="t('hrSettings.title')"
      :description="t('hrSettings.subtitle')"
    />

    <VSkeletonLoader
      v-if="loading"
      type="card"
    />

    <VAlert
      v-if="!loading && data && !canManage"
      type="info"
      variant="tonal"
      icon="tabler-eye"
      class="mb-4"
      data-test="workforce-settings-readonly"
    >
      {{ t('hrSettings.readOnlyNotice') }}
    </VAlert>

    <VCard v-if="!loading && data">
      <VTabs
        v-model="currentTab"
        class="border-b"
        show-arrows
      >
        <VTab
          v-for="s in sections"
          :key="s.key"
          :value="s.key"
        >
          <VIcon
            :icon="SECTION_ICON[s.key]"
            start
          />
          {{ t('hrSettings.sections.' + s.key) }}
        </VTab>
      </VTabs>

      <VCardText>
        <VWindow v-model="currentTab">
          <!-- Général -->
          <VWindowItem value="general">
            <!-- ADR-886 — Général = synthèse : le contexte en une ligne, puis l'état réel de chaque réglage -->
            <div class="d-flex flex-wrap gap-2 mb-5">
              <VChip
                v-for="c in contextChips"
                :key="c.key"
                label
                :prepend-icon="c.icon"
              >
                {{ c.value }}
              </VChip>
            </div>
            <!-- ADR-891 — standard Leezr cards (card-grid + lzr-card--flat), no page-specific card style -->
            <VRow
              class="card-grid card-grid-xs mb-4"
              data-test="hr-settings-overview"
            >
              <VCol
                v-for="o in overview"
                :key="o.key"
                cols="12"
                sm="6"
                lg="3"
              >
                <VCard
                  class="lzr-card lzr-card--flat"
                  link
                  :data-test="`hr-overview-${o.key}`"
                  @click="currentTab = o.key"
                >
                  <VCardItem>
                    <template #prepend>
                      <VAvatar
                        :color="o.tone"
                        variant="tonal"
                        rounded
                      >
                        <VIcon :icon="SECTION_ICON[o.key]" />
                      </VAvatar>
                    </template>
                    <VCardTitle class="text-body-1 font-weight-medium text-wrap">
                      {{ t(`hrSettings.sections.${o.key}`) }}
                    </VCardTitle>
                    <template #append>
                      <VIcon
                        icon="tabler-chevron-right"
                        size="18"
                        class="text-disabled"
                      />
                    </template>
                  </VCardItem>
                  <VCardText class="pt-0">
                    <div class="text-body-2 text-high-emphasis">
                      {{ o.status }}
                    </div>
                    <div
                      v-if="o.hint"
                      class="text-caption text-medium-emphasis mt-1"
                    >
                      {{ o.hint }}
                    </div>
                  </VCardText>
                </VCard>
              </VCol>
            </VRow>
            <!-- W-G4B : premier jour de semaine (préférence Company) -->
            <VDivider class="my-4" />
            <div class="text-subtitle-1 font-weight-medium mb-1">
              {{ t('workforceSettings.weekStart.title') }}
            </div>
            <p class="text-body-2 text-medium-emphasis mb-2">
              {{ t('workforceSettings.weekStart.hint') }}
            </p>
            <div class="d-flex gap-3 align-center flex-wrap mb-4" style="max-inline-size: 440px;">
              <AppSelect
                v-model="weekStart"
                :items="weekStartOptions"
                density="compact"
                style="max-inline-size: 280px;"
                :disabled="!can('workforce.manage')"
                data-test="week-start-select"
              />
              <VBtn
                v-if="canManage"
                color="primary"
                size="small"
                :loading="weekStartSaving"
                @click="saveWeekStart"
              >
                {{ t('common.save') }}
              </VBtn>
            </div>

            <VBtn
              v-if="canManage"
              variant="tonal"
              prepend-icon="tabler-wand"
              @click="go('/company/workforce/onboarding')"
            >
              {{ t('workforceOnboarding.launch') }}
            </VBtn>
          </VWindowItem>

          <!-- Temps de travail & pauses (éditable, avec provenance) -->
          <VWindowItem value="worktime">
            <!-- ADR-802 : UN seul formulaire — le même composant que l'étape « Temps de travail » de l'assistant ;
                 le détail ne montre que les règles que ce formulaire ne gère pas (pas de doublon). -->
            <WorkingTimeSetup
              :read-only="!canManage"
              :only="['rhythm', 'rest', 'hours', 'behavior']"
              @loaded="keys => (setupKeys = keys)"
            />
            <VExpansionPanels
              v-if="setupKeys"
              class="mt-6"
              data-test="worktime-advanced"
            >
              <VExpansionPanel :title="t('hrSettings.advancedRules')">
                <VExpansionPanelText>
                  <p class="text-body-2 text-medium-emphasis mb-2">
                    {{ t('hrSettings.advancedRulesIntro') }}
                  </p>
                  <h6 class="text-h6 mt-4 mb-2">
                    {{ t('hrSettings.sections.worktime') }}
                  </h6>
                  <WorkforceRulesSection
                    domain="work-time"
                    :exclude="setupKeys"
                    :read-only="!canManage"
                  />
                  <h6 class="text-h6 mt-6 mb-2">
                    {{ t('hrSettings.breaks') }}
                  </h6>
                  <WorkforceRulesSection
                    domain="breaks"
                    :exclude="setupKeys"
                    :read-only="!canManage"
                  />
                </VExpansionPanelText>
              </VExpansionPanel>
            </VExpansionPanels>
          </VWindowItem>

          <!-- ADR-916 — changements de la convention : automatiques, en vérification juridique, à décider -->
          <VWindowItem value="convention">
            <!-- ADR-919 : the convention is chosen HERE only (section A of the same component) -->
            <WorkingTimeSetup
              :read-only="!canManage"
              :only="['framework']"
              class="mb-6"
            />
            <!-- ADR-921 : where each rule comes from ; inherited values follow the convention by themselves -->
            <!-- ADR-922 : the compliance configuration the company received (operational parameters, controls) -->
            <!-- ADR-931 : ONE list « Votre configuration » (resolved parameters + the company's own settings on the same rows) -->
            <ConventionCompliance :can-manage="canManage" />
            <ConventionChangesSection :can-manage="canManage" />
          </VWindowItem>

          <!-- ADR-870 — Suivi du temps (politiques Company / poste / collaborateur) -->
          <VWindowItem value="timetracking">
            <TimeTrackingSection />
            <ActsSection />
          </VWindowItem>

          <!-- Contrats de travail (W-CONTRACT-3B) — visible si module Contract actif -->
          <VWindowItem value="contract">
            <ContractSettingsSection :employer-identity="ctx.employer_identity || {}" />
          </VWindowItem>

          <!-- Signature électronique (W-SIGNATURE-1) — visible si module Signature actif -->
          <VWindowItem value="signature">
            <SignatureSettingsSection />
          </VWindowItem>
        </VWindow>
      </VCardText>
    </VCard>
  </div>
</template>

