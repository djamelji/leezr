<script setup>
import { timeOfDay } from '@/modules/company/workforce/planningVisuals'

// ADR-768 (M7 LOT 2) — vue d'ensemble de la fiche unifiée : alertes RH, checklist d'intégration
// (mêmes données que l'ancienne fiche Workforce — read-model EmployeeFileReadModel) et synthèse
// accès / contrat / situation. La rémunération n'apparaît que si le serveur l'a fournie.
import MoneyDisplay from '@/core/components/MoneyDisplay.vue'
import { usePersonStore } from '@/modules/company/people/person.store'
import { useCan } from '@/composables/useCan'
import { displayLocale, formatDate } from '@/utils/datetime'
import { $api } from '@/utils/api'
import { useLiveRefresh } from '@/core/live/useLiveRefresh'
import PersonToday from './_PersonToday.vue'
import PersonToTreat from './_PersonToTreat.vue'

defineProps({
  accountMeta: { type: Object, required: true },
})

const emit = defineEmits(['go', 'generate-contract', 'add-contract', 'manage-access'])

const { t, te, locale } = useI18n()
const store = usePersonStore()
const { can } = useCan()

const emp = computed(() => store.employment)
const contract = computed(() => emp.value?.contract)

// ADR-875 — the overview's single « Emploi » card also says how time is tracked (effective policy + origin) and
// which amendments are pending: one card, each line pointing to its single editor.
const policy = ref(null)
const pendingAmendments = ref([])

const loadExtras = async id => {
  policy.value = null
  pendingAmendments.value = []

  // ADR-962.14 — both reads need the HR view of THIS person (right + perimeter) : no call, no « permission required » toast
  if (!id || !store.can.view_hr) return

  const [p, a] = await Promise.all([
    $api(`/workforce/employees/${id}/time-policy`).catch(() => null),
    $api(`/workforce/employees/${id}/amendments`).catch(() => null),
  ])

  policy.value = p?.policy || null
  pendingAmendments.value = (a?.amendments || []).filter(x => ['draft', 'to_sign', 'signed'].includes(x.status))
}

watch(() => store.employeeId, loadExtras, { immediate: true })

// ADR-878 — an amendment signed or a policy changed elsewhere updates this card live (this person only).
useLiveRefresh(['contract.amendment', 'time.policy_changed'], () => loadExtras(store.employeeId), {
  filter: evt => evt?.type === 'time.policy_changed' || Number(evt?.payload?.employee_id) === Number(store.employeeId),
})

const policyOrigin = computed(() => {
  const p = policy.value
  if (!p) return ''

  return p.origin === 'job_role' ? t('glance.policyOrigin.job_role', { role: emp.value?.position?.job_role || '' }) : t(`glance.policyOrigin.${p.origin}`)
})

const steps = computed(() => {
  const o = emp.value?.onboarding
  if (!o) return []

  const list = [
    { key: 'info', done: !!o.info, can: store.can.edit_hr, action: () => emit('go', 'employment') },

    // ADR-950.1 (B) : the step opens the contract ENTRY (always available with the contracts right) ; generating the
    // document stays in the file's actions when the Contracts module is active
    { key: 'contract', done: !!o.contract, can: store.can.manage_contracts, action: () => emit('add-contract') },
  ]

  if (o.signature_module)
    list.push({ key: 'signature', done: !!o.signed_contract, can: can('workforce_signature.request'), action: () => emit('go', 'documents') })
  list.push({ key: 'account', done: !!o.account, can: store.can.manage_access, action: () => emit('manage-access') })
  if (o.planning_module)
    list.push({ key: 'planning', done: !!o.planning_scheduled, can: store.sections.includes('planning'), action: () => emit('go', 'planning') })

  return list
})

const doneCount = computed(() => steps.value.filter(s => s.done).length)
const nextStep = computed(() => steps.value.find(s => !s.done && s.can))

// ADR-822 — « Au quotidien » : une ligne par fonction RÉELLEMENT disponible (le serveur n'envoie
// planning / time / leave / documents que si le module est actif ET la section autorisée).
const has = key => (store.sections || []).includes(key)
const hm = iso => (iso ? timeOfDay(iso) : '') // ADR-893 — wall clock

