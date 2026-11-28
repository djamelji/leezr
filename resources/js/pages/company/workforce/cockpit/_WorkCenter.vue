<script setup>
// ADR-892 — « Centre de travail » of the HR cockpit : the SAME inbox as « Demandes & validations » (same endpoint, same
// actions, same rules, reason asked on rejection), grouped by kind with counts, decided in place when the server offers
// the action, otherwise opened in its own screen. Never a recount, never a fake action.
import AppEmptyState from '@/components/app/AppEmptyState.vue'
import RejectReasonDialog from '../requests/_RejectReasonDialog.vue'
import { useAppToast } from '@/composables/useAppToast'
import { REQUEST_ICON, REQUEST_TONE, describeRequest } from '@/modules/company/workforce/requestItems'
import { $api } from '@/utils/api'
import { useCan } from '@/composables/useCan'
import { displayLocale } from '@/utils/datetime'

const props = defineProps({
  items: { type: Array, required: true },
  error: { type: Boolean, default: false },
  loading: { type: Boolean, default: false },
})

const emit = defineEmits(['changed'])

const { t, locale } = useI18n()
const router = useRouter()
const { toast } = useAppToast()

// ADR-912 — the same total as the menu badge and « À décider » (a grouped row counts the decisions it stands for)
const total = computed(() => props.items.reduce((n, i) => n + Math.max(1, Number(i.weight) || 1), 0))
const kind = ref('all')

const kinds = computed(() => {
  const c = {}
  for (const i of props.items) c[i.type] = (c[i.type] || 0) + Math.max(1, Number(i.weight) || 1) // ADR-912 : a grouped row counts its documents

  return Object.entries(c).sort((a, b) => b[1] - a[1])
})

watch(kinds, k => { if (kind.value !== 'all' && !k.some(([x]) => x === kind.value)) kind.value = 'all' })

const shown = computed(() => (kind.value === 'all' ? props.items : props.items.filter(i => i.type === kind.value)).slice(0, 8))
const since = d => (d ? new Date(d).toLocaleDateString(displayLocale(locale.value), { day: 'numeric', month: 'short' }) : '')

const busy = ref(null)
const reasonFor = ref(null)
function act(item, action) {
  if (action.reason_field && !action._reason) { reasonFor.value = { item, action } 

    return }
  run(item, action)
}
async function run(item, action) {
  busy.value = `${item.type}-${item.id}-${action.key}`
  try {
    await $api(action.url, { method: action.method, body: { ...(action.body || {}), ...(item.version !== undefined ? { expected_version: item.version } : {}) } })
    toast(t(`requests.done.${action.key}`), 'success')
  }
  catch (e) {
    const status = e?.statusCode || e?.response?.status

    toast(status === 409 ? t('requests.alreadyHandled') : (e?.data?.message || e?.response?._data?.message || t('common.error')), status === 409 ? 'warning' : 'error')
  }
  finally {
    busy.value = null
    emit('changed')
  }
}
const { canOpen } = useCan()
const canOpenAll = computed(() => canOpen({ name: 'company-workforce-requests' })) // ADR-919 : no link to a refused page
const openAll = () => router.push({ name: 'company-workforce-requests' })
</script>

<template>
  <VCard
    id="cockpit-inbox"
    class="lzr-card"
    data-test="cockpit-inbox"
  >
    <VCardItem>
      <VCardTitle>{{ t('hrCockpitV2.work.title') }}</VCardTitle>
      <VCardSubtitle>{{ t('hrCockpitV2.work.subtitle', { n: total }) }}</VCardSubtitle>
      <template #append>
        <VBtn
          v-if="canOpenAll"
          variant="text"
          size="small"
          append-icon="tabler-arrow-right"
          data-test="cockpit-inbox-all"
          @click="openAll"
        >
          {{ t('hrCockpitV2.work.all') }}
        </VBtn>
      </template>
    </VCardItem>

    <VCardText v-if="error">
      <VAlert
        type="warning"
        variant="tonal"
        density="compact"
      >
        {{ t('hrCockpitV2.work.error') }}
      </VAlert>
    </VCardText>
    <VCardText v-else-if="loading && !items.length">
      <VSkeletonLoader type="list-item-two-line@4" />
    </VCardText>
    <VCardText v-else-if="!items.length">
      <AppEmptyState
        compact
        icon="tabler-circle-check"
        color="success"
        :title="t('hrCockpitV2.work.empty')"
      />
    </VCardText>

    <template v-else>
      <div class="px-5 pb-2">
        <VChipGroup
          v-model="kind"
          mandatory
          selected-class="text-primary"
          column
        >
          <VChip
            value="all"
            size="small"
            label
            variant="tonal"
          >
            {{ t('requests.all') }} · {{ total }}
          </VChip>
          <VChip
            v-for="[k, n] in kinds"
            :key="k"
            :value="k"
            size="small"
            label
            variant="tonal"
            :data-test="`cockpit-kind-${k}`"
          >
            {{ t(`requests.types.${k}`) }} · {{ n }}
          </VChip>
        </VChipGroup>
      </div>
      <VList
        class="py-0"
        lines="two"
      >
        <VListItem
          v-for="i in shown"
          :key="`${i.type}-${i.id}`"
          :data-test="`cockpit-request-${i.type}-${i.id}`"
        >
          <template #prepend>
            <VAvatar
              :color="REQUEST_TONE[i.type]"
              variant="tonal"
              rounded="lg"
              size="36"
            >
              <VIcon
                :icon="REQUEST_ICON[i.type]"
                size="20"
              />
            </VAvatar>
          </template>
          <VListItemTitle class="font-weight-medium">
            {{ i.employee?.name || t(`requests.types.${i.type}`) }}
          </VListItemTitle>
          <VListItemSubtitle>
            {{ describeRequest(i, t, locale) }}<template v-if="i.type !== 'time_correction' && i.since">
              · {{ t('requests.since', { date: since(i.since) }) }}
            </template>
          </VListItemSubtitle>
          <template #append>
            <div class="d-flex gap-1">
              <template v-if="i.actions">
                <VBtn
                  v-for="a in i.actions"
                  :key="a.key"
                  size="small"
                  :color="a.key === 'approve' ? 'success' : 'error'"
                  :variant="a.key === 'approve' ? 'tonal' : 'text'"
                  :icon="a.key === 'approve' ? 'tabler-check' : 'tabler-x'"
                  :loading="busy === `${i.type}-${i.id}-${a.key}`"
                  :aria-label="t(`requests.actions.${a.key}`)"
                  :title="t(`requests.actions.${a.key}`)"
                  :data-test="`cockpit-${a.key}-${i.type}-${i.id}`"
                  @click="act(i, a)"
                />
              </template>
              <VBtn
                v-else-if="i.link"
                size="small"
                variant="tonal"
                @click="router.push(i.link)"
              >
                {{ t('requests.actions.open') }}
              </VBtn>
            </div>
          </template>
        </VListItem>
      </VList>
      <VCardActions v-if="canOpenAll && (kind === 'all' ? items.length : items.filter(i => i.type === kind).length) > shown.length">
        <VBtn
          variant="text"
          size="small"
          @click="openAll"
        >
          {{ t('hrCockpitV2.work.more', { n: (kind === 'all' ? items.length : items.filter(i => i.type === kind).length) - shown.length }) }}
        </VBtn>
      </VCardActions>
    </template>

    <RejectReasonDialog
      :target="reasonFor"
      @cancel="reasonFor = null"
      @confirm="(i, a) => { reasonFor = null; run(i, a) }"
    />
  </VCard>
</template>
