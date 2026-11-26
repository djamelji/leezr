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
    publishReportLoading.value = true
    try {
      publishReport.value = await $api('/workforce/planning/shifts/publish/preview', { method: 'POST', body: { shift_ids: ids } })
    } catch {
      publishReport.value = null
    } finally {
      publishReportLoading.value = false
    }
  }

  return { boardReport, boardOpen, publishReport, publishReportLoading, publishReason, loadBoardCompliance, loadPublishPreview }
}

/** Findings that matter for the reader (the batch's when publishing), and the people concerned. */
export function complianceSummary(report) {
  const people = (report?.employees ?? []).map(e => ({ ...e, findings: e.findings.filter(f => f.in_batch) }))
  const findings = people.flatMap(e => e.findings)

  return {
    status: report?.status ?? 'empty',
    people: people.filter(e => e.findings.length || e.unverifiable.length),
    blocking: findings.filter(f => f.severity === 'blocking').length,
    approval: findings.filter(f => f.severity === 'approval').length,
    warning: findings.filter(f => f.severity === 'warning').length,
    concerned: people.filter(e => e.findings.some(f => ['blocking', 'approval', 'warning'].includes(f.severity))).length,
  }
}
