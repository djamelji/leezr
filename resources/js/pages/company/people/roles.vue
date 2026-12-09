<script setup>
// ADR-820 → ADR-962.28 (C-026/C-029) : roles left the people space — this address leads to the ONE destination
// `/company/roles` (same right `roles.view` there), query kept (`?module=` preselects a module).
definePage({ meta: { module: 'core.members', anyPermission: ['members.view', 'workforce.view', 'roles.view'] } })

const route = useRoute()
const router = useRouter()

router.replace({ name: 'company-roles', query: route.query })
</script>

<template>
  <div />
</template>
