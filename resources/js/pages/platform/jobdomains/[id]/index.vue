<script setup>
// ADR-820 — /platform/jobdomains/{id} ouvre la section « Général ». Les anciens liens `?tab=` (ADR-797/799)
// sont redirigés vers la section qui porte désormais leur contenu (ADR-475 : onglet dans le chemin).
definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.jobdomains',
    anyPermission: ['manage_jobdomains', 'view_jobdomains', 'review_market_rules_legal'], // ADR-919 : the legal reviewer lands on the conventions
    navActiveLink: 'platform-catalog-tab',
  },
})

const route = useRoute()
const router = useRouter()
const LEGACY = { general: 'general', modules: 'modules', roles: 'functions', organization: 'functions', requirements: 'fields', planning: 'presets' } // ADR-821 ; ADR-919 : each family in its section

// the [tab] page sends a reader without trade right to the conventions (the only section he may read)
router.replace({ name: 'platform-jobdomains-id-tab', params: { id: route.params.id, tab: LEGACY[route.query.tab] || 'overview' } }) // ADR-921 : the overview first
</script>

<template>
  <div />
</template>
