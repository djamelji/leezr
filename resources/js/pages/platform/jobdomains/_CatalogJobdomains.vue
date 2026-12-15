<script setup>
import AppDialog from '@/components/app/AppDialog.vue'
import AppEmptyState from '@/components/app/AppEmptyState.vue'
import { $platformApi } from '@/utils/platformApi'
import { usePlatformJobdomainsStore } from '@/modules/platform-admin/jobdomains/jobdomains.store'
import { useAppToast } from '@/composables/useAppToast'

// Sub-component — no definePage — hub: platform/catalog/[tab].vue
// MF-4 — the trades as cards : what each one is, how many companies use it, whether it is offered at signup and how
// ready it is (computed by the server : conventions, validated provisions, modules, presets). « Créer un métier »
// starts from the universal base and opens the new trade's studio, where the overview says what is left to do.

const { t } = useI18n()
const router = useRouter()
const jobdomainsStore = usePlatformJobdomainsStore()
const { toast } = useAppToast()

const isLoading = ref(true)
const readiness = ref({})
const search = ref('')

// the studio's progress (server-computed, the same the studio overview shows)
const loadReadiness = () => Promise.all(jobdomainsStore.jobdomains.map(async jd => {
  readiness.value[jd.id] = await $platformApi(`/jobdomains/${jd.id}/studio`).catch(() => null)
}))

const progressOf = jd => {
  const p = readiness.value[jd.id]
  if (!p) return null
  const attention = p.readiness?.state === 'attention'
  const tone = attention ? 'error' : (p.state === 'incomplete' ? 'warning' : 'success')

  return { done: p.done, total: p.total, pct: Math.round((100 * p.done) / p.total), tone,
    label: attention ? t('jdIndex.attention') : t(`jdStudio.status.${p.state}`) }
}

onMounted(async () => {
  try {
    await jobdomainsStore.fetchJobdomains()
  }
  finally {
    isLoading.value = false
  }
  loadReadiness()
})

const trades = computed(() => {
  const q = search.value.trim().toLowerCase()

  return [...jobdomainsStore.jobdomains]
    .filter(jd => !q || `${jd.label} ${jd.key} ${jd.sector || ''} ${jd.description || ''}`.toLowerCase().includes(q))
    .sort((a, b) => (b.companies_count || 0) - (a.companies_count || 0) || a.label.localeCompare(b.label))
})


// ─── Create : name first, the code follows ──────────
const isCreateDialogOpen = ref(false)
const createForm = ref({ key: '', label: '', description: '', sector: '' })
const keyTouched = ref(false)
const createLoading = ref(false)

const slug = s => String(s || '').normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').replace(/^[^a-z]+/, '').slice(0, 50)

watch(() => createForm.value.label, v => { if (!keyTouched.value) createForm.value.key = slug(v) })

const openCreate = () => {
  createForm.value = { key: '', label: '', description: '', sector: '' }
  keyTouched.value = false
  isCreateDialogOpen.value = true
}

const createValid = computed(() => createForm.value.label.trim().length >= 2 && /^[a-z][a-z0-9_]*$/.test(createForm.value.key))

const handleCreate = async () => {
  if (!createValid.value) return
  createLoading.value = true

  try {
    const data = await jobdomainsStore.createJobdomain({
      key: createForm.value.key,
      label: createForm.value.label.trim(),
      description: createForm.value.description || null,
      sector: createForm.value.sector || null,
    })

    toast(t('jdIndex.created', { name: data.jobdomain.label }), 'success')
    isCreateDialogOpen.value = false
    router.push({ name: 'platform-jobdomains-id-tab', params: { id: data.jobdomain.id, tab: 'overview' } })
  }
  catch (error) {
    toast(error?.data?.message || Object.values(error?.data?.errors || {})[0]?.[0] || t('platformJobdomains.failedToCreate'), 'error')
  }
  finally {
    createLoading.value = false
  }
}

// ─── Delete (only a trade no company uses) ──────────
const isDeleteDialogOpen = ref(false)
const deletingJobdomain = ref(null)

