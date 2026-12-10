<script setup>
// ADR-962.85 (D7) — the documents of a family (discipline letters, exit documents) customised by the company from the
// settings of their module, through the EXISTING engine : the reference (« to review, not legally validated ») or the
// company's version in use ; customise (a draft copy), edit with the contract editor (Tiptap, closed variable palette),
// preview (sample labels, sandboxed), publish (immutable), new version, back to the reference. Layouts in a table are
// not edited here (the editor would lose them) : previewed only.
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import ContractEditor from '@/pages/company/workforce/contract/_ContractEditor.vue'

const props = defineProps({ family: { type: String, required: true } })
const { t } = useI18n()
const { toast } = useAppToast()
const data = ref(null)
const busy = ref(false)
const editing = ref(null)
const body = ref('')
const editorRef = ref()
const previewHtml = ref('')
const previewOpen = ref(false)
const error = ref('')

async function load() {
  try { data.value = await $api(`/workforce/template-families/${props.family}`) }
  catch { data.value = null }
}
onMounted(load)

const base = computed(() => `/workforce/template-families/${props.family}`)
const tableLayout = html => /<table/i.test(html || '')

async function run(fn) {
  busy.value = true
  error.value = ''
  try { await fn() }
  catch (e) { error.value = Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error') }
  finally { busy.value = false }
}

const draftOf = tpl => tpl.versions.find(v => v.status === 'draft')
const inUseVersion = tpl => tpl.versions.find(v => v.status === 'published')

const open = id => run(async () => {
  const r = await $api(`${base.value}/${id}`)

  editing.value = r.template
  body.value = r.template.body_html || ''
})

const customize = (tpl, fromId = null) => run(async () => {
  const r = await $api(`${base.value}/customize`, { method: 'POST', body: { code: tpl.code, from_id: fromId } })

  editing.value = r.template
  body.value = r.template.body_html || ''
  await load()
})

const save = () => run(async () => {
  const r = await $api(`${base.value}/${editing.value.id}`, { method: 'PUT', body: { body_html: body.value } })

  editing.value = r.template
  toast(t('documentFamilies.saved'), 'success')
})

const publish = () => run(async () => {
  await $api(`${base.value}/${editing.value.id}`, { method: 'PUT', body: { body_html: body.value } })
  data.value = await $api(`${base.value}/${editing.value.id}/publish`, { method: 'POST' })
  editing.value = null
  toast(t('documentFamilies.published'), 'success')
})

const restore = tpl => run(async () => {
  data.value = await $api(`${base.value}/restore`, { method: 'POST', body: { code: tpl.code } })
  toast(t('documentFamilies.restored'), 'success')
})

const preview = id => run(async () => {
  if (editing.value?.status === 'draft' && editing.value.id === id) {
    await $api(`${base.value}/${id}`, { method: 'PUT', body: { body_html: body.value } })
  }
  previewHtml.value = (await $api(`${base.value}/${id}/preview`)).html
  previewOpen.value = true
})

const insertVar = key => editorRef.value?.insertAtCursor(`{{ ${key} }}`)
</script>

<template>
  <VCard
    v-if="data"
    :data-test="`template-family-${family}`"
  >
    <VCardTitle class="text-wrap pt-5 px-6">
      {{ t(`documentFamilies.title.${family}`) }}
    </VCardTitle>
    <VCardText class="d-flex flex-column gap-4">
      <div class="text-body-2 text-medium-emphasis">
        {{ t('documentFamilies.subtitle') }}
      </div>
      <VTable density="compact">
        <tbody>
          <tr
            v-for="tpl in data.templates"
            :key="tpl.code"
            :data-test="`tf-row-${tpl.code}`"
          >
            <td class="py-2">
              <div class="text-body-2">
                {{ tpl.name }}
              </div>
              <div class="text-caption text-medium-emphasis">
                <span v-if="tpl.in_use === 'company'">{{ t('documentFamilies.companyInUse', { n: inUseVersion(tpl)?.version }) }}</span>
                <span v-else>{{ t('documentFamilies.referenceInUse') }}</span>
                <span v-if="draftOf(tpl)"> · {{ t('documentFamilies.draftPending', { n: draftOf(tpl).version }) }}</span>
              </div>
              <div class="d-flex flex-wrap align-center gap-1 mt-1">
                <span
                  v-if="!tpl.editable"
                  class="text-caption text-medium-emphasis me-2"
                  :data-test="`tf-not-editable-${tpl.code}`"
                >{{ t('documentFamilies.tableLayoutShort') }}</span>
                <VBtn
                  v-if="tpl.reference"
                  size="small"
                  variant="text"
                  :data-test="`tf-preview-${tpl.code}`"
                  @click="preview(inUseVersion(tpl)?.id || tpl.reference.id)"
                >
                  {{ t('documentFamilies.preview') }}
                </VBtn>
                <VBtn
                  v-if="draftOf(tpl)"
                  size="small"
                  variant="tonal"
                  :disabled="busy"
                  :data-test="`tf-edit-${tpl.code}`"
                  @click="open(draftOf(tpl).id)"
                >
                  {{ t('documentFamilies.editDraft') }}
                </VBtn>
                <VBtn
                  v-else-if="tpl.editable"
                  size="small"
                  variant="tonal"
                  :disabled="busy"
                  :data-test="`tf-customize-${tpl.code}`"
                  @click="customize(tpl, inUseVersion(tpl)?.id || null)"
                >
                  {{ tpl.in_use === 'company' ? t('documentFamilies.newVersion') : t('documentFamilies.customize') }}
                </VBtn>
                <VBtn
                  v-if="tpl.in_use === 'company'"
                  size="small"
                  variant="text"
                  color="secondary"
                  :disabled="busy"
                  :data-test="`tf-restore-${tpl.code}`"
                  @click="restore(tpl)"
                >
                  {{ t('documentFamilies.restore') }}
                </VBtn>
              </div>
            </td>
          </tr>
        </tbody>
      </VTable>

      <VCard
        v-if="editing"
        variant="outlined"
        data-test="tf-editor"
      >
        <VCardText class="d-flex flex-column gap-3">
          <div class="d-flex align-center gap-2">
            <span class="text-subtitle-2">{{ editing.name }}</span>
            <AppStatusChip
              tone="info"
              :label="t('documentFamilies.draftChip', { n: editing.version })"
            />
          </div>
          <VAlert
            type="warning"
            variant="tonal"
            density="compact"
            :text="t('documentFamilies.legal')"
          />
          <VAlert
            v-if="editing.layout_warnings?.includes('inline_style')"
            type="warning"
            variant="tonal"
            density="compact"
            :text="t('documentFamilies.styleLoss')"
            data-test="tf-style-loss"
          />
          <VAlert
            v-if="tableLayout(body)"
            type="info"
            variant="tonal"
            density="compact"
            :text="t('documentFamilies.tableLayout')"
            data-test="tf-table-layout"
          />
          <template v-else>
            <div class="text-caption text-medium-emphasis">
              {{ t('documentFamilies.variables') }}
            </div>
            <div style="max-block-size: 140px; overflow-y: auto;">
              <VChip
                v-for="v in data.variables"
                :key="v.key"
                size="x-small"
                variant="outlined"
                class="cursor-pointer me-1 mb-1"
                @click="insertVar(v.key)"
              >
                {{ v.label }}
              </VChip>
            </div>
            <ContractEditor
              ref="editorRef"
              v-model="body"
              data-test="tf-body"
            />
          </template>
          <div
            v-if="error"
            class="text-error text-body-2"
            role="alert"
            data-test="tf-error"
          >
            {{ error }}
          </div>
        </VCardText>
        <VCardActions>
          <VBtn
            variant="text"
            :disabled="busy"
            @click="editing = null"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VSpacer />
          <VBtn
            variant="tonal"
            :disabled="busy"
            data-test="tf-editor-preview"
            @click="preview(editing.id)"
          >
            {{ t('documentFamilies.preview') }}
          </VBtn>
          <VBtn
            v-if="!tableLayout(body)"
            variant="tonal"
            :loading="busy"
            data-test="tf-save"
            @click="save"
          >
            {{ t('documentFamilies.save') }}
          </VBtn>
          <VBtn
            color="primary"
            variant="flat"
            :disabled="busy || tableLayout(body)"
            data-test="tf-publish"
            @click="publish"
          >
            {{ t('documentFamilies.publish') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VCardText>

    <VDialog
      v-model="previewOpen"
      max-width="860"
    >
      <VCard :title="t('documentFamilies.previewTitle')">
        <VCardText>
          <iframe
            :srcdoc="previewHtml"
            sandbox=""
            :title="t('documentFamilies.previewTitle')"
            style="inline-size: 100%; block-size: 70vh; border: 0;"
            data-test="tf-preview-frame"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="previewOpen = false"
          >
            {{ t('common.close') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </VCard>
</template>