const daily = computed(() => {
  const e = emp.value
  const rows = []
  if (e?.planning !== undefined && has('planning'))
    rows.push({ key: 'planning', icon: 'tabler-calendar-event', color: 'primary', title: t('personOverview.planning'),
      value: e.planning ? `${formatDate(e.planning.date)} · ${hm(e.planning.start_at)}–${hm(e.planning.end_at)}` : t('personOverview.noShift') })
  if (e?.time !== undefined && has('time'))
    rows.push({ key: 'time', icon: 'tabler-clock', color: 'info', title: t('personOverview.time'),
      value: e.time ? `${formatDate(e.time.date)} · ${t(`workforce.statuses.timeEntry.${e.time.status}`, e.time.status)}` : t('personOverview.noClock') })
  if (e?.leave && has('leave')) {
    const b = e.leave.balances?.[0]

    rows.push({ key: 'leave', icon: 'tabler-beach', color: 'success', title: t('personOverview.leave'),
      value: [b ? t('personOverview.balance', { type: b.type, days: (b.available_hundredths / 100).toLocaleString() }) : null,
        e.leave.pending_requests ? t('personOverview.pending', { count: e.leave.pending_requests }) : null].filter(Boolean).join(' · ') || t('personOverview.noLeave'),
      badge: e.leave.pending_requests || 0 })
  }
  if (e?.documents && has('documents'))
    rows.push({ key: 'documents', icon: 'tabler-file-certificate', color: 'warning', title: t('personOverview.documents'), value: t('personOverview.docCount', { count: e.documents.count }) })

  return rows
})

const contractStatus = st => (te('workforce.statuses.contract.' + st) ? t('workforce.statuses.contract.' + st) : st)
</script>

