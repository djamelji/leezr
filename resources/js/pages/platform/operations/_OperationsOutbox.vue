<script setup>
// ADR-880 — Supervision du bus d'événements (outbox) : compteurs seulement (retard, file, consommations par consommateur,
// transport configuré) — jamais une charge utile, un nom ou une entreprise. Rejeu idempotent réservé à realtime.governance.
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { useAppToast } from '@/composables/useAppToast'
import { $platformApi } from '@/utils/platformApi'

const { t } = useI18n()
const { toast } = useAppToast()
const auth = usePlatformAuthStore()
const data = ref(null)
const busy = ref(false)
async function load() { try { data.value = await $platformApi('/realtime/outbox') } catch { data.value = null } }
onMounted(load)
async function replay() {
  busy.value = true
  try { const r = await $platformApi('/realtime/outbox/replay', { method: 'POST' }); toast(t('outbox.replayed', { n: r.dispatched }), 'success'); await load() }
  catch { toast(t('common.error'), 'error') }
  finally { busy.value = false }
}
</script>

<template>
  <VCard
    v-if="data"
    class="mt-6"
    data-test="platform-outbox"
  >
    <VCardItem>
      <VCardTitle>{{ t('outbox.title') }}</VCardTitle>
      <VCardSubtitle>{{ t('outbox.hint', { transport: data.transport }) }}</VCardSubtitle>
      <template #append>
        <VBtn
          v-if="auth.hasPermission('realtime.governance')"
          size="small"
          variant="tonal"
          :loading="busy"
          :disabled="!data.pending"
          data-test="platform-outbox-replay"
          @click="replay"
        >
          {{ t('outbox.replay') }}
        </VBtn>
      </template>
    </VCardItem>
    <VCardText>
      <VRow>
        <VCol
          v-for="k in ['pending', 'oldest_pending_seconds', 'events_24h', 'companies_24h']"
          :key="k"
          cols="6"
          md="3"
        >
          <div class="text-caption text-medium-emphasis">
            {{ t(`outbox.${k}`) }}
          </div>
          <div
            class="text-h5"
            :class="{ 'text-warning': k === 'oldest_pending_seconds' && data[k] > 120 }"
          >
            {{ data[k] }}
          </div>
        </VCol>
      </VRow>
      <div class="d-flex flex-wrap gap-2 mt-2">
        <VChip
          v-for="c in data.consumers"
          :key="c.key"
          size="small"
          variant="tonal"
        >
          {{ c.key }} · {{ t('outbox.processed', { n: c.processed_24h }) }}
        </VChip>
      </div>
    </VCardText>
  </VCard>
</template>
