<script setup>
// ADR-872 — panneau Assistant RH : visible seulement si l'IA est configurée par Platform ET activée par l'entreprise.
// Les réponses viennent d'outils métier exécutés avec VOS droits ; un brouillon (niveau 2) ne s'applique jamais seul.
import { $api } from '@/utils/api'

const { t } = useI18n()
const status = ref(null)
const question = ref('')
const busy = ref(false)
const turns = ref([])

onMounted(async () => { try { status.value = await $api('/assistant/status') } catch { status.value = null } })

async function ask() {
  const q = question.value.trim()
  if (!q) return
  busy.value = true
  try {
    const r = await $api('/assistant/ask', { method: 'POST', body: { question: q } })
    turns.value.unshift({ q, r })
    question.value = ''
  }
  catch (e) { turns.value.unshift({ q, r: { state: 'error', message: e?.data?.message || t('common.error') } }) }
  finally { busy.value = false }
}
</script>

<template>
  <VCard
    v-if="status?.state === 'ready' || status?.state === 'over_budget'"
    variant="outlined"
    class="mb-4"
    data-test="assistant-panel"
  >
    <VCardItem>
      <VCardTitle class="d-flex align-center gap-2">
        <VIcon icon="tabler-sparkles" /> {{ t('assistant.title') }}
      </VCardTitle>
      <VCardSubtitle>{{ t('assistant.subtitle') }}</VCardSubtitle>
    </VCardItem>
    <VCardText>
      <VAlert
        v-if="status.state === 'over_budget'"
        type="info"
        variant="tonal"
        density="compact"
      >
        {{ t('assistant.overBudget') }}
      </VAlert>
      <div
        v-else
        class="d-flex gap-2"
      >
        <AppTextField
          v-model="question"
          :placeholder="t('assistant.placeholder')"
          data-test="assistant-question"
          @keyup.enter="ask"
        />
        <VBtn
          :loading="busy"
          icon="tabler-send"
          :aria-label="t('assistant.send')"
          data-test="assistant-send"
          @click="ask"
        />
      </div>
      <div
        v-for="(x, i) in turns"
        :key="i"
        class="mt-3"
        data-test="assistant-turn"
      >
        <div class="text-caption text-medium-emphasis">
          {{ x.q }}
        </div>
        <div
          v-if="x.r.answer"
          class="text-body-2"
        >
          {{ x.r.answer }}
        </div>
        <div
          v-else-if="x.r.refused"
          class="text-body-2 text-warning"
        >
          {{ t('assistant.refused') }}
        </div>
        <div
          v-else-if="x.r.message"
          class="text-body-2 text-error"
        >
          {{ x.r.message }}
        </div>
        <div
          v-if="x.r.draft_id"
          class="text-caption"
        >
          <VIcon
            icon="tabler-file-pencil"
            size="14"
          /> {{ t('assistant.draftReady') }}
        </div>
        <div
          v-if="x.r.tool"
          class="text-caption text-disabled"
        >
          {{ t('assistant.usedTool', { tool: x.r.tool }) }}
        </div>
      </div>
      <p class="text-caption text-medium-emphasis mt-3 mb-0">
        {{ t('assistant.disclaimer') }}
      </p>
    </VCardText>
  </VCard>
</template>
