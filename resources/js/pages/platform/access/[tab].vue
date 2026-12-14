<script setup>
import AppTabFamily from '@/components/app/AppTabFamily.vue'
/**
 * Platform Access Management — Tabbed master page (Users + Roles)
 * Pattern: settings/[tab].vue
 * ADR-380
 */
import PlatformLogsTab from './_PlatformLogsTab.vue'
import CompanyLogsTab from '../companies/_CompanyLogsTab.vue'
import RolesTab from './_RolesTab.vue'
import UsersTab from './_UsersTab.vue'
import PeopleTab from './_PeopleTab.vue'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.users',
    anyPermission: ['manage_platform_users', 'manage_roles', 'view_audit_logs', 'view_company_users'], // M-C.3 : + People // ADR-801 : union des onglets
    navActiveLink: 'platform-access-tab',
  },
})

const { t } = useI18n()
const route = useRoute('platform-access-tab')
const auth = usePlatformAuthStore()

// ADR-598 LOT C: access tabs filtered by effective permission.
const tabs = computed(() => [
  { title: t('platformUsers.title'), icon: 'tabler-user-shield', tab: 'users', permission: 'manage_platform_users' },
  { title: t('platformRoles.title'), icon: 'tabler-shield-lock', tab: 'roles', permission: 'manage_roles' },
  { title: t('audit.journalTab'), icon: 'tabler-file-search', tab: 'logs', permission: 'view_audit_logs' },
  { title: t('platformCompanyUsers.title'), icon: 'tabler-users-group', tab: 'people', permission: 'view_company_users', module: 'platform.companies' }, // M-C.3 : every user account across the companies (was Entreprises › Membres)
].filter(item => (!item.permission || auth.hasPermission(item.permission)) && !(item.module && auth.isModuleInactive(item.module))))

const activeTab = computed({
  get: () => {
    const allowed = tabs.value.map(tb => tb.tab)

    return allowed.includes(route.params.tab) ? route.params.tab : (allowed[0] ?? route.params.tab)
  },
  set: () => route.params.tab,
})

// ADR-962.36 (H5.1, P-003 / P-010) — ONE audit journal : what the Platform team did, or what happened in the companies
// (same right `view_audit_logs`, same endpoints) ; `?scope=companies&company=<id>` opens it on a company.
const router = useRouter()
const logScope = computed({
  get: () => (route.query.scope === 'companies' ? 'companies' : 'platform'),
  set: v => router.replace({ query: { ...route.query, scope: v === 'companies' ? 'companies' : undefined, company: v === 'companies' ? route.query.company : undefined } }),
})
const logCompany = computed(() => (/^\d+$/.test(String(route.query.company || '')) ? Number(route.query.company) : null))

// ADR-861 (L7.7) — one family « Accès Platform » : who, with which rights, and the trace of what they did
const groups = computed(() => [{ key: 'access', icon: 'tabler-user-shield', title: t('l7.access.family'), items: tabs.value }])
</script>

<template>
  <div>
    <AppTabFamily
      :family="t('l7.access.family')"
      :groups="groups"
      route-name="platform-access-tab"
      :active="activeTab"
      hint-prefix="l7.access.hint"
      test="access"
    />

    <VWindow
      v-model="activeTab"
      class="mt-6 disable-tab-transition"
      :touch="false"
    >
      <VWindowItem value="users">
        <UsersTab />
      </VWindowItem>

      <VWindowItem value="roles">
        <RolesTab />
      </VWindowItem>

      <VWindowItem value="people">
        <PeopleTab />
      </VWindowItem>

      <VWindowItem value="logs">
        <AppSelect
          v-model="logScope"
          :items="[{ title: t('audit.scopePlatform'), value: 'platform' }, { title: t('audit.scopeCompanies'), value: 'companies' }]"
          :label="t('audit.scope')"
          class="mb-4"
          style="max-inline-size: 280px;"
          data-test="audit-scope"
        />
        <PlatformLogsTab v-if="logScope === 'platform'" />
        <CompanyLogsTab
          v-else
          :key="logCompany || 'all'"
          :company-id="logCompany"
        />
      </VWindowItem>
    </VWindow>
  </div>
</template>
