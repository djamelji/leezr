<script setup>
// ADR-962.81 (D5a) — ÉQUIPE › DISCIPLINE : the disciplinary cases of the company (preparation only : nothing is
// pronounced before D5b) ; and, from Réglages (same address /discipline/settings, right `settings`), the module
// settings : the company scale confirmed from the VALIDATED Market catalogue (only warning and blame are carried by
// the engine), advanced : four-eyes validation. Without a validated catalogue, said — nothing confirmable.
// ADR-962.83 — above the cases, the « to handle » queue : operational alerts (blocked, deadlines, contests, requalified
// facts, receipts to follow), each leading to its case — never a legal delay, never a new menu.
import AppEmptyState from '@/components/app/AppEmptyState.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import DisciplineAutomationCard from '@/components/workforce/DisciplineAutomationCard.vue'
import DisciplineCaseDrawer from '@/components/workforce/DisciplineCaseDrawer.vue'
import DocumentTemplateFamilyCard from '@/components/workforce/DocumentTemplateFamilyCard.vue'
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { formatDate, formatDateTime } from '@/utils/datetime'

definePage({ name: 'company-workforce-discipline', meta: { module: 'workforce_discipline', moduleHistory: true, historyEntry: true, permission: 'workforce_discipline.open' } })

const { t } = useI18n()
const route = useRoute()
const { can, canWrite } = useCan()
const { toast } = useAppToast()
const tab = computed(() => (route.params.tab === 'settings' && canWrite('workforce_discipline.settings') ? 'settings' : 'cases'))

// ── cases ──
const cases = ref([])
const loading = ref(true)
const filter = ref('open')
const caseOpen = ref(false)
const caseId = ref(null)
const STATUS_TONE = { draft: 'info', abandoned: 'secondary', closed_without_sanction: 'secondary', pronounced: 'error' }
const queue = ref([])
const QUEUE_TONE = { blocked: 'error', requalified: 'error', contest: 'warning', deadline: 'warning', prescription: 'warning', receipt: 'info' }
async function loadQueue() {
  try { queue.value = (await $api('/workforce/discipline/queue')).items || [] }
  catch { queue.value = [] }
}
const router = useRouter()
function openItem(i) {
  if (i.case_id) { caseId.value = i.case_id; caseOpen.value = true }
  else router.push(`/company/people/employee-${i.employee_id}/profile`)
}

const headers = computed(() => [
  { title: t('discipline.cases.col.employee'), key: 'employee' },
  { title: t('discipline.cases.col.path'), key: 'path_label' },
  { title: t('discipline.cases.col.planned'), key: 'planned_label' },
  { title: t('discipline.cases.col.opened'), key: 'opened_at' },
  { title: t('discipline.cases.col.status'), key: 'status', align: 'end' },
])

async function loadCases() {
  loading.value = true
  try { cases.value = (await $api('/workforce/discipline-cases', { query: { status: filter.value } })).cases || [] }
  catch { cases.value = [] }
  finally { loading.value = false }
  loadQueue()
}
watch(filter, loadCases)

