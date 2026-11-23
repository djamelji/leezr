<script setup>
// ADR-872 — Réglages › API & intégrations › Assistant IA : état réel (non configuré / désactivé / prêt / budget atteint),
// activation explicite par l'entreprise (désactivée par défaut, D-10), plafond mensuel, ordres permanents (niveau 3,
// plafonnés) et « Suspendre l'IA ». Les assistants externes (MCP) passent par un compte de service assistant:read/draft.
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'

const { t } = useI18n()
const { toast } = useAppToast()
const s = ref(null)
const cap = ref(200)

async function load() {
  s.value = await $api('/assistant/settings')
  cap.value = s.value.monthly_cap
}
onMounted(load)

const tone = st => ({ ready: 'success', disabled: 'secondary', not_configured: 'warning', over_budget: 'warning' })[st] || 'secondary'
async function save(body) {
  try { await $api('/assistant/settings', { method: 'PUT', body: { enabled: s.value.state !== 'disabled' && s.value.state !== 'not_configured', monthly_request_cap: cap.value, ...body } }); await load(); toast(t('assistant.saved'), 'success') }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
}
async function addOrder(tool) {
  try { await $api('/assistant/orders', { method: 'POST', body: { tool, max_actions: 20 } }); await load() }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
}
async function setOrder(o, status) { await $api(`/assistant/orders/${o.id}`, { method: 'PUT', body: { status } }); await load() }
</script>

<template>
  <VCard
    v-if="s"
    class="lzr-card lzr-card--flat"
    data-test="assistant-settings"
  >
    <VCardItem>
      <VCardTitle class="d-flex align-center gap-2">
        {{ t('assistant.settingsTitle') }}
        <AppStatusChip
          :tone="tone(s.state)"
          :label="t(`assistant.state.${s.state}`)"
          data-test="assistant-state"
        />
      </VCardTitle>
      <VCardSubtitle>{{ t(`assistant.stateHelp.${s.state}`, { provider: s.provider?.name || '' }) }}</VCardSubtitle>
    </VCardItem>
    <VCardText class="d-flex flex-column gap-4">
      <div class="d-flex flex-wrap align-center gap-3">
        <VSwitch
          :model-value="s.state !== 'disabled' && s.state !== 'not_configured'"
          :disabled="s.state === 'not_configured'"
          :label="t('assistant.enable')"
          hide-details
          data-test="assistant-enable"
          @update:model-value="v => save({ enabled: v })"
        />
        <AppTextField
          v-model.number="cap"
          type="number"
          :label="t('assistant.cap')"
          style="max-inline-size: 220px;"
          @change="save({})"
        />
        <span class="text-caption">{{ t('assistant.used', { used: s.used_this_month, cap: s.monthly_cap }) }}</span>
      </div>
      <div>
        <div class="text-subtitle-2 mb-1">
          {{ t('assistant.ordersTitle') }}
        </div>
        <div
          v-for="o in s.orders"
          :key="o.id"
          class="d-flex align-center gap-2"
        >
          <code>{{ o.tool }}</code> · {{ t('assistant.cap20', { n: o.max_actions }) }}
          <AppStatusChip
            :tone="o.status === 'active' ? 'success' : 'secondary'"
            :label="o.status"
          />
          <VBtn
            size="x-small"
            variant="text"
            @click="setOrder(o, o.status === 'active' ? 'paused' : 'active')"
          >
            {{ o.status === 'active' ? t('integrations.pause') : t('integrations.resume') }}
          </VBtn>
        </div>
        <VBtn
          v-for="a in s.automatable"
          :key="a.name"
          size="small"
          variant="tonal"
          class="mt-2"
          :disabled="s.state === 'not_configured'"
          @click="addOrder(a.name)"
        >
          {{ t('assistant.addOrder') }} : {{ a.description }}
        </VBtn>
      </div>
      <VBtn
        color="error"
        variant="tonal"
        :disabled="s.orders_suspended"
        data-test="assistant-suspend"
        @click="save({ orders_suspended: true })"
      >
        {{ s.orders_suspended ? t('assistant.suspended') : t('assistant.suspend') }}
      </VBtn>
      <p class="text-caption text-medium-emphasis mb-0">
        {{ t('assistant.mcpHint') }}
      </p>
    </VCardText>
  </VCard>
</template>
