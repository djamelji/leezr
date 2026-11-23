<script setup>
// ADR-892 — « Planning du jour » of the HR cockpit : ONE line per person (shift, presence, lateness, absence, anomaly
// merged), a time axis 5 h → 23 h with the « now » line, the state said in words, and the useful next step per line.
// Presentation only : rows come from useHrCockpit.
import AppEmptyState from '@/components/app/AppEmptyState.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { displayLocale } from '@/utils/datetime'
import { useDisplay } from 'vuetify'

const props = defineProps({
  rows: { type: Array, required: true },
  now: { type: Number, required: true },
  loading: { type: Boolean, default: false },
  filtered: { type: Boolean, default: false },
})
const emit = defineEmits(['clear-filter'])

const { t, locale } = useI18n()
const router = useRouter()
const { smAndDown } = useDisplay()

const H0 = 5
const H1 = 23
const hours = Array.from({ length: (H1 - H0) / 3 + 1 }, (_, i) => H0 + i * 3)
const pct = d => { const x = new Date(d); return Math.min(100, Math.max(0, ((x.getHours() + x.getMinutes() / 60) - H0) / (H1 - H0) * 100)) }
const nowPct = computed(() => pct(props.now))
const hm = d => (d ? new Date(d).toLocaleTimeString(displayLocale(locale.value), { hour: '2-digit', minute: '2-digit' }) : '')
const dayShort = d => (d ? new Date(d).toLocaleDateString(displayLocale(locale.value), { day: 'numeric', month: 'short' }) : '')
const initials = n => (n || '?').split(' ').map(x => x[0]).slice(0, 2).join('').toUpperCase()

// state → theme tone (one vocabulary everywhere : chip, avatar, bar)
const TONE = { late: 'warning', anomaly: 'error', present: 'success', break: 'info', upcoming: 'primary', unplanned: 'success', done: 'secondary', absent: 'secondary' }
const tone = s => TONE[s] || 'secondary'

const detail = r => {
  if (r.state === 'absent') return t('hrCockpitV2.detail.absent', { type: r.absent.type || '', until: dayShort(r.absent.until) })
  if (r.state === 'late') return t('hrCockpitV2.detail.late', { min: r.late.minutes, start: hm(r.late.start) })
  if (r.state === 'anomaly') return t(`hrCockpitV2.detail.anomaly.${r.anomaly.kind}`, { since: `${dayShort(r.anomaly.since)} ${hm(r.anomaly.since)}` })
    + (r.anomalies.length > 1 ? ` · ${t('hrCockpitV2.detail.moreAnomalies', { n: r.anomalies.length - 1 })}` : '')
  if (r.state === 'present' || r.state === 'unplanned') return t('hrCockpitV2.detail.present', { since: hm(r.present.since) })
  if (r.state === 'break') return t('hrCockpitV2.detail.break', { since: hm(r.present.since) })
  if (r.planned) return r.shifts.map(s => `${hm(s.start)}–${hm(s.end)}`).join(' · ')

  return ''
}

const LIMIT = 12
const expanded = ref(false)
const shown = computed(() => (expanded.value ? props.rows : props.rows.slice(0, LIMIT)))

const openPerson = r => router.push({ name: 'company-people-person-ref', params: { personRef: `employee-${r.employee_id}`, tab: 'time' } })
const openPlanning = () => router.push({ name: 'company-workforce-planning' })
const openCorrection = r => router.push({ name: 'company-workforce-time', query: { date: (r.anomaly?.since || '').slice(0, 10) } })
</script>

