<script setup>
import { usePlatformNotificationStore } from '@/modules/platform-admin/notifications/notifications.store'

const { t, te } = useI18n()

// ADR-962.61 — the Platform / Companies boundary made visible : the operator chooses whose notifications they set
// (Platform by default) ; a « both » topic appears on either side
const scopeFilter = ref('platform')
const shownTopics = computed(() => scopeFilter.value === 'all' ? store.topics : store.topics.filter(x => x.scope === scopeFilter.value || x.scope === 'both'))
// ADR-962.61 — subject names in the operator's language from the stable key, unless an operator customised the label
const topicLabel = x => (x.label === x.default_label && te(`notificationTopics.${x.key.replace(/\./g, '_')}`)) ? t(`notificationTopics.${x.key.replace(/\./g, '_')}`) : x.label
const severityLabel = s => te(`notifications.severityLevels.${s}`) ? t(`notifications.severityLevels.${s}`) : s
const store = usePlatformNotificationStore()
const isEditDialogVisible = ref(false)
const editingTopic = ref(null)
const editForm = ref({})

onMounted(() => store.fetchTopics())

const categoryColors = {
  billing: 'primary',
  members: 'info',
  modules: 'success',
  security: 'error',
  system: 'secondary',
  support: 'warning',
}

const severityColors = {
  info: 'info',
  success: 'success',
  warning: 'warning',
  error: 'error',
}

const headers = [
  { title: '', key: 'icon', width: 50, sortable: false },
  { title: t('notifications.topic'), key: 'label' },
  { title: t('notifications.category'), key: 'category' },
  { title: t('notifications.scope'), key: 'scope' },
  { title: t('notifications.severity'), key: 'severity' },
  { title: t('notifications.defaultChannels'), key: 'default_channels', sortable: false },
  { title: t('notifications.deliveries7d'), key: 'delivery_count_7d' },
  { title: t('notifications.active'), key: 'is_active', sortable: false },
]

const openEdit = topic => {
  editingTopic.value = topic
  editForm.value = {
    label: topic.label,
    icon: topic.icon,
    severity: topic.severity,
    default_channels: [...(topic.default_channels || [])],
    sort_order: topic.sort_order,
  }
  isEditDialogVisible.value = true
}

const saveEdit = async () => {
  if (!editingTopic.value) return
  await store.updateTopic(editingTopic.value.key, editForm.value)
  isEditDialogVisible.value = false
}

const toggleActive = async topic => {
  await store.toggleTopic(topic.key)
}
</script>

