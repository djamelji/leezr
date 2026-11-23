<script setup>
// ADR-880 — Platform › Market › Règles : règles datées du marché (paie, temps de travail, suivi du temps) et leurs
// versions. Rien n'est modifié dans le passé : on publie une NOUVELLE version, au plus tôt demain, avec sa source, après
// simulation de l'impact (entreprises du marché, version remplacée). Les références légales restent alignées sur le code.
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import AppDrawer from '@/components/app/AppDrawer.vue'
import { useAppToast } from '@/composables/useAppToast'
import { $platformApi } from '@/utils/platformApi'

const props = defineProps({ marketKey: { type: String, required: true } })
const { t } = useI18n()
const { toast } = useAppToast()

const data = ref(null)
const failed = ref(false)
const domainFilter = ref(null)
async function load() {
  try { data.value = await $platformApi(`/markets/${props.marketKey}/rules`); failed.value = false }
  catch { failed.value = true }
}
onMounted(load)

const domains = computed(() => [...new Set((data.value?.rules || []).map(r => r.domain))])
const rules = computed(() => (data.value?.rules || []).filter(r => !domainFilter.value || r.domain === domainFilter.value))
const inForce = r => r.versions.find(v => v.id === r.in_force_id)
const show = v => Object.entries(v || {}).map(([k, x]) => `${k}: ${Array.isArray(x) ? x.join(', ') : x}`).join(' · ')
const tone = s => ({ in_force: 'success', scheduled: 'info', past: 'secondary' })[s]

// new version
const drawer = ref(false)
const form = ref({})
const preview = ref(null)
const formError = ref('')
function openVersion(r) {
  const cur = inForce(r)?.value || r.versions[0]?.value || {}
  form.value = { domain: r.domain, rule_key: r.rule_key, valueText: JSON.stringify(cur, null, 2), effective_from: new Date(Date.now() + 864e5).toISOString().slice(0, 10), reference: '' }
  preview.value = null
  formError.value = ''
  drawer.value = true
}
const body = () => ({ domain: form.value.domain, rule_key: form.value.rule_key, value: JSON.parse(form.value.valueText), effective_from: form.value.effective_from, reference: form.value.reference })
async function simulate() {
  formError.value = ''
  try { preview.value = await $platformApi(`/markets/${props.marketKey}/rules/simulate`, { method: 'POST', body: body() }) }
  catch (e) { formError.value = e instanceof SyntaxError ? t('marketRules.badJson') : (Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')) }
}
async function publish() {
  try { await $platformApi(`/markets/${props.marketKey}/rules`, { method: 'POST', body: body() }); drawer.value = false; toast(t('marketRules.published'), 'success'); await load() }
  catch (e) { formError.value = Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error') }
}
</script>

<template>
  <VCard data-test="market-rules">
    <VCardItem>
      <VCardTitle>{{ t('marketRules.title') }}</VCardTitle>
      <VCardSubtitle>{{ t('marketRules.hint', { n: data?.companies ?? 0 }) }}</VCardSubtitle>
    </VCardItem>
    <VAlert
      v-if="failed"
      type="error"
      variant="tonal"
      class="ma-4"
    >
      {{ t('common.error') }}
    </VAlert>
    <template v-else-if="data">
      <div class="d-flex flex-wrap gap-2 px-6 pb-2">
        <VChip
          :color="!domainFilter ? 'primary' : undefined"
          size="small"
          @click="domainFilter = null"
        >
          {{ t('marketRules.all') }}
        </VChip>
        <VChip
          v-for="d in domains"
          :key="d"
          :color="domainFilter === d ? 'primary' : undefined"
          size="small"
          @click="domainFilter = d"
        >
          {{ d }}
        </VChip>
      </div>
      <VList lines="three">
        <VListItem
          v-for="r in rules"
          :key="`${r.domain}|${r.rule_key}`"
          :data-test="`market-rule-${r.rule_key}`"
        >
          <VListItemTitle class="d-flex align-center gap-2 flex-wrap">
            <code>{{ r.rule_key }}</code>
            <span class="text-caption text-medium-emphasis">{{ r.domain }}</span>
          </VListItemTitle>
          <div
            v-for="v in r.versions"
            :key="v.id"
            class="d-flex align-center gap-2 flex-wrap text-body-2 mt-1"
          >
            <AppStatusChip
              :tone="tone(v.state)"
              :label="t(`marketRules.state.${v.state}`)"
            />
            <span>{{ show(v.value) }}</span>
            <span class="text-medium-emphasis">· {{ t('marketRules.from', { date: v.effective_from }) }}<span v-if="v.effective_until"> → {{ v.effective_until }}</span> · {{ v.source }}<span v-if="v.reference"> · {{ v.reference }}</span></span>
          </div>
          <template #append>
            <VBtn
              size="small"
              variant="tonal"
              data-test="market-rule-new-version"
              @click="openVersion(r)"
            >
              {{ t('marketRules.newVersion') }}
            </VBtn>
          </template>
        </VListItem>
      </VList>
    </template>

    <AppDrawer
      v-model="drawer"
      :title="t('marketRules.newVersionOf', { rule: form.rule_key })"
    >
      <div class="d-flex flex-column gap-4">
        <AppTextarea
          v-model="form.valueText"
          rows="6"
          :label="t('marketRules.value')"
          class="font-monospace"
        />
        <AppTextField
          v-model="form.effective_from"
          type="date"
          :label="t('marketRules.effectiveFrom')"
          :hint="t('marketRules.noPast')"
          persistent-hint
        />
        <AppTextField
          v-model="form.reference"
          :label="t('marketRules.reference')"
          data-test="market-rule-reference"
        />
        <VAlert
          v-if="preview"
          type="info"
          variant="tonal"
          density="compact"
          data-test="market-rule-impact"
        >
          {{ t('marketRules.impact', { n: preview.companies, date: preview.effective_from }) }}
        </VAlert>
        <VAlert
          v-if="formError"
          type="error"
          variant="tonal"
          density="compact"
        >
          {{ formError }}
        </VAlert>
        <div class="d-flex gap-2">
          <VBtn
            variant="tonal"
            data-test="market-rule-simulate"
            @click="simulate"
          >
            {{ t('marketRules.simulate') }}
          </VBtn>
          <VBtn
            color="primary"
            :disabled="!preview || !form.reference"
            data-test="market-rule-publish"
            @click="publish"
          >
            {{ t('marketRules.publish') }}
          </VBtn>
        </div>
      </div>
    </AppDrawer>
  </VCard>
</template>
