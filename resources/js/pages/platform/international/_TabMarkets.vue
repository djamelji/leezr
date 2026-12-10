<script setup>
import { usePlatformMarketsStore } from '@/modules/platform-admin/markets/markets.store'
import { useAppToast } from '@/composables/useAppToast'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'

const { t } = useI18n()
const router = useRouter()
const marketsStore = usePlatformMarketsStore()
const { toast } = useAppToast()

// ADR-962.62 (H5.3c) — readers (view_markets / publish_market_rules) see the list ; writing stays manage_markets
const platformAuth = usePlatformAuthStore()
const canManage = computed(() => platformAuth.hasPermission('manage_markets'))

const isLoading = ref(true)

// Import / Export
const importFile = ref(null)
const importLoading = ref(false)
const isImportPreviewOpen = ref(false)
const importPreview = ref(null)

const handleExport = async () => {
  try {
    const data = await marketsStore.exportMarkets()
    const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')

    a.href = url
    a.download = 'markets-export.json'
    a.click()
    URL.revokeObjectURL(url)
  }
  catch (error) {
    toast(error?.data?.message || t('common.error'), 'error')
  }
}

const handleImportFile = async file => {
  if (!file)
    return

  const formData = new FormData()

  formData.append('file', file)
  importLoading.value = true

  try {
    importPreview.value = await marketsStore.importMarketsPreview(formData)
    isImportPreviewOpen.value = true
  }
  catch (error) {
    toast(error?.data?.message || t('common.error'), 'error')
  }
  finally {
    importLoading.value = false
  }
}

const handleImportApply = async () => {
  if (!importFile.value)
    return

  const formData = new FormData()

  formData.append('file', importFile.value)
  importLoading.value = true

  try {
    const data = await marketsStore.importMarketsApply(formData)

    toast(data.message || t('marketImport.applied'), 'success')
    isImportPreviewOpen.value = false
    importFile.value = null
  }
  catch (error) {
    toast(error?.data?.message || t('common.error'), 'error')
  }
  finally {
    importLoading.value = false
  }
}

// Create dialog
const isCreateDialogOpen = ref(false)
const createLoading = ref(false)

const createForm = ref({
  key: '',
  name: '',
  // CU (ADR-907) — a new Market is entered explicitly, never prefilled with France's values
  currency: '',
  locale: '',
  timezone: '',
  dial_code: '',
})

const headers = [
  { title: t('markets.flag'), key: 'flag_svg', width: '60px', sortable: false },
  { title: t('markets.key'), key: 'key', width: '80px' },
  { title: t('markets.name'), key: 'name' },
  { title: t('markets.currency'), key: 'currency', width: '100px' },
  { title: t('markets.locale'), key: 'locale', width: '120px' },
  { title: t('markets.timezone'), key: 'timezone' },
  { title: t('markets.isDefault'), key: 'is_default', width: '100px', align: 'center' },
  { title: t('markets.isActive'), key: 'is_active', width: '100px', align: 'center' },
  { title: t('markets.companiesCount'), key: 'companies_count', width: '120px', align: 'center' },
  { title: t('common.actions'), key: 'actions', sortable: false, width: '100px', align: 'center' },
]

onMounted(async () => {
  try {
    await marketsStore.fetchMarkets()
  }
  finally {
    isLoading.value = false
  }
})

const openCreateDialog = () => {
  createForm.value = {
    key: '',
    name: '',
    currency: '',
    locale: '',
    timezone: '',
    dial_code: '',
  }
  isCreateDialogOpen.value = true
}

const handleCreate = async () => {
  createLoading.value = true

  try {
    const data = await marketsStore.createMarket({ ...createForm.value })

    toast(data.message || t('markets.created'), 'success')
    isCreateDialogOpen.value = false
    router.push({ name: 'platform-markets-key', params: { key: data.market.key } })
  }
  catch (error) {
    toast(error?.data?.message || t('common.error'), 'error')
  }
  finally {
    createLoading.value = false
  }
}

const handleToggleActive = async market => {
  try {
    const data = await marketsStore.toggleActive(market.id)

    toast(data.message, 'success')
  }
  catch (error) {
    toast(error?.data?.message || t('common.error'), 'error')
  }
}

const handleSetDefault = async market => {
  try {
    const data = await marketsStore.setDefault(market.id)

    toast(data.message, 'success')
    await marketsStore.fetchMarkets()
  }
  catch (error) {
    toast(error?.data?.message || t('common.error'), 'error')
  }
}

const navigateToMarket = key => {
  router.push({ name: 'platform-markets-key', params: { key } })
}
</script>

