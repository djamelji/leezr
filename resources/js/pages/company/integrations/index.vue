<script setup>
// ADR-871 (Workforce 6.0 phase 5) — « API & intégrations » : comptes de service (scopes, jeton affiché une seule fois,
// rotation avec chevauchement, révocation), webhooks sortants signés (événements, état des envois, rejeu), journal des
// appels, connexions. Aucun secret n'est jamais réaffiché ; un scope n'est proposé que si l'administrateur le détient.
definePage({ meta: { surface: 'structure', module: 'core.workflows', permission: 'integrations.manage' } })

import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import AppDrawer from '@/components/app/AppDrawer.vue'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { displayLocale } from '@/utils/datetime'
import Connections from './_Connections.vue'
import { useLiveRefresh } from '@/core/live/useLiveRefresh'
import AssistantSettings from './_AssistantSettings.vue'

const { t, locale } = useI18n()
const { toast } = useAppToast()

const data = ref(null)
const loading = ref(true)
const error = ref(false)
const tab = ref('clients')

async function load() {
  error.value = false
  try { data.value = await $api('/integrations') }
  catch { error.value = true }
  finally { loading.value = false }
}
onMounted(load)
// ADR-878 — an inbound event from a connected system (or a sync) refreshes the page live.
useLiveRefresh(['integration.'], () => load())

