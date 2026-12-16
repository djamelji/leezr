<script setup>
// W-G4A (ADR-644) — tableau Planning visuel (FullCalendar, déjà présent). Vues semaine/jour/liste,
// shifts (horodatés, brouillon vs publié) + absences W-G3 (journée), chevauchements signalés
// (bord rouge). Données scopées + filtrées + bornées CÔTÉ SERVEUR (/shifts/board). Lecture seule.
import FullCalendar from '@fullcalendar/vue3'
import dayGridPlugin from '@fullcalendar/daygrid'
import timeGridPlugin from '@fullcalendar/timegrid'
import listPlugin from '@fullcalendar/list'
import interactionPlugin from '@fullcalendar/interaction'
import frLocale from '@fullcalendar/core/locales/fr' // ADR-824 : « Toute la journée », boutons et liens en français
import { useDisplay, useTheme } from 'vuetify'
import { usePlanningStore } from '@/modules/company/workforce/planning.store'
import { useWorldStore } from '@/core/stores/world'

const props = defineProps({
  filters: { type: Object, default: () => ({}) },
  firstDay: { type: Number, default: null }, // premier jour de semaine (préférence Company)
  editable: { type: Boolean, default: false }, // drag-drop autorisé (brouillons uniquement)
  // M6.D — mode CONTRÔLÉ par le parent (vue + date pilotées par l'ancrage partagé) :
  // quand `view` est fourni, on masque la toolbar interne (navigation unifiée côté parent).
  view: { type: String, default: null },
  anchorDate: { type: [String, Date], default: null },
})
const emit = defineEmits(['select', 'conflicts', 'move', 'range'])

const { locale } = useI18n()
const { smAndDown } = useDisplay()
const store = usePlanningStore()
const world = useWorldStore()
const refCalendar = ref()
const loading = ref(false)

// E3-B (ADR-697) — Planning mobile = AGENDA (liste par jour), pas une grille hebdo compressée.
// Desktop = grille semaine. Bascule la vue au changement de breakpoint (sans recharger).
// M6.D — en mode contrôlé (`view` fourni), c'est le parent qui fixe la vue : on n'auto-bascule plus.
watch(smAndDown, isMobile => {
  if (props.view) return
  refCalendar.value?.getApi()?.changeView(isMobile ? 'listWeek' : 'timeGridWeek')
})

// M6.D — synchronisation vue + date depuis le parent (ancrage partagé).
watch(() => props.view, v => { if (v) refCalendar.value?.getApi()?.changeView(v) })
watch(() => props.anchorDate, d => { if (d) refCalendar.value?.getApi()?.gotoDate(d) })

// ADR-891 — event colours come from the THEME (FullCalendar needs real colours, so they are resolved from the current
// Vuetify theme, light or dark) : draft = secondary, published = primary, completed = success, conflict = error,
// absence pending = warning, absence approved = neutral grey.
const vTheme = useTheme()
const themeColors = computed(() => vTheme.current.value.colors)
const SHIFT_COLOR_C = computed(() => ({ draft: themeColors.value.secondary, published: themeColors.value.primary, completed: themeColors.value.success }))
const ABSENCE_COLOR_C = computed(() => ({ pending: themeColors.value.warning, approved: themeColors.value['grey-600'] || themeColors.value.secondary, consumed: themeColors.value['grey-600'] || themeColors.value.secondary }))

watch(() => props.filters, () => refCalendar.value?.getApi()?.refetchEvents(), { deep: true })

const fetchEvents = (info, successCallback) => {
  loading.value = true
  const from = info.startStr.slice(0, 10)
  const to = info.endStr.slice(0, 10)

  store.fetchBoard({ from, to, ...props.filters }).then(board => {
    emit('conflicts', board.conflicts || [])

    const shiftEvents = (board.shifts || []).map(s => {
      const isDraft = s.status === 'draft'

      return {
        id: s.id,
        title: s.employee_name + (s.location ? ` · ${s.location}` : ''),
        start: s.start,
        end: s.end,
        allDay: false,
        // Édition directe (drag/resize) UNIQUEMENT pour les brouillons — les publiés sont figés.
        editable: props.editable && isDraft,
        startEditable: props.editable && isDraft,
        durationEditable: props.editable && isDraft,
        backgroundColor: SHIFT_COLOR_C.value[s.status] || SHIFT_COLOR_C.value.published,
        borderColor: s.has_conflict ? themeColors.value.error : (SHIFT_COLOR_C.value[s.status] || SHIFT_COLOR_C.value.published),
        classNames: isDraft ? ['shift-draft'] : [],
        extendedProps: { ...s, kind: 'shift' },
      }
    })

    const absenceEvents = (board.absences || []).map(a => ({
      id: a.id,
      title: `🌴 ${a.employee_name} · ${a.leave_type}`,
      start: a.start,
      end: a.end,
      allDay: true,
      backgroundColor: ABSENCE_COLOR_C.value[a.status] || ABSENCE_COLOR_C.value.approved,
      borderColor: ABSENCE_COLOR_C.value[a.status] || ABSENCE_COLOR_C.value.approved,
      extendedProps: { ...a, kind: 'absence' },
    }))

    successCallback([...absenceEvents, ...shiftEvents])
  }).catch(() => successCallback([])).finally(() => { loading.value = false })
}