<template>
  <div>
    <!-- Header -->
    <div class="d-flex align-center justify-space-between mb-6">
      <div>
        <h5 class="text-h5">
          {{ t('markets.title') }}
        </h5>
      </div>
      <div
        v-if="canManage"
        class="d-flex gap-2"
        data-test="markets-write-actions"
      >
        <VBtn
          variant="outlined"
          prepend-icon="tabler-download"
          @click="handleExport"
        >
          {{ t('common.export') }}
        </VBtn>
        <VBtn
          variant="outlined"
          prepend-icon="tabler-upload"
          :loading="importLoading"
          @click="$refs.importInput.click()"
        >
          {{ t('common.import') }}
        </VBtn>
        <input
          ref="importInput"
          type="file"
          accept=".json"
          class="d-none"
          @change="e => { importFile = e.target.files[0]; handleImportFile(e.target.files[0]) }"
        >
        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          @click="openCreateDialog"
        >
          {{ t('markets.addMarket') }}
        </VBtn>
      </div>
    </div>

    <!-- Markets Table -->
    <VCard>
      <VDataTable
        :headers="headers"
        :items="marketsStore.markets"
        :loading="isLoading"
        class="text-no-wrap"
        @click:row="(_, { item }) => navigateToMarket(item.key)"
      >
        <template #item.flag_svg="{ item }">
          <span
            v-if="item.flag_svg"
            v-html="item.flag_svg"
            class="d-inline-flex"
            style="width: 32px; height: 22px;"
          />
          <VIcon
            v-else
            icon="tabler-flag"
            size="20"
            color="disabled"
          />
        </template>

        <template #item.key="{ item }">
          <span class="font-weight-medium">{{ item.key }}</span>
        </template>

        <template #item.is_default="{ item }">
          <VChip
            v-if="item.is_default"
            color="primary"
            size="small"
          >
            {{ t('markets.isDefault') }}
          </VChip>
        </template>

        <template #item.is_active="{ item }">
          <VChip
            :color="item.is_active ? 'success' : 'secondary'"
            size="small"
          >
            {{ item.is_active ? t('common.active') : t('common.inactive') }}
          </VChip>
        </template>

        <template #item.actions="{ item }">
          <VMenu v-if="canManage">
            <template #activator="{ props }">
              <VBtn
                :aria-label="$t('common.actions')"
                v-bind="props"
                icon="tabler-dots-vertical"
                variant="text"
                size="small"
                @click.stop
              />
            </template>
            <VList density="compact">
              <VListItem @click="navigateToMarket(item.key)">
                <template #prepend>
                  <VIcon
                    icon="tabler-edit"
                    size="20"
                  />
                </template>
                <VListItemTitle>{{ t('common.edit') }}</VListItemTitle>
              </VListItem>
              <VListItem
                v-if="!item.is_default"
                @click="handleSetDefault(item)"
              >
                <template #prepend>
                  <VIcon
                    icon="tabler-star"
                    size="20"
                  />
                </template>
                <VListItemTitle>{{ t('markets.setDefault') }}</VListItemTitle>
              </VListItem>
              <VListItem @click="handleToggleActive(item)">
                <template #prepend>
                  <VIcon
                    :icon="item.is_active ? 'tabler-eye-off' : 'tabler-eye'"
                    size="20"
                  />
                </template>
                <VListItemTitle>{{ item.is_active ? t('common.deactivate') : t('common.activate') }}</VListItemTitle>
              </VListItem>
            </VList>
          </VMenu>
        </template>

        <template #no-data>
          <div class="text-center pa-8">
            <VIcon
              icon="tabler-world-off"
              size="48"
              color="secondary"
              class="mb-4"
            />
            <p class="text-body-1 text-medium-emphasis">
              {{ t('markets.noMarkets') }}
            </p>
          </div>
        </template>
      </VDataTable>
    </VCard>

    <!-- Import Preview Dialog -->
    <VDialog
      v-model="isImportPreviewOpen"
      max-width="500"
    >
      <VCard :title="t('marketImport.preview')">
        <VCardText v-if="importPreview">
          <div
            v-if="importPreview.markets_to_create?.length"
            class="mb-4"
          >
            <p class="text-body-2 font-weight-medium mb-2">
              {{ t('marketImport.marketsToCreate') }} ({{ importPreview.markets_to_create.length }})
            </p>
            <VChip
              v-for="key in importPreview.markets_to_create"
              :key="key"
              color="success"
              size="small"
              class="me-1 mb-1"
            >
              {{ key }}
            </VChip>
          </div>
          <div v-if="importPreview.markets_to_update?.length">
            <p class="text-body-2 font-weight-medium mb-2">
              {{ t('marketImport.marketsToUpdate') }} ({{ importPreview.markets_to_update.length }})
            </p>
            <VChip
              v-for="key in importPreview.markets_to_update"
              :key="key"
              color="warning"
              size="small"
              class="me-1 mb-1"
            >
              {{ key }}
            </VChip>
          </div>
          <p
            v-if="!importPreview.markets_to_create?.length && !importPreview.markets_to_update?.length"
            class="text-medium-emphasis"
          >
            {{ t('marketImport.noChanges') }}
          </p>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="outlined"
            @click="isImportPreviewOpen = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="importLoading"
            :disabled="!importPreview?.markets_to_create?.length && !importPreview?.markets_to_update?.length"
            @click="handleImportApply"
          >
            {{ t('marketImport.applied') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Create Market Dialog -->
    <VDialog
      v-model="isCreateDialogOpen"
      max-width="500"
    >
      <VCard :title="t('markets.addMarket')">
        <VCardText>
          <VRow>
            <VCol cols="12">
              <AppTextField
                v-model="createForm.key"
                :label="t('markets.key')"
                placeholder="FR"
                hint="ISO country code (e.g. FR, US, GB)"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="createForm.name"
                :label="t('markets.name')"
                placeholder="France"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="createForm.currency"
                :label="t('markets.currency')"
                placeholder="EUR"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="createForm.locale"
                :label="t('markets.locale')"
                placeholder="fr-FR"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="createForm.timezone"
                :label="t('markets.timezone')"
                placeholder="Europe/Paris"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="createForm.dial_code"
                :label="t('markets.dialCode')"
                placeholder="+33"
              />
            </VCol>
          </VRow>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="outlined"
            @click="isCreateDialogOpen = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="createLoading"
            @click="handleCreate"
          >
            {{ t('common.create') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>
