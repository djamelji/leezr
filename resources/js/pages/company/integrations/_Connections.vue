<script setup>
// ADR-871 — Connexions : connecteur universel / prestataire de paie par fichier. Identifiants reliés par CSV
// (aperçu → confirmation, conflits jamais écrasés, garde-fou de volume), export des variables de paie (Leezr maître,
// idempotent), conflits à résoudre, adresse de réception signée. Les éditeurs nommés ne sont pas proposés.
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import AppDrawer from '@/components/app/AppDrawer.vue'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'

const props = defineProps({ connections: { type: Array, default: () => [] } })
const emit = defineEmits(['changed', 'secret'])
const { t } = useI18n()
const { toast } = useAppToast()

const providers = ref([])
onMounted(async () => { try { providers.value = (await $api('/integrations/providers')).providers } catch { providers.value = [] } })
const available = computed(() => providers.value.filter(p => p.status === 'available').map(p => ({ value: p.key, title: p.name })))
const errorsOf = e => { const b = e?.data || e?.response?._data || {}; return Object.values(b.errors || {})[0]?.[0] || b.message || t('common.error') }

// create
const createOpen = ref(false)
const form = ref({ provider_key: 'generic_payroll', label: '' })
async function create() {
  try {
    const r = await $api('/integrations/connections', { method: 'POST', body: form.value })
    createOpen.value = false
    emit('secret', { title: t('integrations.inboundOnce'), value: `${r.inbound_url}\n${r.inbound_secret}` })
    emit('changed')
  }
  catch (e) { toast(errorsOf(e), 'error') }
}

