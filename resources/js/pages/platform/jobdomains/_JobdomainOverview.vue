<script setup>
// ADR-921 — Vue d'ensemble d'un métier qui s'entretient seul : état de préparation, conventions trouvées, presets,
// modules et fonctions préparés, sociétés concernées, dernière veille, exceptions. La validation juridique se fait ici,
// sur les conventions du métier, pour les relecteurs habilités (référentiel partagé en arrière-plan).
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { formatDate } from '@/utils/datetime'
import ConventionLegal from './_ConventionLegal.vue'

const props = defineProps({ data: { type: Object, required: true }, busy: { type: String, default: null } })
const emit = defineEmits(['prepare', 'watch', 'go'])
const { t } = useI18n()
const auth = usePlatformAuthStore()
const canManage = computed(() => auth.hasPermission('manage_jobdomains'))
const canReadLegal = computed(() => ['view_markets', 'manage_markets', 'publish_market_rules', 'review_market_rules_legal'].some(p => auth.hasPermission(p)))
const reviewing = ref(null)

const STATE = { ready: 'success', partial: 'warning', attention: 'error' }
const d = computed(() => props.data)

const kpis = computed(() => [
  { key: 'conventions', icon: 'tabler-scale', color: 'primary', value: d.value.conventions.filter(c => c.found).length, hint: t('jobdomainAuto.kpi.conventionsHint', { n: d.value.conventions.filter(c => !c.found).length }) },
  { key: 'presets', icon: 'tabler-stack-2', color: 'info', value: d.value.presets.filter(p => p.published).length, hint: t('jobdomainAuto.kpi.presetsHint', { n: d.value.presets.filter(p => p.conditional).length }) },
  { key: 'modules', icon: 'tabler-puzzle', color: 'success', value: d.value.modules.start.length + d.value.modules.recommended.length, hint: t('jobdomainAuto.kpi.modulesHint', { n: d.value.modules.start.length }) },
  { key: 'functions', icon: 'tabler-hierarchy-2', color: 'secondary', value: d.value.conventions.reduce((s, c) => s + c.functions, 0), hint: t('jobdomainAuto.kpi.functionsHint') },
  { key: 'companies', icon: 'tabler-building', color: 'warning', value: d.value.companies.total, hint: t('jobdomainAuto.kpi.companiesHint', { n: d.value.companies.confirmed }) },
  { key: 'exceptions', icon: 'tabler-alert-triangle', color: d.value.exceptions.length ? 'error' : 'success', value: d.value.exceptions.length, hint: t('jobdomainAuto.kpi.exceptionsHint') },
])

const when = iso => (iso ? formatDate(iso.slice(0, 10)) : t('jobdomainAuto.never'))
</script>

