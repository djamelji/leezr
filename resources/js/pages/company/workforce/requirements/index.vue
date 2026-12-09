<script setup>
// ADR-792 (L2) — « Informations & documents demandés » (tous les postes, ou un poste choisi).
// ADR-817 (L1) : l'éditeur est partagé avec la fiche d'un poste (Organisation › Postes › [poste]).
import RequirementsEditor from './_RequirementsEditor.vue'
import RequirementAuthority from './_RequirementAuthority.vue'
import RecommendedRequirements from './_RecommendedRequirements.vue'

definePage({ meta: { module: 'workforce', surface: 'structure', anyPermission: ['settings.manage', 'documents.configure'] } })

const editor = ref(null) // ADR-955 : adopting a recommendation reloads the editor (one configuration)
// ADR-962.32 (C-060) — the ONE place where what is asked is edited ; the position file and the catalogue link here,
// on the position (`?scope=job_role:<id>`) or on everyone
const route = useRoute()
const initialScope = typeof route.query.scope === 'string' && /^(?:all|job_role:\d+)$/.test(route.query.scope) ? route.query.scope : null
</script>

<template>
  <div>
    <RequirementsEditor
      ref="editor"
      :initial-scope="initialScope"
    >
      <template #before>
        <RequirementAuthority />
        <RecommendedRequirements @adopted="editor?.load()" />
      </template>
    </RequirementsEditor>
  </div>
</template>
