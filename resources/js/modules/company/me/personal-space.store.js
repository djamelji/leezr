/**
 * ADR-769 (M7 LOT 3) — « Mon espace » : capacités PERSONNELLES réelles de la personne connectée
 * dans l'entreprise courante (`GET /profile/space`). Le serveur décide ; ce store est la SEULE
 * source consultée par l'accueil, la navigation personnelle et le pointage pour savoir si une API
 * self-service existe — aucun écran ne sonde un module absent (pas de 403 décoratif).
 */
import { useAuthStore } from '@/core/stores/auth'
import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { $api } from '@/utils/api'
import { registerTenantScoped } from '@/core/runtime/tenantScoped'

export const usePersonalSpaceStore = defineStore('personal-space', () => {
  const data = ref(null)
  const loading = ref(false)
  const failed = ref(false)
  let pending = null

  const capabilities = computed(() => data.value?.capabilities || {})
  const counts = computed(() => data.value?.counts || {})
  const hasEmployee = computed(() => !!data.value?.has_employee)
  const ready = computed(() => data.value !== null)
  const can = key => !!capabilities.value[key]

  // EMP-FIX-01 (R1) — an answer is applied only to the company it was asked for : a company switch (or a reset) while a
  // request is in flight drops it (never company A's capabilities shown in company B)
  let generation = 0
  const currentCompany = () => Number(useAuthStore().currentCompanyId) || null

  const stale = (res, gen, company) => gen !== generation || company !== currentCompany()
    || (res?.company_id != null && Number(res.company_id) !== company)

  /** Idempotent : une seule requête par contexte d'entreprise, partagée par tous les consommateurs. */
  function load(force = false) {
    if (data.value && !force) return Promise.resolve(data.value)
    if (pending) return pending
    if (useAuthStore().isCompanySuspended) return Promise.resolve(null) // ADR-847 : refused while suspended — not requested
    const gen = generation
    const company = currentCompany()

    loading.value = true
    failed.value = false
    pending = $api('/profile/space')
      .then(res => {
        if (stale(res, gen, company)) return data.value
        data.value = res

        return res
      })
      .catch(() => {
        if (gen === generation) { failed.value = true; data.value = null }

        return null
      })
      .finally(() => { if (gen === generation) { loading.value = false; pending = null } })

    return pending
  }

  /**
   * EMP-FIX-01 — live refresh (modules / roles / plan changed elsewhere) : only what was already loaded, in the
   * background ; a failed refresh keeps the last answer (the sections never vanish on a network hiccup).
   */
  function refresh() {
    if (!data.value || pending || useAuthStore().isCompanySuspended) return Promise.resolve(data.value)
    const gen = generation
    const company = currentCompany()

    pending = $api('/profile/space', { _silent403: true }) // a background refresh never toasts
      .then(res => {
        if (!stale(res, gen, company)) data.value = res

        return data.value
      })
      .catch(() => data.value)
      .finally(() => { if (gen === generation) pending = null })

    return pending
  }

  function reset() {
    generation++
    data.value = null
    failed.value = false
    loading.value = false
    pending = null
  }

  registerTenantScoped('personal-space', { reset, reload: () => load(true), refresh })

  return { data, loading, failed, capabilities, counts, hasEmployee, ready, can, load, refresh, reset }
})
