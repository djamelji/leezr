<script setup>
// ADR-874 — « Vue RH » : le centre opérationnel en direct (données réelles du périmètre du lecteur, jamais de compteur
// décoratif). Maintenant : présents, retards, absents, anomalies. Aujourd'hui : frise des créneaux publiés avec la ligne
// « maintenant ». À traiter : la boîte de validations, avec décision sur place (mêmes endpoints, mêmes règles). Le tout
// se met à jour par le bus temps réel ; les retards sont recalculés chaque minute (dépendent de l'heure).
definePage({ meta: { surface: 'hr', module: 'workforce', permission: 'workforce.view' } })

import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import AppEmptyState from '@/components/app/AppEmptyState.vue'
import LiveIndicator from '@/components/app/LiveIndicator.vue'
import RejectReasonDialog from './requests/_RejectReasonDialog.vue'
import { live } from '@/core/live/liveClient'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { displayLocale } from '@/utils/datetime'
import { formatMinutes } from '@/utils/workUnits'

const { t, locale } = useI18n()
const { toast } = useAppToast()
const router = useRouter()

const data = ref(null)
const inbox = ref([])
const assistant = ref(null)
const loading = ref(true)
const failed = ref(false)
const failedInfo = ref(null)
const focus = ref(null) // present | late | absent | anomalies
const busy = ref(null)
const now = ref(Date.now())

async function load() {
  try {
    const [c, r] = await Promise.all([$api('/workforce/cockpit'), $api('/workforce/requests').catch(() => ({ items: [] }))])
    data.value = c
    inbox.value = r.items || []
    failed.value = false
  }
  catch (e) { // ADR-889
    failed.value = true
    const body = e?.data || e?.response?._data || {}
    failedInfo.value = { pending: body.code === 'schema_pending', message: body.code === 'schema_pending' ? body.message : null }
  }
  finally { loading.value = false }
}
onMounted(async () => {
  await load()
  try { assistant.value = await $api('/assistant/status') } catch { assistant.value = null }
})
let timer = null
const offs = ['time.', 'leave', 'shift', 'request.', 'expense.', 'shift_swap', 'contract.amendment', 'live.resync_required']
  .map(p => live.on(p, () => { clearTimeout(timer); timer = setTimeout(load, 400) }))
const tick = setInterval(() => { now.value = Date.now(); load() }, 60000)
onBeforeUnmount(() => { offs.forEach(o => o()); clearTimeout(timer); clearInterval(tick) })

const hm = d => new Date(d).toLocaleTimeString(displayLocale(locale.value), { hour: '2-digit', minute: '2-digit' })
const day = d => new Date(d).toLocaleDateString(displayLocale(locale.value), { day: 'numeric', month: 'short' })
const initials = n => (n || '?').split(' ').map(x => x[0]).slice(0, 2).join('').toUpperCase()
const openPerson = id => router.push({ name: 'company-people-person-ref', params: { personRef: `employee-${id}`, tab: 'overview' } })

const kpis = computed(() => {
  const d = data.value
  if (!d) return []

  return [
    { key: 'present', icon: 'tabler-player-play', color: 'success', value: d.present.length, label: t('hrCockpit.kpi.present'), sub: t('hrCockpit.kpi.of', { n: d.headcount }) },
    { key: 'late', icon: 'tabler-clock-exclamation', color: d.late.length ? 'warning' : 'secondary', value: d.late.length, label: t('hrCockpit.kpi.late') },
    { key: 'absent', icon: 'tabler-beach', color: 'info', value: d.absent.length, label: t('hrCockpit.kpi.absent') },
    { key: 'anomalies', icon: 'tabler-alert-triangle', color: d.anomalies.length ? 'error' : 'secondary', value: d.anomalies.length, label: t('hrCockpit.kpi.anomalies') },
    { key: 'inbox', icon: 'tabler-inbox', color: inbox.value.length ? 'primary' : 'secondary', value: inbox.value.length, label: t('hrCockpit.kpi.inbox') },
  ]
})
function onKpi(k) {
  if (k === 'inbox') { document.getElementById('cockpit-inbox')?.scrollIntoView({ behavior: 'smooth' }); return }
  focus.value = focus.value === k ? null : k
}