<template>
  <!-- MF-6 pass 2 : an operational workspace — the work in the main column, the reference facts in a rail -->
  <div class="lz27-ws">
    <div class="lz27-ws__main">
    <!-- ADR-962.16 (C-024 P2) — the two first questions : today, and what waits for me -->
    <PersonToday />
    <PersonToTreat />
    <VAlert
      v-for="(a, i) in emp?.alerts || []"
      :key="i"
      :type="a.level"
      variant="tonal"
      density="compact"
      class="mb-2"
    >
      {{ t('employeeFile.alerts.' + a.key, { count: a.count || 0 }) }}
      <!-- MF-2 (J-03) — the take-over is done where the balances are -->
      <RouterLink
        v-if="a.key === 'leave_rights_to_take_over' && store.employeeId"
        :to="{ name: 'company-workforce-leave', params: { tab: 'balances' }, query: { employee: store.employeeId } }"
        class="ms-1"
        data-test="person-leave-takeover-link"
      >
        {{ t('leaveTakeOver.action') }}
      </RouterLink>
    </VAlert>

    <!-- MF-6 : onboarding progress read with the Leezr dot — one dot per step, the next step carries the accent -->
    <section
      v-if="steps.length && doneCount < steps.length"
      class="lz27-panel lz27-onboard mb-4"
      data-test="person-onboarding"
    >
      <header class="lz27-onboard__head">
        <h3 class="lz27-section-title">
          {{ t('onboarding.title') }}
        </h3>
        <div
          class="lz27-onboard__track"
          :aria-label="`${doneCount} / ${steps.length}`"
        >
          <span
            v-for="step in steps"
            :key="step.key"
            class="lz27-onboard__pip"
            :class="{ 'lz27-onboard__pip--done': step.done }"
          />
          <span class="lz27-meta ms-2">{{ doneCount }} / {{ steps.length }}</span>
        </div>
      </header>
      <ol class="lz27-onboard__steps">
        <li
          v-for="step in steps"
          :key="step.key"
          class="lz27-onboard__step"
          :class="{ 'lz27-onboard__step--done': step.done }"
        >
          <span
            class="lz27-dot"
            :class="step.done ? 'lz27-dot--done' : (step === nextStep ? 'lz27-dot--brand-ring' : 'lz27-dot--off')"
          >{{ t('onboarding.steps.' + step.key) }}</span>
          <span
            v-if="step.done"
            class="lz27-meta"
          >{{ t('onboarding.ok') }}</span>
          <VBtn
            v-else-if="step.can"
            size="small"
            :variant="step === nextStep ? 'flat' : 'text'"
            :color="step === nextStep ? 'primary' : undefined"
            :data-test="`onboarding-do-${step.key}`"
            @click="step.action"
          >
            {{ t('onboarding.do') }}
          </VBtn>
        </li>
      </ol>
    </section>

    </div>
    <aside class="lz27-ws__rail">
      <!-- Emploi : poste métier, rattachement, contrat (les droits logiciels sont dans « Accès ») -->
        <VCard
          v-if="emp"
          variant="flat"
          class="lz27-rail-block mb-4"
          data-test="person-overview-employment"
        >
          <VCardItem>
            <VCardTitle>{{ t('personOverview.situation') }}</VCardTitle>
            <template #append>
              <VBtn
                v-if="has('employment')"
                variant="text"
                size="small"
                @click="emit('go', 'employment')"
              >
                {{ t('personOverview.seeAll') }}
              </VBtn>
            </template>
          </VCardItem>
          <VList
            density="compact"
            class="pt-0"
          >
            <!-- ADR-962.17 (C-024 P3) — position, team and manager are in the file header : not repeated here -->
            <VListItem prepend-icon="tabler-file-text">
              <VListItemSubtitle>{{ t('employeeFile.tabs.contract') }}</VListItemSubtitle>
              <VListItemTitle v-if="contract">
                {{ contract.contract_type ? t(`employees.contractTypes.${contract.contract_type}`, contract.contract_type) : '' }} · {{ contract.weekly_hours }} h / {{ t('personOverview.week') }}
                <span v-if="contract.start_date"> · {{ t('personOverview.since', { date: formatDate(contract.start_date) }) }}</span>
              </VListItemTitle>
              <VListItemTitle
                v-else
                :class="store.data?.situation?.situation === 'former' ? 'text-medium-emphasis' : 'text-warning'"
              >
                {{ store.data?.situation?.situation === 'former' ? t('employeeFile.formerNoContract') : t('employeeFile.noContract') }}
              </VListItemTitle>
              <template
                v-if="contract"
                #append
              >
                <span
                  class="lz27-dot"
                  :class="contract.status === 'active' ? 'lz27-dot--done' : 'lz27-dot--off'"
                >{{ contractStatus(contract.status) }}</span>
              </template>
            </VListItem>
            <VListItem
              v-if="contract?.compensation && store.can.view_compensation"
              prepend-icon="tabler-coins"
              data-test="person-overview-salary"
            >
              <VListItemSubtitle>{{ t('employeeFile.salary') }}</VListItemSubtitle>
              <VListItemTitle class="d-flex align-center gap-1">
                <MoneyDisplay
                  :amount="contract.compensation.base_salary_cents"
                  :currency="contract.compensation.currency || 'EUR'"
                  color="high-emphasis"
                />
                <span class="text-medium-emphasis">/ {{ te('employees.payFrequency.' + contract.compensation.pay_frequency) ? t('employees.payFrequency.' + contract.compensation.pay_frequency) : contract.compensation.pay_frequency }}</span>
              </VListItemTitle>
            </VListItem>
            <VListItem
              v-if="pendingAmendments.length"
              prepend-icon="tabler-file-plus"
              data-test="person-overview-amendments"
              @click="emit('go', 'contract')"
            >
              <VListItemSubtitle>{{ t('glance.amendments') }}</VListItemSubtitle>
              <VListItemTitle class="d-flex flex-wrap gap-1">
                <VChip
                  v-for="a in pendingAmendments"
                  :key="a.id"
                  size="small"
                  label
                  :color="a.status === 'to_sign' ? 'warning' : 'info'"
                >
                  {{ t('glance.amendment', { status: t(`amendments.status.${a.status}`), date: formatDate(a.effective_date) }) }}
                </VChip>
              </VListItemTitle>
            </VListItem>
            <VListItem
              v-if="policy"
              prepend-icon="tabler-fingerprint"
              data-test="person-overview-time-policy"
            >
              <VListItemSubtitle>{{ t('glance.time') }}</VListItemSubtitle>
              <VListItemTitle>{{ t(`timePolicy.modes.${policy.mode}`) }} — {{ policyOrigin }}</VListItemTitle>
              <template
                v-if="can('workforce.manage')"
                #append
              >
                <VBtn
                  size="x-small"
                  variant="text"
                  :to="{ name: 'company-workforce-settings-tab', params: { tab: 'timetracking' } }"
                  data-test="person-overview-edit-policy"
                >
                  {{ t('common.edit') }}
                </VBtn>
              </template>
            </VListItem>
          </VList>
        </VCard>

        <VCard
          v-else-if="store.can.create_hr_record"
          variant="flat"
          class="lz27-panel"
          data-test="person-overview-no-hr"
        >
          <VCardItem
            :title="t('people.hrLink.noRecordTitle')"
            :subtitle="t('people.hrLink.noRecordHint')"
          />
          <VCardActions class="px-6 pb-4">
            <VBtn
              variant="tonal"
              prepend-icon="tabler-id-badge-2"
              @click="emit('go', 'create-hr')"
            >
              {{ t('people.hrLink.createTitle') }}
            </VBtn>
          </VCardActions>
        </VCard>
      <!-- Au quotidien + accès logiciel -->
        <VCard
          variant="flat"
          class="lz27-rail-block"
          data-test="person-overview-daily"
        >
          <VCardItem :title="t('personOverview.daily')" />
          <VList class="pt-0">
            <VListItem
              v-for="row in daily"
              :key="row.key"
              :data-test="`person-overview-${row.key}`"
              @click="emit('go', row.key)"
            >
              <template #prepend>
                <span class="lz27-glyph me-3">
                  <VIcon
                    :icon="row.icon"
                    size="18"
                  />
                </span>
              </template>
              <VListItemTitle>{{ row.title }}</VListItemTitle>
              <VListItemSubtitle>{{ row.value }}</VListItemSubtitle>
              <template #append>
                <VBadge
                  v-if="row.badge"
                  :content="row.badge"
                  color="warning"
                  inline
                />
                <VIcon
                  icon="tabler-chevron-right"
                  size="18"
                  class="text-disabled"
                />
              </template>
            </VListItem>
            <!-- ADR-962.14 (C-024 P1) — clickable only when the Access section exists (was : a click that did nothing) -->
            <VListItem
              data-test="person-overview-access"
              :link="has('access')"
              v-on="has('access') ? { click: () => emit('go', 'access') } : {}"
            >
              <template #prepend>
                <span class="lz27-glyph me-3">
                  <VIcon
                    icon="tabler-key"
                    size="18"
                  />
                </span>
              </template>
              <VListItemTitle>{{ t('people.tabs.access') }}</VListItemTitle>
              <VListItemSubtitle>{{ [accountMeta.label, store.account.role?.name].filter(Boolean).join(' · ') }}</VListItemSubtitle>
              <template
                v-if="has('access')"
                #append
              >
                <VIcon
                  icon="tabler-chevron-right"
                  size="18"
                  class="text-disabled"
                />
              </template>
            </VListItem>
          </VList>
        </VCard>
    </aside>
  </div>
