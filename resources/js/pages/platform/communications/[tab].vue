<script setup>
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import CommunicationsSupport from './_CommunicationsSupport.vue'
import CommunicationsDocumentation from './_CommunicationsDocumentation.vue'
import SupportAssignmentQueue from './_SupportAssignmentQueue.vue'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.support',
    anyPermission: ['manage_support', 'assign_support', 'manage_documentation'], // ADR-801 / 801.1
    navActiveLink: 'platform-communications-tab',
  },
})

const { t } = useI18n()
const route = useRoute('platform-communications-tab')
const router = useRouter()
const auth = usePlatformAuthStore()

// ADR-598 LOT C: communications tabs filtered by effective permission.
const tabs = computed(() => [
  { title: t('platformCommunications.tabs.support'), icon: 'tabler-message-circle-cog', tab: 'support', permission: ['manage_support', 'assign_support'] }, // ADR-801.1
  { title: t('platformCommunications.tabs.documentation'), icon: 'tabler-book', tab: 'documentation', permission: 'manage_documentation' },
].filter(item => !item.permission || [].concat(item.permission).some(p => auth.hasPermission(p))))

const activeTab = computed({
  get: () => {
    const allowed = tabs.value.map(tb => tb.tab)

    return allowed.includes(route.params.tab) ? route.params.tab : (allowed[0] ?? route.params.tab)
  },
  set: val => router.replace({ name: 'platform-communications-tab', params: { tab: val } }),
})

// ADR-962.64 (H5.3d S3) — the menu opens « support » ; an operator who may only edit the documentation lands on it, and
// the address follows (no support call, so no 403)
watchEffect(() => {
  const allowed = tabs.value.map(tb => tb.tab)
  if (allowed.length && !allowed.includes(route.params.tab))
    router.replace({ name: 'platform-communications-tab', params: { tab: allowed[0] } })
})
</script>

<template>
  <div>
    <AppPageHeader
      :eyebrow="t('l7.companies.group')"
      :title="t('platformCommunications.title')"
      :description="t('platformCommunications.subtitle')"
    />

    <VTabs
      v-model="activeTab"
      class="v-tabs-pill"
    >
      <VTab
        v-for="item in tabs"
        :key="item.tab"
        :value="item.tab"
        :to="{ name: 'platform-communications-tab', params: { tab: item.tab } }"
      >
        <VIcon
          size="20"
          start
          :icon="item.icon"
        />
        {{ item.title }}
      </VTab>
    </VTabs>

    <VWindow
      v-model="activeTab"
      class="mt-6 disable-tab-transition"
      :touch="false"
    >
      <VWindowItem value="support">
        <!-- ADR-801.1 : full support desk for manage_support ; dispatch-only queue for assign_support alone -->
        <CommunicationsSupport v-if="auth.hasPermission('manage_support')" />
        <SupportAssignmentQueue v-else />
      </VWindowItem>

      <VWindowItem value="documentation">
        <CommunicationsDocumentation />
      </VWindowItem>
    </VWindow>
  </div>
</template>
