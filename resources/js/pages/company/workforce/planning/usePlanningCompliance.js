// C2.2 (ADR-907) — prospective compliance of the planning : the alerts of the visible weeks (drafts included) and the
// preview of a publication. The server decides (the publication re-evaluates everything) ; this only shows it.
import { ref } from 'vue'
import { $api } from '@/utils/api'

export function usePlanningCompliance() {
  const boardReport = ref(null)
  const boardOpen = ref(false)
  const publishReport = ref(null)
  const publishReportLoading = ref(false)
  const publishReason = ref('')
  const publishAck = ref(false) // C2.2.1 — explicit acknowledgement of essential checks not verifiable

  const loadBoardCompliance = async (from, to) => {
    try {
      boardReport.value = await $api(`/workforce/planning/compliance?from=${from}&to=${to}`)
    } catch {
      boardReport.value = null
    }
  }

  const loadPublishPreview = async ids => {
    publishReport.value = null
    publishReason.value = ''
    publishAck.value = false
    publishReportLoading.value = true
    try {
      publishReport.value = await $api('/workforce/planning/shifts/publish/preview', { method: 'POST', body: { shift_ids: ids } })
    } catch {
      publishReport.value = null
    } finally {
      publishReportLoading.value = false
    }
  }

  return { boardReport, boardOpen, publishReport, publishReportLoading, publishReason, publishAck, loadBoardCompliance, loadPublishPreview }
}

const RANK = { blocking: 4, approval: 3, warning: 2, unverified: 1, compliant: 0 }

/** Findings that matter for the reader (the batch's when publishing), and the people concerned. */
export function complianceSummary(report) {
  const people = (report?.employees ?? []).map(e => ({ ...e, findings: e.findings.filter(f => f.in_batch) }))
  const findings = people.flatMap(e => e.findings)

  return {
    status: report?.status ?? 'empty',
    // C2.2.1 — the people to act on first : blocking, then a reason, a warning, an unknown
    people: people.filter(e => e.findings.length || e.unverifiable.length).sort((a, b) => (RANK[b.status] ?? 0) - (RANK[a.status] ?? 0)),
    blocking: findings.filter(f => f.severity === 'blocking').length,
    approval: findings.filter(f => f.severity === 'approval').length,
    warning: findings.filter(f => f.severity === 'warning').length,
    concerned: people.filter(e => e.findings.some(f => ['blocking', 'approval', 'warning'].includes(f.severity))).length,
    critical: report?.critical_unverifiable ?? [],
    referential: !!report?.referential_incomplete, // C2.2.1 — the Market's essential referential is missing : refused
    referentialMissing: report?.referential_missing ?? [],
    market: report?.market_key ?? null,
  }
}
