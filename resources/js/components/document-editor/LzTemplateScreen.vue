<script setup>
// MF-5 — the ONE screen of a document template (Platform, JobDomain, Company ; contracts first) : full page, the Core
// document editor, no drawer. A draft saves itself (a second after the last keystroke, one request at a time, nothing
// lost on leaving) ; a published version is read as it is and changes through a new version. The preview is the PDF
// itself (same renderer as the generated document). The host gives an adapter : where the template lives and its rules.
import LzDocumentEditor from './LzDocumentEditor.vue'
import { fieldCatalogue } from './fieldCatalogue'
import { useAppToast } from '@/composables/useAppToast'

const props = defineProps({
  templateId: { type: Number, required: true },
  // { load(id), variables(), save(id, payload), publish(id), newVersion(id), preview(id, doc) → Blob,
  //   editPath(id), backTo, canManage, clauses?, properties?: [{ key, label }] — simple text properties of the template }
  adapter: { type: Object, required: true },
})

const router = useRouter()
const { t, locale } = useI18n()
const { toast } = useAppToast()

const id = computed(() => props.templateId)
const tpl = ref(null)
const doc = ref({ body_html: '', header_html: '', footer_html: '' })
const name = ref('')
const properties = ref({})
const showProperties = ref(false)
const fields = ref([])
const state = ref('idle') // idle | dirty | saving | saved | error
const savedAt = ref(null)
const loadError = ref(false)

const isDraft = computed(() => tpl.value?.status === 'draft')

// loading fills the screen : never a change (only a person's edit saves — opening a template mutates nothing)
let loading = false

const load = async () => {
  loading = true
  try {
    const [full, vars] = await Promise.all([props.adapter.load(id.value), props.adapter.variables().catch(() => [])])

    tpl.value = full
    name.value = full.name
    properties.value = Object.fromEntries((props.adapter.properties || []).map(p => [p.key, full[p.key] ?? '']))
    doc.value = { body_html: full.body_html || '', header_html: full.header_html || '', footer_html: full.footer_html || '' }
    fields.value = fieldCatalogue(vars, t)
    state.value = 'idle'
    await nextTick()
  }
  catch { loadError.value = true }
  finally { loading = false }
}

onMounted(load)
watchEffect(() => { if (tpl.value) document.title = `${tpl.value.name} · ${t('docEditor.pageTitle')} · Leezr` })

// the contract types its conditional clauses cover : one marker per type
const clauses = computed(() => (props.adapter.clauses === false ? [] : ['cdi', 'cdd', 'stage', 'alternance']).map(c => ({
  token: `#if contract.contract_type == ${c}`,
  label: t('docEditor.clause.equals', { field: fields.value.find(f => f.key === 'contract.contract_type_label')?.label || t('docEditor.clause.other'), value: c.toUpperCase() }),
})))

// ── autosave : one request at a time, the last state always wins, nothing lost on leaving ──
let timer = null
let pending = null

const save = async () => {
  if (!isDraft.value)
    return
  clearTimeout(timer)
  if (state.value === 'saving') {
    pending = true

    return
  }
  state.value = 'saving'
  try {
    await props.adapter.save(id.value, { name: name.value, ...properties.value, ...doc.value })
    savedAt.value = new Date()
    state.value = pending ? 'dirty' : 'saved'
  }
  catch (e) {
    state.value = 'error'
    toast(e?.data?.message || t('docEditor.saveFailed'), 'error')
  }
  if (pending) {
    pending = null
    save()
  }
}

const changed = () => {
  if (loading || !isDraft.value)
    return
  state.value = 'dirty'
  clearTimeout(timer)
  timer = setTimeout(save, 1000)
}

watch(doc, changed, { deep: true })
watch(properties, changed, { deep: true })
watch(name, changed)

const unsaved = computed(() => ['dirty', 'saving', 'error'].includes(state.value))
const beforeUnload = e => { if (unsaved.value) { e.preventDefault(); e.returnValue = '' } }

onMounted(() => window.addEventListener('beforeunload', beforeUnload))
onBeforeUnmount(() => { window.removeEventListener('beforeunload', beforeUnload); clearTimeout(timer) })
onBeforeRouteLeave(async () => {
  if (state.value === 'dirty')
    await save()

  return state.value !== 'error' || window.confirm(t('docEditor.leaveUnsaved'))
})

