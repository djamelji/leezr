<script setup>
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import { usePlatformSettingsStore } from '@/modules/platform-admin/settings/settings.store'
import { useAppToast } from '@/composables/useAppToast'

definePage({
  name: 'platform-modules-key', // ADR-821 : sections dans le chemin (/platform/modules/{key}/{section})
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.modules',
    permission: ['manage_modules', 'view_modules'],
    navActiveLink: 'platform-catalog-tab',
  },
})

const { t, te } = useI18n()
// ADR-821 — fiche module en sections routées : Général · Fonctionnalités · Dépendances · Permissions ·
// Commercialisation · Sociétés · Avancé (éditeur technique).
const SECTIONS = [
  { key: 'general', icon: 'tabler-id' }, { key: 'features', icon: 'tabler-apps' }, { key: 'dependencies', icon: 'tabler-hierarchy' },
  { key: 'permissions', icon: 'tabler-shield-lock' }, { key: 'commercial', icon: 'tabler-receipt' }, { key: 'companies', icon: 'tabler-building' },
  { key: 'advanced', icon: 'tabler-code' },
]
const section = computed(() => (SECTIONS.some(x => x.key === route.params.tab) ? route.params.tab : 'general'))

// ADR-842 (M5, UXP-14) — a section with nothing to show is not offered as a tab (its address still opens it,
// with its empty state) : a simple module shows General · Commercial · Companies · Advanced.
const has = v => Array.isArray(v) ? v.length > 0 : Boolean(v && Object.keys(v).length)
const visibleSections = computed(() => SECTIONS.filter(sec => {
  const m = mod.value
  if (!m) return true
  if (sec.key === 'features') return has(m.nav_items) || has(m.contributions) || has(m.data_needs) || has(m.setup_steps)
  if (sec.key === 'dependencies') return has(m.requires_all) || has(m.dependents_all)
  if (sec.key === 'permissions') return has(m.permissions)

  return true
}))
const { moduleName } = useCatalogText()
const route = useRoute()
const router = useRouter()
const settingsStore = usePlatformSettingsStore()
const { toast } = useAppToast()

const isLoading = ref(true)
const isSaving = ref(false)
const togglingGlobal = ref(false)
const showExpertMode = ref(false)
const companiesLoaded = ref(false)

// Profile data (read-only manifest)
const mod = ref(null)
const dependents = ref([])
const companies = ref([])
const compatibleJobdomainsDetail = ref(null)
const includedByJobdomains = ref([])
const availableJobdomains = ref([])

// Editable platform config (ADR-206: addon_pricing replaces pricing_mode/model/metric/params)
const platformConfig = ref({
  is_listed: false,
  is_sellable: false,
  show_as_upcoming: false,
  addon_pricing: null,
  settings_schema: null,
  notes: null,
  display_name_override: null,
  description_override: null,
  min_plan_override: null,
  sort_order_override: null,
  compatible_jobdomains_override: null,
  icon_type: null,
  icon_name: null,
})

// ADR-206: Addon pricing UI state (flattened for form ergonomics)
const addonEnabled = ref(false)
const pricingModel = ref(null)
const pricingMetric = ref(null)

// Manifest defaults (for persistent hints on override fields)
const manifestDefaults = ref({
  name: '',
  description: '',
  min_plan: null,
  sort_order: 0,
  compatible_jobdomains: null,
})

// ADR-209: Hydration guard — prevents pricingModel watcher from resetting fields during load
const hydrating = ref(false)

// Snapshot for dirty detection
const originalConfigSnapshot = ref('')

// Structured pricing refs
const flatPrice = ref(null)
const planFlatPrices = ref({ starter: null, pro: null, business: null })
const perSeatIncluded = ref({ starter: null, pro: null, business: null })
const perSeatOverage = ref({ starter: null, pro: null, business: null })
const usageUnitPrice = ref(null)
const tiers = ref([{ up_to: null, price: null }])

// Expert mode JSON refs
const expertPricingJson = ref('{}')
const expertSchemaJson = ref('{}')
const expertPricingError = ref('')
const expertSchemaError = ref('')

// ─── Options (user-friendly labels) ─────────────────
const pricingStructureOptions = computed(() => [
  { title: t('platformModules.fixedPrice'), value: 'flat' },
  { title: t('platformModules.priceVariesByPlan'), value: 'plan_flat' },
  { title: t('platformModules.perActiveUser'), value: 'per_seat' },
  { title: t('platformModules.usageBased'), value: 'usage' },
  { title: t('platformModules.tieredPricing'), value: 'tiered' },
])

const pricingUnitOptions = computed(() => [
  { title: t('platformModules.notUsageBased'), value: 'none' },
  { title: t('platformModules.perActiveUser'), value: 'users' },
  { title: t('platformModules.perShipment'), value: 'shipments' },
  { title: t('platformModules.perSmsSent'), value: 'sms' },
  { title: t('platformModules.perApiCall'), value: 'api_calls' },
  { title: t('platformModules.perGbStored'), value: 'storage_gb' },
])

// ─── Computed: is pricing editor active? ────────────
const isPricingActive = computed(() => addonEnabled.value)

// ADR-206: Core/internal modules cannot have addon pricing
const canHaveAddonPricing = computed(() => {
  if (!mod.value) return false
  return mod.value.type !== 'core' && mod.value.type !== 'internal'
})

// Metric should only show for usage/tiered models
const showMetricSelector = computed(() => {
  const m = pricingModel.value

  return isPricingActive.value && (m === 'usage' || m === 'tiered')
})

// ─── Hydration ──────────────────────────────────────
const hydratePricingFields = params => {
  const model = pricingModel.value

  // Reset all
  flatPrice.value = null
  planFlatPrices.value = { starter: null, pro: null, business: null }
  perSeatIncluded.value = { starter: null, pro: null, business: null }
  perSeatOverage.value = { starter: null, pro: null, business: null }
  usageUnitPrice.value = null
  tiers.value = [{ up_to: null, price: null }]

  if (!params || !model)
    return

  if (model === 'flat') {
    flatPrice.value = params.price_monthly ?? null
  }
  else if (model === 'plan_flat') {
    planFlatPrices.value = {
      starter: params.starter ?? null,
      pro: params.pro ?? null,
      business: params.business ?? null,
    }
  }
  else if (model === 'per_seat') {
    perSeatIncluded.value = {
      starter: params.included?.starter ?? null,
      pro: params.included?.pro ?? null,
      business: params.included?.business ?? null,
    }
    perSeatOverage.value = {
      starter: params.overage_unit_price?.starter ?? null,
      pro: params.overage_unit_price?.pro ?? null,
      business: params.overage_unit_price?.business ?? null,
    }
  }
  else if (model === 'usage') {
    usageUnitPrice.value = params.unit_price ?? null
  }
  else if (model === 'tiered') {
    tiers.value = Array.isArray(params.tiers) && params.tiers.length
      ? params.tiers.map(t => ({ up_to: t.up_to ?? null, price: t.price ?? null }))
      : [{ up_to: null, price: null }]
  }
}

