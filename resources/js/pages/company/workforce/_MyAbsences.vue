<script setup>
// Finalisation 2 (ADR-908) — Mon activité › « Mes absences » : my absences with their three dimensions, those waiting
// for a document (and until when), the file of each one (send, replace, complement, extend, decisions, history).
// MF-2 (M-E J-03) — three things the person does NOT confuse : the documents expected from me (an action, first), my
// LEAVE requests (a balance, a decision) and my other ABSENCES (sickness, events… : a decision and a document).
import AbsenceFileDrawer from '@/components/workforce/AbsenceFileDrawer.vue'
import { $api } from '@/utils/api'
import { formatDate } from '@/utils/datetime'

const { t, te, locale } = useI18n()
const route = useRoute()
const data = ref(null)
const load = async () => { data.value = await $api('/workforce/me/absences').catch(() => null) }
onMounted(load)
defineExpose({ load })
const fileOpen = ref(false)
const fileId = ref(null)
const openFile = id => { fileId.value = id; fileOpen.value = true }
const jTone = s => ({ accepted: 'success', submitted: 'info', in_review: 'info', expected: 'warning', late: 'error', refused: 'error' })[s] || 'secondary'
const sTone = s => ({ approved: 'success', consumed: 'success', pending: 'warning', rejected: 'error' })[s] || 'secondary'
const statusLabel = s => (te(`workforce.statuses.leave.${s}`) ? t(`workforce.statuses.leave.${s}`) : s)
const dt = v => (v ? new Date(v).toLocaleString(locale.value, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '')

const rows = computed(() => data.value?.absences || [])
const toJustify = computed(() => rows.value.filter(a => ['expected', 'late', 'refused'].includes(a.justification)))
const leaves = computed(() => rows.value.filter(a => a.category === 'paid_leave').slice(0, 12))
const others = computed(() => rows.value.filter(a => a.category !== 'paid_leave').slice(0, 12))
const groups = computed(() => [{ key: 'leaves', items: leaves.value }, { key: 'others', items: others.value }].filter(g => g.items.length))
const showJust = a => a.justification && !['none', 'not_required'].includes(a.justification)

watch(data, d => { if (route.query.section === 'absences' && d?.absences?.length) document.querySelector('[data-test="my-absences"]')?.scrollIntoView() })
</script>

<template>
  <div
    v-if="rows.length"
    class="d-flex flex-column gap-4 mt-4"
    data-test="my-absences"
  >
    <!-- 1. What is expected from me : a document to send, before a date -->
    <VCard
      v-if="toJustify.length"
      variant="outlined"
      data-test="my-absences-to-justify"
    >
      <VCardItem>
        <VCardTitle>{{ t('myAbsences.toJustifyTitle') }}</VCardTitle>
        <VCardSubtitle class="text-wrap">
          {{ t('myAbsences.toJustifyHint') }}
        </VCardSubtitle>
      </VCardItem>
      <VCardText>
        <div
          v-for="a in toJustify"
          :key="`j-${a.id}`"
          class="d-flex flex-wrap align-center gap-2 py-1"
          :data-test="`my-absence-justify-${a.id}`"
        >
          <span class="text-body-2 font-weight-medium">{{ formatDate(a.date_from) }}<template v-if="a.date_to !== a.date_from">
            → {{ formatDate(a.date_to) }}
          </template></span>
          <span class="text-body-2">{{ a.type }}</span>
          <AppStatusChip
            :tone="jTone(a.justification)"
            :label="t(`absenceFile.just.${a.justification}`)"
          />
          <span
            v-if="a.due"
            class="text-caption text-warning"
          >{{ t('myAbsences.before', { date: dt(a.due) }) }}</span>
          <VSpacer />
          <VBtn
            size="small"
            color="warning"
            variant="tonal"
            prepend-icon="tabler-upload"
            :data-test="`my-absence-send-${a.id}`"
            @click="openFile(a.id)"
          >
            {{ t('myAbsences.send') }}
          </VBtn>
        </div>
      </VCardText>
    </VCard>

    <!-- 2. My leave requests (a balance) · 3. my other absences (sickness, events…) -->
    <VCard
      v-for="group in groups"
      :key="group.key"
      variant="outlined"
      :data-test="`my-absences-${group.key}`"
    >
      <VCardItem>
        <VCardTitle>{{ t(`myAbsences.${group.key}Title`) }}</VCardTitle>
        <VCardSubtitle class="text-wrap">
          {{ t(`myAbsences.${group.key}Hint`) }}
        </VCardSubtitle>
      </VCardItem>
      <VCardText>
        <div
          v-for="a in group.items"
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
            :tone="sTone(a.status)"
            :label="statusLabel(a.status)"
            :data-test="`my-absence-status-${a.id}`"
          />
          <AppStatusChip
            v-if="showJust(a)"
            :tone="jTone(a.justification)"
            :label="t('myAbsences.justification', { state: t(`absenceFile.just.${a.justification}`) })"
          />
          <VSpacer />
          <VBtn
            size="x-small"
            variant="text"
            :data-test="`my-absence-open-${a.id}`"
            @click="openFile(a.id)"
          >
            {{ t('myAbsences.open') }}
          </VBtn>
        </div>
      </VCardText>
    </VCard>

    <AbsenceFileDrawer
      v-model="fileOpen"
      :leave-id="fileId"
      @changed="load"
    />
  </div>
</template>
