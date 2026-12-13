<script setup>
// ADR-967.12 (LC-4) — Platform › Live Cockpit › Profils d'affichage › un profil (lecture pour view_devices)
import ProfileEditor from '@/modules/platform-admin/live-cockpit/ProfileEditor.vue'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.live_cockpit',
    anyPermission: ['view_devices', 'manage_devices'],
  },
})

const route = useRoute()
</script>

<template>
  <ProfileEditor
    :id="String(route.params.id)"
    :key="String(route.params.id)"
  />
</template>
