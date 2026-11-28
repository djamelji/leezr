<script setup>
// ADR-918 (O7) — the conventions side of ONE JobDomain : its activity codes (data the discovery reads), the conventions
// discovered from the SHARED legal referential (evidence, legal coverage — read, never copied), and its CONDITIONAL
// preset recommendations (convention, categories, dates). ADR-919 : `part` = « discovery » (JobDomain › Conventions) or
// « links » (JobDomain › Presets : variants by convention, category and territory, chosen in lists — never free text).
import { $platformApi } from '@/utils/platformApi'
import { useAppToast } from '@/composables/useAppToast'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'

const props = defineProps({ jobdomainId: { type: Number, required: true }, part: { type: String, default: 'discovery' } })
const emit = defineEmits(['loaded'])
const { t } = useI18n()
const { toast } = useAppToast()
const data = ref(null)
const codes = ref('')
const market = ref('FR')
const busy = ref(false)
const link = ref({ kind: 'planning', family_key: null, convention_collective_id: null, categories: [], subdivision_key: null })
const KINDS = ['rbac', 'organization', 'requirements', 'planning']

// lists for the variant form : published families, categories of the chosen convention, territories of the market
const families = ref([])
const legal = ref(null)
const subdivisions = ref([])

const load = async () => {
  data.value = await $platformApi(`/jobdomains/${props.jobdomainId}/conventions`).catch(() => null)
  codes.value = ((data.value?.activity_codes || {})[market.value] || []).join(', ')
  emit('loaded', data.value)
}

onMounted(async () => {
  await load()
  if (props.part !== 'links') return
  // ADR-919 : only what the reader may read is asked (categories and territories need a Market right)
  const auth = usePlatformAuthStore()
  const marketRead = ['view_markets', 'manage_markets', 'publish_market_rules'].some(k => auth.hasPermission(k))
  ;[families.value, legal.value, subdivisions.value] = await Promise.all([
    $platformApi('/presets').then(r => (r.presets || []).filter(p => p.status === 'published')).catch(() => []),
    marketRead ? $platformApi('/rule-governance/conventions').catch(() => null) : null,
    marketRead ? $platformApi(`/markets/${market.value}/geography`).then(g => g.subdivisions || []).catch(() => []) : [],
  ])
})

const familyItems = computed(() => [...new Map(families.value.filter(f => f.kind === link.value.kind).map(f => [f.family_key, { value: f.family_key, title: f.label || f.family_key }])).values()])

const relevant = computed(() => {
  const ids = data.value?.relevant_ids || []
  const named = Object.values(data.value?.markets || {}).flat()

  return ids.map(id => ({ value: id, title: named.find(c => c.id === id)?.name || (legal.value?.conventions || []).find(c => c.id === id)?.name || `#${id}` }))
})

const categoryItems = computed(() => ((legal.value?.conventions || []).find(c => c.id === link.value.convention_collective_id)?.categories || [])
  .filter(k => !k.archived_at).map(k => ({ value: k.key, title: k.label })))

const conventionName = id => relevant.value.find(c => c.value === id)?.title

const candidates = computed(() => (data.value?.markets || {})[market.value] || [])
const LEGAL = { validated: 'success', partially_validated: 'warning', not_validated: 'secondary', no_rules: 'secondary' }
const err = e => e?.data?.message || Object.values(e?.data?.errors || {})[0]?.[0] || t('common.error')

const saveCodes = async () => {
  busy.value = true
  try {
    const all = { ...(data.value?.activity_codes || {}) }

    all[market.value] = codes.value.split(/[\s,;]+/).map(c => c.trim()).filter(Boolean)
    await $platformApi(`/jobdomains/${props.jobdomainId}/conventions/activity-codes`, { method: 'PUT', body: { activity_codes: all } })
    toast(t('jobdomainConventions.saved'), 'success'); await load()
  } catch (e) { toast(err(e), 'error') } finally { busy.value = false }
}

const refresh = async () => {
  busy.value = true
  try {
    const r = await $platformApi(`/jobdomains/${props.jobdomainId}/conventions/refresh`, { method: 'POST', body: { market_key: market.value } })

    toast(t('jobdomainConventions.refreshed', { status: r.status }), r.status === 'succeeded' ? 'success' : 'warning'); await load()
  } catch (e) { toast(err(e), 'error') } finally { busy.value = false }
}

const addLink = async () => {
  busy.value = true
  try {
    await $platformApi(`/jobdomains/${props.jobdomainId}/conventions/links`, { method: 'POST', body: { kind: link.value.kind, family_key: link.value.family_key,
      convention_collective_id: link.value.convention_collective_id, categories: link.value.categories.length ? link.value.categories : null,
      subdivision_key: link.value.subdivision_key || null, market_key: market.value } })
    toast(t('jobdomainConventions.linkAdded'), 'success'); link.value = { ...link.value, family_key: null, categories: [] }; await load()
  } catch (e) { toast(err(e), 'error') } finally { busy.value = false }
}

const removeLink = async id => {
  try { await $platformApi(`/jobdomains/${props.jobdomainId}/conventions/links/${id}`, { method: 'DELETE' }); await load() } catch (e) { toast(err(e), 'error') }
}
</script>

