<script setup>
import { usePlatformMarketsStore } from '@/modules/platform-admin/markets/markets.store'
import { useAppToast } from '@/composables/useAppToast'
import MarketRules from './_MarketRules.vue'
import MarketWorkforceDefaults from './_MarketWorkforceDefaults.vue'
import MarketGeography from './_MarketGeography.vue'
import MarketPresets from './_MarketPresets.vue'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.markets',
    anyPermission: ['manage_markets', 'view_markets', 'publish_market_rules'], // ADR-801 · ADR-897 : readers and validators see the rules
    navActiveLink: 'platform-settings-tab', // ADR-962.63 : Paramètres › International › Marchés
  },
})

const { t } = useI18n()
const route = useRoute('platform-markets-key')
const router = useRouter()
const marketsStore = usePlatformMarketsStore()
const { toast } = useAppToast()

const isLoading = ref(true)
const isSaving = ref(false)
// ADR-897 — a reader / validator (no manage_markets) only reaches the dated rules of the Market
const canManage = computed(() => usePlatformAuthStore().hasPermission('manage_markets'))
const canReadTrades = computed(() => ['manage_jobdomains', 'view_jobdomains', 'review_market_rules_legal'].some(p => usePlatformAuthStore().hasPermission(p))) // ADR-949
const activeTab = ref(useRoute().query.rule !== undefined ? 'rules' : (canManage.value ? 'general' : 'rules')) // ADR-930 : the reviewer arrives on the rule to verify
const backTo = computed(() => ({ name: 'platform-settings-tab', params: { tab: 'markets' } })) // ADR-962.63 : back to Paramètres › International › Marchés, for every reader

// General form
const form = reactive({
  key: '',
  name: '',
  currency: '',
  locale: '',
  timezone: '',
  dial_code: '',
  flag_code: '',
  flag_svg: '',
  is_active: true,
  is_default: false,
  sort_order: 0,
  recovery_window_days: '', // P4 (D-P4-1) : empty → the default (30 days)
})

// Legal status dialog
const isLegalDialogOpen = ref(false)
const legalDialogMode = ref('create')
const legalForm = reactive({
  id: null,
  key: '',
  name: '',
  description: '',
  is_vat_applicable: true,
  vat_rate: 20,
  is_default: false,
  sort_order: 0,
})

// Companies pagination
const companiesPage = ref(1)

const loadMarket = async () => {
  isLoading.value = true

  try {
    const data = await marketsStore.fetchMarket(route.params.key, companiesPage.value)

    Object.assign(form, {
      key: data.market.key,
      name: data.market.name,
      currency: data.market.currency,
      locale: data.market.locale,
      timezone: data.market.timezone,
      dial_code: data.market.dial_code,
      flag_code: data.market.flag_code || '',
      flag_svg: data.market.flag_svg || '',
      is_active: data.market.is_active,
      is_default: data.market.is_default,
      sort_order: data.market.sort_order,
      recovery_window_days: data.market.recovery_window_days ?? '',
    })
  }
  catch {
    toast(t('common.error'), 'error')
    router.push(backTo.value)
  }
  finally {
    isLoading.value = false
  }
}

onMounted(loadMarket)

// ─── General save ───────────────────────────────────
const saveGeneral = async () => {
  isSaving.value = true

  try {
    const data = await marketsStore.updateMarket(marketsStore.currentMarket.id, {
      ...form,
      recovery_window_days: form.recovery_window_days === '' || form.recovery_window_days === null ? null : Number(form.recovery_window_days),
      language_keys: marketsStore.currentMarket?.languages?.map(l => l.key) || [],
    })

    toast(data.message || t('markets.saved'), 'success')
  }
  catch (error) {
    toast(error?.data?.message || t('common.error'), 'error')
  }
  finally {
    isSaving.value = false
  }
}

// ─── Flag reset ─────────────────────────────────────
const hasDefaultFlag = computed(() => {
  return ['FR', 'GB'].includes(form.key)
})

const resetToDefaultFlag = async () => {
  const data = await marketsStore.fetchMarket(route.params.key)

  form.flag_svg = data.market.flag_svg || ''
  form.flag_code = data.market.flag_code || ''
}