// detail
const current = ref(null)
const detail = ref(null)
async function open(c) {
  current.value = c
  detail.value = await $api(`/integrations/connections/${c.id}`)
  preview.value = null
}
const csv = ref('external_id;email\n')
const preview = ref(null)
const ack = ref(false)
async function doPreview() {
  try { preview.value = (await $api(`/integrations/connections/${current.value.id}/external-ids/preview`, { method: 'POST', body: { csv: csv.value } })).run; ack.value = false }
  catch (e) { toast(errorsOf(e), 'error') }
}
async function doConfirm() {
  try {
    await $api(`/integrations/connections/${current.value.id}/runs/${preview.value.id}/confirm`, { method: 'POST', body: { acknowledge_volume: ack.value } })
    preview.value = null
    await open(current.value)
  }
  catch (e) { toast(errorsOf(e), 'error') }
}
const period = ref(new Date().toISOString().slice(0, 7))
async function doExport() {
  try {
    const res = await $api.raw(`/integrations/connections/${current.value.id}/payroll-export`, { method: 'POST', body: { period: period.value }, responseType: 'blob' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(res._data)
    a.download = `variables-paie-${period.value}.csv`
    a.click()
    toast(t('integrations.exported', { n: res.headers.get('X-Leezr-Missing-External-Ids') || 0 }), 'success')
    await open(current.value)
  }
  catch (e) { toast(errorsOf(e), 'error') }
}
async function resolve(c, resolution) {
  await $api(`/integrations/conflicts/${c.id}/resolve`, { method: 'POST', body: { resolution } })
  await open(current.value)
}
</script>

<template>
  <VCard
    class="lzr-card lzr-card--flat"
    data-test="integrations-connections"
  >
    <VCardItem>
      <VCardTitle>{{ t('integrations.connectionsTitle') }}</VCardTitle>
      <VCardSubtitle>{{ t('integrations.connectionsHint') }}</VCardSubtitle>
      <template #append>
        <VBtn
          prepend-icon="tabler-plus"
          data-test="integrations-new-connection"
          @click="form = { provider_key: 'generic_payroll', label: '' }; createOpen = true"
        >
          {{ t('integrations.newConnection') }}
        </VBtn>
      </template>
    </VCardItem>
    <VList>
      <VListItem
        v-for="c in props.connections"
        :key="c.id"
        :title="c.label"
        :subtitle="c.provider_key"
        :active="current?.id === c.id"
        :data-test="`integrations-connection-${c.id}`"
        @click="open(c)"
      >
        <template #append>
          <AppStatusChip
            :tone="c.status === 'active' ? 'success' : 'secondary'"
            :label="t(`integrations.connStatus.${c.status}`)"
          />
        </template>
      </VListItem>
    </VList>

    <template v-if="detail">
      <VDivider />
      <VCardText class="d-flex flex-column gap-4">
        <div class="text-body-2">
          {{ t('integrations.links', { n: detail.links }) }}
        </div>
        <!-- link identifiers -->
        <div>
          <div class="text-subtitle-2 mb-1">
            {{ t('integrations.importIds') }}
          </div>
          <AppTextarea
            v-model="csv"
            rows="4"
            :hint="t('integrations.csvHint')"
            persistent-hint
            data-test="integrations-csv"
          />
          <VBtn
            class="mt-2"
            variant="tonal"
            data-test="integrations-preview"
            @click="doPreview"
          >
            {{ t('integrations.preview') }}
          </VBtn>
          <div
            v-if="preview"
            class="mt-3"
            data-test="integrations-plan"
          >
            <VChip
              v-for="(n, k) in preview.counts"
              v-show="k !== 'volume_guard'"
              :key="k"
              size="small"
              class="me-2 mb-1"
            >
              {{ t(`integrations.plan.${k}`) }} · {{ n }}
            </VChip>
            <VCheckbox
              v-if="preview.counts.volume_guard"
              v-model="ack"
              :label="t('integrations.volumeAck')"
              density="compact"
            />
            <VBtn
              color="primary"
              size="small"
              data-test="integrations-confirm"
              @click="doConfirm"
            >
              {{ t('integrations.confirm') }}
            </VBtn>
          </div>
        </div>
        <!-- payroll variables -->
        <div class="d-flex flex-wrap align-center gap-2">
          <AppTextField
            v-model="period"
            :label="t('integrations.period')"
            style="max-inline-size: 180px;"
          />
          <VBtn
            prepend-icon="tabler-file-export"
            data-test="integrations-export"
            @click="doExport"
          >
            {{ t('integrations.exportPayroll') }}
          </VBtn>
        </div>
        <!-- conflicts -->
        <div v-if="detail.conflicts.length">
          <div class="text-subtitle-2 mb-1">
            {{ t('integrations.conflicts') }}
          </div>
          <div
            v-for="c in detail.conflicts"
            :key="c.id"
            class="d-flex align-center gap-2 flex-wrap"
          >
            <code>{{ c.diff.leezr }} ↔ {{ c.diff.external }}</code>
            <VBtn
              size="x-small"
              variant="tonal"
              @click="resolve(c, 'keep_leezr')"
            >
              {{ t('integrations.keepLeezr') }}
            </VBtn>
            <VBtn
              size="x-small"
              variant="text"
              @click="resolve(c, 'take_external')"
            >
              {{ t('integrations.takeExternal') }}
            </VBtn>
          </div>
        </div>
        <!-- runs -->
        <div>
          <div class="text-subtitle-2 mb-1">
            {{ t('integrations.runs') }}
          </div>
          <div
            v-for="r in detail.runs"
            :key="r.id"
            class="text-body-2"
          >
            #{{ r.id }} · {{ r.flow }} · {{ r.status }} · {{ Object.entries(r.counts || {}).filter(([k]) => k !== 'volume_guard').map(([k, v]) => `${k} ${v}`).join(', ') }}
          </div>
        </div>
      </VCardText>
    </template>

    <AppDrawer
      v-model="createOpen"
      :title="t('integrations.newConnection')"
    >
      <div class="d-flex flex-column gap-4">
        <AppSelect
          v-model="form.provider_key"
          :items="available"
          :label="t('integrations.provider')"
        />
        <AppTextField
          v-model="form.label"
          :label="t('integrations.label')"
          data-test="integrations-connection-label"
        />
        <VBtn
          color="primary"
          :disabled="!form.label"
          data-test="integrations-connection-save"
          @click="create"
        >
          {{ t('integrations.createConnection') }}
        </VBtn>
      </div>
    </AppDrawer>
  </VCard>
</template>