<template>
  <div data-test="jobdomain-conventions">
    <template v-if="part === 'discovery'">
      <VCard class="mb-6">
        <VCardItem
          :title="t('jobdomainConventions.codesTitle')"
          :subtitle="t('jobdomainConventions.codesHint')"
        />
        <VCardText class="d-flex flex-wrap gap-3 align-start">
          <AppSelect
            v-model="market"
            :items="Object.keys(data?.markets || { FR: [] })"
            :label="t('jobdomainConventions.market')"
            style="max-inline-size: 140px;"
            @update:model-value="load"
          />
          <AppTextField
            v-model="codes"
            :label="t('jobdomainConventions.codes')"
            placeholder="49.41A, 52.10B"
            class="flex-grow-1"
            data-test="jd-activity-codes"
          />
          <VBtn
            v-platform-can="'manage_jobdomains'"
            :loading="busy"
            class="mt-sm-6"
            @click="saveCodes"
          >
            {{ t('common.save') }}
          </VBtn>
        </VCardText>
      </VCard>

      <VCard class="mb-6">
        <VCardItem
          :title="t('jobdomainConventions.discoveredTitle')"
          :subtitle="t('jobdomainConventions.discoveredHint')"
        >
          <template #append>
            <VBtn
              v-platform-can="'manage_jobdomains'"
              size="small"
              variant="tonal"
              :disabled="!data?.registry_enabled"
              :loading="busy"
              data-test="jd-conventions-refresh"
              @click="refresh"
            >
              {{ t('jobdomainConventions.refresh') }}
            </VBtn>
          </template>
        </VCardItem>
        <VTable density="comfortable">
          <thead>
            <tr>
              <th>{{ t('jobdomainConventions.convention') }}</th>
              <th>{{ t('jobdomainConventions.evidence') }}</th>
              <th>{{ t('jobdomainConventions.legal') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="c in candidates"
              :key="c.id"
            >
              <td>
                <div class="font-weight-medium">
                  {{ c.name }}
                </div>
                <div class="text-body-2 text-disabled">
                  IDCC {{ c.idcc }}<span v-if="!c.active"> · {{ t('jobdomainConventions.inactive') }}</span>
                </div>
              </td>
              <td class="text-body-2">
                <div v-if="c.origins.includes('curated')">
                  {{ t('jobdomainConventions.curated') }}
                </div>
                <div
                  v-for="(o, code) in c.observed"
                  :key="code"
                >
                  {{ t('jobdomainConventions.observed', { code, share: Math.round(o.share * 100), sample: o.sample }) }}
                </div>
              </td>
              <td>
                <VChip
                  size="small"
                  label
                  variant="tonal"
                  :color="LEGAL[c.legal_status] || 'secondary'"
                >
                  {{ t('jobdomainConventions.legalStatus.' + c.legal_status, { v: c.rules_validated, n: c.rules_validated + c.rules_to_review }) }}
                </VChip>
              </td>
            </tr>
            <tr v-if="!candidates.length">
              <td
                colspan="3"
                class="text-disabled"
              >
                {{ t('jobdomainConventions.none') }}
              </td>
            </tr>
          </tbody>
        </VTable>
      </VCard>
    </template>
    <VCard v-else>
      <VCardItem
        :title="t('jobdomainConventions.linksTitle')"
        :subtitle="t('jobdomainConventions.linksHint')"
      />
      <VCardText>
        <VList
          v-if="(data?.conditional_links || []).length"
          class="border rounded mb-4"
        >
          <VListItem
            v-for="l in data.conditional_links"
            :key="l.id"
          >
            <VListItemTitle>{{ t(`jobdomainExperience.family.${l.kind}`) }} · {{ families.find(f => f.family_key === l.family_key)?.label || l.family_key }}</VListItemTitle>
            <VListItemSubtitle>
              {{ [l.convention, (l.categories || []).join(', '), l.subdivision_key, l.effective_from].filter(Boolean).join(' · ') }}
            </VListItemSubtitle>
            <template #append>
              <IconBtn
                v-platform-can="'manage_jobdomains'"
                :aria-label="t('jobdomainConventions.remove')"
                @click="removeLink(l.id)"
              >
                <VIcon icon="tabler-x" />
              </IconBtn>
            </template>
          </VListItem>
        </VList>
        <div
          v-platform-can="'manage_jobdomains'"
          class="d-flex flex-wrap gap-3 align-start"
        >
          <AppSelect
            v-model="link.kind"
            :items="KINDS.map(k => ({ value: k, title: t(`jobdomainExperience.family.${k}`) }))"
            :label="t('jobdomainConventions.kind')"
            style="max-inline-size: 220px;"
            data-test="jd-link-kind"
            @update:model-value="link.family_key = null"
          />
          <AppSelect
            v-model="link.family_key"
            :items="familyItems"
            :label="t('jobdomainConventions.family')"
            :no-data-text="t('jobdomainConventions.noFamily')"
            style="min-inline-size: 240px;"
            data-test="jd-link-family"
          />
          <AppSelect
            v-model="link.convention_collective_id"
            :items="relevant"
            :label="t('jobdomainConventions.convention')"
            clearable
            style="min-inline-size: 240px;"
            data-test="jd-link-convention"
            @update:model-value="link.categories = []"
          />
          <AppSelect
            v-model="link.categories"
            :items="categoryItems"
            :label="t('jobdomainConventions.categories')"
            :disabled="!categoryItems.length"
            multiple
            chips
            clearable
            style="min-inline-size: 220px;"
            data-test="jd-link-categories"
          />
          <AppSelect
            v-if="subdivisions.length"
            v-model="link.subdivision_key"
            :items="subdivisions.map(d => ({ value: d.key, title: d.name || d.key }))"
            :label="t('jobdomainConventions.territory')"
            clearable
            style="min-inline-size: 200px;"
          />
          <VBtn
            :disabled="!link.family_key || (!link.convention_collective_id && !link.categories.length && !link.subdivision_key)"
            data-test="jd-link-add"
            :loading="busy"
            class="mt-sm-6"
            @click="addLink"
          >
            {{ t('jobdomainConventions.add') }}
          </VBtn>
        </div>
      </VCardText>
    </VCard>
  </div>
</template>
