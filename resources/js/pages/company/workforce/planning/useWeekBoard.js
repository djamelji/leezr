// ADR-893 (Lot 3) — derived data of the week board (pure, read-only) : days with their totals and coverage, the state of
// each person over the week, and the figures of the week. Everything comes from the planning context (same store, same
// rows, same absences as every other view) — no request, no business rule re-implemented here.
import { computed } from 'vue'
import { shiftMins } from '@/modules/company/workforce/planningVisuals'
import { localIsoDate } from '@/utils/datetime'

const activeShifts = list => (list || []).filter(s => s && s.status !== 'cancelled')

export function useWeekBoard(ctx) {
  const { weekDates, searchedGridRows, filteredGridRows, absencesByEmployeeDay, isConfirmedAbsence, coverageLines, rowHasActiveContract, rowLoad } = ctx

  // « today » is the LOCAL day of the browser (the former UTC `toISOString()` flipped the day after 23:00 / before 01:00)
  const today = computed(() => localIsoDate())

  const days = computed(() => weekDates.value.map((date, idx) => {
    const d = new Date(`${date}T00:00:00`)
    let mins = 0
    let people = 0
    ;(searchedGridRows.value || []).forEach(r => {
      const list = activeShifts(r.shifts?.[idx])
      if (list.length) people++
      list.forEach(s => { mins += shiftMins(s) })
    })
    let need = 0
    let assigned = 0
    let gaps = 0
    let published = 0 // C2.2.1 — coverage already published (drafts out) ; « assigned » is the forecast with drafts
    let observed = null // ADR-904 — really there (today / past days ; null for future days)
    ;(coverageLines.value || []).forEach(l => {
      const c = l.byDate?.[date]
      if (!c) return
      need += Number(c.headcount || 0)
      assigned += Math.min(Number(c.assigned || 0), Number(c.headcount || 0))
      published += Math.min(Number(c.published_assigned ?? c.assigned ?? 0), Number(c.headcount || 0))
      if (c.observed_assigned !== null && c.observed_assigned !== undefined) observed = (observed || 0) + Math.min(Number(c.observed_assigned), Number(c.headcount || 0))
      if (Number(c.gap || 0) > 0) gaps += Number(c.gap)
    })

    return {
      date, idx, mins, people,
      dayNum: d.getDate(),
      today: date === today.value,
      weekend: [0, 6].includes(d.getDay()),
      coverage: need ? { need, assigned, published, gaps, observed, pct: Math.round(assigned / need * 100), tone: (gaps || (observed !== null && observed < assigned)) ? 'error' : 'success' } : null,
    }
  }))

  // State of one person over the week : what the grid says in words (no contract, absent, conflicts…)
  const rowInfo = row => {
    const absDays = absencesByEmployeeDay.value?.[row.employee_id] || {}
    let shifts = 0
    let absent = 0
    let conflicts = 0
    for (let i = 0; i < 7; i++) {
      const list = activeShifts(row.shifts?.[i])
      const abs = (absDays[i] || []).filter(isConfirmedAbsence)

      shifts += list.length
      if (abs.length) absent++
      if (abs.length && list.length) conflicts++
    }

    return { shifts, absent, conflicts, noContract: !rowHasActiveContract(row), load: rowLoad(row) }
  }

  // Figures of the week, over the people of the perimeter matching the filters (not only the scheduled ones)
  const stats = computed(() => {
    const rows = filteredGridRows.value || []
    const out = { people: rows.length, scheduled: 0, unscheduled: 0, noContract: 0, absent: 0, conflicts: 0, mins: 0, drafts: 0, over: 0 }

    rows.forEach(r => {
      const info = rowInfo(r)
      if (info.shifts) out.scheduled++
      else if (!info.noContract) out.unscheduled++
      if (info.noContract) out.noContract++
      if (info.absent) out.absent++
      out.conflicts += info.conflicts
      out.mins += info.load.mins
      if (info.load.over) out.over++
      Object.values(r.shifts || {}).forEach(list => { out.drafts += (list || []).filter(s => s.status === 'draft').length })
    })
    out.gaps = days.value.reduce((n, d) => n + (d.coverage?.gaps || 0), 0)

    return out
  })

  return { days, rowInfo, stats, today }
}
