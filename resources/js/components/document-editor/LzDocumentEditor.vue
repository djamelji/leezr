<script setup>
// MF-5 — the ONE Core document editor (contracts first, then amendments, attestations, letters). The page IS the
// editor : an A4 sheet whose margins and fonts are the PDF's, an editable header and footer repeated on every page,
// fields shown as chips with readable names, conditional clauses as readable markers. Nothing technical is typed or
// shown. The host page saves (autosave) and previews ; this component only edits { body_html, header_html, footer_html }.
import { useEditor, EditorContent } from '@tiptap/vue-3'
import { StarterKit } from '@tiptap/starter-kit'
import { Placeholder } from '@tiptap/extension-placeholder'
import { Underline } from '@tiptap/extension-underline'
import { TextAlign } from '@tiptap/extension-text-align'
import { TextStyle } from '@tiptap/extension-text-style'
import { FontFamily } from '@tiptap/extension-font-family'
import { Color } from '@tiptap/extension-color'
import { Image } from '@tiptap/extension-image'
import { Table } from '@tiptap/extension-table'
import { TableRow } from '@tiptap/extension-table-row'
import { TableCell } from '@tiptap/extension-table-cell'
import { TableHeader } from '@tiptap/extension-table-header'
import { DocClause, DocField, PageBreak, tokensToNodes } from './extensions'

const props = defineProps({
  modelValue: { type: Object, required: true }, // { body_html, header_html, footer_html }
  fields: { type: Array, default: () => [] }, // [{ key, label, group }]
  clauses: { type: Array, default: () => [] }, // [{ token: '#if contract.contract_type == cdd', label }]
  readonly: { type: Boolean, default: false },
  hideFields: { type: Boolean, default: false },
  zones: { type: Boolean, default: true }, // header and footer of the page (a body-only document has none) // the host shows something else beside the sheet (the PDF preview)
})

const emit = defineEmits(['update:modelValue', 'error'])
const { t } = useI18n()

const labels = computed(() => Object.fromEntries(props.fields.map(f => [f.key, f.label])))
const fieldLabel = key => labels.value[key] || t('docEditor.unknownField')

