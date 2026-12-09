<script setup>
// ADR-962.8 (H3) — THE clock actions, one implementation for the person's home and « Mon espace › Aujourd'hui »
// (they had drifted : the home let a break end before its legal minimum, ignored an open entry and the right to clock,
// and named the same actions differently). Rules : ADR-779 (clock first), ADR-896 (several periods a day).
import { useWorkforceClockStore } from '@/core/stores/workforce-clock'
import { useAppToast } from '@/composables/useAppToast'

const props = defineProps({
  // keeps each place's test ids (me-clock-in, home-clock-restart…)
  testPrefix: { type: String, default: 'me' },
})

const { t } = useI18n()
const { toast } = useAppToast()
const clock = useWorkforceClockStore()
const busy = ref(false)

async function act(fn) {
  if (busy.value) return
  busy.value = true
  try {
    await fn()
    toast(t('workforceMe.clockActionSuccess'), 'success')
  }
  catch (error) {
    toast((error?.data?.message || error?.response?._data?.message) || t('common.error'), 'error')
  }
  finally {
    busy.value = false
  }
}

const id = s => `${props.testPrefix}-${s}`
</script>

<template>
  <VBtn
    v-if="clock.employee && clock.canClock && ['not_started', 'idle'].includes(clock.clockStatus) && !clock.openEntry"
    color="success"
    prepend-icon="tabler-player-play"
    :loading="busy"
    :data-test="id('clock-in')"
    @click="act(clock.clockIn)"
  >
    {{ t('workforceClock.clockIn') }}
  </VBtn>
  <template v-else-if="clock.isWorking">
    <VBtn
      color="warning"
      variant="tonal"
      prepend-icon="tabler-coffee"
      :loading="busy"
      :data-test="id('start-break')"
      @click="act(clock.startBreak)"
    >
      {{ t('workforceClock.startBreak') }}
    </VBtn>
    <VBtn
      color="error"
      variant="tonal"
      prepend-icon="tabler-player-stop"
      :loading="busy"
      :data-test="id('clock-out')"
      @click="act(clock.clockOut)"
    >
      {{ t('workforceClock.clockOut') }}
    </VBtn>
  </template>
  <VBtn
    v-else-if="clock.isOnBreak"
    color="success"
    prepend-icon="tabler-player-play"
    :loading="busy"
    :disabled="clock.breakBelowMinimum && !clock.canResumeNow"
    :data-test="id('end-break')"
    @click="act(clock.endBreak)"
  >
    {{ t('workforceClock.endBreak') }}
  </VBtn>
  <VBtn
    v-else-if="clock.employee && clock.isCompleted && clock.canStartPeriod"
    color="success"
    variant="tonal"
    prepend-icon="tabler-player-play"
    :loading="busy"
    :data-test="id('clock-restart')"
    @click="act(clock.clockIn)"
  >
    {{ t('workforceClock.restartPeriod') }}
  </VBtn>
</template>
