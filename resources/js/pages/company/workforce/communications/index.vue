<script setup>
// ADR-873 — Communication & reporting RH. Annonces : publication à une audience (tous, service, poste), suivi des
// accusés TECHNIQUES de lecture (jamais « certifié » ; le recommandé électronique qualifié est indisponible tant que la
// vérification juridique par marché et un prestataire qualifié n'existent pas). Reporting : chiffres réels, CSV.
definePage({ meta: { surface: 'hr', module: 'workforce', permission: 'workforce.view' } })

import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppDrawer from '@/components/app/AppDrawer.vue'
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import { $api } from '@/utils/api'
import { displayLocale } from '@/utils/datetime'

const { t, locale } = useI18n()
const { toast } = useAppToast()
const { can } = useCan()
const tab = ref('announcements')
const list = ref([])
const report = ref(null)
const reportError = ref('')

async function load() {
  list.value = (await $api('/workforce/announcements').catch(() => ({ announcements: [] }))).announcements || []
  try { report.value = await $api('/workforce/reporting'); reportError.value = '' }
  catch (e) { report.value = null; reportError.value = e?.data?.message || t('common.error') }
}
onMounted(load)

const fmt = d => (d ? new Date(d).toLocaleDateString(displayLocale(locale.value), { day: 'numeric', month: 'short', year: 'numeric' }) : '')
const drawer = ref(false)
const form = ref({})
const open = () => { form.value = { title: '', body: '', audience: 'all', ack_required: false }; drawer.value = true }
async function publish() {
  try { await $api('/workforce/announcements', { method: 'POST', body: form.value }); drawer.value = false; toast(t('communications.published'), 'success'); await load() }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
}
async function csv() {
  const res = await $api.raw('/workforce/reporting', { query: { format: 'csv' }, responseType: 'blob' })
  const a = document.createElement('a'); a.href = URL.createObjectURL(res._data); a.download = 'reporting-rh.csv'; a.click()
}
const monthLabel = m => new Date(`${m}-01`).toLocaleDateString(displayLocale(locale.value), { month: 'short' })
</script>

<template>
  <div>
    <AppPageHeader
      :title="t('communications.title')"
      :description="t('communications.subtitle')"
      :eyebrow="t('communications.eyebrow')"
    />
    <VTabs
      v-model="tab"
      class="mb-4"
    >
      <VTab value="announcements">
        {{ t('communications.tabs.announcements') }}
      </VTab>
      <VTab value="reporting">
        {{ t('communications.tabs.reporting') }}
      </VTab>
    </VTabs>
    <VWindow v-model="tab">
      <VWindowItem value="announcements">
        <VCard class="lzr-card lzr-card--flat">
          <VCardItem>
            <VCardTitle>{{ t('communications.listTitle') }}</VCardTitle>
            <VCardSubtitle>{{ t('communications.levels') }}</VCardSubtitle>
            <template #append>
              <VBtn
                v-if="can('workforce.announcements_manage')"
                prepend-icon="tabler-speakerphone"
                data-test="announcement-new"
                @click="open"
              >
                {{ t('communications.new') }}
              </VBtn>
            </template>
          </VCardItem>
          <VList lines="two">
            <VListItem
              v-if="!list.length"
              :title="t('communications.none')"
            />
            <VListItem
              v-for="a in list"
              :key="a.id"
              :title="a.title"
              :subtitle="`${fmt(a.published_at)} · ${t(`communications.audiences.${a.audience}`)}`"
              :data-test="`announcement-${a.id}`"
            >
              <template #append>
                <span
                  v-if="a.ack_required"
                  class="text-body-2"
                >{{ t('communications.acks', { n: a.acknowledged, total: a.targeted }) }}</span>
                <span
                  v-else
                  class="text-caption text-medium-emphasis"
                >{{ t('communications.targeted', { total: a.targeted }) }}</span>
              </template>
            </VListItem>
          </VList>
          <VAlert
            type="info"
            variant="tonal"
            class="ma-4"
            density="compact"
          >
            {{ t('communications.qualifiedUnavailable') }}
          </VAlert>
        </VCard>
      </VWindowItem>

      <VWindowItem value="reporting">
        <VAlert
          v-if="reportError"
          type="info"
          variant="tonal"
        >
          {{ reportError }}
        </VAlert>
        <VCard
          v-else-if="report"
          class="lzr-card lzr-card--flat"
          data-test="hr-reporting"
        >
          <VCardItem>
            <VCardTitle>{{ t('reporting.title') }}</VCardTitle>
            <VCardSubtitle>{{ t('reporting.headcount', { n: report.headcount.active }) }}</VCardSubtitle>
            <template #append>
              <VBtn
                variant="tonal"
                prepend-icon="tabler-file-export"
                data-test="hr-reporting-csv"
                @click="csv"
              >
                CSV
              </VBtn>
            </template>
          </VCardItem>
          <div class="overflow-x-auto">
            <VTable density="compact">
              <thead>
                <tr>
                  <th>{{ t('reporting.indicator') }}</th>
                  <th
                    v-for="m in report.period.months"
                    :key="m"
                    class="text-end"
                  >
                    {{ monthLabel(m) }}
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="row in [['hires', report.hires], ['exits', report.exits], ['worked_hours', report.worked_hours], ['expenses', report.expenses]]"
                  :key="row[0]"
                >
                  <td>{{ t(`reporting.rows.${row[0]}`) }}</td>
                  <td
                    v-for="m in report.period.months"
                    :key="m"
                    class="text-end"
                  >
                    {{ row[1][m] || '·' }}
                  </td>
                </tr>
                <tr
                  v-for="(vals, type) in report.absence_days"
                  :key="type"
                >
                  <td>{{ t('reporting.rows.absence', { type }) }}</td>
                  <td
                    v-for="m in report.period.months"
                    :key="m"
                    class="text-end"
                  >
                    {{ vals[m] || '·' }}
                  </td>
                </tr>
              </tbody>
            </VTable>
          </div>
        </VCard>
      </VWindowItem>
    </VWindow>

    <AppDrawer
      v-model="drawer"
      :title="t('communications.new')"
    >
      <div class="d-flex flex-column gap-4">
        <AppTextField
          v-model="form.title"
          :label="t('communications.titleField')"
          data-test="announcement-title"
        />
        <AppTextarea
          v-model="form.body"
          rows="5"
          :label="t('communications.body')"
          data-test="announcement-body"
        />
        <AppSelect
          v-model="form.audience"
          :items="[{ value: 'all', title: t('communications.audiences.all') }]"
          :label="t('communications.audience')"
        />
        <VCheckbox
          v-model="form.ack_required"
          :label="t('communications.ackRequired')"
          :hint="t('communications.ackHint')"
          persistent-hint
          data-test="announcement-ack"
        />
        <VBtn
          color="primary"
          :disabled="!form.title || !form.body"
          data-test="announcement-publish"
          @click="publish"
        >
          {{ t('communications.publish') }}
        </VBtn>
      </div>
    </AppDrawer>
  </div>
</template>
