<script setup>
// MF-5 — a company contract template, full page, in the ONE Core template screen (no drawer).
import LzTemplateScreen from '@/components/document-editor/LzTemplateScreen.vue'
import { useContractStore } from '@/modules/company/workforce/contract.store'
import { useCan } from '@/composables/useCan'

definePage({
  path: '/company/documents/templates/contract/:id(\\d+)',
  meta: { module: 'workforce_contract', permission: 'workforce_contract.manage_templates', layoutWide: true },
})

const route = useRoute()
const store = useContractStore()
const { can } = useCan()

const adapter = {
  load: id => store.fetchTemplate(id),
  variables: () => store.fetchVariables(),
  save: (id, payload) => store.updateTemplate(id, payload),
  publish: id => store.publish(id),
  newVersion: id => store.createVersion(id),
  preview: (id, doc) => store.previewPdf({ templateId: id, bodyHtml: doc.body_html, headerHtml: doc.header_html, footerHtml: doc.footer_html }),
  editPath: id => `/company/documents/templates/contract/${id}`,
  backTo: '/company/documents/templates',
  get canManage() { return can('workforce_contract.manage_templates') },
}
</script>

<template>
  <LzTemplateScreen
    :template-id="Number(route.params.id)"
    :adapter="adapter"
  />
</template>