</template>

<style scoped>
.lz27-ws { display: grid; align-items: start; gap: 1.5rem; grid-template-columns: minmax(0, 1fr) minmax(18rem, 24rem); }
.lz27-ws__rail { position: sticky; inset-block-start: 5.5rem; }
@media (max-width: 1099px) { .lz27-ws { grid-template-columns: minmax(0, 1fr); } .lz27-ws__rail { position: static; } }
.lz27-rail-block { border-radius: var(--lz27-radius); background: var(--lz27-inset) !important; }
.lz27-rail-block :deep(.v-list) { background: transparent; }
.lz27-rail-block :deep(.v-list-item-title) { white-space: normal; line-height: 1.4; }
.lz27-onboard { padding: 1.25rem 1.5rem; }
.lz27-onboard__head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.75rem; margin-block-end: 0.75rem; }
.lz27-onboard__track { display: flex; align-items: center; gap: 0.375rem; }
.lz27-onboard__pip { border-radius: 999px; background: var(--lz27-line-strong); block-size: 0.375rem; inline-size: 1.75rem; transition: background-color 0.25s ease; }
.lz27-onboard__pip--done { background: rgb(var(--v-theme-success)); }
.lz27-onboard__steps { padding: 0; margin: 0; list-style: none; }
.lz27-onboard__step { display: flex; align-items: center; justify-content: space-between; gap: 1rem; min-block-size: 2.75rem; border-block-start: 1px solid var(--lz27-line); }
.lz27-onboard__step .lz27-dot { color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)); font-size: 0.9375rem; white-space: normal; }
.lz27-onboard__step--done .lz27-dot { color: var(--lz27-text-3); }
@media (prefers-reduced-motion: reduce) { .lz27-onboard__pip { transition: none; } }
</style>