// ── timeline (5 h → 23 h) ──
const H0 = 5
const H1 = 23
const pct = d => { const x = new Date(d); return Math.min(100, Math.max(0, ((x.getHours() + x.getMinutes() / 60) - H0) / (H1 - H0) * 100)) }
const nowPct = computed(() => pct(now.value))
const hours = Array.from({ length: (H1 - H0) / 2 + 1 }, (_, i) => H0 + i * 2)
const stateColor = s => ({ present: 'success', late: 'warning', absent: 'secondary', done: 'secondary', upcoming: 'primary' })[s]
const timeline = computed(() => {
  const rows = data.value?.today || []
  if (!focus.value || focus.value === 'anomalies') return rows
  const map = { present: 'present', late: 'late', absent: 'absent' }

  return rows.filter(r => r.state === map[focus.value])
})

// ── inbox decisions ──
const describe = i => {
  const s = i.summary || {}
  if (i.type === 'leave') return t('requests.leave', { from: day(s.start), to: day(s.end) })
  if (i.type === 'timesheet') return t('requests.timesheet', { from: day(s.start), to: day(s.end) })
  if (i.type === 'shift_swap') return t(s.kind === 'give' ? 'requests.give' : 'requests.swap', { with: s.with, day: day(s.date), from: s.start, to: s.end })
  if (i.type === 'day_declaration') return t('requestsDay.day', { kind: t(`myTime.kinds.${s.kind}`), date: day(s.date) })
  if (i.type === 'time_correction') return t('requests.timeCorrection', { date: day(s.since) })
  if (i.type === 'document') return t('requests.document', { count: s.count || 0 })
  if (i.type === 'expense') return `${s.amount} ${s.currency} · ${t(`expenses.categories.${s.category}`)}`
  if (i.type === 'amendment') return t('requests.amendment', { kind: t(`amendments.types.${s.kind}`), date: day(s.effective_date) })

  return ''
}
// ADR-887 — same rule as the inbox: a rejection asks its reason first
const reasonFor = ref(null)
function act(item, action) {
  if (action.reason_field && !action._reason) {
    reasonFor.value = { item, action }

    return
  }

  return run(item, action)
}
async function run(item, action) {
  busy.value = `${item.type}-${item.id}-${action.key}`
  try {
    await $api(action.url, { method: action.method, body: { ...(action.body || {}), ...(item.version !== undefined ? { expected_version: item.version } : {}) } })
    toast(t(`requests.done.${action.key}`), 'success')
    inbox.value = inbox.value.filter(x => !(x.type === item.type && x.id === item.id))
  }
  catch (e) {
    toast((e?.statusCode || e?.response?.status) === 409 ? t('requests.alreadyHandled') : (e?.data?.message || t('common.error')), 'warning')
    await load()
  }
  finally { busy.value = null }
}

const askAssistant = async () => {
  try {
    const r = await $api('/assistant/ask', { method: 'POST', body: { question: t('hrCockpit.ai.question') } })
    toast(r.answer || t('assistant.refused'), r.answer ? 'info' : 'warning')
  }
  catch { toast(t('common.error'), 'error') }
}
</script>