<template>
  <VCard>
    <VCardTitle class="d-flex align-center">
      <VIcon
        icon="tabler-bell-cog"
        class="me-2"
      />
      {{ t('notifications.topicManagement') }}
    </VCardTitle>
    <VCardSubtitle>
      {{ t('notifications.topicManagementDesc') }}
    </VCardSubtitle>

    <!-- ADR-897 — topics declared in code but not installed / untranslated : signalled, installed only by system:sync -->
    <VCardText
      v-if="store.install"
      class="pb-0"
    >
      <VAlert
        v-if="store.install.missing.length || store.install.mismatch.length"
        type="warning"
        variant="tonal"
        density="compact"
        data-test="notif-topics-missing"
      >
        <div class="font-weight-medium">
          {{ t('notifications.install.missingTitle', { n: store.install.missing.length + store.install.mismatch.length }) }}
        </div>
        <div class="text-body-2">
          <code
            v-for="k in store.install.missing"
            :key="k"
            class="me-2"
          >{{ k }}</code>
          <code
            v-for="m in store.install.mismatch"
            :key="m.key"
            class="me-2"
          >{{ m.key }} ({{ m.database }} ≠ {{ m.code }})</code>
        </div>
        <div class="text-body-2 mt-1">
          {{ t('notifications.install.missingHint') }}
        </div>
      </VAlert>
      <VAlert
        v-else
        type="success"
        variant="tonal"
        density="compact"
        data-test="notif-topics-ok"
      >
        {{ t('notifications.install.ok', { n: store.install.declared }) }}
      </VAlert>
      <div
        v-if="store.install.untranslated.length"
        class="text-body-2 text-medium-emphasis mt-2"
        data-test="notif-topics-untranslated"
      >
        {{ t('notifications.install.untranslated', { list: [...new Set(store.install.untranslated.map(u => u.key))].join(', ') }) }}
      </div>
    </VCardText>

    <VCardText class="pb-0">
      <!-- same filter chips as « Mes notifications » -->
      <div
        class="d-flex gap-2 flex-wrap"
        data-test="notif-scope-filter"
      >
        <VChip
          v-for="sc in ['platform', 'company', 'all']"
          :key="sc"
          :color="scopeFilter === sc ? 'primary' : undefined"
          :variant="scopeFilter === sc ? 'elevated' : 'outlined'"
          :class="{ 'scope-active': scopeFilter === sc }"
          size="small"
          @click="scopeFilter = sc"
        >
          {{ t(`notifications.scopeFilter.${sc}`) }}
        </VChip>
      </div>
      <div class="text-body-2 text-medium-emphasis mt-2">
        {{ t(`notifications.scopeFilter.hint_${scopeFilter}`) }}
      </div>
    </VCardText>

    <VDataTable
      :headers="headers"
      :items="shownTopics"
      :loading="store.loading"
      item-value="key"
      class="text-no-wrap"
      @click:row="(e, { item }) => openEdit(item)"
    >
      <template #item.icon="{ item }">
        <VAvatar
          size="32"
          :color="severityColors[item.severity] || 'info'"
          variant="tonal"
        >
          <VIcon
            :icon="item.icon"
            size="18"
          />
        </VAvatar>
      </template>

      <template #item.label="{ item }">
        <span
          :title="item.key"
          data-test="notif-topic-label"
        >{{ topicLabel(item) }}</span>
      </template>

      <template #item.category="{ item }">
        <VChip
          size="small"
          :color="categoryColors[item.category] || 'secondary'"
        >
          {{ t(`notifications.category${item.category.charAt(0).toUpperCase() + item.category.slice(1)}`) }}
        </VChip>
      </template>

      <template #item.scope="{ item }">
        <VChip
          size="small"
          variant="outlined"
        >
          {{ t(`notifications.scope${item.scope.charAt(0).toUpperCase() + item.scope.slice(1)}`) }}
        </VChip>
      </template>

      <template #item.severity="{ item }">
        <VChip
          size="small"
          :color="severityColors[item.severity]"
        >
          {{ severityLabel(item.severity) }}
        </VChip>
      </template>

      <template #item.default_channels="{ item }">
        <VChip
          v-for="ch in item.default_channels"
          :key="ch"
          size="small"
          class="me-1"
        >
          {{ ch === 'in_app' ? t('notifications.channelInApp') : t('notifications.channelEmail') }}
        </VChip>
      </template>

      <template #item.is_active="{ item }">
        <VSwitch
          :model-value="item.is_active"
          hide-details
          density="compact"
          @update:model-value="toggleActive(item)"
        />
      </template>
    </VDataTable>
  </VCard>

  <!-- Edit Dialog -->
  <VDialog
    v-model="isEditDialogVisible"
    max-width="500"
  >
    <VCard :title="t('notifications.editTopic')">
      <VCardText>
        <VRow>
          <VCol cols="12">
            <AppTextField
              v-model="editForm.label"
              :label="t('notifications.label')"
            />
          </VCol>
          <VCol cols="12">
            <AppTextField
              v-model="editForm.icon"
              :label="t('notifications.icon')"
            />
          </VCol>
          <VCol cols="12">
            <AppSelect
              v-model="editForm.severity"
              :items="['info', 'success', 'warning', 'error']"
              :label="t('notifications.severity')"
            />
          </VCol>
          <VCol cols="12">
            <div class="text-body-2 mb-2">
              {{ t('notifications.defaultChannels') }}
            </div>
            <VCheckbox
              :model-value="editForm.default_channels.includes('in_app')"
              :label="t('notifications.channelInApp')"
              hide-details
              @update:model-value="v => {
                if (v) editForm.default_channels.push('in_app')
                else editForm.default_channels = editForm.default_channels.filter(c => c !== 'in_app')
              }"
            />
            <VCheckbox
              :model-value="editForm.default_channels.includes('email')"
              :label="t('notifications.channelEmail')"
              hide-details
              @update:model-value="v => {
                if (v) editForm.default_channels.push('email')
                else editForm.default_channels = editForm.default_channels.filter(c => c !== 'email')
              }"
            />
          </VCol>
          <VCol cols="12">
            <AppTextField
              v-model.number="editForm.sort_order"
              :label="t('notifications.sortOrder')"
              type="number"
            />
          </VCol>
        </VRow>
      </VCardText>
      <VCardActions>
        <VSpacer />
        <VBtn
          variant="outlined"
          @click="isEditDialogVisible = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          @click="saveEdit"
        >
          {{ t('common.save') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