// ─── Build pricing params from structured refs ──────
const buildPricingParams = () => {
  const model = pricingModel.value

  if (!model)
    return null

  if (model === 'flat')
    return { price_monthly: Number(flatPrice.value) || 0 }

  if (model === 'plan_flat') {
    return {
      starter: planFlatPrices.value.starter != null ? Number(planFlatPrices.value.starter) : null,
      pro: planFlatPrices.value.pro != null ? Number(planFlatPrices.value.pro) : null,
      business: planFlatPrices.value.business != null ? Number(planFlatPrices.value.business) : null,
    }
  }

  if (model === 'per_seat') {
    return {
      included: {
        starter: perSeatIncluded.value.starter != null ? Number(perSeatIncluded.value.starter) : null,
        pro: perSeatIncluded.value.pro != null ? Number(perSeatIncluded.value.pro) : null,
        business: perSeatIncluded.value.business != null ? Number(perSeatIncluded.value.business) : null,
      },
      overage_unit_price: {
        starter: perSeatOverage.value.starter != null ? Number(perSeatOverage.value.starter) : null,
        pro: perSeatOverage.value.pro != null ? Number(perSeatOverage.value.pro) : null,
        business: perSeatOverage.value.business != null ? Number(perSeatOverage.value.business) : null,
      },
    }
  }

  if (model === 'usage')
    return { unit_price: Number(usageUnitPrice.value) || 0 }

  if (model === 'tiered')
    return { tiers: tiers.value.map(t => ({ up_to: t.up_to != null ? Number(t.up_to) : null, price: Number(t.price) || 0 })) }

  return null
}

// ─── ADR-206: Build addon_pricing JSON ──────────────
const buildAddonPricing = () => {
  if (!addonEnabled.value || !pricingModel.value)
    return null

  return {
    pricing_model: pricingModel.value,
    pricing_metric: pricingMetric.value,
    pricing_params: buildPricingParams(),
  }
}

// ─── Current payload for dirty detection ────────────
const currentPayload = computed(() => JSON.stringify({
  is_listed: platformConfig.value.is_listed,
  is_sellable: platformConfig.value.is_sellable,
  show_as_upcoming: !!platformConfig.value.show_as_upcoming,
  addon_pricing: buildAddonPricing(),
  settings_schema: platformConfig.value.settings_schema,
  notes: platformConfig.value.notes,
  display_name_override: platformConfig.value.display_name_override,
  description_override: platformConfig.value.description_override,
  min_plan_override: platformConfig.value.min_plan_override,
  sort_order_override: platformConfig.value.sort_order_override,
  compatible_jobdomains_override: platformConfig.value.compatible_jobdomains_override,
  icon_type: platformConfig.value.icon_type,
  icon_name: platformConfig.value.icon_name,
}))

const isDirty = computed(() => currentPayload.value !== originalConfigSnapshot.value)

// ─── Pricing preview ────────────────────────────────
const metricLabel = computed(() => {
  const m = pricingMetric.value
  const opt = pricingUnitOptions.value.find(o => o.value === m)

  return opt?.title || m || ''
})

// ─── Pricing visual identity ────────────────────────
const pricingModelIcon = computed(() => {
  const icons = {
    flat: 'tabler-currency-dollar',
    plan_flat: 'tabler-layers-linked',
    per_seat: 'tabler-users',
    usage: 'tabler-activity',
    tiered: 'tabler-chart-bar',
  }

  return icons[pricingModel.value] || 'tabler-currency-dollar'
})

const pricingModeColor = computed(() => addonEnabled.value ? 'success' : 'secondary')

const pricingPreview = computed(() => {
  if (!addonEnabled.value)
    return { type: 'none', text: t('platformModules.addonPricingDisabled') }

  const model = pricingModel.value
  const params = buildPricingParams()

  if (!model || !params)
    return { type: 'none', text: t('platformModules.selectPricingStructure') }

  if (model === 'flat')
    return { type: 'simple', text: t('platformModules.previewAllPlans', { price: params.price_monthly }) }

  if (model === 'plan_flat') {
    return {
      type: 'table',
      rows: [
        { plan: t('platformModules.starter'), value: params.starter != null ? t('platformModules.previewPlanPrice', { price: params.starter }) : '—' },
        { plan: t('platformModules.pro'), value: params.pro != null ? t('platformModules.previewPlanPrice', { price: params.pro }) : '—' },
        { plan: t('platformModules.business'), value: params.business != null ? t('platformModules.previewPlanPrice', { price: params.business }) : '—' },
      ],
    }
  }

  if (model === 'per_seat') {
    return {
      type: 'table',
      rows: [
        { plan: t('platformModules.starter'), value: t('platformModules.previewPerSeat', { included: params.included?.starter ?? 0, price: params.overage_unit_price?.starter ?? 0 }) },
        { plan: t('platformModules.pro'), value: t('platformModules.previewPerSeat', { included: params.included?.pro ?? 0, price: params.overage_unit_price?.pro ?? 0 }) },
        { plan: t('platformModules.business'), value: t('platformModules.previewPerSeat', { included: params.included?.business ?? 0, price: params.overage_unit_price?.business ?? 0 }) },
      ],
    }
  }

  if (model === 'usage')
    return { type: 'simple', text: t('platformModules.previewUsage', { price: params.unit_price, metric: metricLabel.value || t('platformModules.previewPerUnitFallback') }) }

  if (model === 'tiered') {
    return {
      type: 'tiers',
      rows: params.tiers.map(tier => ({
        range: tier.up_to != null ? t('platformModules.previewUpTo', { n: tier.up_to }) : t('platformModules.previewUnlimited'),
        price: t('platformModules.previewPrice', { price: tier.price }),
      })),
    }
  }

  return null
})

// ─── Data loading ───────────────────────────────────
const loadModuleProfile = async key => {
  isLoading.value = true

  try {
    const data = await settingsStore.fetchModuleProfile(key)

    mod.value = data.module
    dependents.value = data.dependents
    companies.value = data.companies
    companiesLoaded.value = true
    compatibleJobdomainsDetail.value = data.compatible_jobdomains_detail
    includedByJobdomains.value = data.included_by_jobdomains
    availableJobdomains.value = data.available_jobdomains ?? []

    // Hydrate manifest defaults (for persistent hints)
    if (data.manifest_defaults) {
      manifestDefaults.value = data.manifest_defaults
    }

    // Hydrate platform config
    if (data.platform_config) {
      platformConfig.value = { ...platformConfig.value, ...data.platform_config }

      // ADR-206: Hydrate addon pricing UI state from addon_pricing JSON
      // Hydrating flag prevents pricingModel watcher from resetting fields
      hydrating.value = true

      const addon = data.platform_config.addon_pricing
      if (addon) {
        addonEnabled.value = true
        pricingModel.value = addon.pricing_model || null
        pricingMetric.value = addon.pricing_metric || null
        hydratePricingFields(addon.pricing_params)
      }
      else {
        addonEnabled.value = false
        pricingModel.value = null
        pricingMetric.value = null
        hydratePricingFields(null)
      }

      expertSchemaJson.value = JSON.stringify(data.platform_config.settings_schema || {}, null, 2)
    }

    // Wait for watchers to flush before clearing hydration guard
    await nextTick()
    hydrating.value = false

    // Take dirty-detection snapshot
    originalConfigSnapshot.value = currentPayload.value
  }
  catch {
    toast(t('platformModules.moduleNotFound'), 'error')
    router.push({ name: 'platform-catalog-tab', params: { tab: 'modules' } })
  }
  finally {
    isLoading.value = false
  }
}

