<script setup>
import AppStatusText from '@/components/app/AppStatusText.vue'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { $platformApi } from '@/utils/platformApi'

// M-C.2 (2026-12-14) — one company's compatibility with its job domain (people, requirements, modules) and what it
// must provide, read only. Shared by the job domain's Advanced section (pick a company of the domain) and the
// Company record (its own company) : one report, never a typed identifier. The requirements are read only with
// their right (manage_jobdomains or presets.preview_company) — no refused request.
const props = defineProps({ companyId: { type: [Number, String], default: null } })

const { t } = useI18n()
const auth = usePlatformAuthStore()
const report = ref(null)
const companyReq = ref(null)
const loading = ref(false)

const load = async cid => {
  report.value = null
  companyReq.value = null
  if (!cid) return
  loading.value = true
  try {
    const canReq = auth.hasPermission('manage_jobdomains') || auth.hasPermission('presets.preview_company')

    ;[report.value, companyReq.value] = await Promise.all([
      $platformApi(`/companies/${cid}/jobdomain-compatibility`),
      canReq ? $platformApi(`/companies/${cid}/company-requirements`).catch(() => null) : null,
    ])
  }
  finally { loading.value = false }
}

watch(() => props.companyId, load, { immediate: true })
defineExpose({ loading })
</script>

<template>
  <div data-test="company-jobdomain-report">
    <VProgressLinear
      v-if="loading"
      indeterminate
      class="mt-2"
    />
    <template v-if="report">
      <div class="d-flex flex-wrap gap-4 mt-4">
        <div
          v-for="(n, c) in report.summary"
          :key="c"
          class="jd-stat"
        >
          <div class="text-h5">
            {{ n }}
          </div>
          <div class="text-body-2 text-medium-emphasis">
            {{ t(`jobdomainProfile.summary.${c}`) }}
          </div>
        </div>
      </div>
      <div class="jd-row mt-2">
        <div class="flex-grow-1 text-body-2">
          <div>{{ t('jobdomainProfile.reportPeople', report.people) }}</div>
          <div v-if="report.people.position_role_pairs.length">
            {{ t('jobdomainProfile.reportPairs') }} {{ report.people.position_role_pairs.map(p => `${p.pair} (${p.count})`).join(' · ') }}
          </div>
          <div>{{ t('jobdomainProfile.reportRequirements', { historical: report.requirements.historical, parallel: report.requirements.parallel_required, matches: report.requirements.matches, differences: report.requirements.differences }) }}</div>
          <div v-if="report.modules.ambiguous.length">
            {{ t('jobdomainProfile.reportModules', { list: report.modules.ambiguous.join(', ') }) }}
          </div>
        </div>
      </div>
      <VAlert
        type="info"
        variant="tonal"
        density="compact"
        class="mt-2"
      >
        {{ t('jobdomainProfile.reportGuarantee') }}
      </VAlert>
      <template v-if="companyReq">
        <div
          class="text-overline mt-4"
          data-test="jd-company-requirements"
        >
          {{ t('jobdomainProfile.companyReqTitle') }}
        </div>
        <div class="text-body-2 text-medium-emphasis mb-1">
          {{ companyReq.legal_representative ? t('jobdomainProfile.legalRep', { name: companyReq.legal_representative.name }) : t('jobdomainProfile.legalRepNone') }}
        </div>
        <div
          v-for="it in companyReq.items"
          :key="it.subject + it.kind + it.code"
          class="jd-row"
        >
          <div class="flex-grow-1">
            <div class="text-body-2">
              {{ it.label }}<span
                v-if="it.required"
                class="text-error"
              > *</span> · {{ t(`presetEditor.subject.${it.subject}`) }} · {{ it.kind === 'document' ? t('presetEditor.document') : t('presetEditor.field') }}
            </div>
            <div class="text-body-2 text-medium-emphasis">
              {{ t('jobdomainProfile.why') }} {{ it.sources.map(src => src.type === 'registry' ? `${src.source} ${src.ref || ''} ${src.version ? 'v' + src.version : ''}`.trim() : t('jobdomainProfile.historicalActivation')).join(' · ') }}
            </div>
          </div>
          <AppStatusText
            :tone="it.state === 'provided' ? 'success' : (it.required ? 'warning' : 'info')"
            :text="t(`jobdomainProfile.reqState.${it.state}`)"
          />
        </div>
      </template>
    </template>
  </div>
</template>

<style scoped>
.jd-row { display: flex; align-items: center; gap: 12px; padding-block: 10px; flex-wrap: wrap; }
.jd-row + .jd-row { border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); }
.jd-stat { min-inline-size: 110px; }
</style>
