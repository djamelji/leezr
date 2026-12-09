/**
 * ADR-753 (Phase 1) — store de la fiche Collaborateur unifiée. Lit le read-model Core
 * `/company/people/{personRef}` (agrège User/Membership/Employee/CompanyRole + sections
 * Workforce autorisées) et l'historique d'audit réel. Aucune donnée dérivée côté client :
 * le serveur décide de ce qui est visible (masquage read-model).
 */
import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { $api } from '@/utils/api'

export const usePersonStore = defineStore('company-person', () => {
  const data = ref(null)
  const loading = ref(false)
  const error = ref(null)
  const errorStatus = ref(null) // ADR-812 : 403/404 = fiche hors périmètre ou inexistante (pas une panne)

  const identity = computed(() => data.value?.identity || {})
  const account = computed(() => data.value?.account || {})
  const employment = computed(() => data.value?.employment || null)
  const sections = computed(() => data.value?.available_sections || [])
  const can = computed(() => data.value?.can || {})
  const employeeId = computed(() => data.value?.employee_id || null)
  const userId = computed(() => data.value?.user_id || null)
  const membershipId = computed(() => data.value?.membership_id || null)
  const personRef = computed(() => data.value?.person_ref || null)

  async function load(ref) {
    loading.value = true
    error.value = null
    errorStatus.value = null
    try {
      data.value = await $api(`/company/people/${encodeURIComponent(ref)}`)
    }
    catch (e) {
      error.value = e?.data?.message || e?.message || 'load_error'
      errorStatus.value = e?.status ?? e?.statusCode ?? e?.response?.status ?? null
      data.value = null
    }
    finally {
      loading.value = false
    }
  }

  // Attribution de rôle — RÉUTILISE l'endpoint members sécurisé (→ MembershipSecurityPolicy côté
  // serveur : anti-escalade, dernier admin, owner, pas d'auto-modification). Aucune logique dupliquée.
  async function changeRole(companyRoleId) {
    const mid = data.value?.membership_id
    if (!mid) throw new Error('no_membership')

    return $api(`/company/members/${mid}`, { method: 'PUT', body: { company_role_id: companyRoleId } })
  }

  // ── ADR-768 (M7 LOT 2) — actions de la fiche : RÉUTILISENT les endpoints sécurisés existants
  // (Members / Workforce). Le serveur revérifie chaque action ; `can.*` ne sert qu'à l'affichage.
  const memberUrl = suffix => {
    const mid = data.value?.membership_id
    if (!mid) throw new Error('no_membership')

    return `/company/members/${mid}${suffix}`
  }

  const suspendAccess = reason => $api(memberUrl('/suspend'), { method: 'POST', body: { reason: reason || null } })
  const restoreAccess = () => $api(memberUrl('/restore'), { method: 'POST' })
  // ADR-962.22 (G-3) — a person with an HR record : the access is revoked (HR data kept, record unlinked) with the
  // optional reason audited, as the former dialog did ; an account without HR record : the membership is removed.
  const removeAccess = reason => (data.value?.employee_id
    ? $api(`/workforce/employees/${data.value.employee_id}/access/revoke`, { method: 'POST', body: { reason: reason || null } })
    : $api(memberUrl(''), { method: 'DELETE' }))
  const resendInvitation = () => (data.value?.employee_id
    ? $api(`/workforce/employees/${data.value.employee_id}/access/resend`, { method: 'POST' })
    : $api(memberUrl('/resend-invitation'), { method: 'POST' }))
  const sendPasswordReset = () => $api(memberUrl('/reset-password'), { method: 'POST' })
  const setPassword = body => $api(memberUrl('/password'), { method: 'PUT', body })

  // Pont EXPLICITE compte ↔ fiche RH (jamais par nom/e-mail).
  const fetchLinkCandidates = async () => (await $api('/workforce/employees/link-candidates')).candidates || []
  const createHrRecord = body => $api('/workforce/employees/from-member', { method: 'POST', body: { ...body, user_id: data.value?.user_id } })
  const linkAccount = userId => $api(`/workforce/employees/${data.value?.employee_id}/link-account`, { method: 'POST', body: { user_id: userId } })

  // Bulletins publiés (autorité paie côté serveur).
  const payslips = ref([])
  const payslipsLoading = ref(false)
  async function loadPayslips(ref) {
    payslipsLoading.value = true
    try { payslips.value = (await $api(`/company/people/${encodeURIComponent(ref)}/payslips`)).payslips || [] }
    catch { payslips.value = [] }
    finally { payslipsLoading.value = false }
  }
  const downloadPayslip = (ref, id) => $api(`/company/people/${encodeURIComponent(ref)}/payslips/${id}/download`, { responseType: 'blob' })

  const history = ref([])
  const historyLoading = ref(false)
  async function loadHistory(ref) {
    historyLoading.value = true
    try {
      const res = await $api(`/company/people/${encodeURIComponent(ref)}/history`)
      history.value = res.entries || []
    }
    catch { history.value = [] }
    finally { historyLoading.value = false }
  }

  return {
    data, loading, error, errorStatus,
    identity, account, employment, sections, can, employeeId, userId, membershipId, personRef,
    history, historyLoading,
    load, loadHistory, changeRole,
    suspendAccess, restoreAccess, removeAccess, resendInvitation, sendPasswordReset, setPassword,
    fetchLinkCandidates, createHrRecord, linkAccount,
    payslips, payslipsLoading, loadPayslips, downloadPayslip,
  }
})
