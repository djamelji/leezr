<script setup>
import RolesManager from './_RolesManager.vue'
import RoleCapabilities from './_RoleCapabilities.vue'
import PendingAccessReview from './_PendingAccessReview.vue'

// ADR-962.28 (C-026/C-029) — « Rôles & autorisations », ONE destination (`/company/roles`, Réglages › Accès) : the
// simple view « par capacité » (ADR-803.1), the grouped review of pending access (ADR-809) and the RBAC manager
// « par rôle ». Moved as is out of the people space : same components, same rights (`roles.view` to read, the server
// decides every write), nothing duplicated.

const { t } = useI18n()
const rolesView = ref('capabilities')
const accessRevision = ref(0) // refreshes both views after a grouped confirmation
</script>

<template>
  <VCard
    flat
    border
  >
    <div class="pa-4 pb-0">
      <VTabs
        v-model="rolesView"
        class="v-tabs-pill"
        density="compact"
        data-test="roles-view"
      >
        <VTab
          value="capabilities"
          data-test="roles-view-capabilities"
        >
          {{ t('moduleSetup.byCapability') }}
        </VTab>
        <VTab
          value="roles"
          data-test="roles-view-roles"
        >
          {{ t('moduleSetup.byRole') }}
        </VTab>
      </VTabs>
    </div>
    <div class="px-4 pt-4">
      <PendingAccessReview @confirmed="accessRevision++" />
    </div>
    <VCardText v-if="rolesView === 'capabilities'">
      <RoleCapabilities :key="`caps-${accessRevision}`" />
    </VCardText>
    <RolesManager
      v-else
      :key="`roles-${accessRevision}`"
    />
  </VCard>
</template>