<template>
  <div data-test="hr-cockpit">
    <AppPageHeader
      :title="t('hrCockpit.title')"
      :description="data ? t(`hrCockpit.scope.${data.scope}`, { at: hm(data.at) }) : ''"
      :eyebrow="t('hrCockpit.eyebrow')"
    >
      <template #actions>
        <LiveIndicator />
        <VBtn
          variant="tonal"
          prepend-icon="tabler-calendar"
          :to="{ name: 'company-workforce-planning' }"
        >
          {{ t('hrCockpit.openPlanning') }}
        </VBtn>
      </template>
    </AppPageHeader>

    <VSkeletonLoader
      v-if="loading"
      type="card, card"
    />
    <VAlert
      v-else-if="failed"
      :type="failedInfo?.pending ? 'info' : 'error'"
      variant="tonal"
    >
      {{ failedInfo?.message || t('common.error') }}
    </VAlert>

    <template v-else-if="data">
      <!-- KPI strip: clickable, filters the timeline -->
      <div
        class="cockpit-kpis mb-4"
        role="toolbar"
        :aria-label="t('hrCockpit.kpi.label')"
      >
        <button
          v-for="k in kpis"
          :key="k.key"
          type="button"
          class="cockpit-kpi"
          :class="{ 'cockpit-kpi--on': focus === k.key }"
          :aria-pressed="focus === k.key"
          :data-test="`cockpit-kpi-${k.key}`"
          @click="onKpi(k.key)"
        >
          <VAvatar
            :color="k.color"
            variant="tonal"
            rounded="lg"
            size="40"
          >
            <VIcon :icon="k.icon" />
          </VAvatar>
          <span class="text-start">
            <span class="d-block text-h5 font-weight-bold">{{ k.value }}<small
              v-if="k.sub"
              class="text-body-2 text-medium-emphasis"
            > {{ k.sub }}</small></span>
            <span class="d-block text-body-2 text-medium-emphasis">{{ k.label }}</span>
          </span>
        </button>
      </div>

      <VRow class="card-grid card-grid-md">
        <!-- Today -->
        <VCol
          cols="12"
          lg="7"
        >
          <VCard
            class="lzr-card"
            data-test="cockpit-today"
          >
            <VCardItem>
              <VCardTitle>{{ t('hrCockpit.today') }}</VCardTitle>
              <VCardSubtitle>{{ t('hrCockpit.todayHint', { n: data.today.length }) }}</VCardSubtitle>
            </VCardItem>
            <VCardText>
              <AppEmptyState
                v-if="!timeline.length"
                icon="tabler-calendar-off"
                :title="t('hrCockpit.noShift')"
              />
              <div
                v-else
                class="tl"
              >
                <div class="tl-axis">
                  <span
                    v-for="h in hours"
                    :key="h"
                    :style="{ insetInlineStart: `${((h - H0) / (H1 - H0)) * 100}%` }"
                  >{{ h }}h</span>
                </div>
                <div
                  v-for="r in timeline"
                  :key="r.shift_id"
                  class="tl-row"
                  role="button"
                  tabindex="0"
                  :data-test="`cockpit-shift-${r.shift_id}`"
                  @click="openPerson(r.employee_id)"
                  @keyup.enter="openPerson(r.employee_id)"
                >
                  <span class="tl-name text-truncate">{{ r.name }}</span>
                  <span class="tl-track">
                    <span
                      class="tl-now"
                      :style="{ insetInlineStart: `${nowPct}%` }"
                    />
                    <span
                      class="tl-bar"
                      :class="[`bg-${stateColor(r.state)}`, { 'tl-bar--muted': ['absent', 'done'].includes(r.state) }]"
                      :style="{ insetInlineStart: `${pct(r.start)}%`, inlineSize: `${Math.max(2, pct(r.end) - pct(r.start))}%` }"
                      :title="`${hm(r.start)} – ${hm(r.end)} · ${t(`hrCockpit.state.${r.state}`)}`"
                    >{{ hm(r.start) }}–{{ hm(r.end) }}</span>
                  </span>
                </div>
              </div>
            </VCardText>
          </VCard>
        </VCol>

        <!-- Inbox -->
        <VCol
          id="cockpit-inbox"
          cols="12"
          lg="5"
        >
          <VCard
            class="lzr-card"
            data-test="cockpit-inbox"
          >
            <VCardItem>
              <VCardTitle>{{ t('hrCockpit.inbox') }}</VCardTitle>
              <template #append>
                <VBtn
                  size="small"
                  variant="text"
                  :to="{ name: 'company-workforce-requests' }"
                >
                  {{ inbox.length > 6 ? t('hrCockpit.seeAllN', { n: inbox.length }) : t('hrCockpit.seeAll') }}
                </VBtn>
              </template>
            </VCardItem>
            <AppEmptyState
              v-if="!inbox.length"
              icon="tabler-circle-check"
              :title="t('requests.empty')"
            />
            <VList
              v-else
              lines="two"
              density="compact"
            >
              <VListItem
                v-for="i in inbox.slice(0, 6)"
                :key="`${i.type}-${i.id}`"
                :data-test="`cockpit-request-${i.type}-${i.id}`"
              >
                <VListItemTitle class="d-flex align-center gap-2">
                  {{ i.employee?.name }}
                  <AppStatusChip
                    tone="secondary"
                    :label="t(`requests.types.${i.type}`)"
                  />
                </VListItemTitle>
                <VListItemSubtitle>{{ describe(i) }}</VListItemSubtitle>
                <template #append>
                  <div
                    v-if="i.actions"
                    class="d-flex gap-1"
                  >
                    <VBtn
                      v-for="a in i.actions"
                      :key="a.key"
                      size="x-small"
                      :icon="a.key === 'approve' ? 'tabler-check' : 'tabler-x'"
                      :color="a.key === 'approve' ? 'success' : 'error'"
                      variant="tonal"
                      :aria-label="t(`requests.actions.${a.key}`)"
                      :loading="busy === `${i.type}-${i.id}-${a.key}`"
                      :data-test="`cockpit-${a.key}-${i.type}-${i.id}`"
                      @click="act(i, a)"
                    />
                  </div>
                  <VBtn
                    v-else-if="i.link"
                    size="x-small"
                    variant="text"
                    @click="router.push(i.link)"
                  >
                    {{ t('requests.actions.open') }}
                  </VBtn>
                </template>
              </VListItem>
            </VList>
          </VCard>
        </VCol>

        <!-- Now: present / late / absent / anomalies -->
        <VCol
          v-for="col in ['present', 'late', 'absent', 'anomalies']"
          :key="col"
          cols="12"
          sm="6"
          lg="3"
        >
          <VCard
            class="lzr-card"
            :class="{ 'cockpit-focus': focus === col, 'cockpit-col--empty': !data[col].length }"
            :data-test="`cockpit-${col}`"
          >
            <VCardItem>
              <VCardTitle class="text-body-1 font-weight-medium">
                {{ t(`hrCockpit.kpi.${col}`) }} · {{ data[col].length }}
              </VCardTitle>
            </VCardItem>
            <VCardText
              v-if="!data[col].length"
              class="text-body-2 text-medium-emphasis"
            >
              {{ t(`hrCockpit.none.${col}`) }}
            </VCardText>
            <VList
              v-else
              density="compact"
              class="cockpit-list"
            >
              <VListItem
                v-for="(p, idx) in data[col].slice(0, 8)"
                :key="`${col}-${p.employee_id}-${idx}`"
                @click="openPerson(p.employee_id)"
              >
                <template #prepend>
                  <VAvatar
                    size="28"
                    color="primary"
                    variant="tonal"
                    class="text-caption"
                  >
                    {{ initials(p.name) }}
                  </VAvatar>
                </template>
                <VListItemTitle class="text-body-2">
                  {{ p.name }}
                </VListItemTitle>
                <VListItemSubtitle class="text-caption">
                  <template v-if="col === 'present'">
                    {{ t('hrCockpit.since', { at: hm(p.since) }) }}<span v-if="p.on_break"> · {{ t('hrCockpit.onBreak') }}</span>
                  </template>
                  <template v-else-if="col === 'late'">
                    {{ t('hrCockpit.lateBy', { n: formatMinutes(p.minutes), at: hm(p.start) }) }}
                  </template>
                  <template v-else-if="col === 'absent'">
                    {{ p.type }} · {{ t('hrCockpit.until', { date: day(p.until) }) }}
                  </template>
                  <template v-else>
                    {{ t(`hrCockpit.anomaly.${p.kind}`) }} · {{ p.kind === 'open_punch' ? day(p.since) : hm(p.since) }}
                  </template>
                </VListItemSubtitle>
              </VListItem>
            </VList>
          </VCard>
        </VCol>

        <!-- Follow-ups -->
        <VCol cols="12">
          <div class="cockpit-follow">
            <RouterLink
              class="cockpit-follow-item"
              :to="{ name: 'company-workforce-requests' }"
            >
              <VIcon icon="tabler-file-pencil" /> <strong>{{ data.amendments_to_sign }}</strong> {{ t('hrCockpit.follow.amendments') }}
            </RouterLink>
            <RouterLink
              v-if="data.documents_to_review !== null"
              class="cockpit-follow-item"
              :to="{ name: 'company-documents-tab', params: { tab: 'todo' } }"
            >
              <VIcon icon="tabler-file-search" /> <strong>{{ data.documents_to_review }}</strong> {{ t('hrCockpit.follow.documents') }}
            </RouterLink>
            <span class="cockpit-follow-item">
              <VIcon icon="tabler-receipt-2" /> <strong>{{ data.payslips_this_month }}</strong> {{ t('hrCockpit.follow.payslips') }}
            </span>
            <RouterLink
              v-if="data.integrations"
              class="cockpit-follow-item"
              :class="{ 'text-error': data.integrations.failed_runs_7d || data.integrations.webhooks_failing }"
              :to="{ name: 'company-integrations' }"
            >
              <VIcon icon="tabler-plug-connected" />
              {{ data.integrations.failed_runs_7d || data.integrations.webhooks_failing ? t('hrCockpit.follow.syncErrors', { n: data.integrations.failed_runs_7d + data.integrations.webhooks_failing }) : t('hrCockpit.follow.syncOk') }}
            </RouterLink>
            <span
              class="cockpit-follow-item"
              data-test="cockpit-ai"
            >
              <VIcon icon="tabler-sparkles" />
              <template v-if="assistant?.state === 'ready'">
                <VBtn
                  size="x-small"
                  variant="tonal"
                  @click="askAssistant"
                >{{ t('hrCockpit.ai.analyse') }}</VBtn>
              </template>
              <template v-else>{{ t(`assistant.state.${assistant?.state || 'not_configured'}`) }} — {{ t('hrCockpit.ai.off') }}</template>
            </span>
          </div>
        </VCol>
      </VRow>
    </template>
    <RejectReasonDialog
      :target="reasonFor"
      @cancel="reasonFor = null"
      @confirm="(i, a) => { reasonFor = null; run(i, a) }"
    />
  </div>
