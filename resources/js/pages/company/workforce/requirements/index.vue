<script setup>
// ADR-792 (L2) — « Informations & documents demandés » (tous les postes, ou un poste choisi).
// ADR-817 (L1) : l'éditeur est partagé avec la fiche d'un poste (Organisation › Postes › [poste]).
import RequirementsEditor from './_RequirementsEditor.vue'
import RequirementAuthority from './_RequirementAuthority.vue'
import RecommendedRequirements from './_RecommendedRequirements.vue'

definePage({ meta: { module: 'workforce', surface: 'structure', anyPermission: ['settings.manage', 'documents.configure'] } })

const editor = ref(null) // ADR-955 : adopting a recommendation reloads the editor (one configuration)
</script>

<template>
  <div>
    <RequirementsEditor ref="editor">
      <template #before>
        <RequirementAuthority />
        <RecommendedRequirements @adopted="editor?.load()" />
      </template>
    </RequirementsEditor>
  </div>
</template>
