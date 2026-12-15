<script setup>
// MF-5 — the ONE Rôles space : role managers (roles.view) see accesses ; team managers (workforce.view) the job roles
// that Organisation › Postes used to list — the server strips what they may not see.
definePage({ meta: { module: 'core.roles', anyPermission: ['roles.view', 'workforce.view'] } })

// ADR-962.28 (C-026/C-029) — « Rôles & autorisations » : ONE address, one label, reached from Réglages › Accès (and
// from the « access to confirm » decision). Same guard as before (`roles.view`) ; the people space no longer hosts it
// (its former address `/company/people/roles` leads here, query kept : `?module=` still preselects a module).
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import RolesSpace from './people/_RolesSpace.vue'

const { t } = useI18n()

watchEffect(() => { document.title = `${t('peopleList.tabRoles')} · Leezr` })
</script>

<template>
  <div>
    <SettingsReturnLink />
    <AppPageHeader
      :title="t('peopleList.tabRoles')"
      :description="t('roles.pageSubtitle')"
    />
    <RolesSpace />
  </div>
</template>
