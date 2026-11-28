<script setup>
// ADR-921 — Paramètres RH › Convention : each rule of the company with WHERE its value comes from (your convention,
// the law, your own setting), since when, for whom — per establishment or category on request. An own setting can go
// back to the recommended value ; a setting that no longer complies is said, never shown as compliant. No Platform word.
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { formatDate } from '@/utils/datetime'

const props = defineProps({ canManage: { type: Boolean, default: false } })
const emit = defineEmits(['changed'])
const { t, te } = useI18n()
const label = r => (te(`hrSettings.rules.${r.key}`) ? t(`hrSettings.rules.${r.key}`) : (te(`workingTime.f.${r.key}`) ? t(`workingTime.f.${r.key}`) : r.label))
const { toast } = useAppToast()
const data = ref(null)
const establishment = ref(null)
const category = ref(null)
const reverting = ref(null)
const open = ref(false)

const load = async () => {
  data.value = await $api('/workforce/convention-setup/rules', { query: { establishment_id: establishment.value || undefined, category: category.value || undefined } }).catch(() => null)
}

watch([establishment, category], load)
onMounted(load)

const SOURCE = { convention: { tone: 'primary', icon: 'tabler-scale' }, law: { tone: 'info', icon: 'tabler-building-bank' }, own: { tone: 'warning', icon: 'tabler-adjustments' }, default: { tone: 'secondary', icon: 'tabler-circle-dashed' } }
const show = v => (v === true ? t('common.yes') : v === false ? t('common.no') : (v ?? '—'))
const rows = computed(() => (data.value?.rules || []).filter(r => open.value || r.provenance === 'overridden' || !r.compliant || r.pending_review))

const revert = async r => {
  reverting.value = r.key
  try {
    await $api(`/workforce/convention-setup/rules/${r.key}/revert`, { method: 'POST' })
    toast(t('ruleSources.reverted'), 'success')
    await load()
    emit('changed')
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { reverting.value = null }
}
</script>

<template>
  <VCard
    variant="outlined"
    class="mb-6"
    data-test="rule-sources"
  >
    <VCardItem
      :title="t('ruleSources.title')"
      :subtitle="t('ruleSources.hint')"
    />
    <VCardText
      v-if="data"
      class="d-flex flex-wrap gap-3"
    >
      <AppSelect
        v-if="data.establishments.length"
        v-model="establishment"
        :items="[{ value: null, title: t('ruleSources.allEstablishments') }, ...data.establishments.map(e => ({ value: e.id, title: e.name }))]"
        :label="t('ruleSources.establishment')"
        style="min-inline-size: 220px;"
        data-test="rule-sources-establishment"
      />
      <AppSelect
        v-if="data.categories.length"
        v-model="category"
        :items="[{ value: null, title: t('ruleSources.allCategories') }, ...data.categories.map(c => ({ value: c.key, title: c.label }))]"
        :label="t('ruleSources.category')"
        style="min-inline-size: 220px;"
        data-test="rule-sources-category"
      />
      <VSpacer />
      <VSwitch
        v-model="open"
        :label="t('ruleSources.showAll')"
        hide-details
        density="compact"
        data-test="rule-sources-all"
      />
    </VCardText>
    <VProgressLinear
      v-if="!data"
      indeterminate
    />
    <VTable
      v-else
      density="comfortable"
    >
      <thead>
        <tr>
          <th>{{ t('ruleSources.rule') }}</th>
          <th>{{ t('ruleSources.value') }}</th>
          <th>{{ t('ruleSources.source') }}</th>
          <th>{{ t('ruleSources.since') }}</th>
          <th />
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="r in rows"
          :key="r.key"
          :data-test="`rule-source-${r.key}`"
        >
          <td>
            {{ label(r) }}
            <div
              v-if="Object.keys(r.scope || {}).length"
              class="text-caption text-medium-emphasis"
            >
              {{ Object.values(r.scope).join(' · ') }}
            </div>
          </td>
          <td>
            <span class="font-weight-medium">{{ show(r.value) }}</span>
            <div
              v-if="r.provenance === 'overridden' && r.recommended !== null && r.recommended !== r.value"
              class="text-caption text-medium-emphasis"
            >
              {{ t('ruleSources.recommended', { v: show(r.recommended) }) }}
            </div>
          </td>
          <td>
            <VChip
              size="small"
              label
              variant="tonal"
              :color="SOURCE[r.source]?.tone"
              :prepend-icon="SOURCE[r.source]?.icon"
            >
              {{ t(`ruleSources.from.${r.source}`) }}
            </VChip>
            <VChip
              v-if="r.legal_status === 'to_review' || r.legal_status === 'software_default'"
              size="small"
              label
              :color="r.legal_status === 'to_review' ? 'warning' : 'secondary'"
              variant="tonal"
              class="ms-1"
              :data-test="`rule-legal-${r.legal_status}`"
            >
              {{ t(`ruleSources.legal.${r.legal_status}`) }}
            </VChip>
            <VChip
              v-if="!r.compliant"
              size="small"
              label
              color="error"
              variant="tonal"
              class="ms-1"
              :data-test="`rule-source-noncompliant-${r.key}`"
            >
              {{ t('ruleSources.notCompliant') }}
            </VChip>
            <VChip
              v-else-if="r.pending_review"
              size="small"
              label
              color="warning"
              variant="tonal"
              class="ms-1"
            >
              {{ t('ruleSources.pending') }}
            </VChip>
            <div
              v-if="r.reference"
              class="text-caption text-medium-emphasis text-truncate"
              style="max-inline-size: 260px;"
            >
              {{ r.reference }}
            </div>
          </td>
          <td class="text-body-2">
            {{ r.effective_from ? formatDate(r.effective_from) : '—' }}
          </td>
          <td class="text-end">
            <VBtn
              v-if="props.canManage && r.revertible"
              size="small"
              variant="tonal"
              :color="r.compliant ? 'secondary' : 'error'"
              :loading="reverting === r.key"
              :data-test="`rule-source-revert-${r.key}`"
              @click="revert(r)"
            >
              {{ t('ruleSources.revert') }}
            </VBtn>
          </td>
        </tr>
        <tr v-if="!rows.length">
          <td
            colspan="5"
            class="text-medium-emphasis"
          >
            {{ t('ruleSources.allInherited') }}
          </td>
        </tr>
      </tbody>
    </VTable>
  </VCard>
</template>