</template>

<style scoped>
.cockpit-kpis { display: grid; gap: 12px; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); }
.cockpit-kpi { display: flex; align-items: center; gap: 12px; padding: 14px 16px; border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); border-radius: 12px; background: rgb(var(--v-theme-surface)); color: inherit; cursor: pointer; transition: border-color .15s, box-shadow .15s; }
.cockpit-kpi:hover, .cockpit-kpi:focus-visible { border-color: rgb(var(--v-theme-primary)); outline: none; }
.cockpit-kpi--on { border-color: rgb(var(--v-theme-primary)); box-shadow: 0 0 0 2px rgba(var(--v-theme-primary), .2); }
.tl { position: relative; padding-block-start: 20px; }
.tl-axis { position: relative; block-size: 16px; margin-inline-start: 140px; font-size: 11px; color: rgba(var(--v-theme-on-surface), .55); }
.tl-axis span { position: absolute; transform: translateX(-50%); }
.tl-row { display: flex; align-items: center; gap: 8px; min-block-size: 32px; border-radius: 6px; cursor: pointer; }
.tl-row:hover, .tl-row:focus-visible { background: rgba(var(--v-theme-on-surface), .04); outline: none; }
.tl-name { inline-size: 132px; flex: none; font-size: 13px; }
.tl-track { position: relative; flex: 1; block-size: 24px; background: repeating-linear-gradient(90deg, rgba(var(--v-theme-on-surface), .05) 0 1px, transparent 1px calc(100% / 9)); border-radius: 4px; }
.tl-bar { position: absolute; inset-block: 2px; border-radius: 4px; padding-inline: 6px; font-size: 11px; line-height: 20px; color: #fff; white-space: nowrap; overflow: hidden; }
.tl-bar--muted { opacity: .55; }
.tl-now { position: absolute; inset-block: -4px; inline-size: 2px; background: rgb(var(--v-theme-error)); z-index: 1; }
.cockpit-list { max-block-size: 320px; overflow-y: auto; }
.cockpit-col--empty { min-block-size: 0 !important; } /* ADR-888 — an empty column never takes a full card height (phone) */
.cockpit-focus { box-shadow: 0 0 0 2px rgb(var(--v-theme-primary)) !important; }
.cockpit-follow { display: flex; flex-wrap: wrap; gap: 12px; }
.cockpit-follow-item { display: inline-flex; align-items: center; gap: 6px; padding: 8px 12px; border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); border-radius: 10px; color: inherit; text-decoration: none; font-size: 14px; }
@media (max-width: 600px) { .tl-name { inline-size: 88px; } .tl-axis { margin-inline-start: 96px; } }
</style>