// ── settings ──
const settings = ref(null)
const scale = ref([])
const fourEyes = ref(false)
const saving = ref(false)
const settingsError = ref('')
async function loadSettings() {
  try {
    settings.value = await $api('/workforce/discipline/settings')
    scale.value = (settings.value.catalog?.sanctions || []).map(s => ({ ...s, label: s.label === s.name ? '' : s.label }))
    fourEyes.value = settings.value.four_eyes
  }
  catch { settings.value = null }
}
watch(scale, () => { if (scale.value.some(s => s.enabled)) settingsError.value = '' }, { deep: true })
async function saveSettings() {
  settingsError.value = ''
  if (!scale.value.some(s => s.enabled)) { settingsError.value = t('discipline.settings.atLeastOne') 

    return }
  saving.value = true
  try {
    settings.value = await $api('/workforce/discipline/settings', { method: 'PUT', body: { four_eyes: fourEyes.value, scale: scale.value.map(s => ({ code: s.code, label: s.label || null, enabled: s.enabled })) } })
    toast(t('discipline.settings.saved'), 'success')
  }
  catch (e) { settingsError.value = Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error') }
  finally { saving.value = false }
}

watch(tab, v => (v === 'settings' ? loadSettings() : loadCases()), { immediate: true })

const day = d => formatDate(d, { timeZone: 'UTC' })
</script>

<template>
  <div>
    <SettingsReturnLink v-if="tab === 'settings'" />
    <AppPageHeader
      :title="tab === 'settings' ? t('discipline.settings.title') : t('discipline.cases.pageTitle')"
      :description="tab === 'settings' ? t('discipline.settings.subtitle') : t('discipline.cases.pageSubtitle')"
    >
      <template #actions>
        <VBtn
          v-if="tab === 'cases' && canWrite('workforce_discipline.settings')"
          variant="tonal"
          prepend-icon="tabler-settings"
          :to="{ name: 'company-workforce-discipline', params: { tab: 'settings' } }"
          data-test="discipline-configure"
        >
          {{ t('discipline.settings.configure') }}
        </VBtn>
      </template>
    </AppPageHeader>

    <template v-if="tab === 'cases'">
      <VCard
        v-if="queue.length"
        class="mb-4"
        data-test="discipline-queue"
      >
        <VCardItem>
          <VCardTitle>{{ t('discipline.queue.title') }}</VCardTitle>
          <VCardSubtitle>{{ t('discipline.queue.subtitle') }}</VCardSubtitle>
        </VCardItem>
        <VList
          lines="two"
          density="compact"
        >
          <VListItem
            v-for="(i, n) in queue"
            :key="n"
            :data-test="`discipline-queue-${i.kind}`"
            @click="openItem(i)"
          >
            <VListItemTitle class="d-flex flex-wrap align-center gap-2">
              <AppStatusChip
                :tone="QUEUE_TONE[i.kind]"
                :label="i.label"
              />
              <span class="font-weight-medium">{{ i.employee }}</span>
              <span
                v-if="i.due"
                class="text-body-2"
              >{{ t('discipline.queue.due', { date: day(i.due) }) }}</span>
            </VListItemTitle>
            <VListItemSubtitle v-if="i.details.length">
              {{ i.details.join(' · ') }}
            </VListItemSubtitle>
          </VListItem>
        </VList>
      </VCard>
      <VChipGroup
        v-model="filter"
        mandatory
        selected-class="text-primary"
        class="mb-4"
      >
        <VChip
          v-for="f in ['open', 'closed', 'all']"
          :key="f"
          :value="f"
          variant="tonal"
        >
          {{ t(`discipline.cases.filter.${f}`) }}
        </VChip>
      </VChipGroup>
      <VCard>
        <VDataTable
          :headers="headers"
          :items="cases"
          :loading="loading"
          :items-per-page="25"
          data-test="discipline-cases-table"
          @click:row="(_, { item }) => { caseId = item.id; caseOpen = true }"
        >
          <template #item.employee="{ item }">
            <span class="font-weight-medium">{{ item.employee.name }}</span>
            <VIcon
              v-if="item.automatic"
              icon="tabler-robot"
              size="16"
              class="ms-1 text-medium-emphasis"
              :aria-label="t('discipline.automation.originShort')"
            />
          </template>
          <template #item.planned_label="{ item }">
            {{ item.planned_label || '—' }}
          </template>
          <template #item.opened_at="{ item }">
            {{ item.opened_at ? formatDateTime(item.opened_at) : '—' }}
          </template>
          <template #item.status="{ item }">
            <AppStatusChip
              :tone="STATUS_TONE[item.status]"
              :label="item.status_label"
            />
          </template>
          <template #no-data>
            <AppEmptyState
              compact
              icon="tabler-gavel"
              :title="t('discipline.cases.empty')"
              :text="t('discipline.cases.emptyHint')"
            />
          </template>
        </VDataTable>
      </VCard>
      <DisciplineCaseDrawer
        v-model="caseOpen"
        :case-id="caseId"
        @changed="loadCases"
      />
    </template>

    <VCard
      v-else-if="settings"
      data-test="discipline-settings"
    >
      <VCardText class="d-flex flex-column gap-4">
        <VAlert
          v-if="!settings.catalog"
          type="warning"
          variant="tonal"
          :title="t('discipline.settings.noCatalogTitle')"
          :text="t('discipline.settings.noCatalog')"
          data-test="discipline-no-catalog"
        />
        <template v-else>
          <VAlert
            :type="settings.confirmed && !settings.confirmed.outdated ? 'success' : 'info'"
            variant="tonal"
            density="compact"
            :text="settings.confirmed
              ? (settings.confirmed.outdated ? t('discipline.settings.outdated') : t('discipline.settings.confirmedAt', { date: day(settings.confirmed.at) }))
              : t('discipline.settings.toConfirm')"
            data-test="discipline-scale-state"
          />
          <VTable density="compact">
            <thead>
              <tr>
                <th>{{ t('discipline.settings.col.measure') }}</th>
                <th>{{ t('discipline.settings.col.label') }}</th>
                <th>{{ t('discipline.settings.col.interview') }}</th>
                <th class="text-end">
                  {{ t('discipline.settings.col.enabled') }}
                </th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="s in scale"
                :key="s.code"
                :data-test="`discipline-scale-${s.code}`"
              >
                <td>
                  <div class="text-body-2">
                    {{ s.name }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    {{ s.kind === 'conservatory' ? t('discipline.settings.conservatory') : (s.supported ? t('discipline.settings.supported') : t('discipline.settings.unsupported')) }}
                  </div>
                </td>
                <td style="min-inline-size: 12rem;">
                  <AppTextField
                    v-model="s.label"
                    density="compact"
                    :placeholder="s.name"
                    :aria-label="t('discipline.settings.labelFor', { name: s.name })"
                  />
                </td>
                <td class="text-caption">
                  {{ t(`discipline.cases.interviewNeed.${s.interview}`) }}
                </td>
                <td class="text-end">
                  <VSwitch
                    v-model="s.enabled"
                    density="compact"
                    hide-details
                    class="d-inline-flex"
                    :disabled="s.kind === 'conservatory'"
                    :aria-label="t('discipline.settings.enable', { name: s.name })"
                    :data-test="`discipline-scale-enable-${s.code}`"
                  />
                </td>
              </tr>
            </tbody>
          </VTable>
          <VExpansionPanels variant="accordion">
            <VExpansionPanel :title="t('discipline.settings.advanced')">
              <VExpansionPanelText>
                <VSwitch
                  v-model="fourEyes"
                  :label="t('discipline.settings.fourEyes')"
                  :hint="t('discipline.settings.fourEyesHint')"
                  persistent-hint
                  data-test="discipline-four-eyes"
                />
              </VExpansionPanelText>
            </VExpansionPanel>
          </VExpansionPanels>
          <div
            v-if="settingsError"
            class="text-error text-body-2"
            role="alert"
            data-test="discipline-settings-error"
          >
            {{ settingsError }}
          </div>
        </template>
      </VCardText>
      <VCardActions v-if="settings.catalog">
        <VSpacer />
        <VBtn
          color="primary"
          variant="flat"
          :loading="saving"
          data-test="discipline-settings-save"
          @click="saveSettings"
        >
          {{ t('discipline.settings.confirm') }}
        </VBtn>
      </VCardActions>
    </VCard>
    <DisciplineAutomationCard
      v-if="tab === 'settings' && settings"
      class="mt-6"
    />
    <DocumentTemplateFamilyCard
      v-if="tab === 'settings' && settings"
      family="discipline"
      class="mt-6"
    />
  </div>
</template>