// Drag/resize d'un brouillon → on délègue au parent (confirmation + PUT verrou optimiste + revert).
const onEventChange = info => {
  if (info.event.extendedProps.kind !== 'shift' || info.event.extendedProps.status !== 'draft') {
    info.revert()

    return
  }
  emit('move', {
    shift: info.event.extendedProps,
    start: info.event.start?.toISOString(),
    end: info.event.end?.toISOString(),
    revert: info.revert,
  })
}

const calendarOptions = computed(() => ({
  plugins: [dayGridPlugin, timeGridPlugin, listPlugin, interactionPlugin],
  initialView: props.view || (smAndDown.value ? 'listWeek' : 'timeGridWeek'),
  ...(props.anchorDate ? { initialDate: props.anchorDate } : {}),
  locales: [frLocale],
  allDayText: locale.value?.startsWith('fr') ? 'Journée' : 'All day', // la colonne horaire est étroite
  locale: locale.value?.startsWith('fr') ? 'fr' : 'en',
  timeZone: world.timezone || 'local',
  // Premier jour de semaine : préférence Company (W-G4B) si fournie, sinon déduit de la locale par
  // FullCalendar (fr→lundi, en-US→dimanche). Jamais présumé lundi en dur.
  ...(props.firstDay !== null ? { firstDay: props.firstDay } : {}),
  // ADR-824 : en vue horaire, hauteur bornée → la journée s'ouvre à 6 h (scrollTime) au lieu d'afficher 24 h d'un bloc ;
  // les heures de nuit restent accessibles par défilement (shifts traversant minuit).
  height: (props.view || '').startsWith('timeGrid') ? 680 : 'auto',
  nowIndicator: true,
  editable: props.editable,
  eventDurationEditable: props.editable,
  // M6.D — mode contrôlé : toolbar interne masquée (navigation unifiée côté parent).
  headerToolbar: props.view
    ? false
    : (smAndDown.value
      ? { start: 'prev,next', center: 'title', end: 'listWeek,timeGridDay' }
      : { start: 'prev,next today', center: 'title', end: 'timeGridWeek,timeGridDay,listWeek' }),
  ...(locale.value?.startsWith('fr') ? { buttonText: { today: "Aujourd'hui", week: 'Semaine', day: 'Jour', list: 'Agenda' } } : {}),
  events: fetchEvents,
  eventClick({ event }) { emit('select', event.extendedProps) },
  // ADR-779 (UX4) — choisir une plage horaire ouvre la création préremplie (date + heures).
  // Rien n'est créé ici : le parent ouvre le formulaire, la création reste confirmée.
  selectable: props.editable,
  selectMirror: true,
  select(info) {
    const a = /^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})/.exec(info.startStr || '')
    const b = /T(\d{2}:\d{2})/.exec(info.endStr || '')
    refCalendar.value?.getApi()?.unselect()
    if (a) emit('range', { date: a[1], start: a[2], end: b ? b[1] : null })
  },
  eventDrop: onEventChange,
  eventResize: onEventChange,
  // E3-B : ne pas masquer les heures de nuit (shifts traversant minuit visibles sur la journée).
  slotMinTime: '00:00:00',
  slotMaxTime: '24:00:00',
  scrollTime: '06:00:00',
  expandRows: true,
}))

const refetch = () => refCalendar.value?.getApi()?.refetchEvents()
defineExpose({ refetch })
</script>

<template>
  <div
    class="planning-calendar"
    :class="{ 'planning-calendar--selectable': props.editable }"
  >
    <VProgressLinear
      v-if="loading"
      indeterminate
      color="primary"
    />
    <FullCalendar
      ref="refCalendar"
      :options="calendarOptions"
    />
  </div>
</template>

<style lang="scss">
// ADR-824 : styles Vuexy du calendrier (preset apps/calendar) — jour courant, boutons, grille au thème
@use "@core-scss/template/libs/full-calendar";

.planning-calendar {
  .fc {
    .fc-toolbar-title { font-size: 1.05rem; }
    .fc-event { cursor: pointer; font-size: 0.8rem; }
    .fc-timegrid-event .fc-event-main { padding: 2px 4px; }
    .fc-timegrid-axis-cushion { white-space: nowrap; font-size: var(--lz-type-caption-size); } // R2.1 caption step
    // Brouillon : rayé pour le distinguer du publié.
    .shift-draft { background-image: repeating-linear-gradient(45deg, transparent, transparent 4px, rgba(255,255,255,.25) 4px, rgba(255,255,255,.25) 8px); opacity: .85; }
  }
}

// ADR-905.2 — choosing a time range (ADR-779) must stay possible on a day where shifts already exist : by default a
// shift fills its WHOLE column (the preset removes FullCalendar's margin : measured 0 px), so a drag starting on the busy hours hit the shift
// instead of selecting a range. A planner keeps a FREE BAND on the right of each column, always selectable.
// (more specific than the Vuexy calendar preset, which sets `.fc-direction-ltr .fc-timegrid-col-events { margin: 0 }`
// — the preset itself is not modified)
.planning-calendar.planning-calendar--selectable .fc.fc-direction-ltr .fc-timegrid-col-events,
.planning-calendar.planning-calendar--selectable .fc.fc-direction-rtl .fc-timegrid-col-events {
  margin-block: 0;
  margin-inline: 2px 28px;
}
</style>
