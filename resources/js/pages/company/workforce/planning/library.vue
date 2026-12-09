<script setup>
import PlanningPage from './index.vue'

// ADR-962.28 (C-057) — « Bibliothèque du planning » : the planning's library (schedule templates, week templates, task
// types, import from the job domain) is CONFIGURED from Réglages › Organisation & RH ; the planning APPLIES it (palette,
// « Préparer la semaine »). Same view and same rights as the former « Modèles » mode of the planning (reading :
// `workforce.planning_view` ; every write keeps its own server right) — nothing duplicated, no right changed.

definePage({ meta: { module: 'workforce_planning', permission: 'workforce.planning_view' } })
</script>

<template>
  <PlanningPage library />
</template>
