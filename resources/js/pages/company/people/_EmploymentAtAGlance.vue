<script setup>
// ADR-875 — « Emploi, contrat et temps » en un coup d'œil, sur la fiche : chaque information vient de SA source unique
// (poste et dates : Emploi ; contrat en vigueur + avenants : Contrat ; suivi du temps : politique effective avec son
// origine) et indique où elle se modifie. Aucune saisie ici : un lien vers le seul éditeur, selon les droits.
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { useCan } from '@/composables/useCan'
import { $api } from '@/utils/api'
import { displayLocale } from '@/utils/datetime'

const props = defineProps({
  employee: { type: Object, required: true },
  personRef: { type: String, required: true },
  canEdit: { type: Boolean, default: false }, // ADR-962.14 — server `edit_hr` (right AND perimeter)
})
const emit = defineEmits(['edit-employment'])
const { t, locale } = useI18n()
const { can } = useCan()
const router = useRouter()

const contract = ref(null) // situation (values + amendments)
const amendments = ref([])
const policy = ref(null)

onMounted(async () => {
  const id = props.employee.id
  const [c, p] = await Promise.all([
    can('workforce.view') ? $api(`/workforce/employees/${id}/amendments`).catch(() => null) : null,
    $api(`/workforce/employees/${id}/time-policy`).catch(() => null),
  ])
  contract.value = c?.situation || null
  amendments.value = (c?.amendments || []).filter(a => ['draft', 'to_sign', 'signed'].includes(a.status))
  policy.value = p?.policy || null
})

const day = d => (d ? new Date(d).toLocaleDateString(displayLocale(locale.value), { day: 'numeric', month: 'short', year: 'numeric' }) : '—')
const v = computed(() => contract.value?.values || {})
const goContract = () => router.push({ name: 'company-people-person-ref', params: { personRef: props.personRef, tab: 'documents' }, hash: '#person-section-contract' })
const goPolicy = () => router.push({ name: 'company-workforce-settings-tab', params: { tab: 'timetracking' } })
const originLabel = computed(() => {
  const p = policy.value
  if (!p) return ''
  if (p.origin === 'job_role') return t('glance.policyOrigin.job_role', { role: props.employee.job_role?.title || props.employee.job_title || '' })

  return t(`glance.policyOrigin.${p.origin}`)
})
</script>

<template>
  <VCard
    variant="outlined"
    class="mb-6"
    data-test="employment-glance"
  >
    <div class="glance">
      <!-- Employment -->
      <div class="glance-cell">
        <div class="text-overline text-medium-emphasis">
          {{ t('glance.employment') }}
        </div>
        <div class="text-body-1 font-weight-medium">
          {{ employee.job_role?.title || employee.job_title || t('glance.noRole') }}
        </div>
        <div class="text-body-2 text-medium-emphasis">
          {{ employee.department?.name || '—' }} · {{ t('glance.since', { date: day(employee.hire_date) }) }}
        </div>
        <VBtn
          v-if="canEdit"
          size="x-small"
          variant="text"
          class="px-0 mt-1"
          prepend-icon="tabler-pencil"
          data-test="glance-edit-employment"
          @click="emit('edit-employment')"
        >
          {{ t('glance.editIn', { where: t('glance.employment') }) }}
        </VBtn>
      </div>

      <!-- Contract -->
      <div class="glance-cell">
        <div class="text-overline text-medium-emphasis">
          {{ t('glance.contract') }}
        </div>
        <template v-if="contract">
          <div class="text-body-1 font-weight-medium">
            {{ v.contract_type ? t(`employees.contractTypes.${v.contract_type}`, v.contract_type) : '' }} · {{ v.weekly_hours ? t('glance.hours', { n: v.weekly_hours }) : '' }}
          </div>
          <div class="text-body-2 text-medium-emphasis">
            {{ t('glance.from', { date: day(v.start_date) }) }}<span v-if="v.end_date"> · {{ t('glance.to', { date: day(v.end_date) }) }}</span>
          </div>
          <div
            v-if="amendments.length"
            class="mt-1 d-flex flex-wrap gap-1"
          >
            <AppStatusChip
              v-for="a in amendments"
              :key="a.id"
              :tone="a.status === 'to_sign' ? 'warning' : 'info'"
              :label="t('glance.amendment', { status: t(`amendments.status.${a.status}`), date: day(a.effective_date) })"
            />
          </div>
        </template>
        <div
          v-else
          class="text-body-2 text-medium-emphasis"
        >
          {{ t('glance.noContract') }}
        </div>
        <VBtn
          size="x-small"
          variant="text"
          class="px-0 mt-1"
          prepend-icon="tabler-file-text"
          data-test="glance-open-contract"
          @click="goContract"
        >
          {{ t('glance.openContract') }}
        </VBtn>
      </div>

      <!-- Time tracking -->
      <div class="glance-cell">
        <div class="text-overline text-medium-emphasis">
          {{ t('glance.time') }}
        </div>
        <template v-if="policy">
          <div
            class="text-body-1 font-weight-medium"
            data-test="glance-policy"
          >
            {{ policy.tracking ? t(`tracking.mode.${policy.tracking}`) : t(`timePolicy.modes.${policy.mode}`) }} — {{ originLabel }}
          </div>
          <div class="text-body-2 text-medium-emphasis">
            {{ policy.mode === 'A' ? (policy.channels || []).map(c => t(`timePolicy.channels.${c}`)).join(', ') : '' }}<span v-if="policy.mode === 'A' && policy.geolocation !== 'off'"> · {{ t(`timePolicy.geo.${policy.geolocation}`) }}</span>
            <span v-if="policy.counting === 'days'">{{ t('tracking.counting.days') }}</span>
          </div>
          <VAlert
            v-if="policy.conflicts?.length"
            type="warning"
            variant="tonal"
            density="compact"
            class="mt-1"
          >
            {{ t('glance.policyToReview') }}
          </VAlert>
        </template>
        <VBtn
          v-if="can('workforce.manage')"
          size="x-small"
          variant="text"
          class="px-0 mt-1"
          prepend-icon="tabler-adjustments"
          data-test="glance-edit-policy"
          @click="goPolicy"
        >
          {{ t('glance.editPolicy') }}
        </VBtn>
      </div>
    </div>
  </VCard>
</template>

<style scoped>
.glance { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); }
.glance-cell { padding: 16px 20px; }
.glance-cell + .glance-cell { border-inline-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); }
@media (max-width: 700px) { .glance-cell + .glance-cell { border-inline-start: 0; border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); } }
</style>
