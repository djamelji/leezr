<script setup>
// MF-5 — the job page moved to the ONE Rôles space : /company/roles/jobs/:id. This former address (and its former
// tabs : overview, people, reprise, fields, documents, requirements) leads there, query kept.
definePage({ name: 'company-workforce-organization-positions-id', meta: { module: 'workforce', anyPermission: ['workforce.view', 'roles.view'] } })

const route = useRoute()
const router = useRouter()

router.replace({ path: `/company/roles/jobs/${route.params.id}`, query: route.query })
</script>

<template>
  <div />
</template>