<template>
  <div data-test="jd-overview">
    <VCard class="mb-6">
      <VCardText class="d-flex flex-wrap align-center gap-4">
        <VAvatar
          :color="STATE[d.readiness.state]"
          variant="tonal"
          size="48"
          rounded
        >
          <VIcon
            :icon="d.readiness.state === 'ready' ? 'tabler-circle-check' : 'tabler-progress'"
            size="28"
          />
        </VAvatar>
        <div class="flex-grow-1">
          <div class="text-h6">
            {{ t(`jobdomainAuto.state.${d.readiness.state}`) }}
          </div>
          <div class="text-body-2 text-medium-emphasis">
            {{ d.preparation ? t('jobdomainAuto.lastPreparation', { date: when(d.preparation.at) }) : t('jobdomainAuto.neverPrepared') }}
          </div>
          <!-- ADR-924 : « automatic » only when the watch is enabled, supervised and has succeeded recently -->
          <div
            v-if="d.automation"
            class="text-body-2 mt-1"
            :class="d.automation.automatic ? 'text-success' : (d.automation.state === 'failing' ? 'text-error' : 'text-warning')"
            :data-test="`jd-automation-${d.automation.state}`"
          >
            {{ t(`jobdomainAuto.automation.${d.automation.state}`, { date: when(d.automation.last_success_at || d.automation.last_run?.at), h: d.automation.max_age_hours }) }}
          </div>
          <VProgressLinear
            :model-value="d.readiness.score"
            :color="STATE[d.readiness.state]"
            height="6"
            rounded
            class="mt-2"
            style="max-inline-size: 420px;"
          />
        </div>
        <div
          v-if="canManage"
          class="d-flex gap-2 flex-wrap"
        >
          <VBtn
            variant="tonal"
            prepend-icon="tabler-refresh"
            :loading="busy === 'prepare'"
            data-test="jd-prepare"
            @click="emit('prepare')"
          >
            {{ t('jobdomainAuto.prepare') }}
          </VBtn>
          <VBtn
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-cloud-download"
            :disabled="!d.sources?.watch"
            :loading="busy === 'watch'"
            data-test="jd-watch"
            @click="emit('watch')"
          >
            {{ t('jobdomainAuto.watchNow') }}
          </VBtn>
        </div>
      </VCardText>
    </VCard>

    <VRow class="card-grid card-grid-xs mb-2">
      <VCol
        v-for="k in kpis"
        :key="k.key"
        cols="6"
        md="4"
        lg="2"
      >
        <VCard :data-test="`jd-kpi-${k.key}`">
          <VCardText>
            <VAvatar
              :color="k.color"
              variant="tonal"
              rounded
              size="36"
              class="mb-2"
            >
              <VIcon :icon="k.icon" />
            </VAvatar>
            <div class="text-h5">
              {{ k.value }}
            </div>
            <div class="text-body-2">
              {{ t(`jobdomainAuto.kpi.${k.key}`) }}
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ k.hint }}
            </div>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <VCard
      :title="t('jobdomainAuto.conventionsTitle')"
      :subtitle="t('jobdomainAuto.conventionsHint')"
      class="mt-4"
      data-test="jd-overview-conventions"
    >
      <VTable density="comfortable">
        <thead>
          <tr>
            <th>{{ t('jobdomainConventions.convention') }}</th>
            <th>{{ t('jobdomainAuto.col.origin') }}</th>
            <th>{{ t('jobdomainAuto.col.legal') }}</th>
            <th>{{ t('jobdomainAuto.col.companies') }}</th>
            <th v-if="canReadLegal" />
          </tr>
        </thead>
        <tbody>
          <template
            v-for="c in d.conventions"
            :key="c.id"
          >
            <tr>
              <td>
                <div class="font-weight-medium">
                  {{ c.name }}
                </div>
                <div class="text-caption text-disabled">
                  IDCC {{ c.idcc }} · {{ t('jobdomainAuto.texts', { n: c.texts }) }}
                </div>
              </td>
              <td class="text-body-2">
                {{ c.found ? t('jobdomainAuto.origin.found') : t('jobdomainAuto.origin.company') }}
                <div
                  v-for="(o, code) in (c.observed || {})"
                  :key="code"
                  class="text-caption text-medium-emphasis"
                >
                  {{ t('jobdomainConventions.observed', { code, share: Math.round(o.share * 100), sample: o.sample }) }}
                </div>
              </td>
              <td>
                <VChip
                  size="small"
                  label
                  variant="tonal"
                  :color="c.to_review ? 'warning' : (c.validated ? 'success' : 'secondary')"
                >
                  {{ t('jobdomainAuto.legal', { v: c.validated, n: c.provisions }) }}
                </VChip>
              </td>
              <td>{{ c.companies }}</td>
              <td
                v-if="canReadLegal"
                class="text-end"
              >
                <VBtn
                  v-if="c.provisions"
                  size="small"
                  variant="text"
                  :prepend-icon="reviewing === c.id ? 'tabler-chevron-up' : 'tabler-scale'"
                  :data-test="`jd-review-${c.id}`"
                  @click="reviewing = reviewing === c.id ? null : c.id"
                >
                  {{ t('jobdomainAuto.review') }}
                </VBtn>
              </td>
            </tr>
            <tr v-if="reviewing === c.id">
              <td
                :colspan="canReadLegal ? 5 : 4"
                class="pa-4"
              >
                <ConventionLegal :ids="[c.id]" />
              </td>
            </tr>
          </template>
          <tr v-if="!d.conventions.length">
            <td
              colspan="5"
              class="text-disabled"
            >
              {{ t('jobdomainAuto.noConvention') }}
            </td>
          </tr>
        </tbody>
      </VTable>
      <VCardText class="text-caption text-medium-emphasis">
        {{ t('jobdomainAuto.indexOnly') }}
      </VCardText>
    </VCard>
  </div>
</template>