// ─── Legal statuses ─────────────────────────────────
const openAddLegal = () => {
  legalDialogMode.value = 'create'
  Object.assign(legalForm, { id: null, key: '', name: '', description: '', is_vat_applicable: true, vat_rate: 20, is_default: false, sort_order: 0 })
  isLegalDialogOpen.value = true
}

const openEditLegal = ls => {
  legalDialogMode.value = 'edit'
  Object.assign(legalForm, { ...ls })
  isLegalDialogOpen.value = true
}

const saveLegal = async () => {
  try {
    if (legalDialogMode.value === 'create') {
      const data = await marketsStore.createLegalStatus(form.key, { ...legalForm })

      toast(data.message || t('legalStatuses.saved'), 'success')
    }
    else {
      const data = await marketsStore.updateLegalStatus(legalForm.id, { ...legalForm })

      toast(data.message || t('legalStatuses.saved'), 'success')
    }
    isLegalDialogOpen.value = false
  }
  catch (error) {
    toast(error?.data?.message || t('common.error'), 'error')
  }
}

const deleteLegal = async id => {
  try {
    const data = await marketsStore.deleteLegalStatus(id)

    toast(data.message || t('legalStatuses.deleted'), 'success')
  }
  catch (error) {
    toast(error?.data?.message || t('common.error'), 'error')
  }
}

// ─── Languages ──────────────────────────────────────
const allLanguages = ref([])

const loadLanguages = async () => {
  await marketsStore.fetchLanguages()
  allLanguages.value = marketsStore.languages
}

const assignedLanguageKeys = computed(() => {
  return marketsStore.currentMarket?.languages?.map(l => l.key) || []
})

const toggleLanguage = async langKey => {
  const current = [...assignedLanguageKeys.value]
  const idx = current.indexOf(langKey)

  if (idx !== -1)
    current.splice(idx, 1)
  else
    current.push(langKey)

  try {
    await marketsStore.updateMarket(marketsStore.currentMarket.id, {
      ...form,
      language_keys: current,
    })
    await loadMarket()
    toast(t('markets.saved'), 'success')
  }
  catch (error) {
    toast(error?.data?.message || t('common.error'), 'error')
  }
}

watch(activeTab, val => {
  if (val === 'languages' && allLanguages.value.length === 0)
    loadLanguages()
})

// ─── Companies pagination ───────────────────────────
const loadCompaniesPage = async page => {
  companiesPage.value = page
  await marketsStore.fetchMarket(route.params.key, page)
}

const companyHeaders = [
  { title: t('common.name'), key: 'name' },
  { title: t('common.status'), key: 'status', width: '120px' },
  { title: t('legalStatuses.title'), key: 'legal_status_key' },
  { title: t('common.actions'), key: 'actions', sortable: false, width: '100px' },
]

const legalHeaders = [
  { title: t('legalStatuses.key'), key: 'key', width: '120px' },
  { title: t('legalStatuses.name'), key: 'name' },
  { title: t('legalStatuses.description'), key: 'description' },
  { title: t('legalStatuses.subjectToVat'), key: 'vat_display', width: '160px' },
  { title: t('legalStatuses.isDefault'), key: 'is_default', width: '100px', align: 'center' },
  { title: t('common.actions'), key: 'actions', sortable: false, width: '120px' },
]
</script>