const confirmDelete = jobdomain => {
  deletingJobdomain.value = jobdomain
  isDeleteDialogOpen.value = true
}

const handleDelete = async () => {
  if (!deletingJobdomain.value) return

  try {
    const data = await jobdomainsStore.deleteJobdomain(deletingJobdomain.value.id)

    toast(data.message, 'success')
  }
  catch (error) {
    toast(error?.data?.message || t('platformJobdomains.failedToDelete'), 'error')
  }
  finally {
    isDeleteDialogOpen.value = false
    deletingJobdomain.value = null
  }
}
</script>

<template>
  <div data-test="jd-index">
    <div class="d-flex flex-wrap align-center gap-3 mb-5">
      <div class="flex-grow-1">
        <p class="text-body-2 text-medium-emphasis mb-0">
          {{ t('jdIndex.subtitle') }}
        </p>
      </div>
      <AppTextField
        v-if="jobdomainsStore.jobdomains.length > 6"
        v-model="search"
        :placeholder="t('jdIndex.search')"
        :aria-label="t('jdIndex.search')"
        prepend-inner-icon="tabler-search"
        density="compact"
        style="max-inline-size: 260px;"
      />
      <VBtn
        v-platform-can="'manage_jobdomains'"
        prepend-icon="tabler-plus"
        data-test="jd-create"
        @click="openCreate"
      >
        {{ t('jdIndex.create') }}
      </VBtn>
    </div>

    <div
      v-if="isLoading"
      class="jd-cards"
    >
      <VSkeletonLoader
        v-for="n in 3"
        :key="n"
        type="article"
      />
    </div>

    <AppEmptyState
      v-else-if="!trades.length"
      :title="t('platformJobdomains.noJobDomains')"
    />

    <div
      v-else
      class="jd-cards"
    >
      <VCard
        v-for="jd in trades"
        :key="jd.id"
        class="jd-card"
        :data-test="`jd-card-${jd.key}`"
      >
        <VCardItem>
          <VCardTitle class="text-wrap">
            <RouterLink
              :to="{ name: 'platform-jobdomains-id-tab', params: { id: jd.id, tab: 'overview' } }"
              class="jd-card__link"
            >
              {{ jd.label }}
            </RouterLink>
          </VCardTitle>
          <VCardSubtitle>{{ jd.sector || t('jdIndex.noSector') }}</VCardSubtitle>
          <template #append>
            <VMenu v-if="!jd.companies_count">
              <template #activator="{ props: p }">
                <IconBtn
                  v-platform-can="'manage_jobdomains'"
                  v-bind="p"
                  :aria-label="t('jdIndex.more', { name: jd.label })"
                >
                  <VIcon icon="tabler-dots-vertical" />
                </IconBtn>
              </template>
              <VList density="compact">
                <VListItem
                  prepend-icon="tabler-trash"
                  class="text-error"
                  @click="confirmDelete(jd)"
                >
                  {{ t('common.delete') }}
                </VListItem>
              </VList>
            </VMenu>
          </template>
        </VCardItem>

        <VCardText class="flex-grow-1">
          <p class="text-body-2 mb-4 jd-card__desc">
            {{ jd.description || t('jdIndex.noDescription') }}
          </p>

          <div class="d-flex flex-wrap gap-2 mb-4">
            <VChip
              size="small"
              label
              variant="tonal"
              :color="jd.is_active ? 'success' : 'secondary'"
            >
              {{ jd.is_active ? t('jdStudio.availability.active') : t('jdStudio.availability.inactive') }}
            </VChip>
            <VChip
              size="small"
              label
              variant="tonal"
              :color="jd.signup_available ? 'primary' : 'secondary'"
            >
              {{ jd.signup_available ? t('jdStudio.availability.signup') : t('jdStudio.availability.noSignup') }}
            </VChip>
          </div>

          <div
            v-if="progressOf(jd)"
            :data-test="`jd-card-readiness-${jd.key}`"
          >
            <div class="d-flex align-center justify-space-between text-body-2 mb-1">
              <span :class="`text-${progressOf(jd).tone}`">{{ progressOf(jd).label }}</span>
              <span class="text-medium-emphasis">{{ progressOf(jd).done }}/{{ progressOf(jd).total }}</span>
            </div>
            <VProgressLinear
              :model-value="progressOf(jd).pct"
              :color="progressOf(jd).tone"
              rounded
              height="6"
              :aria-label="t('jdIndex.readiness', { n: progressOf(jd).pct })"
            />
          </div>
          <VSkeletonLoader
            v-else
            type="text"
          />
        </VCardText>

        <VDivider />
        <div class="d-flex align-center px-5 py-3">
          <VIcon
            icon="tabler-building"
            size="18"
            class="me-2 text-medium-emphasis"
          />
          <span class="text-body-2 flex-grow-1">{{ t('jdIndex.companies', jd.companies_count || 0) }}</span>
          <VBtn
            size="small"
            variant="tonal"
            :to="{ name: 'platform-jobdomains-id-tab', params: { id: jd.id, tab: 'overview' } }"
            :data-test="`jd-open-${jd.key}`"
          >
            {{ t('jdIndex.open') }}
          </VBtn>
        </div>
      </VCard>
    </div>

    <!-- ─── Create ──────────────────────────────── -->
    <AppDialog
      v-model="isCreateDialogOpen"
      :title="t('jdIndex.createTitle')"
      :subtitle="t('jdIndex.createSubtitle')"
      :max-width="560"
      :persistent="createLoading"
    >
      <VForm
        class="d-flex flex-column gap-4"
        data-test="jd-create-form"
        @submit.prevent="handleCreate"
      >
        <AppTextField
          v-model="createForm.label"
          :label="t('jdIndex.name')"
          :placeholder="t('jdIndex.namePlaceholder')"
          autofocus
          data-test="jd-create-label"
        />
        <AppTextField
          v-model="createForm.sector"
          :label="t('jdIndex.sector')"
          :placeholder="t('jdIndex.sectorPlaceholder')"
          data-test="jd-create-sector"
        />
        <AppTextarea
          v-model="createForm.description"
          :label="t('jdIndex.description')"
          :placeholder="t('jdIndex.descriptionPlaceholder')"
          rows="2"
          data-test="jd-create-description"
        />
        <AppTextField
          v-model="createForm.key"
          :label="t('jdIndex.code')"
          :hint="t('jdIndex.codeHint')"
          persistent-hint
          data-test="jd-create-key"
          @update:model-value="keyTouched = true"
        />
        <VAlert
          type="info"
          variant="tonal"
          density="compact"
          class="text-body-2"
        >
          {{ t('jdIndex.baseline') }}
        </VAlert>
      </VForm>
      <template #actions>
        <VBtn
          variant="tonal"
          color="secondary"
          :disabled="createLoading"
          @click="isCreateDialogOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :disabled="!createValid"
          :loading="createLoading"
          data-test="jd-create-submit"
          @click="handleCreate"
        >
          {{ t('jdIndex.createSubmit') }}
        </VBtn>
      </template>
    </AppDialog>

    <!-- ─── Delete ──────────────────────────────── -->
    <AppDialog
      v-model="isDeleteDialogOpen"
      :title="t('platformJobdomains.confirmDeleteTitle')"
      :max-width="440"
    >
      <p class="text-body-1 mb-0">
        {{ t('platformJobdomains.confirmDeleteMessage', { name: deletingJobdomain?.label }) }}
      </p>
      <template #actions>
        <VBtn
          variant="tonal"
          color="secondary"
          @click="isDeleteDialogOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="error"
          @click="handleDelete"
        >
          {{ t('common.delete') }}
        </VBtn>
      </template>
    </AppDialog>
  </div>
</template>

<style scoped>
.jd-cards {
  display: grid;
  gap: 24px;
  grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
}

.jd-card {
  display: flex;
  flex-direction: column;
}

.jd-card__link {
  color: inherit;
  text-decoration: none;
}

.jd-card__link:hover {
  text-decoration: underline;
}

.jd-card__link:focus-visible {
  outline: 2px solid rgb(var(--v-theme-primary));
  outline-offset: 2px;
}

.jd-card__desc {
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}
</style>
