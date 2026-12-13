<script setup>
// ADR-967.12 (LC-4) — Platform › Live Cockpit › Profils d'affichage › nouveau profil
import ProfileEditor from '@/modules/platform-admin/live-cockpit/ProfileEditor.vue'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.live_cockpit',
    permission: 'manage_devices',
  },
})
</script>

<template>
  <ProfileEditor />
</template>