const stateLabel = computed(() => ({
  dirty: t('docEditor.state.dirty'),
  saving: t('docEditor.state.saving'),
  saved: savedAt.value ? t('docEditor.state.saved', { time: savedAt.value.toLocaleTimeString(locale.value, { hour: '2-digit', minute: '2-digit' }) }) : '',
  error: t('docEditor.state.error'),
}[state.value] || ''))

// ── preview : the PDF itself, beside the sheet ──
const previewUrl = ref(null)
const previewing = ref(false)

// ── MF-5 review assistant : suggestions only, the person inserts or ignores each one ──
const editorRef = ref(null)
const suggestions = ref(null)
const reviewing = ref(false)
const reviewAvailable = ref(false)

onMounted(async () => {
  if (props.adapter.reviewStatus)
    reviewAvailable.value = !!(await props.adapter.reviewStatus().catch(() => null))?.available
})

const review = async () => {
  reviewing.value = true
  previewUrl.value = null
  try {
    const labels = Object.fromEntries(fields.value.map(f => [f.key, f.label]))
    const res = await props.adapter.review(id.value, doc.value, labels)

    suggestions.value = (res?.data || []).map((s, i) => ({ ...s, i, done: false }))
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { reviewing.value = false }
}

const acceptSuggestion = s => { editorRef.value?.insertText(s.proposed_text); s.done = true }
const dropSuggestion = s => { suggestions.value = suggestions.value.filter(x => x !== s) }

const preview = async () => {
  previewing.value = true
  try {
    if (state.value === 'dirty')
      await save()
    const blob = await props.adapter.preview(id.value, doc.value)

    if (previewUrl.value)
      URL.revokeObjectURL(previewUrl.value)
    previewUrl.value = URL.createObjectURL(blob)
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { previewing.value = false }
}

onBeforeUnmount(() => { if (previewUrl.value) URL.revokeObjectURL(previewUrl.value) })

// ── lifecycle ──
const busy = ref(false)

const act = async (fn, ok, then) => {
  busy.value = true
  try {
    if (state.value === 'dirty')
      await save()
    const res = await fn()

    toast(ok, 'success')
    await then?.(res)
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = false }
}

const publish = () => act(() => props.adapter.publish(id.value), t('contractTpl.published'), load)
const newVersion = () => act(() => props.adapter.newVersion(id.value), t('contractTpl.versioned'), res => router.replace(props.adapter.editPath(res.id)))

watch(id, load)

const canManage = computed(() => props.adapter.canManage !== false)
</script>

<template>
  <div
    class="lz-tpl"
    data-test="doc-template-page"
  >
    <VAlert
      v-if="loadError"
      type="error"
      variant="tonal"
    >
      {{ t('docEditor.loadFailed') }}
    </VAlert>

    <template v-else-if="tpl">
      <header class="lz-tpl__head">
        <RouterLink
          :to="adapter.backTo"
          class="lz-tpl__back"
        >
          <VIcon
            icon="tabler-arrow-left"
            size="16"
          />
          {{ t('docEditor.back') }}
        </RouterLink>
        <div class="lz-tpl__title-row">
          <input
            v-model="name"
            class="lz-tpl__name"
            :readonly="!isDraft"
            :aria-label="t('docEditor.name')"
            data-test="doc-template-name"
          >
          <span
            class="lz-tag"
            :class="{ 'lz-tag--accent': tpl.status === 'published', 'lz-tag--warn': tpl.status === 'draft' }"
          >{{ t(`docEditor.status.${tpl.status}`) }} · v{{ tpl.version }}</span>
          <span
            class="lz-tpl__state"
            role="status"
            aria-live="polite"
            data-test="doc-template-state"
          >{{ stateLabel }}</span>
          <VSpacer />
          <VBtn
            v-if="adapter.review && reviewAvailable && canManage && isDraft"
            variant="text"
            prepend-icon="tabler-sparkles"
            :loading="reviewing"
            data-test="doc-template-review"
            @click="review"
          >
            {{ t('docEditor.review.action') }}
          </VBtn>
          <VBtn
            variant="text"
            prepend-icon="tabler-file-type-pdf"
            :loading="previewing"
            data-test="doc-template-preview"
            @click="preview"
          >
            {{ t('docEditor.preview') }}
          </VBtn>
          <VBtn
            v-if="canManage && isDraft"
            color="primary"
            :loading="busy"
            data-test="doc-template-publish"
            @click="publish"
          >
            {{ t('contractTpl.publish') }}
          </VBtn>
          <VBtn
            v-else-if="canManage && tpl.status === 'published'"
            color="primary"
            variant="tonal"
            :loading="busy"
            data-test="doc-template-new-version"
            @click="newVersion"
          >
            {{ t('contractTpl.newVersion') }}
          </VBtn>
        </div>
        <div
          v-if="adapter.properties?.length"
          class="mt-1"
        >
          <button
            type="button"
            class="lz-disclosure"
            :aria-expanded="showProperties"
            data-test="doc-template-properties"
            @click="showProperties = !showProperties"
          >
            <VIcon
              :icon="showProperties ? 'tabler-chevron-down' : 'tabler-chevron-right'"
              size="16"
            />
            {{ t('docEditor.properties') }}
          </button>
          <div
            v-if="showProperties"
            class="lz-tpl__props"
          >
            <AppTextField
              v-for="p in adapter.properties"
              :key="p.key"
              v-model="properties[p.key]"
              :label="p.label"
              :readonly="!isDraft"
              density="compact"
            />
          </div>
        </div>
        <p
          v-if="!isDraft"
          class="lz-tpl__note"
        >
          {{ t('docEditor.immutable') }}
        </p>
      </header>

      <div
        class="lz-tpl__work"
        :class="{ 'lz-tpl__work--preview': previewUrl || suggestions }"
      >
        <LzDocumentEditor
          ref="editorRef"
          v-model="doc"
          :fields="fields"
          :clauses="clauses"
          :readonly="!isDraft"
          :hide-fields="!!previewUrl || !!suggestions"
          @error="m => toast(m, 'warning')"
        />
        <section
          v-if="suggestions && !previewUrl"
          class="lz-tpl__preview lz-tpl__review"
          :aria-label="t('docEditor.review.title')"
          data-test="doc-template-review-panel"
        >
          <div class="lz-tpl__preview-head">
            <span>{{ t('docEditor.review.title') }}</span>
            <VBtn
              icon="tabler-x"
              size="small"
              variant="text"
              :aria-label="t('common.close')"
              @click="suggestions = null"
            />
          </div>
          <div class="lz-tpl__review-body">
            <p class="lz-tpl__review-note">
              {{ t('docEditor.review.note') }}
            </p>
            <p
              v-if="!suggestions.length"
              class="lz-tpl__review-note"
              data-test="doc-template-review-empty"
            >
              {{ t('docEditor.review.none') }}
            </p>
            <article
              v-for="s in suggestions"
              :key="s.i"
              class="lz-tpl__sugg"
              :class="{ 'lz-tpl__sugg--done': s.done }"
              :data-test="`doc-template-suggestion-${s.i}`"
            >
              <span class="lz-tpl__sugg-kind">{{ t(`docEditor.review.kind.${s.kind}`) }}</span>
              <h4>{{ s.title }}</h4>
              <p v-if="s.detail">
                {{ s.detail }}
              </p>
              <blockquote v-if="s.proposed_text">
                {{ s.proposed_text }}
              </blockquote>
              <div class="d-flex gap-2 mt-2">
                <VBtn
                  v-if="s.proposed_text && !s.done"
                  size="small"
                  color="primary"
                  variant="flat"
                  :data-test="`doc-template-suggestion-insert-${s.i}`"
                  @click="acceptSuggestion(s)"
                >
                  {{ t('docEditor.review.insert') }}
                </VBtn>
                <span
                  v-else-if="s.done"
                  class="lz-tpl__review-note"
                >{{ t('docEditor.review.inserted') }}</span>
                <VBtn
                  size="small"
                  variant="text"
                  :data-test="`doc-template-suggestion-drop-${s.i}`"
                  @click="dropSuggestion(s)"
                >
                  {{ t('docEditor.review.ignore') }}
                </VBtn>
              </div>
            </article>
          </div>
        </section>
        <section
          v-if="previewUrl"
          class="lz-tpl__preview"
          :aria-label="t('docEditor.preview')"
        >
          <div class="lz-tpl__preview-head">
            <span>{{ t('docEditor.previewTitle') }}</span>
            <VBtn
              icon="tabler-x"
              size="small"
              variant="text"
              :aria-label="t('common.close')"
              @click="previewUrl = null"
            />
          </div>
          <iframe
            :src="previewUrl"
            :title="t('docEditor.previewTitle')"
            data-test="doc-template-preview-frame"
          />
        </section>
      </div>
    </template>

    <VSkeletonLoader
      v-else
      type="heading, image"
    />
  </div>
</template>

<style lang="scss" scoped>
.lz-tpl {
  display: flex;
  flex-direction: column;
  block-size: calc(100dvh - 7rem);
  min-block-size: 32rem;

  &__head { padding-block-end: 0.75rem; }

  &__back {
    display: inline-flex;
    align-items: center;
    color: rgb(var(--v-theme-primary));
    font-size: 0.75rem;
    font-weight: 600;
    gap: 0.25rem;
    letter-spacing: 0.06em;
    text-transform: uppercase;
  }

  &__title-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.75rem;
    margin-block-start: 0.25rem;
  }

  &__name {
    border-radius: 6px;
    color: rgb(var(--v-theme-on-surface));
    font-size: 1.5rem;
    font-weight: 700;
    inline-size: min(32rem, 100%);
    outline: none;
    padding-block: 0.125rem;
    padding-inline: 0.25rem;
    margin-inline-start: -0.25rem;

    &:not([readonly]):hover, &:focus-visible { background: rgba(var(--v-theme-on-surface), 0.05); }
  }

  &__props {
    display: grid;
    gap: 0.75rem;
    grid-template-columns: repeat(auto-fill, minmax(12rem, 1fr));
    margin-block: 0.5rem;
    max-inline-size: 48rem;
  }

  &__state { color: rgba(var(--v-theme-on-surface), 0.6); font-size: 0.8125rem; }
  &__note { color: rgba(var(--v-theme-on-surface), 0.65); font-size: 0.875rem; margin: 0.25rem 0 0; }

  &__work {
    display: grid;
    flex: 1;
    border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    border-radius: 8px;
    grid-template-columns: minmax(0, 1fr);
    min-block-size: 0;
    overflow: hidden;

    &--preview { grid-template-columns: minmax(0, 1fr) minmax(0, 0.8fr); }

    > :first-child { min-block-size: 0; }
  }

  &__preview {
    display: flex;
    flex-direction: column;
    border-inline-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));

    iframe { flex: 1; border: 0; inline-size: 100%; }
  }

  &__preview-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding-block: 0.25rem;
    padding-inline: 0.75rem;
    font-size: 0.8125rem;
    font-weight: 600;
  }

  @media (max-width: 960px) {
    block-size: auto;

    &__work--preview { grid-template-columns: minmax(0, 1fr); }
    &__preview iframe { min-block-size: 70vh; }
  }
}

.lz-tpl__review-body { overflow: auto; padding: 0.75rem 1rem 1rem; }
.lz-tpl__review-note { margin: 0 0 0.75rem; color: rgba(var(--v-theme-on-surface), 0.7); font-size: 0.8125rem; }
.lz-tpl__sugg { padding: 0.75rem 0; border-block-start: 1px solid rgba(var(--v-theme-on-surface), 0.08); }
.lz-tpl__sugg h4 { margin: 0.25rem 0; font-size: 0.9375rem; font-weight: 600; }
.lz-tpl__sugg p { margin: 0; color: rgba(var(--v-theme-on-surface), 0.78); font-size: 0.875rem; }
.lz-tpl__sugg blockquote { margin: 0.5rem 0 0; padding: 0.5rem 0.75rem; border-inline-start: 3px solid rgb(var(--v-theme-primary)); border-radius: 4px; background: rgba(var(--v-theme-primary), 0.06); font-size: 0.875rem; }
.lz-tpl__sugg--done { opacity: 0.6; }
.lz-tpl__sugg-kind { color: rgba(var(--v-theme-on-surface), 0.7); font-size: 0.75rem; font-weight: 500; }
</style>
