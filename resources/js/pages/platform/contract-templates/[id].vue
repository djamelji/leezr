<script setup>
// MF-5 — a Platform contract template (common or of a trade), full page, in the ONE Core template screen : the same
// editor as the companies'. Publishing keeps its legal rule (ADR-934.2 : a validated legal review first).
import LzTemplateScreen from '@/components/document-editor/LzTemplateScreen.vue'
import { $platformApi } from '@/utils/platformApi'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.modules',
    anyPermission: ['manage_jobdomains', 'view_jobdomains'],
    navActiveLink: 'platform-catalog-tab',
    layoutWide: true,
  },
})

const route = useRoute()
const auth = usePlatformAuthStore()
const { t } = useI18n()

const adapter = {
  load: id => $platformApi(`/contract-templates/${id}`),
  variables: async () => (await $platformApi('/contract-templates/variables')).data ?? [],
  save: (id, payload) => $platformApi(`/contract-templates/${id}`, { method: 'PUT', body: payload }),
  publish: id => $platformApi(`/contract-templates/${id}/publish`, { method: 'POST' }),
  newVersion: id => $platformApi(`/contract-templates/${id}/version`, { method: 'POST' }),
  preview: (id, doc) => $platformApi('/contract-templates/preview-pdf', { method: 'POST', responseType: 'blob', body: { template_id: id, ...doc } }),
  editPath: id => `/platform/contract-templates/${id}`,
  // MF-5 — review assistant (AI gateway ; suggestions only)
  reviewStatus: () => $platformApi('/contract-templates/review-status'),
  review: (id, doc, labels) => $platformApi(`/contract-templates/${id}/review`, { method: 'POST', body: { ...doc, field_labels: labels } }),
  backTo: route.query.from || '/platform/catalog/contract-templates',
  get canManage() { return auth.hasPermission('manage_jobdomains') },
  properties: [
    { key: 'contract_type', label: t('contractTpl.col.type') },
    { key: 'market_key', label: t('docEditor.market') },
  ],
}
</script>

<template>
  <LzTemplateScreen
    :template-id="Number(route.params.id)"
    :adapter="adapter"
  />
</template>