const fmt = d => (d ? new Date(d).toLocaleString(displayLocale(locale.value), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : t('integrations.never'))
const errorsOf = e => {
  const b = e?.data || e?.response?._data || {}

  return Object.values(b.errors || {})[0]?.[0] || b.message || t('common.error')
}

// ── secret shown once ──
const secret = ref(null) // { title, value }
const copy = async v => { try { await navigator.clipboard.writeText(v); toast(t('integrations.copied'), 'success') } catch { /* ignore */ } }

// ── service account ──
const clientDrawer = ref(false)
const clientForm = ref({ name: '', scopes: [], sensitive_reason: '' })
const clientError = ref('')
const needsReason = computed(() => clientForm.value.scopes.some(s => (data.value?.scopes || []).find(x => x.key === s)?.sensitivity !== 'work'))

async function createClient() {
  clientError.value = ''
  try {
    const r = await $api('/integrations/api-clients', { method: 'POST', body: clientForm.value })
    clientDrawer.value = false
    secret.value = { title: t('integrations.tokenOnce'), value: r.token }
    await load()
  }
  catch (e) { clientError.value = errorsOf(e) }
}
async function rotate(c) {
  try {
    const r = await $api(`/integrations/api-clients/${c.id}/rotate`, { method: 'POST' })
    secret.value = { title: t('integrations.tokenRotated'), value: r.token }
    await load()
  }
  catch (e) { toast(errorsOf(e), 'error') }
}
async function revoke(c) {
  try { await $api(`/integrations/api-clients/${c.id}/revoke`, { method: 'POST' }); toast(t('integrations.revoked'), 'success'); await load() }
  catch (e) { toast(errorsOf(e), 'error') }
}

// ── webhook ──
const hookDrawer = ref(false)
const hookForm = ref({ url: 'https://', events: [] })
const hookError = ref('')
async function createHook() {
  hookError.value = ''
  try {
    const r = await $api('/integrations/webhooks', { method: 'POST', body: hookForm.value })
    hookDrawer.value = false
    secret.value = { title: t('integrations.secretOnce'), value: r.secret }
    await load()
  }
  catch (e) { hookError.value = errorsOf(e) }
}
async function setHook(h, status) {
  await $api(`/integrations/webhooks/${h.id}/status`, { method: 'POST', body: { status } })
  await load()
}
const hookTone = s => ({ active: 'success', paused: 'secondary', failing: 'error' })[s] || 'secondary'
</script>

<template>
  <div>
    <AppPageHeader
      :title="t('integrations.title')"
      :description="t('integrations.subtitle')"
      :eyebrow="t('integrations.eyebrow')"
    />

    <VSkeletonLoader
      v-if="loading"
      type="article"
    />
    <VAlert
      v-else-if="error"
      type="error"
      variant="tonal"
    >
      {{ t('common.error') }}
    </VAlert>
    <template v-else>
      <VAlert
        v-if="secret"
        type="warning"
        variant="tonal"
        class="mb-4"
        closable
        data-test="integrations-secret"
        @click:close="secret = null"
      >
        <div class="font-weight-medium">
          {{ secret.title }}
        </div>
        <div class="d-flex align-center gap-2 mt-2 flex-wrap">
          <code
            class="text-body-2 pa-2 rounded bg-surface"
            style="white-space: pre-wrap; word-break: break-all;"
          >{{ secret.value }}</code>
          <VBtn
            size="small"
            variant="tonal"
            prepend-icon="tabler-copy"
            @click="copy(secret.value)"
          >
            {{ t('integrations.copy') }}
          </VBtn>
        </div>
      </VAlert>

      <VTabs
        v-model="tab"
        class="mb-4"
      >
        <VTab value="clients">
          {{ t('integrations.tabs.clients') }}
        </VTab>
        <VTab value="webhooks">
          {{ t('integrations.tabs.webhooks') }}
        </VTab>
        <VTab value="connections">
          {{ t('integrations.tabs.connections') }}
        </VTab>
        <VTab value="assistant">
          {{ t('integrations.tabs.assistant') }}
        </VTab>
        <VTab value="journal">
          {{ t('integrations.tabs.journal') }}
        </VTab>
      </VTabs>

      <VWindow v-model="tab">
        <!-- Service accounts -->
        <VWindowItem value="clients">
          <VCard class="lzr-card lzr-card--flat">
            <VCardItem>
              <VCardTitle>{{ t('integrations.clientsTitle') }}</VCardTitle>
              <VCardSubtitle>{{ t('integrations.baseUrl') }} <code>{{ data.base_url }}</code> · <a :href="`${data.base_url}/openapi.json`" target="_blank" rel="noopener">OpenAPI</a></VCardSubtitle>
              <template #append>
                <VBtn
                  prepend-icon="tabler-plus"
                  data-test="integrations-new-client"
                  @click="clientForm = { name: '', scopes: [], sensitive_reason: '' }; clientError = ''; clientDrawer = true"
                >
                  {{ t('integrations.newClient') }}
                </VBtn>
              </template>
            </VCardItem>
            <VList lines="two">
              <VListItem
                v-if="!data.clients.length"
                :title="t('integrations.noClient')"
              />
              <VListItem
                v-for="c in data.clients"
                :key="c.id"
                :data-test="`integrations-client-${c.id}`"
              >
                <VListItemTitle class="d-flex align-center gap-2 flex-wrap">
                  {{ c.name }}
                  <AppStatusChip
                    :tone="c.status === 'active' ? 'success' : 'secondary'"
                    :label="t(`integrations.clientStatus.${c.status}`)"
                  />
                  <AppStatusChip
                    v-if="c.status === 'active' && c.inactive_90d"
                    tone="warning"
                    :label="t('integrations.inactive90')"
                  />
                </VListItemTitle>
                <VListItemSubtitle>{{ c.scopes.join(' · ') }} — {{ t('integrations.lastUsed', { at: fmt(c.last_used_at) }) }}</VListItemSubtitle>
                <template #append>
                  <div
                    v-if="c.status === 'active'"
                    class="d-flex gap-1"
                  >
                    <VBtn
                      size="small"
                      variant="text"
                      @click="rotate(c)"
                    >
                      {{ t('integrations.rotate') }}
                    </VBtn>
                    <VBtn
                      size="small"
                      variant="text"
                      color="error"
                      @click="revoke(c)"
                    >
                      {{ t('integrations.revoke') }}
                    </VBtn>
                  </div>
                </template>
              </VListItem>
            </VList>
          </VCard>
        </VWindowItem>

        <!-- Webhooks -->
        <VWindowItem value="webhooks">
          <VCard class="lzr-card lzr-card--flat">
            <VCardItem>
              <VCardTitle>{{ t('integrations.webhooksTitle') }}</VCardTitle>
              <VCardSubtitle>{{ t('integrations.webhooksHint') }}</VCardSubtitle>
              <template #append>
                <VBtn
                  prepend-icon="tabler-plus"
                  data-test="integrations-new-webhook"
                  @click="hookForm = { url: 'https://', events: [] }; hookError = ''; hookDrawer = true"
                >
                  {{ t('integrations.newWebhook') }}
                </VBtn>
              </template>
            </VCardItem>
            <VList lines="two">
              <VListItem
                v-if="!data.webhooks.length"
                :title="t('integrations.noWebhook')"
              />
              <VListItem
                v-for="h in data.webhooks"
                :key="h.id"
              >
                <VListItemTitle class="d-flex align-center gap-2 flex-wrap">
                  <span class="text-truncate">{{ h.url }}</span>
                  <AppStatusChip
                    :tone="hookTone(h.status)"
                    :label="t(`integrations.hookStatus.${h.status}`)"
                  />
                </VListItemTitle>
                <VListItemSubtitle>
                  {{ h.events.join(' · ') }} — {{ t('integrations.secretMasked', { s: h.secret }) }} —
                  <span
                    v-for="(n, s) in h.deliveries"
                    :key="s"
                  >{{ t(`integrations.delivery.${s}`) }} {{ n }} </span>
                </VListItemSubtitle>
                <template #append>
                  <VBtn
                    size="small"
                    variant="text"
                    @click="setHook(h, h.status === 'paused' ? 'active' : 'paused')"
                  >
                    {{ h.status === 'paused' ? t('integrations.resume') : t('integrations.pause') }}
                  </VBtn>
                </template>
              </VListItem>
            </VList>
          </VCard>
        </VWindowItem>

        <!-- Connections -->
        <VWindowItem value="connections">
          <Connections
            :connections="data.connections"
            @changed="load"
            @secret="v => (secret = v)"
          />
        </VWindowItem>

        <!-- AI assistant -->
        <VWindowItem value="assistant">
          <AssistantSettings />
        </VWindowItem>

        <!-- Journal -->
        <VWindowItem value="journal">
          <VCard class="lzr-card lzr-card--flat">
            <VCardItem>
              <VCardTitle>{{ t('integrations.journalTitle') }}</VCardTitle>
              <VCardSubtitle>{{ t('integrations.journalCounts', { calls: data.journal.calls_30d, errors: data.journal.errors_30d }) }}</VCardSubtitle>
            </VCardItem>
            <VTable density="compact">
              <thead>
                <tr>
                  <th>{{ t('integrations.when') }}</th><th>{{ t('integrations.call') }}</th><th>{{ t('integrations.status') }}</th><th>ms</th><th>{{ t('integrations.requestId') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="r in data.journal.recent"
                  :key="r.request_id"
                >
                  <td>{{ fmt(r.created_at) }}</td><td><code>{{ r.method }} /{{ r.route }}</code></td>
                  <td>
                    <AppStatusChip
                      :tone="r.status < 400 ? 'success' : 'error'"
                      :label="String(r.status)"
                    />
                  </td>
                  <td>{{ r.duration_ms }}</td><td><code>{{ r.request_id }}</code></td>
                </tr>
              </tbody>
            </VTable>
          </VCard>
        </VWindowItem>
      </VWindow>
    </template>

    <AppDrawer
      v-model="clientDrawer"
      :title="t('integrations.newClient')"
    >
      <div class="d-flex flex-column gap-4">
        <AppTextField
          v-model="clientForm.name"
          :label="t('integrations.clientName')"
          data-test="integrations-client-name"
        />
        <div>
          <div class="text-body-2 mb-1">
            {{ t('integrations.scopesLabel') }}
          </div>
          <VCheckbox
            v-for="s in data?.scopes || []"
            :key="s.key"
            v-model="clientForm.scopes"
            :value="s.key"
            :disabled="!s.holdable"
            :label="s.holdable ? `${s.key} — ${t(`integrations.scopeHelp.${s.key.replace(/[:.]/g, '_')}`)}` : `${s.key} — ${t('integrations.notHoldable')}`"
            density="compact"
            hide-details
            :data-test="`integrations-scope-${s.key}`"
          />
        </div>
        <AppTextField
          v-if="needsReason"
          v-model="clientForm.sensitive_reason"
          :label="t('integrations.sensitiveReason')"
        />
        <VAlert
          v-if="clientError"
          type="error"
          variant="tonal"
          density="compact"
        >
          {{ clientError }}
        </VAlert>
        <VBtn
          color="primary"
          :disabled="!clientForm.name || !clientForm.scopes.length"
          data-test="integrations-client-save"
          @click="createClient"
        >
          {{ t('integrations.createClient') }}
        </VBtn>
      </div>
    </AppDrawer>

    <AppDrawer
      v-model="hookDrawer"
      :title="t('integrations.newWebhook')"
    >
      <div class="d-flex flex-column gap-4">
        <AppTextField
          v-model="hookForm.url"
          :label="t('integrations.url')"
          :hint="t('integrations.urlHint')"
          persistent-hint
          data-test="integrations-hook-url"
        />
        <div>
          <div class="text-body-2 mb-1">
            {{ t('integrations.eventsLabel') }}
          </div>
          <VCheckbox
            v-for="e in data?.events || []"
            :key="e.key"
            v-model="hookForm.events"
            :value="e.key"
            :disabled="!e.holdable"
            :label="e.key"
            density="compact"
            hide-details
          />
        </div>
        <VAlert
          v-if="hookError"
          type="error"
          variant="tonal"
          density="compact"
          data-test="integrations-hook-error"
        >
          {{ hookError }}
        </VAlert>
        <VBtn
          color="primary"
          :disabled="!hookForm.events.length"
          data-test="integrations-hook-save"
          @click="createHook"
        >
          {{ t('integrations.createWebhook') }}
        </VBtn>
      </div>
    </AppDrawer>
  </div>
</template>
