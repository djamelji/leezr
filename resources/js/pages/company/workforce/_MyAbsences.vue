<script setup>
// Finalisation 2 (ADR-908) — Mon activité › « Mes absences » : my absences with their three dimensions, those waiting
// for a document (and until when), the file of each one (send, replace, complement, extend, decisions, history).
import AbsenceFileDrawer from '@/components/workforce/AbsenceFileDrawer.vue'
import { $api } from '@/utils/api'
import { formatDate } from '@/utils/datetime'

const { t, locale } = useI18n()
const route = useRoute()
const data = ref(null)
const load = async () => { data.value = await $api('/workforce/me/absences').catch(() => null) }
onMounted(load)
const fileOpen = ref(false)
const fileId = ref(null)
const openFile = id => { fileId.value = id; fileOpen.value = true }
const jTone = s => ({ accepted: 'success', submitted: 'info', expected: 'warning', late: 'error', refused: 'error' })[s] || 'secondary'
const dt = v => (v ? new Date(v).toLocaleString(locale.value, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '')
watch(data, d => { if (route.query.section === 'absences' && d?.absences?.length) document.querySelector('[data-test="my-absences"]')?.scrollIntoView() })
</script>

<template>
  <VCard
    v-if="data?.absences?.length"
    class="mt-4"
    data-test="my-absences"
  >
    <VCardItem>
      <VCardTitle>{{ t('myAbsences.title') }}</VCardTitle>
      <VCardSubtitle v-if="data.expected">
        <span class="text-warning">{{ t('myAbsences.expected', { n: data.expected }) }}</span>
      </VCardSubtitle>
    </VCardItem>
    <VCardText>
      <div
        v-for="a in data.absences.slice(0, 12)"
        :key="a.id"
        class="d-flex flex-wrap align-center gap-2 py-1"
        :data-test="`my-absence-${a.id}`"
      >
        <span class="text-body-2 font-weight-medium">{{ formatDate(a.date_from) }}<template v-if="a.date_to !== a.date_from">
          → {{ formatDate(a.date_to) }}
        </template></span>
        <span class="text-body-2">{{ a.type }}<template v-if="a.start_time">
          · {{ a.start_time }}–{{ a.end_time }}
        </template></span>
        <AppStatusChip
          :tone="jTone(a.justification)"
          :label="t(`absenceFile.just.${a.justification || 'none'}`)"
        />
        <span
          v-if="a.due && ['expected', 'late', 'refused'].includes(a.justification)"
          class="text-caption text-warning"
        >{{ t('myAbsences.before', { date: dt(a.due) }) }}</span>
        <VSpacer />
        <VBtn
          size="x-small"
          variant="tonal"
          :data-test="`my-absence-open-${a.id}`"
          @click="openFile(a.id)"
        >
          {{ t('myAbsences.open') }}
        </VBtn>
      </div>
    </VCardText>
    <AbsenceFileDrawer
      v-model="fileOpen"
      :leave-id="fileId"
      @changed="load"
    />
  </VCard>
</template>
