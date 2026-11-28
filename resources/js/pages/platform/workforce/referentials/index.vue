<script setup>
// ADR-919 (JobDomain finishing) — no autonomous referentials page any more : collective agreements are read, imported
// and legally reviewed in the trade's context (Catalogue › Métiers › [métier] › Conventions, `_ConventionLegal.vue`) ;
// country rules live in Markets › Règles. The former address is kept (same guard) and leads to the trades.
definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.markets',
    anyPermission: ['view_workforce_referentials', 'view_markets', 'manage_markets', 'publish_market_rules', 'review_market_rules_legal'],
  },
})

const router = useRouter()

onMounted(() => router.replace({ name: 'platform-catalog-tab', params: { tab: 'jobdomains' } }))
</script>

<template>
  <div />
</template>