// ─── Lifecycle ──────────────────────────────────────
onMounted(() => loadModuleProfile(route.params.key))

// SPA: re-fetch when navigating between modules
watch(() => route.params.key, newKey => {
  if (newKey)
    loadModuleProfile(newKey)
})

// ADR-209: No watcher on addonEnabled — toggling OFF preserves pricing config.
// The enabled flag inside addon_pricing JSON controls activation, not data.

// ─── Watch pricingModel changes — enforce metric + reset fields ──
watch(pricingModel, (newModel, oldModel) => {
  if (hydrating.value) return // ADR-209: skip during hydration
  if (newModel !== oldModel) {
    hydratePricingFields(null)

    // Auto-correct metric
    if (newModel === 'flat' || newModel === 'plan_flat')
      pricingMetric.value = 'none'
    else if (newModel === 'per_seat')
      pricingMetric.value = 'users'
  }
})

// ─── Expert mode sync ───────────────────────────────
watch(showExpertMode, on => {
  if (on) {
    expertPricingJson.value = JSON.stringify(buildAddonPricing() || {}, null, 2)
    expertSchemaJson.value = JSON.stringify(platformConfig.value.settings_schema || {}, null, 2)
  }
  else {
    try {
      const parsed = JSON.parse(expertPricingJson.value || '{}')

      if (parsed && parsed.pricing_model) {
        addonEnabled.value = true
        pricingModel.value = parsed.pricing_model
        pricingMetric.value = parsed.pricing_metric || null
        hydratePricingFields(parsed.pricing_params)
      }
      expertPricingError.value = ''
    }
    catch (e) {
      expertPricingError.value = `Invalid JSON: ${e.message}`
    }
    try {
      platformConfig.value.settings_schema = JSON.parse(expertSchemaJson.value || '{}')
      expertSchemaError.value = ''
    }
    catch (e) {
      expertSchemaError.value = `Invalid JSON: ${e.message}`
    }
  }
})

// ─── Actions ────────────────────────────────────────
const toggleGlobal = async () => {
  togglingGlobal.value = true

  try {
    const data = await settingsStore.toggleModule(mod.value.key)

    mod.value.is_enabled_globally = data.module.is_enabled_globally
    toast(data.message, 'success')
  }
  catch (error) {
    toast(error?.data?.message || t('platformModules.failedToToggle'), 'error')
  }
  finally {
    togglingGlobal.value = false
  }
}

const saveConfig = async () => {
  isSaving.value = true

  try {
    // If expert mode is on, parse JSON first
    if (showExpertMode.value) {
      try {
        const parsed = JSON.parse(expertPricingJson.value || '{}')

        if (parsed && parsed.pricing_model) {
          addonEnabled.value = true
          pricingModel.value = parsed.pricing_model
          pricingMetric.value = parsed.pricing_metric || null
          hydratePricingFields(parsed.pricing_params)
        }
      }
      catch (e) {
        toast(`Invalid pricing JSON: ${e.message}`, 'error')
        isSaving.value = false

        return
      }
      try {
        platformConfig.value.settings_schema = JSON.parse(expertSchemaJson.value || '{}')
      }
      catch (e) {
        toast(`Invalid schema JSON: ${e.message}`, 'error')
        isSaving.value = false

        return
      }
    }

    const payload = {
      is_listed: platformConfig.value.is_listed,
      is_sellable: platformConfig.value.is_sellable,
      show_as_upcoming: !!platformConfig.value.show_as_upcoming,
      addon_pricing: buildAddonPricing(),
      settings_schema: platformConfig.value.settings_schema,
      notes: platformConfig.value.notes,
      display_name_override: platformConfig.value.display_name_override || null,
      description_override: platformConfig.value.description_override || null,
      min_plan_override: platformConfig.value.min_plan_override || null,
      sort_order_override: platformConfig.value.sort_order_override != null ? Number(platformConfig.value.sort_order_override) : null,
      compatible_jobdomains_override: platformConfig.value.compatible_jobdomains_override?.length ? platformConfig.value.compatible_jobdomains_override : null,
      icon_type: platformConfig.value.icon_type || null,
      icon_name: platformConfig.value.icon_name || null,
    }

    const data = await settingsStore.updateModuleConfig(mod.value.key, payload)

    // Re-hydrate from server response
    const updated = data.module

    platformConfig.value = {
      is_listed: updated.is_listed,
      is_sellable: updated.is_sellable,
      show_as_upcoming: !!updated.show_as_upcoming,
      addon_pricing: updated.addon_pricing,
      settings_schema: updated.settings_schema,
      notes: updated.notes,
      display_name_override: updated.display_name_override,
      description_override: updated.description_override,
      min_plan_override: updated.min_plan_override,
      sort_order_override: updated.sort_order_override,
      compatible_jobdomains_override: updated.compatible_jobdomains_override,
      icon_type: updated.icon_type,
      icon_name: updated.icon_name,
    }

    // Re-hydrate addon pricing UI state
    hydrating.value = true

    const updatedAddon = updated.addon_pricing
    if (updatedAddon) {
      addonEnabled.value = true
      pricingModel.value = updatedAddon.pricing_model || null
      pricingMetric.value = updatedAddon.pricing_metric || null
      hydratePricingFields(updatedAddon.pricing_params)
    }
    else {
      addonEnabled.value = false
      pricingModel.value = null
      pricingMetric.value = null
      hydratePricingFields(null)
    }

    expertSchemaJson.value = JSON.stringify(updated.settings_schema || {}, null, 2)

    await nextTick()
    hydrating.value = false

    originalConfigSnapshot.value = currentPayload.value
    toast(data.message, 'success')
  }
  catch (error) {
    toast(error?.data?.message || t('platformModules.failedToSave'), 'error')
  }
  finally {
    isSaving.value = false
  }
}

const planLabel = planKey => {
  const labels = { pro: t('platformModules.pro'), business: t('platformModules.business') }

  return labels[planKey] || planKey
}

// ADR-861 (L7.7) — one browser-tab title per detail page
watchEffect(() => { if (mod.value) document.title = `${mod.value.name} · ${t(`platformModuleSections.section.${section.value}`)} · ${t('l7.catalog.family')} · Leezr` })
</script>