const clauseLabel = token => {
  if (token === 'else')
    return t('docEditor.clause.else')
  if (token === '/if')
    return t('docEditor.clause.end')
  const known = props.clauses.find(c => c.token === token)
  if (known)
    return known.label
  const expr = token.replace(/^#if\s+/, '')
  let m = expr.match(/^([\w.]+)\s*(==|!=)\s*(.+)$/)
  if (m)
    return t(m[2] === '==' ? 'docEditor.clause.equals' : 'docEditor.clause.differs', { field: fieldLabel(m[1]), value: m[3].replace(/["']/g, '').toUpperCase() })
  m = expr.match(/^([\w.]+)\s+in\s+(.+)$/)
  if (m)
    return t('docEditor.clause.among', { field: fieldLabel(m[1]), values: m[2].split(',').map(v => v.trim().toUpperCase()).join(', ') })
  m = expr.match(/^(!?)([\w.]+)$/)
  if (m)
    return t(m[1] ? 'docEditor.clause.empty' : 'docEditor.clause.filled', { field: fieldLabel(m[2]) })

  return t('docEditor.clause.other')
}

const FONTS = [
  { title: 'Sans', value: 'DejaVu Sans' },
  { title: 'Serif', value: 'DejaVu Serif' },
  { title: 'Times', value: 'Times' },
  { title: 'Helvetica', value: 'Helvetica' },
  { title: 'Courier', value: 'Courier' },
]

const make = (part, placeholder, extra = []) => useEditor({
  content: tokensToNodes(props.modelValue[part] || ''),
  editable: !props.readonly,
  extensions: [
    StarterKit.configure({ heading: { levels: [1, 2, 3] } }),
    Underline, TextStyle, FontFamily, Color,
    TextAlign.configure({ types: ['heading', 'paragraph'] }),
    Placeholder.configure({ placeholder }),
    DocField.configure({ labelFor: fieldLabel }),
    DocClause.configure({ labelFor: clauseLabel }),
    ...extra,
  ],
  onFocus: () => { active.value = part },
  onUpdate: ({ editor }) => emit('update:modelValue', { ...props.modelValue, [part]: editor.getHTML() }),
})

const active = ref('body_html')

const editors = {
  header_html: make('header_html', t('docEditor.headerPlaceholder')),
  body_html: make('body_html', t('docEditor.bodyPlaceholder'), [
    Table.configure({ resizable: false }), TableRow, TableHeader, TableCell, PageBreak, Image.configure({ inline: false }),
  ]),
  footer_html: make('footer_html', t('docEditor.footerPlaceholder')),
}

const ed = computed(() => editors[active.value]?.value)
const body = computed(() => editors.body_html.value)

// the host replaced the document (another version, a reload) : reload the sheets without losing the cursor otherwise
watch(() => props.modelValue, val => {
  for (const [part, e] of Object.entries(editors)) {
    if (e.value && !e.value.isFocused && e.value.getHTML() !== (val[part] || ''))
      e.value.commands.setContent(tokensToNodes(val[part] || ''), false)
  }
})
watch(() => props.readonly, ro => Object.values(editors).forEach(e => e.value?.setEditable(!ro)))
onBeforeUnmount(() => Object.values(editors).forEach(e => e.value?.destroy()))

const run = fn => { if (ed.value) fn(ed.value.chain().focus()).run() }
const is = (name, attrs) => !!ed.value?.isActive(name, attrs)

const blockStyle = computed({
  get: () => (is('heading', { level: 1 }) ? 'h1' : is('heading', { level: 2 }) ? 'h2' : is('heading', { level: 3 }) ? 'h3' : 'p'),
  set: v => run(c => (v === 'p' ? c.setParagraph() : c.setHeading({ level: Number(v.slice(1)) }))),
})

const STYLES = computed(() => [
  { value: 'p', title: t('docEditor.style.text') },
  { value: 'h1', title: t('docEditor.style.title') },
  { value: 'h2', title: t('docEditor.style.section') },
  { value: 'h3', title: t('docEditor.style.subsection') },
])

const font = computed({
  get: () => ed.value?.getAttributes('textStyle')?.fontFamily || null,
  set: v => run(c => (v ? c.setFontFamily(v) : c.unsetFontFamily())),
})

// ── fields panel ──
const search = ref('')

const groups = computed(() => {
  const q = search.value.trim().toLowerCase()
  const out = new Map()
  for (const f of props.fields) {
    if (f.hidden || (q && !`${f.label} ${f.group || ''}`.toLowerCase().includes(q)))
      continue
    const g = f.group || t('docEditor.fieldsOther')
    if (!out.has(g))
      out.set(g, [])
    out.get(g).push(f)
  }

  return [...out.entries()]
})

const insertField = key => run(c => c.insertContent([{ type: 'docField', attrs: { key } }, { type: 'text', text: ' ' }]))

const insertClause = token => run(c => c.insertContent([
  { type: 'docClause', attrs: { token } }, { type: 'text', text: ' … ' }, { type: 'docClause', attrs: { token: '/if' } },
]))

// ── image / logo (embedded in the document, no external link) ──
const fileInput = ref(null)

const onImage = e => {
  const file = e.target.files?.[0]

  e.target.value = ''
  if (!file || !/^image\/(png|jpeg)$/.test(file.type) || file.size > 500 * 1024)
    return emit('error', t('docEditor.imageRule'))
  const reader = new FileReader()

  reader.onload = () => run(c => c.setImage({ src: reader.result, alt: file.name }))
  reader.readAsDataURL(file)
}

// MF-5 — an assistant suggestion accepted by the person : a plain paragraph at the cursor of the body
const insertText = text => body.value?.chain().focus().insertContent({ type: 'paragraph', content: [{ type: 'text', text }] }).run()

defineExpose({ insertField, insertText, focus: () => body.value?.commands.focus() })
</script>

<template>
  <div
    class="lz-doc"
    :class="{ 'lz-doc--readonly': readonly || hideFields }"
    :style="{ '--lz-break-label': `'${t('docEditor.pageBreak')}'` }"
  >
    <!-- toolbar : one row, the most used first ; it acts on the part being edited (header, body or footer) -->
    <div
      v-if="!readonly && ed"
      class="lz-doc__toolbar"
      role="toolbar"
      :aria-label="t('docEditor.toolbar')"
      data-test="doc-editor-toolbar"
    >
      <AppSelect
        v-model="blockStyle"
        :items="STYLES"
        density="compact"
        class="lz-doc__select"
        :aria-label="t('docEditor.styleLabel')"
      />
      <AppSelect
        v-model="font"
        :items="FONTS"
        density="compact"
        class="lz-doc__select"
        :placeholder="t('docEditor.font')"
        :aria-label="t('docEditor.font')"
        clearable
      />
      <span class="lz-doc__sep" />
      <VBtn
        v-for="b in [
          { k: 'bold', i: 'tabler-bold', a: c => c.toggleBold() },
          { k: 'italic', i: 'tabler-italic', a: c => c.toggleItalic() },
          { k: 'underline', i: 'tabler-underline', a: c => c.toggleUnderline() },
        ]"
        :key="b.k"
        :icon="b.i"
        size="small"
        :variant="is(b.k) ? 'tonal' : 'text'"
        :aria-label="t(`docEditor.${b.k}`)"
        :aria-pressed="is(b.k)"
        @click="run(b.a)"
      />
      <span class="lz-doc__sep" />
      <VBtn
        v-for="al in ['left', 'center', 'right', 'justify']"
        :key="al"
        :icon="`tabler-align-${al === 'justify' ? 'justified' : al}`"
        size="small"
        :variant="is({ textAlign: al }) ? 'tonal' : 'text'"
        :aria-label="t(`docEditor.align.${al}`)"
        @click="run(c => c.setTextAlign(al))"
      />
      <span class="lz-doc__sep" />
      <VBtn
        icon="tabler-list"
        size="small"
        :variant="is('bulletList') ? 'tonal' : 'text'"
        :aria-label="t('docEditor.bullets')"
        @click="run(c => c.toggleBulletList())"
      />
      <VBtn
        icon="tabler-list-numbers"
        size="small"
        :variant="is('orderedList') ? 'tonal' : 'text'"
        :aria-label="t('docEditor.numbers')"
        @click="run(c => c.toggleOrderedList())"
      />
      <template v-if="active === 'body_html'">
        <span class="lz-doc__sep" />
        <VBtn
          icon="tabler-table-plus"
          size="small"
          variant="text"
          :aria-label="t('docEditor.table')"
          data-test="doc-editor-table"
          @click="run(c => c.insertTable({ rows: 3, cols: 2, withHeaderRow: false }))"
        />
        <template v-if="is('table')">
          <VBtn
            icon="tabler-row-insert-bottom"
            size="small"
            variant="text"
            :aria-label="t('docEditor.addRow')"
            @click="run(c => c.addRowAfter())"
          />
          <VBtn
            icon="tabler-column-insert-right"
            size="small"
            variant="text"
            :aria-label="t('docEditor.addColumn')"
            @click="run(c => c.addColumnAfter())"
          />
          <VBtn
            icon="tabler-table-minus"
            size="small"
            variant="text"
            :aria-label="t('docEditor.deleteTable')"
            @click="run(c => c.deleteTable())"
          />
        </template>
        <VBtn
          icon="tabler-photo"
          size="small"
          variant="text"
          :aria-label="t('docEditor.image')"
          @click="fileInput?.click()"
        />
        <VBtn
          icon="tabler-page-break"
          size="small"
          variant="text"
          :aria-label="t('docEditor.pageBreak')"
          @click="run(c => c.setPageBreak())"
        />
        <input
          ref="fileInput"
          type="file"
          accept="image/png,image/jpeg"
          hidden
          @change="onImage"
        >
      </template>
      <span class="lz-doc__sep" />
      <VBtn
        icon="tabler-arrow-back-up"
        size="small"
        variant="text"
        :disabled="!ed.can().undo()"
        :aria-label="t('docEditor.undo')"
        @click="run(c => c.undo())"
      />
      <VBtn
        icon="tabler-arrow-forward-up"
        size="small"
        variant="text"
        :disabled="!ed.can().redo()"
        :aria-label="t('docEditor.redo')"
        @click="run(c => c.redo())"
      />
    </div>

    <div class="lz-doc__work">
      <!-- the sheet : A4, the PDF's margins and font -->
      <div class="lz-doc__canvas">
        <article
          class="lz-doc__sheet"
          data-test="doc-editor-sheet"
        >
          <header
            v-if="zones"
            class="lz-doc__zone lz-doc__zone--header"
            :aria-label="t('docEditor.header')"
          >
            <span class="lz-doc__zone-label">{{ t('docEditor.header') }}</span>
            <EditorContent :editor="editors.header_html.value" />
          </header>
          <EditorContent
            class="lz-doc__body"
            :editor="body"
            data-test="doc-editor-body"
          />
          <footer
            v-if="zones"
            class="lz-doc__zone lz-doc__zone--footer"
            :aria-label="t('docEditor.footer')"
          >
            <span class="lz-doc__zone-label">{{ t('docEditor.footer') }}</span>
            <EditorContent :editor="editors.footer_html.value" />
          </footer>
        </article>
      </div>

      <!-- fields : readable names, grouped ; a click inserts the field where the cursor is -->
      <aside
        v-if="!readonly && !hideFields"
        class="lz-doc__fields"
        :aria-label="t('docEditor.fields')"
        data-test="doc-editor-fields"
      >
        <h2 class="lz-doc__fields-title">
          {{ t('docEditor.fields') }}
        </h2>
        <p class="lz-doc__fields-hint">
          {{ t('docEditor.fieldsHint') }}
        </p>
        <AppTextField
          v-model="search"
          density="compact"
          prepend-inner-icon="tabler-search"
          :placeholder="t('docEditor.fieldsSearch')"
          clearable
        />
        <div
          v-for="[group, list] in groups"
          :key="group"
          class="lz-doc__group"
        >
          <div class="lz-doc__group-label">
            {{ group }}
          </div>
          <button
            v-for="f in list"
            :key="f.key"
            type="button"
            class="lz-doc__field-btn"
            :data-test="`doc-field-${f.key}`"
            @mousedown.prevent
            @click="insertField(f.key)"
          >
            {{ f.label }}
          </button>
        </div>
        <template v-if="clauses.length">
          <div class="lz-doc__group-label mt-4">
            {{ t('docEditor.clauses') }}
          </div>
          <button
            v-for="c in clauses"
            :key="c.token"
            type="button"
            class="lz-doc__field-btn lz-doc__field-btn--clause"
            @mousedown.prevent
            @click="insertClause(c.token)"
          >
            {{ c.label }}
          </button>
        </template>
      </aside>
    </div>
  </div>
</template>

<style lang="scss">
// the sheet mirrors DocumentPdfGenerator : A4, margins 20/15/25 mm, DejaVu Sans 11pt
.lz-doc {
  display: flex;
  flex-direction: column;
  block-size: 100%;
  min-block-size: 0;

  &__toolbar {
    position: sticky;
    z-index: 2;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    padding-block: 0.375rem;
    padding-inline: 0.5rem;
    background: rgb(var(--v-theme-surface));
    border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    gap: 0.125rem;
    inset-block-start: 0;
  }

  &__select { flex: 0 0 9.5rem; }

  &__sep {
    block-size: 1.25rem;
    border-inline-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    margin-inline: 0.375rem;
  }

  &__work {
    display: grid;
    flex: 1;
    grid-template-columns: minmax(0, 1fr) 17rem;
    min-block-size: 0;
  }

  &--readonly &__work { grid-template-columns: minmax(0, 1fr); }

  &__canvas {
    overflow: auto;
    padding: 2rem 1rem 4rem;
    background: rgba(var(--v-theme-on-surface), 0.04);
  }

  &__sheet {
    display: flex;
    flex-direction: column;
    box-sizing: border-box;
    padding: 12mm 15mm 10mm;
    margin-inline: auto;
    background: #fff;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 8%), 0 8px 24px rgba(0, 0, 0, 6%);
    color: #333;
    font-family: "DejaVu Sans", "Helvetica Neue", Arial, sans-serif;
    font-size: 11pt;
    inline-size: 210mm;
    line-height: 1.5;
    max-inline-size: 100%;
    min-block-size: 297mm;
  }

  &__zone {
    position: relative;
    border-radius: 4px;
    font-size: 9pt;
    min-block-size: 8mm;
    outline: 1px dashed transparent;
    transition: outline-color 0.15s;

    &:hover, &:focus-within { outline-color: rgba(var(--v-theme-primary), 0.35); }
    &--header { margin-block-end: 8mm; }
    &--footer { margin-block-start: auto; padding-block-start: 8mm; color: #888; font-size: 9pt; text-align: center; }
  }

  &__zone-label {
    position: absolute;
    color: rgb(var(--v-theme-primary));
    font-family: inherit;
    font-size: 0.6875rem;
    inset-block-start: -1.1rem;
    inset-inline-start: 0;
    opacity: 0;
    transition: opacity 0.15s;
  }

  &__zone:hover &__zone-label, &__zone:focus-within &__zone-label { opacity: 1; }

  &__body { flex: 1; }

  .ProseMirror {
    min-block-size: 2em;
    outline: none;

    // the PDF renderer's defaults (dompdf) : what is seen is what is printed
    p, ul, ol { margin-block: 1em; }
    h1 { font-size: 2em; font-weight: 700; margin-block: 0.67em; }
    h2 { font-size: 1.5em; font-weight: 700; margin-block: 0.83em; }
    h3 { font-size: 1.17em; font-weight: 700; margin-block: 1em; }
    ul, ol { padding-inline-start: 40px; }
    > :first-child { margin-block-start: 0; }

    p.is-editor-empty:first-child::before {
      block-size: 0;
      color: #9a9aa0;
      content: attr(data-placeholder);
      float: inline-start;
      pointer-events: none;
    }

    table { border-collapse: collapse; inline-size: 100%; table-layout: fixed; }
    // tables print without borders (signature blocks, layouts) : a dashed guide while editing only
    td, th { padding: 6px 8px; border: 1px dashed #dcdce2; text-align: start; vertical-align: top; }
    img { max-block-size: 40mm; max-inline-size: 100%; }

    [data-page-break] {
      position: relative;
      block-size: 0;
      border-block-start: 1px dashed #b5b5bd;
      margin-block: 1.25em;

      &::after {
        position: absolute;
        padding: 0 0.5em;
        background: #fff;
        color: #8a8a92;
        content: var(--lz-break-label);
        font-size: 8pt;
        inset-block-start: -0.7em;
        inset-inline-start: 50%;
        transform: translateX(-50%);
      }
    }
  }

  .lz-doc-field {
    display: inline-block;
    padding: 0 0.35em;
    border-radius: 4px;
    background: rgba(var(--v-theme-primary), 0.1);
    color: rgb(var(--v-theme-primary));
    cursor: grab;
    font-weight: 500;
    white-space: nowrap;

    &.ProseMirror-selectednode { outline: 2px solid rgb(var(--v-theme-primary)); }
  }

  .lz-doc-clause {
    padding: 0 0.35em;
    border-radius: 4px;
    background: rgba(var(--v-theme-warning), 0.14);
    color: rgb(var(--v-theme-warning));
    font-family: inherit;
    font-size: 0.75rem;
    font-weight: 600;
    vertical-align: middle;

    &.ProseMirror-selectednode { outline: 2px solid rgb(var(--v-theme-warning)); }
  }

  &__fields {
    overflow: auto;
    padding: 1rem;
    border-inline-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  }

  &__fields-title { font-size: 0.9375rem; font-weight: 600; }
  &__fields-hint { color: rgba(var(--v-theme-on-surface), 0.6); font-size: 0.8125rem; margin-block: 0.25rem 0.75rem; }

  &__group { margin-block-start: 1rem; }

  &__group-label {
    color: rgba(var(--v-theme-on-surface), 0.55);
    font-size: 0.6875rem;
    font-weight: 600;
    letter-spacing: 0.06em;
    margin-block-end: 0.25rem;
    text-transform: uppercase;
  }

  &__field-btn {
    display: block;
    padding: 0.3rem 0.5rem;
    border-radius: 6px;
    font-size: 0.875rem;
    inline-size: 100%;
    text-align: start;

    &:hover { background: rgba(var(--v-theme-primary), 0.08); }
    &:focus-visible { outline: 2px solid rgb(var(--v-theme-primary)); }
    &:active { transform: scale(0.98); }
    &--clause { color: rgb(var(--v-theme-warning)); }
  }

  @media (max-width: 960px) {
    &__work { grid-template-columns: minmax(0, 1fr); }
    &__fields { border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); border-inline-start: 0; }
    &__canvas { padding: 1rem 0.5rem; }
    &__sheet { padding: 8mm 6mm; min-block-size: auto; }
  }
}
</style>