<template>
  <VCard
    class="lzr-card"
    data-test="cockpit-today"
  >
    <VCardItem>
      <VCardTitle>{{ t('hrCockpitV2.today.title') }}</VCardTitle>
      <VCardSubtitle>{{ t('hrCockpitV2.today.subtitle', { n: rows.length }) }}</VCardSubtitle>
      <template #append>
        <VBtn
          variant="text"
          size="small"
          append-icon="tabler-arrow-right"
          @click="openPlanning"
        >
          {{ t('hrCockpitV2.today.planning') }}
        </VBtn>
      </template>
    </VCardItem>

    <VCardText v-if="loading && !rows.length">
      <VSkeletonLoader type="list-item-avatar-two-line@5" />
    </VCardText>

    <VCardText v-else-if="!rows.length">
      <AppEmptyState
        compact
        icon="tabler-calendar-off"
        :title="filtered ? t('hrCockpitV2.today.emptyFiltered') : t('hrCockpitV2.today.empty')"
        :text="filtered ? '' : t('hrCockpitV2.today.emptyHint')"
      />
      <div
        v-if="filtered"
        class="text-center"
      >
        <VBtn
          variant="text"
          size="small"
          @click="emit('clear-filter')"
        >
          {{ t('hrCockpitV2.today.clearFilter') }}
        </VBtn>
      </div>
    </VCardText>

    <template v-else>
      <!-- time axis (desktop) -->
      <div
        v-if="!smAndDown"
        class="day-axis-row"
        aria-hidden="true"
      >
        <span />
        <div class="day-axis">
          <span
            v-for="h in hours"
            :key="h"
            :style="{ insetInlineStart: `${(h - H0) / (H1 - H0) * 100}%` }"
          >{{ h }} h</span>
        </div>
      </div>
      <VList
        class="py-0"
        lines="two"
      >
        <VListItem
          v-for="r in shown"
          :key="r.employee_id"
          class="day-row"
          :data-test="`cockpit-row-${r.employee_id}`"
          @click="openPerson(r)"
        >
          <template #prepend>
            <VAvatar
              :color="tone(r.state)"
              variant="tonal"
              size="36"
            >
              <span class="text-caption font-weight-bold">{{ initials(r.name) }}</span>
            </VAvatar>
          </template>

          <div class="day-row__body">
            <div class="day-row__who">
              <div class="d-flex align-center flex-wrap gap-2">
                <span class="font-weight-medium text-high-emphasis">{{ r.name }}</span>
                <AppStatusChip
                  :tone="tone(r.state)"
                  :label="t(`hrCockpitV2.state.${r.state}`)"
                />
              </div>
              <div class="text-caption text-medium-emphasis text-truncate">
                {{ detail(r) }}
              </div>
            </div>
            <!-- desktop : shifts on the day axis, the « now » line -->
            <div
              v-if="!smAndDown"
              class="day-track"
            >
              <span
                class="day-track__now"
                :style="{ insetInlineStart: `${nowPct}%` }"
              />
              <span
                v-for="s in r.shifts"
                :key="s.shift_id"
                class="day-track__bar"
                :class="`bg-${tone(r.state)}`"
                :style="{ insetInlineStart: `${pct(s.start)}%`, inlineSize: `${Math.max(2, pct(s.end) - pct(s.start))}%` }"
                :title="`${hm(s.start)}–${hm(s.end)}`"
              />
              <span
                v-if="r.present && !r.planned"
                class="day-track__dot bg-success"
                :style="{ insetInlineStart: `${pct(r.present.since)}%` }"
                :title="hm(r.present.since)"
              />
            </div>
          </div>

          <template #append>
            <VMenu location="bottom end">
              <template #activator="{ props: mp }">
                <IconBtn
                  v-bind="mp"
                  size="small"
                  :aria-label="t('hrCockpitV2.today.actions', { name: r.name })"
                  @click.stop
                >
                  <VIcon icon="tabler-dots-vertical" />
                </IconBtn>
              </template>
              <VList density="compact">
                <VListItem
                  prepend-icon="tabler-user"
                  :title="t('hrCockpitV2.today.openFile')"
                  @click="openPerson(r)"
                />
                <VListItem
                  prepend-icon="tabler-calendar"
                  :title="t('hrCockpitV2.today.openPlanning')"
                  @click="openPlanning"
                />
                <VListItem
                  v-if="r.anomaly"
                  prepend-icon="tabler-clock-edit"
                  :title="t('hrCockpitV2.today.correct')"
                  @click="openCorrection(r)"
                />
              </VList>
            </VMenu>
          </template>
        </VListItem>
      </VList>
      <VCardActions v-if="rows.length > LIMIT">
        <VBtn
          variant="text"
          size="small"
          @click="expanded = !expanded"
        >
          {{ expanded ? t('hrCockpitV2.today.less') : t('hrCockpitV2.today.more', { n: rows.length }) }}
        </VBtn>
      </VCardActions>
    </template>
  </VCard>
</template>

<style scoped>
.day-axis-row { display: grid; grid-template-columns: minmax(0, 42%) minmax(0, 1fr); gap: 16px; padding-inline: calc(16px + 52px) calc(16px + 44px); }
.day-axis { position: relative; block-size: 18px; font-size: 0.6875rem; color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)); }
.day-axis span { position: absolute; transform: translateX(-50%); white-space: nowrap; }
.day-axis span:first-child { transform: none; }
.day-axis span:last-child { transform: translateX(-100%); }
.day-row__body { display: grid; grid-template-columns: minmax(0, 42%) minmax(0, 1fr); align-items: center; gap: 16px; }
.day-row__who { min-inline-size: 0; }
.day-track { position: relative; block-size: 22px; border-radius: 6px; background: repeating-linear-gradient(90deg, rgba(var(--v-theme-on-surface), var(--v-hover-opacity)) 0 1px, transparent 1px calc(100% / 6)); }
.day-track__bar { position: absolute; inset-block: 4px; border-radius: 4px; }
.day-track__dot { position: absolute; inset-block-start: 7px; inline-size: 8px; block-size: 8px; border-radius: 50%; transform: translateX(-50%); }
.day-track__now { position: absolute; inset-block: -3px; inline-size: 2px; background: rgb(var(--v-theme-error)); z-index: 1; }
@media (max-width: 959px) {
  .day-row__body { grid-template-columns: minmax(0, 1fr); }
}
</style>