<template>
  <div>
    <!-- Loading -->
    <VCard
      v-if="isLoading"
      class="pa-8 text-center"
    >
      <VProgressCircular indeterminate />
    </VCard>

    <template v-else-if="mod">
      <!-- ADR-861 (L7.7) : shared page header — way back, identity chips, the global switch as the page action -->
      <AppPageHeader
        :back="{ to: { name: 'platform-catalog-tab', params: { tab: 'modules' } }, label: t('l7.catalog.family') }"
        :eyebrow="t('l7.module.eyebrow')"
        :title="moduleName(mod.key, mod.name)"
        data-test="pm-header"
      >
        <template #meta>
          <!-- ADR-962.43 : the technical key stays for diagnosis, in a discreet form -->
          <code
            class="text-caption text-disabled me-1"
            :title="t('platformModules.technicalKey')"
          >{{ mod.key }}</code>
          <VChip
            :color="mod.type === 'core' ? 'primary' : 'info'"
            size="x-small"
          >
            {{ mod.type === 'core' ? t('platformModules.typeAlways') : t('platformModules.typeModule') }}
          </VChip>
          <VChip
            v-if="mod.min_plan"
            color="warning"
            size="x-small"
          >
            {{ t('platformModules.minPrefix', { plan: planLabel(mod.min_plan) }) }}
          </VChip>
          <VChip
            :color="mod.is_enabled_globally ? 'success' : 'error'"
            size="x-small"
          >
            {{ mod.is_enabled_globally ? t('platformModules.enabled') : t('platformModules.disabled') }}
          </VChip>
        </template>
        <template #actions>
          <div class="d-flex align-center gap-2">
            <span class="text-body-2 text-medium-emphasis">{{ t('platformModules.global') }}</span>
            <VSwitch
              v-platform-can:disable="'manage_modules'"
              :model-value="mod.is_enabled_globally"
              :loading="togglingGlobal"
              :aria-label="t('platformModules.global')"
              hide-details
              color="primary"
              @update:model-value="toggleGlobal"
            />
          </div>
        </template>
      </AppPageHeader>

      <VTabs
        :model-value="section"
        show-arrows
        class="border-b mb-6"
        data-test="pm-tabs"
      >
        <VTab
          v-for="sec in visibleSections.concat(SECTIONS.filter(x => x.key === section && !visibleSections.some(v => v.key === x.key)))"
          :key="sec.key"
          :value="sec.key"
          :prepend-icon="sec.icon"
          :to="sec.key === 'general' ? `/platform/modules/${route.params.key}` : `/platform/modules/${route.params.key}/${sec.key}`"
          exact
          :data-test="`pm-tab-${sec.key}`"
        >
          {{ t(`platformModuleSections.section.${sec.key}`) }}
        </VTab>
      </VTabs>

      <template v-if="section === 'general'">
          <!-- Module Identity (editable overrides + read-only technical) -->
          <VCard
            :title="t('platformModules.moduleIdentity')"
            class="mb-6"
          >
            <VCardText>
              <!-- Editable overrides -->
              <div class="text-body-2 font-weight-medium mb-3">
                {{ t('platformModules.displayOverrides') }}
              </div>
              <VRow>
                <VCol
                  cols="12"
                  md="6"
                >
                  <AppTextField
                    v-model="platformConfig.display_name_override"
                    :label="t('platformModules.displayName')"
                    :placeholder="manifestDefaults.name"
                    :hint="t('platformModules.manifestPrefix', { value: manifestDefaults.name })"
                    persistent-hint
                    clearable
                  />
                </VCol>
                <VCol
                  cols="12"
                  md="6"
                >
                  <AppTextField
                    :model-value="mod.key"
                    :label="t('platformModules.key')"
                    disabled
                  />
                </VCol>
                <VCol cols="12">
                  <AppTextarea
                    v-model="platformConfig.description_override"
                    :label="t('platformModules.descriptionLabel')"
                    :placeholder="manifestDefaults.description"
                    :hint="t('platformModules.manifestPrefix', { value: manifestDefaults.description })"
                    persistent-hint
                    clearable
                    rows="2"
                  />
                </VCol>
                <VCol
                  cols="12"
                  md="6"
                >
                  <VSelect
                    v-model="platformConfig.min_plan_override"
                    :items="[{ title: t('platformModules.pro'), value: 'pro' }, { title: t('platformModules.business'), value: 'business' }]"
                    :label="t('platformModules.minPlanOverride')"
                    :placeholder="manifestDefaults.min_plan || t('platformModules.none')"
                    :hint="t('platformModules.manifestPrefix', { value: manifestDefaults.min_plan || t('platformModules.none') })"
                    persistent-hint
                    clearable
                  />
                </VCol>
                <VCol
                  cols="12"
                  md="6"
                >
                  <AppTextField
                    v-model="platformConfig.sort_order_override"
                    type="number"
                    :label="t('platformModules.sortOrderOverride')"
                    :placeholder="String(manifestDefaults.sort_order)"
                    :hint="t('platformModules.manifestPrefix', { value: manifestDefaults.sort_order })"
                    persistent-hint
                    clearable
                  />
                </VCol>
              </VRow>

              <VDivider class="my-4" />

              <!-- Icon override -->
              <div class="text-body-2 font-weight-medium mb-3">
                {{ t('platformModules.icon') }}
              </div>
              <VRow>
                <VCol
                  cols="12"
                  md="4"
                >
                  <VSelect
                    v-model="platformConfig.icon_type"
                    :items="[{ title: t('platformModules.tablerIcon'), value: 'tabler' }, { title: t('platformModules.imageSvg'), value: 'image' }]"
                    :label="t('platformModules.iconType')"
                    clearable
                  />
                </VCol>
                <VCol
                  cols="12"
                  md="8"
                >
                  <AppTextField
                    v-model="platformConfig.icon_name"
                    :label="t('platformModules.iconName')"
                    placeholder="tabler-puzzle"
                    :hint="t('platformModules.iconNameHint')"
                    persistent-hint
                    clearable
                  />
                </VCol>
              </VRow>

              <VDivider class="my-4" />

              <!-- Read-only technical metadata -->
              <div class="text-body-2 font-weight-medium mb-3">
                {{ t('platformModules.technicalMetadata') }}
              </div>
              <VRow>
                <VCol
                  cols="12"
                  md="6"
                >
                  <AppTextField
                    :model-value="mod.type"
                    :label="t('common.type')"
                    disabled
                  />
                </VCol>
                <VCol
                  cols="12"
                  md="6"
                >
                  <AppTextField
                    :model-value="mod.surface"
                    :label="t('platformModules.surface')"
                    disabled
                  />
                </VCol>
              </VRow>
            </VCardText>

            <VDivider />

            <!-- Entitlement logic -->
            <VCardText>
              <div class="text-body-1 font-weight-medium mb-3">
                {{ t('platformModules.entitlementLogic') }}
              </div>
              <div class="d-flex flex-column gap-2">
                <div class="d-flex align-center gap-2">
                  <VIcon
                    :icon="mod.type === 'core' ? 'tabler-check' : 'tabler-minus'"
                    :color="mod.type === 'core' ? 'success' : 'secondary'"
                    size="18"
                  />
                  <span class="text-body-2">
                    <strong>{{ t('platformModules.coreGate') }}</strong> {{ mod.type === 'core' ? t('platformModules.coreGateAlways') : t('platformModules.coreGatePass') }}
                  </span>
                </div>
                <div class="d-flex align-center gap-2">
                  <VIcon
                    :icon="mod.min_plan ? 'tabler-check' : 'tabler-minus'"
                    :color="mod.min_plan ? 'warning' : 'secondary'"
                    size="18"
                  />
                  <span class="text-body-2">
                    <strong>{{ t('platformModules.planGate') }}</strong> {{ mod.min_plan ? t('platformModules.planGateRequired', { plan: planLabel(mod.min_plan) }) : t('platformModules.planGateNone') }}
                  </span>
                </div>
                <div class="d-flex align-center gap-2">
                  <VIcon
                    :icon="mod.compatible_jobdomains ? 'tabler-check' : 'tabler-minus'"
                    :color="mod.compatible_jobdomains ? 'info' : 'secondary'"
                    size="18"
                  />
                  <span class="text-body-2">
                    <strong>{{ t('platformModules.compatGate') }}</strong> {{ mod.compatible_jobdomains ? t('platformModules.compatGateRestricted', { list: mod.compatible_jobdomains.join(', ') }) : t('platformModules.compatGateAll') }}
                  </span>
                </div>
                <div class="d-flex align-center gap-2">
                  <VIcon
                    icon="tabler-check"
                    color="success"
                    size="18"
                  />
                  <span class="text-body-2">
                    <strong>{{ t('platformModules.sourceGate') }}</strong> {{ t('platformModules.sourceGateInfo') }}
                  </span>
                </div>
              </div>
            </VCardText>
          </VCard>

          <!-- Save button -->
          <VBtn
            v-platform-can="'manage_modules'"
            :loading="isSaving"
            :disabled="!isDirty"
            :variant="isDirty ? 'elevated' : 'tonal'"
            class="mb-6"
            @click="saveConfig"
          >
            {{ t('platformModules.saveConfiguration') }}
          </VBtn>

      </template>
      <template v-else-if="section === 'features'">
          <VCard
            class="mb-6"
            data-test="pm-features"
          >
            <VCardItem>
              <VCardTitle>{{ t('platformModuleSections.featuresTitle') }}</VCardTitle>
              <VCardSubtitle class="text-wrap">
                {{ t('platformModuleSections.featuresHint') }}
              </VCardSubtitle>
            </VCardItem>
            <VList density="compact">
              <VListSubheader>{{ t('platformModuleSections.pages') }}</VListSubheader>
              <VListItem
                v-for="n in mod.nav_items || []"
                :key="n.key"
                prepend-icon="tabler-layout-sidebar"
                :title="$te(`nav.company.${n.key}`) ? $t(`nav.company.${n.key}`) : n.title"
                :subtitle="n.group || ''"
              />
              <VListItem
                v-if="!(mod.nav_items || []).length"
                :title="t('platformModuleSections.noPages')"
              />
              <VListSubheader>{{ t('platformModuleSections.setup') }}</VListSubheader>
              <VListItem
                v-for="st in mod.setup_steps || []"
                :key="st"
                prepend-icon="tabler-list-check"
                :title="$te(`moduleSetup.steps.${st}`) ? $t(`moduleSetup.steps.${st}`) : st"
              />
              <VListItem
                v-if="!(mod.setup_steps || []).length"
                :title="t('platformModuleSections.noSetup')"
              />
            </VList>
          </VCard>
          <VCard
            class="mb-6"
            data-test="pm-data-needs"
          >
            <VCardItem>
              <VCardTitle>{{ t('platformModuleSections.dataNeedsTitle') }}</VCardTitle>
              <VCardSubtitle class="text-wrap">
                {{ t('platformModuleSections.dataNeedsHint') }}
              </VCardSubtitle>
            </VCardItem>
            <VList density="compact">
              <VListItem
                v-for="n in mod.data_needs || []"
                :key="n.key"
                prepend-icon="tabler-database"
                :title="$te(`moduleData.need.${n.key}.label`) ? $t(`moduleData.need.${n.key}.label`) : n.label"
                :subtitle="[ $t(`moduleData.type.${n.type}`), n.unique ? $t('moduleData.unique') : null, n.blocks ? $t(`moduleData.blocks.${n.blocks}`) : null ].filter(Boolean).join(' · ')"
              />
              <VListItem
                v-if="!(mod.data_needs || []).length"
                :title="t('platformModuleSections.noDataNeeds')"
              />
            </VList>
            <VCardText class="text-body-2 text-medium-emphasis">
              {{ t('platformModuleSections.contributions', mod.contributions || { fields: 0, documents: 0, requirements: 0 }) }}
            </VCardText>
          </VCard>
      </template>
      <template v-else-if="section === 'dependencies'">
          <VCard
            class="mb-6"
            data-test="pm-dependencies"
          >
            <VCardItem>
              <VCardTitle>{{ t('platformModuleSections.dependenciesTitle') }}</VCardTitle>
              <VCardSubtitle class="text-wrap">
                {{ t('platformModuleSections.dependenciesHint') }}
              </VCardSubtitle>
            </VCardItem>
            <VCardText>
              <div class="text-body-2 text-medium-emphasis mb-2">
                {{ t('platformModuleSections.needsAll') }}
              </div>
              <VChip
                v-for="r in mod.requires_all || []"
                :key="r"
                size="small"
                label
                class="me-1 mb-1"
                :to="`/platform/modules/${r}`"
              >
                {{ moduleName(r, r) }}
              </VChip>
              <span
                v-if="!(mod.requires_all || []).length"
                class="text-disabled"
              >—</span>
              <div class="text-body-2 text-medium-emphasis mt-4 mb-2">
                {{ t('platformModuleSections.usedByAll') }}
              </div>
              <VChip
                v-for="r in mod.dependents_all || []"
                :key="r"
                size="small"
                label
                color="info"
                variant="tonal"
                class="me-1 mb-1"
                :to="`/platform/modules/${r}`"
              >
                {{ moduleName(r, r) }}
              </VChip>
              <span
                v-if="!(mod.dependents_all || []).length"
                class="text-disabled"
              >—</span>
            </VCardText>
          </VCard>
          <!-- Organize (read-only info) -->
          <VCard :title="t('platformModules.organize')">
            <VCardText>
              <!-- Compatibility (editable override) -->
              <div class="text-body-2 font-weight-medium mb-2">
                {{ t('platformModules.compatibleJobdomainsOverride') }}
              </div>
              <VCombobox
                v-model="platformConfig.compatible_jobdomains_override"
                :items="availableJobdomains.map(jd => jd.key)"
                :label="t('platformModules.compatibleJobdomainsOverride')"
                :hint="platformConfig.compatible_jobdomains_override?.length ? t('platformModules.compatibleJobdomainsHint') : t('platformModules.manifestPrefix', { value: manifestDefaults.compatible_jobdomains?.join(', ') || t('platformModules.allJobDomains') })"
                persistent-hint
                multiple
                chips
                closable-chips
                clearable
                class="mb-4"
              />

              <VDivider class="mb-4" />

              <!-- Included by -->
              <div class="text-body-2 font-weight-medium mb-2">
                {{ t('platformModules.includedBy') }}
              </div>
              <template v-if="includedByJobdomains.length">
                <div class="d-flex flex-wrap gap-1 mb-4">
                  <VChip
                    v-for="jd in includedByJobdomains"
                    :key="jd.id"
                    size="small"
                    color="success"
                    variant="tonal"
                    :to="{ name: 'platform-jobdomains-id', params: { id: jd.id } }"
                  >
                    {{ jd.label }}
                  </VChip>
                </div>
              </template>
              <template v-else>
                <span class="text-disabled text-body-2 d-block mb-4">{{ t('platformModules.notIncludedByDefault') }}</span>
              </template>

              <!-- ADR-821 : dépendances affichées une seule fois (carte « Dépendances », transitive et traduite) -->
            </VCardText>
          </VCard>
          <!-- Save button -->
          <VBtn
            v-platform-can="'manage_modules'"
            :loading="isSaving"
            :disabled="!isDirty"
            :variant="isDirty ? 'elevated' : 'tonal'"
            class="mb-6"
            @click="saveConfig"
          >
            {{ t('platformModules.saveConfiguration') }}
          </VBtn>

      </template>
      <template v-else-if="section === 'permissions'">
        <VRow>
          <VCol
            cols="12"
            md="6"
          >
          <!-- Permissions (read-only chips) -->
          <VCard
            :title="t('platformModules.permissionsTitle')"
            class="mb-6"
          >
            <VCardText>
              <template v-if="mod.permissions && mod.permissions.length">
                <div class="d-flex flex-wrap gap-1">
                  <VChip
                    v-for="perm in mod.permissions"
                    :key="perm.key"
                    size="small"
                    variant="tonal"
                  >
                    {{ perm.label }}
                  </VChip>
                </div>
              </template>
              <span
                v-else
                class="text-disabled text-body-2"
              >{{ t('platformModules.noPermissions') }}</span>
            </VCardText>
          </VCard>

          </VCol>
          <VCol
            cols="12"
            md="6"
          >
          <!-- Capability Bundles (read-only chips + hint) -->
          <VCard
            :title="t('platformModules.capabilityBundles')"
            class="mb-6"
          >
            <VCardText>
              <template v-if="mod.bundles && mod.bundles.length">
                <div
                  v-for="bundle in mod.bundles"
                  :key="bundle.key"
                  class="mb-3"
                >
                  <VChip
                    size="small"
                    :color="bundle.is_admin ? 'warning' : 'info'"
                    variant="tonal"
                    class="mb-1"
                  >
                    {{ bundle.label }}
                  </VChip>
                  <div
                    v-if="bundle.hint"
                    class="text-body-2 text-medium-emphasis ms-1"
                  >
                    {{ bundle.hint }}
                  </div>
                </div>
              </template>
              <span
                v-else
                class="text-disabled text-body-2"
              >{{ t('platformModules.noBundles') }}</span>
              <div class="text-body-2 text-medium-emphasis mt-3">
                {{ t('platformModules.bundlesDescription') }}
              </div>
            </VCardText>
          </VCard>

          </VCol>
        </VRow>
      </template>
      <template v-else-if="section === 'commercial'">
          <VCard
            class="mb-6"
            data-test="pm-offer"
          >
            <VCardItem>
              <VCardTitle>{{ t('platformModuleSections.offerTitle') }}</VCardTitle>
              <VCardSubtitle class="text-wrap">
                {{ t('platformModuleSections.offerHint') }}
              </VCardSubtitle>
            </VCardItem>
            <VAlert
              v-if="mod.sale_state === 'status_blocks'"
              type="warning"
              variant="tonal"
              density="compact"
              class="mx-6 mb-2"
              data-test="pm-offer-not-on-sale"
            >
              {{ t('platformModuleSections.offerNotOnSale') }}
            </VAlert>
            <VCardText class="d-flex flex-wrap gap-2">
              <VChip
                v-for="(st, p) in mod.offer || {}"
                :key="p"
                label
                variant="tonal"
                :color="{ included: 'success', with_dependency: 'info', option: 'warning', not_included: 'secondary', not_on_sale: 'secondary' }[st]"
              >
                <strong class="me-1">{{ te(`platformModules.${p}`) ? t(`platformModules.${p}`) : p }}</strong> · {{ t(`planModules.status.${st}`) }}
              </VChip>
            </VCardText>
          </VCard>
          <!-- Commercial -->
          <VCard
            :title="t('platformModules.commercial')"
            class="mb-6"
          >
            <VCardText>
              <!-- ADR-962.40 (H5.2b) — the declared status comes first : « in preparation » is never sold, whatever the switches -->
              <div
                class="d-flex flex-wrap align-center gap-2 mb-2"
                data-test="pm-delivery-status"
              >
                <span class="text-body-2 text-medium-emphasis">{{ t('platformModuleSections.deliveryStatus') }}</span>
                <VChip
                  label
                  size="small"
                  variant="tonal"
                  :color="(mod.commercial_status || 'available') === 'available' ? 'success' : 'secondary'"
                >
                  {{ t(`platformModulesCatalog.commercial.${mod.commercial_status || 'available'}`) }}
                </VChip>
              </div>
              <VAlert
                v-if="mod.sale_state"
                :type="mod.sale_state === 'sellable' ? 'success' : mod.sale_state === 'status_blocks' ? 'warning' : 'info'"
                variant="tonal"
                density="compact"
                class="mb-4"
                data-test="pm-sale-state"
              >
                {{ t(`platformModuleSections.saleState.${mod.sale_state}`) }}
              </VAlert>
              <div class="d-flex flex-column gap-y-4">
                <VSwitch
                  v-platform-can:disable="'manage_modules'"
                  v-model="platformConfig.is_listed"
                  :label="t('platformModules.listedInCatalog')"
                  color="primary"
                  hide-details
                />
                <VSwitch
                  v-platform-can:disable="'manage_modules'"
                  v-model="platformConfig.is_sellable"
                  :label="t('platformModules.sellable')"
                  color="primary"
                  hide-details
                />
                <VSwitch
                  v-platform-can:disable="'manage_modules'"
                  v-model="platformConfig.show_as_upcoming"
                  :label="t('platformModules.showAsUpcoming')"
                  :hint="t('platformModules.showAsUpcomingHint')"
                  persistent-hint
                  color="primary"
                  data-test="platform-module-show-as-upcoming"
                />
              </div>

              <VDivider class="my-4" />

              <AppTextarea
                v-model="platformConfig.notes"
                :label="t('platformModules.notes')"
                rows="3"
                :placeholder="t('platformModules.notesPlaceholder')"
              />
            </VCardText>
          </VCard>

          <!-- Pricing Editor -->
          <VCard class="mb-6">
            <VCardTitle class="d-flex align-center">
              <VIcon
                :icon="pricingModelIcon"
                :color="pricingModeColor"
                class="me-2"
              />
              {{ t('platformModules.addonPricing') }}
              <VChip
                v-if="addonEnabled"
                color="success"
                size="x-small"
                variant="tonal"
                class="ms-2"
              >
                {{ t('platformModules.addonLabel') }}
              </VChip>
            </VCardTitle>
            <VCardText>
              <!-- ADR-207: Addon pricing toggle -->
              <VSwitch
                v-platform-can:disable="'manage_modules'"
                v-model="addonEnabled"
                :label="addonEnabled ? t('platformModules.addonPricingEnabled') : t('platformModules.addonPricingDisabled')"
                :disabled="!canHaveAddonPricing"
                color="success"
                hide-details
                class="mb-2"
              />
              <div
                v-if="!canHaveAddonPricing"
                class="text-body-2 text-warning mb-4"
              >
                {{ t('platformModules.addonPricingBlockedHint', { type: mod?.type }) }}
              </div>
              <div
                v-else
                class="text-body-2 text-medium-emphasis mb-4"
              >
                {{ t('platformModules.addonPricingHint') }}
              </div>

              <!-- Pricing structure (only when addon enabled) -->
              <template v-if="isPricingActive">
                <VDivider class="mb-4" />

                <VRow>
                  <VCol
                    cols="12"
                    :md="showMetricSelector ? 6 : 12"
                  >
                    <AppSelect
                      v-model="pricingModel"
                      :items="pricingStructureOptions"
                      :label="t('platformModules.pricingStructure')"
                      clearable
                    />
                  </VCol>
                  <VCol
                    v-if="showMetricSelector"
                    cols="12"
                    md="6"
                  >
                    <AppSelect
                      v-model="pricingMetric"
                      :items="pricingUnitOptions"
                      :label="t('platformModules.pricingUnit')"
                      clearable
                    />
                    <div class="text-body-2 text-medium-emphasis mt-1">
                      {{ t('platformModules.pricingUnitHint') }}
                    </div>
                  </VCol>
                </VRow>

                <VDivider
                  v-if="pricingModel"
                  class="my-4"
                />

                <!-- ADR-631e: all addon prices are catalog HT (tax_mode=exclusive), like plan prices. -->
                <div
                  v-if="pricingModel"
                  class="text-caption text-medium-emphasis mb-3 d-flex align-center gap-1"
                >
                  <VIcon icon="tabler-info-circle" size="16" />
                  {{ t('platformModules.pricesAreExclTax') }}
                </div>

                <!-- ADR-962.43 — billing only computes fixed prices (flat / plan_flat) today : said when another model is chosen -->
                <VAlert
                  v-if="pricingModel && !['flat', 'plan_flat'].includes(pricingModel)"
                  type="warning"
                  variant="tonal"
                  density="compact"
                  class="mb-4"
                  data-test="pm-pricing-not-billed"
                >
                  {{ t('platformModules.pricingModelNotBilled') }}
                </VAlert>

                <!-- Flat -->
                <template v-if="pricingModel === 'flat'">
                  <div class="text-body-2 font-weight-medium mb-3">
                    {{ t('platformModules.flatMonthlyPrice') }}
                  </div>
                  <VRow>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <AppTextField
                        v-model="flatPrice"
                        type="number"
                        :label="t('platformModules.monthlyAddonPrice')"
                        placeholder="29"
                      />
                    </VCol>
                  </VRow>
                </template>

                <!-- Plan Flat -->
                <template v-if="pricingModel === 'plan_flat'">
                  <div class="text-body-2 font-weight-medium mb-1">
                    {{ t('platformModules.planFlatPrice') }}
                  </div>
                  <div class="text-body-2 text-medium-emphasis mb-3">
                    {{ t('platformModules.planFlatHint') }}
                  </div>
                  <VRow>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppTextField
                        v-model="planFlatPrices.starter"
                        type="number"
                        :label="t('platformModules.starter')"
                        placeholder="49"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppTextField
                        v-model="planFlatPrices.pro"
                        type="number"
                        :label="t('platformModules.pro')"
                        placeholder="29"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppTextField
                        v-model="planFlatPrices.business"
                        type="number"
                        :label="t('platformModules.business')"
                        placeholder="19"
                      />
                    </VCol>
                  </VRow>
                </template>

                <!-- Per Seat -->
                <template v-if="pricingModel === 'per_seat'">
                  <div class="text-body-2 font-weight-medium mb-3">
                    {{ t('platformModules.includedSeats') }}
                  </div>
                  <VRow>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppTextField
                        v-model="perSeatIncluded.starter"
                        type="number"
                        :label="t('platformModules.starter')"
                        placeholder="5"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppTextField
                        v-model="perSeatIncluded.pro"
                        type="number"
                        :label="t('platformModules.pro')"
                        placeholder="10"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppTextField
                        v-model="perSeatIncluded.business"
                        type="number"
                        :label="t('platformModules.business')"
                        placeholder="25"
                      />
                    </VCol>
                  </VRow>

                  <VDivider class="my-4" />

                  <div class="text-body-2 font-weight-medium mb-3">
                    {{ t('platformModules.extraUserPrice') }}
                  </div>
                  <VRow>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppTextField
                        v-model="perSeatOverage.starter"
                        type="number"
                        :label="t('platformModules.starter')"
                        placeholder="1.00"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppTextField
                        v-model="perSeatOverage.pro"
                        type="number"
                        :label="t('platformModules.pro')"
                        placeholder="0.80"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppTextField
                        v-model="perSeatOverage.business"
                        type="number"
                        :label="t('platformModules.business')"
                        placeholder="0.60"
                      />
                    </VCol>
                  </VRow>
                </template>

                <!-- Usage -->
                <template v-if="pricingModel === 'usage'">
                  <div class="text-body-2 font-weight-medium mb-3">
                    {{ t('platformModules.usageUnitCost') }}
                  </div>
                  <VRow>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <AppTextField
                        v-model="usageUnitPrice"
                        type="number"
                        :label="t('platformModules.pricePerUnit')"
                        placeholder="0.05"
                      />
                    </VCol>
                  </VRow>
                </template>

                <!-- Tiered -->
                <template v-if="pricingModel === 'tiered'">
                  <div class="text-body-2 font-weight-medium mb-3">
                    {{ t('platformModules.additionalTiers') }}
                  </div>
                  <div
                    v-for="(tier, i) in tiers"
                    :key="i"
                    class="mb-3"
                  >
                    <VRow>
                      <VCol
                        cols="12"
                        md="5"
                      >
                        <AppTextField
                          v-model="tier.up_to"
                          type="number"
                          :label="i === 0 ? t('platformModules.upToUnits') : ''"
                          placeholder="1000"
                        />
                      </VCol>
                      <VCol
                        cols="12"
                        md="5"
                      >
                        <AppTextField
                          v-model="tier.price"
                          type="number"
                          :label="i === 0 ? t('platformModules.price') : ''"
                          placeholder="10"
                        />
                      </VCol>
                      <VCol
                        cols="12"
                        md="2"
                        class="d-flex align-end"
                      >
                        <IconBtn
                          v-platform-can="'manage_modules'"
                          :aria-label="$t('common.close')"
                          v-if="tiers.length > 1"
                          color="error"
                          @click="tiers.splice(i, 1)"
                        >
                          <VIcon icon="tabler-x" />
                        </IconBtn>
                      </VCol>
                    </VRow>
                  </div>
                  <VBtn
                    v-platform-can="'manage_modules'"
                    variant="tonal"
                    size="small"
                    prepend-icon="tabler-plus"
                    @click="tiers.push({ up_to: null, price: null })"
                  >
                    {{ t('platformModules.addTier') }}
                  </VBtn>
                </template>
              </template>

              <!-- Preview -->
              <template v-if="pricingPreview">
                <VDivider class="my-4" />
                <div class="text-body-2 font-weight-medium mb-2">
                  {{ t('platformModules.revenuePreview') }}
                </div>

                <VAlert
                  :color="pricingModeColor"
                  variant="tonal"
                  class="text-body-2"
                >
                  <template #prepend>
                    <VIcon :icon="pricingModelIcon" />
                  </template>
                  <template v-if="pricingPreview.type === 'simple' || pricingPreview.type === 'included' || pricingPreview.type === 'none'">
                    {{ pricingPreview.text }}
                  </template>
                  <template v-else-if="pricingPreview.type === 'table'">
                    <div
                      v-for="row in pricingPreview.rows"
                      :key="row.plan"
                      class="d-flex justify-space-between py-1"
                    >
                      <strong>{{ row.plan }}</strong>
                      <span>{{ row.value }}</span>
                    </div>
                  </template>
                  <template v-else-if="pricingPreview.type === 'tiers'">
                    <div
                      v-for="(row, i) in pricingPreview.rows"
                      :key="i"
                      class="d-flex justify-space-between py-1"
                    >
                      <span>{{ row.range }}</span>
                      <strong>{{ row.price }}</strong>
                    </div>
                  </template>
                </VAlert>
              </template>
            </VCardText>
          </VCard>

          <!-- Save button -->
          <VBtn
            v-platform-can="'manage_modules'"
            :loading="isSaving"
            :disabled="!isDirty"
            :variant="isDirty ? 'elevated' : 'tonal'"
            class="mb-6"
            @click="saveConfig"
          >
            {{ t('platformModules.saveConfiguration') }}
          </VBtn>

      </template>
      <template v-else-if="section === 'companies'">
          <!-- Companies (lazy-loaded) -->
          <VExpansionPanels class="mb-6">
            <VExpansionPanel>
              <VExpansionPanelTitle>
                <VIcon
                  icon="tabler-buildings"
                  class="me-2"
                />
                {{ t('platformModules.companiesUsingModule') }}
                <VChip
                  v-if="companiesLoaded"
                  size="x-small"
                  class="ms-2"
                >
                  {{ companies.length }}
                </VChip>
              </VExpansionPanelTitle>
              <VExpansionPanelText>
                <VTable
                  v-if="companies.length"
                  class="text-no-wrap"
                >
                  <thead>
                    <tr>
                      <th>{{ t('platformModules.company') }}</th>
                      <th>{{ t('platformModules.slug') }}</th>
                      <th class="text-center">
                        {{ t('platformModules.status') }}
                      </th>
                      <th class="text-center">
                        {{ t('platformModules.plan') }}
                      </th>
                      <th style="width: 100px;" />
                    </tr>
                  </thead>
                  <tbody>
                    <tr
                      v-for="c in companies"
                      :key="c.id"
                    >
                      <td class="font-weight-medium">
                        {{ c.name }}
                      </td>
                      <td>
                        <code>{{ c.slug }}</code>
                      </td>
                      <td class="text-center">
                        <VChip
                          :color="c.status === 'active' ? 'success' : 'error'"
                          size="small"
                          variant="tonal"
                        >
                          {{ c.status }}
                        </VChip>
                      </td>
                      <td class="text-center">
                        {{ c.plan_key || t('platformModules.starter').toLowerCase() }}
                      </td>
                      <td>
                        <VBtn
                          size="small"
                          variant="tonal"
                          :to="`/platform/companies/${c.id}`"
                        >
                          {{ t('common.view') }}
                        </VBtn>
                      </td>
                    </tr>
                  </tbody>
                </VTable>

                <div
                  v-else
                  class="text-center text-disabled pa-4"
                >
                  {{ t('platformModules.noCompaniesUsingModule') }}
                </div>
              </VExpansionPanelText>
            </VExpansionPanel>
          </VExpansionPanels>
      </template>
      <template v-else-if="section === 'advanced'">
          <!-- Expert mode toggle -->
          <div class="d-flex align-center gap-2 mb-4">
            <VSwitch
              v-model="showExpertMode"
              :label="t('platformModules.expertMode')"
              hide-details
              density="compact"
            />
            <span class="text-body-2 text-medium-emphasis">{{ t('platformModules.editRawJson') }}</span>
          </div>
          <VAlert
            type="info"
            variant="tonal"
            density="compact"
            class="mb-4"
            data-test="pm-advanced-hint"
          >
            {{ t('platformModules.advancedHint') }}
          </VAlert>

          <!-- Expert mode card -->
          <VCard
            v-if="showExpertMode"
            :title="t('platformModules.rawJson')"
            class="mb-6"
          >
            <VCardText>
              <AppTextarea
                v-model="expertPricingJson"
                :label="t('platformModules.addonPricingJson')"
                rows="6"
                :error-messages="expertPricingError ? [expertPricingError] : []"
                style="font-family: monospace;"
                class="mb-4"
                @input="expertPricingError = ''"
              />
              <AppTextarea
                v-model="expertSchemaJson"
                :label="t('platformModules.settingsSchemaJson')"
                rows="8"
                :error-messages="expertSchemaError ? [expertSchemaError] : []"
                style="font-family: monospace;"
                @input="expertSchemaError = ''"
              />
            </VCardText>
          </VCard>

          <!-- Save button -->
          <VBtn
            v-platform-can="'manage_modules'"
            :loading="isSaving"
            :disabled="!isDirty"
            :variant="isDirty ? 'elevated' : 'tonal'"
            class="mb-6"
            @click="saveConfig"
          >
            {{ t('platformModules.saveConfiguration') }}
          </VBtn>

      </template>
    </template>
  </div>
</template>
