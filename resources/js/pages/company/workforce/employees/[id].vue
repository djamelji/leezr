<script setup>
definePage({ meta: { module: 'workforce', permission: 'workforce.view' } })

// ADR-768 → ADR-962.26 (C-024 P6-B) : the historic employee page is retired (parity proven, ADR-962.24/25).
// This ADDRESS is kept for good : the id IS an Employee id, so the reference is built in the same space, never
// guessed. Query kept (the 8 former `?tab=` lead to the matching section) ; `legacy` dropped — it no longer opens
// anything else. The file applies its own server capabilities (another company / outside the perimeter : 404).
const route = useRoute()
const router = useRouter()

onMounted(() => {
  const { legacy, ...query } = route.query

  router.replace({ path: `/company/people/employee-${route.params.id}`, query })
})
</script>

<template>
  <div class="d-flex justify-center pa-12">
    <VProgressCircular indeterminate />
  </div>
</template>
