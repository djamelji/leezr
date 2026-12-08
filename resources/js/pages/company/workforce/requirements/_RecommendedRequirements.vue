<script setup>
// ADR-955 (lot C) — « Pièces recommandées pour votre métier » : what the JobDomain recommends per position (e.g. the
// driving licence for driving positions), offered with its status and adopted explicitly (ADR-820 : never implied).
// The server computes every status ; adoption goes through the preset engine (recorded, audited).
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'

const emit = defineEmits(['adopted'])
const { t, te } = useI18n()
const { toast } = useAppToast()
const docLabel = d => (te(`documents.type.${d.code}`) ? t(`documents.type.${d.code}`) : d.label)

const data = ref(null)
const chosen = ref([])
const saving = ref(false)

const load = async () => {
  try {
    data.value = await $api('/workforce/requirements/recommended')
    chosen.value = (data.value.items ?? []).filter(i => i.suggested).map(i => i.key)
  }
  catch { data.value = null }
}

onMounted(load)

const adoptable = computed(() => (data.value?.items ?? []).filter(i => i.status === 'new'))
const done = computed(() => (data.value?.items ?? []).filter(i => i.status !== 'new' && i.status !== 'not_applicable'))
const byPosition = computed(() => data.value?.authority === 'position')
const scopeLabel = i => (i.all_positions ? t('recommendedRequirements.allPositions') : i.positions.join(', '))

const adopt = async () => {
  saving.value = true
  try {
    await $api('/workforce/requirements/recommended/adopt', { method: 'POST', body: { keys: chosen.value } })
    toast(t('recommendedRequirements.adopted'), 'success')
    await load()
    emit('adopted')
  }
  catch (e) {
    toast(e?.data?.errors?.keys?.[0] ?? e?.data?.message ?? t('common.error'), 'error')
  }
  finally { saving.value = false }
}
</script>

<template>
  <AppSettingsGroup
    v-if="data?.available && (adoptable.length || done.length)"
    :title="t('recommendedRequirements.title')"
    :description="t('recommendedRequirements.description')"
    class="mb-6"
    data-test="requirements-recommended"
  >
    <div class="pa-5">
      <VAlert
        v-if="!byPosition"
        type="info"
        variant="tonal"
        class="mb-4"
        data-test="requirements-recommended-role"
      >
        {{ t('recommendedRequirements.needsPosition') }}
      </VAlert>

      <div
        v-for="i in adoptable"
        :key="i.key"
        class="d-flex align-center gap-2"
      >
        <VCheckbox
          v-model="chosen"
          :value="i.key"
          :disabled="!byPosition"
          density="compact"
          hide-details
          :data-test="`requirements-recommended-${i.key}`"
        />
        <span class="text-body-1">{{ docLabel(i) }}</span>
        <span class="text-body-2 text-medium-emphasis">· {{ scopeLabel(i) }}</span>
        <VChip
          v-if="i.suggested"
          size="x-small"
          color="primary"
          variant="tonal"
        >
          {{ t('recommendedRequirements.suggested') }}
        </VChip>
      </div>

      <div
        v-for="i in done"
        :key="i.key"
        class="d-flex align-center gap-2 py-1 text-body-2 text-medium-emphasis"
      >
        <VIcon
          icon="tabler-check"
          size="18"
          color="success"
        />
        {{ docLabel(i) }} · {{ scopeLabel(i) }} · {{ t('recommendedRequirements.alreadyRequired') }}
      </div>

      <div
        v-if="adoptable.length"
        class="d-flex align-center gap-3 mt-4"
      >
        <VBtn
          :disabled="!byPosition || !chosen.length"
          :loading="saving"
          data-test="requirements-recommended-adopt"
          @click="adopt"
        >
          {{ t('recommendedRequirements.adopt', { n: chosen.length }, chosen.length) }}
        </VBtn>
        <span class="text-body-2 text-medium-emphasis">{{ t('recommendedRequirements.note') }}</span>
      </div>
    </div>
  </AppSettingsGroup>
</template>
