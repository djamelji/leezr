<script setup>
// ADR-869 (Workforce 6.0 phase 3) — the employee gives away or exchanges an upcoming published shift with an ELIGIBLE
// colleague, answers colleagues' requests, follows the manager's decision. Real API, live updates (shift_swap.*).
import AppDrawer from '@/components/app/AppDrawer.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { live } from '@/core/live/liveClient'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { displayLocale } from '@/utils/datetime'

const props = defineProps({
  shifts: { type: Array, default: () => [] }, // my upcoming published shifts (from /workforce/me/shifts)
})

const emit = defineEmits(['changed'])
const { t, locale } = useI18n()
const { toast } = useAppToast()

const swaps = ref([])
const loading = ref(true)
const busy = ref(null)

const fmtDay = d => new Date(d).toLocaleDateString(displayLocale(locale.value), { weekday: 'short', day: 'numeric', month: 'short' })

const tone = s => ({ proposed: 'warning', accepted: 'info', applied: 'success', declined: 'secondary', rejected: 'error', cancelled: 'secondary', needs_review: 'warning' })[s] || 'secondary'

async function load() {
  try { swaps.value = (await $api('/workforce/me/shift-swaps')).swaps || [] }
  catch { swaps.value = [] }
  finally { loading.value = false }
}

onMounted(load)

const off = live.on('shift_swap', () => { load(); emit('changed') })
onBeforeUnmount(off)

const incoming = computed(() => swaps.value.filter(s => s.role === 'target' && s.status === 'proposed'))
const others = computed(() => swaps.value.filter(s => !(s.role === 'target' && s.status === 'proposed')))
const openFor = shiftId => swaps.value.some(s => ['proposed', 'accepted'].includes(s.status) && s.shift?.id === shiftId)

// ── propose ──
const drawer = ref(false)
const current = ref(null)
const kind = ref('give')
const candidates = ref([])
const targets = ref([])
const choice = ref(null)
const message = ref('')
const formError = ref('')

async function openPropose(shift) {
  current.value = shift
  kind.value = 'give'
  choice.value = null
  message.value = ''
  formError.value = ''
  drawer.value = true
  const [c, tg] = await Promise.all([
    $api(`/workforce/me/shifts/${shift.id}/swap-candidates`).catch(() => ({ candidates: [] })),
    $api(`/workforce/me/shifts/${shift.id}/swap-targets`).catch(() => ({ targets: [] })),
  ])
  candidates.value = c.candidates || []
  targets.value = tg.targets || []
}

const options = computed(() => kind.value === 'give'
  ? candidates.value.map(c => ({ value: `e:${c.id}`, title: c.name }))
  : targets.value.map(x => ({ value: `s:${x.shift_id}:${x.employee_id}`, title: `${x.name} · ${fmtDay(x.date)} ${x.start}–${x.end}` })))

async function propose() {
  formError.value = ''
  const [k, a, b] = choice.value.split(':')
  const body = k === 'e'
    ? { shift_id: current.value.id, type: 'give', target_employee_id: Number(a), message: message.value || null }
    : { shift_id: current.value.id, type: 'swap', target_shift_id: Number(a), target_employee_id: Number(b), message: message.value || null }
  busy.value = 'propose'
  try {
    await $api('/workforce/me/shift-swaps', { method: 'POST', body })
    drawer.value = false
    toast(t('swaps.sent'), 'success')
    await load()
  }
  catch (e) { formError.value = e?.data?.message || e?.response?._data?.message || t('common.error') }
  finally { busy.value = null }
}

async function act(s, action, body) {
  busy.value = `${action}-${s.id}`
  try {
    await $api(`/workforce/me/shift-swaps/${s.id}/${action}`, { method: 'POST', body: { ...body, expected_version: s.version } })
    await load()
    emit('changed')
  }
  catch (e) {
    toast((e?.statusCode || e?.response?.status) === 409 ? t('swaps.changed') : (e?.data?.message || e?.response?._data?.message || t('common.error')), 'warning')
    await load()
  }
  finally { busy.value = null }
}