<template>
  <div>
    <!-- Back + Header -->
    <div class="d-flex align-center mb-6">
      <VBtn
        :aria-label="$t('common.back')"
        icon="tabler-arrow-left"
        variant="text"
        class="me-2"
        @click="router.push(backTo)"
      />
      <div v-if="!isLoading">
        <h4 class="text-h4">
          {{ form.name }}
        </h4>
        <span class="text-body-2 text-medium-emphasis">{{ form.key }} — {{ form.currency }} — {{ form.locale }}</span>
      </div>
      <VProgressCircular
        v-else
        indeterminate
        size="24"
      />
    </div>

    <!-- Tabs -->
    <VTabs
      v-model="activeTab"
      class="v-tabs-pill mb-6"
    >
      <VTab
        v-if="canManage"
        value="general"
      >
        <VIcon
          size="20"
          start
          icon="tabler-settings"
        />
        {{ t('markets.tabs.general') }}
      </VTab>
      <VTab
        v-if="canManage"
        value="legal"
      >
        <VIcon
          size="20"
          start
          icon="tabler-gavel"
        />
        {{ t('markets.tabs.legalStatuses') }}
      </VTab>
      <VTab
        v-if="canManage"
        value="languages"
      >
        <VIcon
          size="20"
          start
          icon="tabler-language"
        />
        {{ t('markets.tabs.languages') }}
      </VTab>
      <VTab value="rules">
        <VIcon
          size="20"
          start
          icon="tabler-gavel"
        />
        {{ t('marketRules.tab') }}
      </VTab>
      <VTab
        v-if="canManage"
        value="companies"
      >
        <VIcon
          size="20"
          start
          icon="tabler-building"
        />
        {{ t('markets.tabs.companies') }}
      </VTab>
    </VTabs>

    <VWindow
      v-model="activeTab"
      class="disable-tab-transition"
      :touch="false"
    >
      <!-- Tab 1: General -->
      <VWindowItem value="general">
        <VCard :loading="isLoading">
          <VCardText v-if="!isLoading">
            <VRow>
              <VCol
                cols="12"
                md="6"
              >
                <AppTextField
                  v-model="form.name"
                  :label="t('markets.name')"
                />
              </VCol>
              <VCol
                cols="12"
                md="6"
              >
                <AppTextField
                  v-model="form.key"
                  :label="t('markets.key')"
                  disabled
                />
              </VCol>
              <VCol
                cols="12"
                md="4"
              >
                <AppTextField
                  v-model="form.currency"
                  :label="t('markets.currency')"
                />
              </VCol>
              <VCol
                cols="12"
                md="4"
              >
                <AppTextField
                  v-model="form.locale"
                  :label="t('markets.locale')"
                />
              </VCol>
              <VCol
                cols="12"
                md="4"
              >
                <AppTextField
                  v-model="form.dial_code"
                  :label="t('markets.dialCode')"
                />
              </VCol>
              <VCol
                cols="12"
                md="6"
              >
                <AppTextField
                  v-model="form.timezone"
                  :label="t('markets.timezone')"
                />
              </VCol>
              <VCol
                cols="12"
                md="6"
              >
                <AppTextField
                  v-model="form.sort_order"
                  :label="t('markets.sortOrder')"
                  type="number"
                />
              </VCol>
              <!-- P4 (D-P4-1) : the data recovery window after the end of a contract ; a change applies to the contracts ending from now on -->
              <VCol
                cols="12"
                md="6"
              >
                <AppTextField
                  v-model="form.recovery_window_days"
                  :label="t('markets.recoveryWindowDays')"
                  :hint="t('markets.recoveryWindowHint')"
                  persistent-hint
                  type="number"
                  min="1"
                  max="365"
                  placeholder="30"
                  data-test="market-recovery-window"
                />
              </VCol>
              <VCol
                cols="12"
                md="6"
              >
                <VSwitch
                  v-model="form.is_active"
                  :label="t('markets.isActive')"
                />
              </VCol>
              <VCol
                cols="12"
                md="6"
              >
                <VSwitch
                  v-model="form.is_default"
                  :label="t('markets.isDefault')"
                  disabled
                />
              </VCol>

              <!-- Flag Section -->
              <VCol cols="12">
                <h6 class="text-h6 mb-2">
                  {{ t('markets.flag') }}
                </h6>
              </VCol>
              <VCol
                cols="12"
                md="4"
              >
                <AppTextField
                  v-model="form.flag_code"
                  :label="t('markets.flagCode')"
                  placeholder="FR"
                  hint="ISO 3166-1 alpha-2"
                />
              </VCol>
              <VCol
                cols="12"
                md="8"
              >
                <div class="d-flex align-center gap-4">
                  <div
                    v-if="form.flag_svg"
                    v-html="form.flag_svg"
                    style="width: 64px; height: 44px;"
                    class="border rounded pa-1 d-flex align-center justify-center"
                  />
                  <VIcon
                    v-else
                    icon="tabler-flag-off"
                    size="40"
                    color="disabled"
                  />
                  <VBtn
                    v-if="hasDefaultFlag"
                    variant="outlined"
                    size="small"
                    prepend-icon="tabler-restore"
                    @click="resetToDefaultFlag"
                  >
                    {{ t('markets.flagReset') }}
                  </VBtn>
                </div>
              </VCol>
              <VCol cols="12">
                <AppTextarea
                  v-model="form.flag_svg"
                  :label="t('markets.flagSvg')"
                  rows="4"
                  placeholder="<svg viewBox='0 0 640 480'>...</svg>"
                  :hint="t('markets.flagSvgHint')"
                />
              </VCol>
            </VRow>
          </VCardText>
          <VDivider />
          <VCardActions class="pa-4">
            <VBtn
              color="primary"
              :loading="isSaving"
              :disabled="isLoading"
              @click="saveGeneral"
            >
              {{ t('common.save') }}
            </VBtn>
          </VCardActions>
        </VCard>
      </VWindowItem>

      <!-- Tab 2: Legal Statuses -->
      <VWindowItem value="legal">
        <VCard>
          <VCardTitle class="d-flex align-center justify-space-between">
            <span>{{ t('legalStatuses.title') }}</span>
            <VBtn
              size="small"
              color="primary"
              prepend-icon="tabler-plus"
              @click="openAddLegal"
            >
              {{ t('legalStatuses.addStatus') }}
            </VBtn>
          </VCardTitle>
          <VDataTable
            :headers="legalHeaders"
            :items="marketsStore.currentMarket?.legal_statuses || []"
            class="text-no-wrap"
          >
            <template #item.vat_display="{ item }">
              <template v-if="item.is_vat_applicable">
                <VChip
                  color="info"
                  size="small"
                >
                  {{ item.vat_rate }}%
                </VChip>
              </template>
              <span
                v-else
                class="text-medium-emphasis text-body-2"
              >{{ t('legalStatuses.notSubjectToVat') }}</span>
            </template>
            <template #item.is_default="{ item }">
              <VChip
                v-if="item.is_default"
                color="primary"
                size="small"
              >
                {{ t('legalStatuses.isDefault') }}
              </VChip>
            </template>
            <template #item.actions="{ item }">
              <VBtn
                :aria-label="$t('common.edit')"
                icon="tabler-edit"
                variant="text"
                size="small"
                @click="openEditLegal(item)"
              />
              <VBtn
                :aria-label="$t('common.delete')"
                :title="$t('common.delete')"
                icon="tabler-trash"
                variant="text"
                size="small"
                color="error"
                @click="deleteLegal(item.id)"
              />
            </template>
          </VDataTable>
        </VCard>
      </VWindowItem>

      <!-- Tab 3: Languages -->
      <VWindowItem value="languages">
        <VCard>
          <VCardTitle>{{ t('markets.tabs.languages') }}</VCardTitle>
          <VCardText>
            <p class="text-body-2 text-medium-emphasis mb-4">
              {{ t('languages.title') }}
            </p>
            <div class="d-flex flex-wrap gap-3">
              <VChip
                v-for="lang in allLanguages"
                :key="lang.key"
                :color="assignedLanguageKeys.includes(lang.key) ? 'primary' : 'default'"
                :variant="assignedLanguageKeys.includes(lang.key) ? 'elevated' : 'outlined'"
                size="large"
                @click="toggleLanguage(lang.key)"
              >
                <VIcon
                  v-if="assignedLanguageKeys.includes(lang.key)"
                  start
                  icon="tabler-check"
                />
                {{ lang.native_name }} ({{ lang.key }})
              </VChip>
            </div>
          </VCardText>
        </VCard>
      </VWindowItem>

      <!-- ADR-880 — Règles du marché (versions datées) -->
      <VWindowItem value="rules">
        <!-- C1 (ADR-907) — fuseaux admis et subdivisions du Market -->
        <MarketGeography
          v-if="activeTab === 'rules'"
          :market-key="String(route.params.key)"
        />
        <!-- ADR-919 : Workforce readiness and default absence types of the country (moved from the former referentials) -->
        <MarketWorkforceDefaults
          v-if="activeTab === 'rules'"
          :market-key="String(route.params.key)"
        />
        <MarketRules
          v-if="activeTab === 'rules'"
          :market-key="String(route.params.key)"
        />
        <!-- ADR-962.62 (H5.3c) — the organisation presets that concern this market (read only, jobdomain readers) -->
        <MarketPresets
          v-if="activeTab === 'rules'"
          :market-key="String(route.params.key)"
        />
        <!-- ADR-949 — the collective agreements are read and reviewed in each trade's context (ADR-919) -->
        <VCard
          v-if="activeTab === 'rules' && canReadTrades"
          class="mt-6"
          data-test="market-trade-conventions-link"
        >
          <VList>
            <VListItem
              :to="{ name: 'platform-catalog-tab', params: { tab: 'jobdomains' } }"
              prepend-icon="tabler-scale"
              append-icon="tabler-chevron-right"
              :title="t('regulatoryNav.tradeConventions')"
              :subtitle="t('regulatoryNav.tradeConventionsHint')"
              lines="two"
            />
          </VList>
        </VCard>
      </VWindowItem>

      <!-- Tab 4: Companies -->
      <VWindowItem value="companies">
        <VCard>
          <VCardTitle>{{ t('markets.tabs.companies') }}</VCardTitle>
          <VDataTable
            :headers="companyHeaders"
            :items="marketsStore.marketCompanies"
          >
            <template #item.status="{ item }">
              <VChip
                :color="item.status === 'active' ? 'success' : 'warning'"
                size="small"
              >
                {{ item.status }}
              </VChip>
            </template>
            <template #item.actions="{ item }">
              <VBtn
                :aria-label="$t('common.view')"
                icon="tabler-eye"
                variant="text"
                size="small"
                :to="`/platform/companies/${item.id}`"
              />
            </template>
            <template #bottom>
              <VDivider />
              <div class="d-flex align-center justify-end pa-2">
                <VPagination
                  v-if="marketsStore.marketCompaniesPagination.last_page > 1"
                  v-model="companiesPage"
                  :length="marketsStore.marketCompaniesPagination.last_page"
                  density="comfortable"
                  @update:model-value="loadCompaniesPage"
                />
              </div>
            </template>
          </VDataTable>
        </VCard>
      </VWindowItem>
    </VWindow>

    <!-- Legal Status Dialog -->
    <VDialog
      v-model="isLegalDialogOpen"
      max-width="500"
    >
      <VCard :title="legalDialogMode === 'create' ? t('legalStatuses.addStatus') : t('common.edit')">
        <VCardText>
          <VRow>
            <VCol cols="12">
              <AppTextField
                v-model="legalForm.key"
                :label="t('legalStatuses.key')"
                :disabled="legalDialogMode === 'edit'"
                placeholder="sas"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="legalForm.name"
                :label="t('legalStatuses.name')"
                placeholder="SAS"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="legalForm.description"
                :label="t('legalStatuses.description')"
              />
            </VCol>
            <VCol cols="12">
              <VSwitch
                v-model="legalForm.is_vat_applicable"
                :label="t('legalStatuses.subjectToVat')"
                color="primary"
              />
            </VCol>
            <VCol
              v-if="legalForm.is_vat_applicable"
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="legalForm.vat_rate"
                :label="t('legalStatuses.vatRate')"
                type="number"
                suffix="%"
              />
            </VCol>
            <VCol
              v-if="!legalForm.is_vat_applicable"
              cols="12"
            >
              <span class="text-body-2 text-medium-emphasis">{{ t('legalStatuses.notSubjectToVat') }}</span>
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <VSwitch
                v-model="legalForm.is_default"
                :label="t('legalStatuses.isDefault')"
              />
            </VCol>
          </VRow>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="outlined"
            @click="isLegalDialogOpen = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            @click="saveLegal"
          >
            {{ t('common.save') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>