defineExpose({ openPropose, openFor })
</script>

<template>
  <div data-test="my-swaps">
    <!-- Requests I must answer -->
    <VAlert
      v-for="s in incoming"
      :key="s.id"
      type="info"
      variant="tonal"
      class="mb-3"
      :data-test="`swap-incoming-${s.id}`"
    >
      <div class="text-body-2">
        <strong>{{ s.requester.name }}</strong>
        {{ s.type === 'give' ? t('swaps.asksGive', { day: fmtDay(s.shift.date), from: s.shift.start, to: s.shift.end }) : t('swaps.asksSwap', { day: fmtDay(s.shift.date), from: s.shift.start, to: s.shift.end, other: `${fmtDay(s.target_shift.date)} ${s.target_shift.start}–${s.target_shift.end}` }) }}
        <span
          v-if="s.message"
          class="text-medium-emphasis"
        > · « {{ s.message }} »</span>
      </div>
      <div class="d-flex gap-2 mt-2">
        <VBtn
          size="small"
          color="success"
          :loading="busy === `respond-${s.id}`"
          :data-test="`swap-accept-${s.id}`"
          @click="act(s, 'respond', { accept: true })"
        >
          {{ t('swaps.accept') }}
        </VBtn>
        <VBtn
          size="small"
          variant="text"
          @click="act(s, 'respond', { accept: false })"
        >
          {{ t('swaps.decline') }}
        </VBtn>
      </div>
    </VAlert>

    <!-- My other requests -->
    <div
      v-for="s in others"
      :key="s.id"
      class="d-flex align-center gap-2 py-2"
      :data-test="`swap-${s.id}`"
    >
      <VIcon
        :icon="s.type === 'give' ? 'tabler-arrow-forward-up' : 'tabler-arrows-exchange'"
        size="18"
      />
      <span class="text-body-2 flex-grow-1">
        {{ s.role === 'requester' ? t('swaps.mineTo', { name: s.target.name }) : t('swaps.mineFrom', { name: s.requester.name }) }}
        · {{ fmtDay(s.shift.date) }} {{ s.shift.start }}–{{ s.shift.end }}
      </span>
      <AppStatusChip
        :tone="tone(s.status)"
        :label="t(`swaps.status.${s.status}`)"
      />
      <VBtn
        v-if="s.role === 'requester' && ['proposed', 'accepted'].includes(s.status)"
        size="x-small"
        variant="text"
        @click="act(s, 'cancel', {})"
      >
        {{ t('common.cancel') }}
      </VBtn>
    </div>

    <AppDrawer
      v-model="drawer"
      :title="t('swaps.title')"
      :subtitle="current ? fmtDay(current.date) : ''"
    >
      <div class="d-flex flex-column gap-4">
        <VBtnToggle
          v-model="kind"
          mandatory
          divided
          variant="outlined"
          density="comfortable"
          @update:model-value="choice = null"
        >
          <VBtn value="give">
            {{ t('swaps.give') }}
          </VBtn>
          <VBtn value="swap">
            {{ t('swaps.swap') }}
          </VBtn>
        </VBtnToggle>
        <p class="text-body-2 text-medium-emphasis mb-0">
          {{ kind === 'give' ? t('swaps.giveHint') : t('swaps.swapHint') }}
        </p>
        <AppSelect
          v-model="choice"
          :items="options"
          :label="kind === 'give' ? t('swaps.colleague') : t('swaps.theirShift')"
          :no-data-text="t('swaps.noneEligible')"
          data-test="swap-choice"
        />
        <AppTextField
          v-model="message"
          :label="t('swaps.message')"
          maxlength="300"
        />
        <VAlert
          v-if="formError"
          type="error"
          variant="tonal"
          density="compact"
        >
          {{ formError }}
        </VAlert>
        <VBtn
          color="primary"
          size="large"
          :disabled="!choice"
          :loading="busy === 'propose'"
          data-test="swap-send"
          @click="propose"
        >
          {{ t('swaps.send') }}
        </VBtn>
      </div>
    </AppDrawer>
  </div>
</template>
