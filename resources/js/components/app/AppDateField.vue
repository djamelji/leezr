<script setup>
// C3.1-UX (ADR-907) — the application date field : composes the Vuexy AppDateTimePicker (stock, @core untouched) with
// one shared configuration (utils/dateFieldConfig) : ISO value, readable localised display, keyboard entry, calendar in
// the person's language starting on Monday, min / max bounds with a translated message. `config` keeps the
// screen-specific options (applied last).
import { French } from 'flatpickr/dist/l10n/fr.js'
import { Arabic } from 'flatpickr/dist/l10n/ar.js'
import { dateFieldConfig, isoDateBefore } from '@/utils/dateFieldConfig'

defineOptions({ inheritAttrs: false })

const props = defineProps({
  mode: { type: String, default: 'date' }, // date | datetime | month
  min: { type: String, default: null },
  max: { type: String, default: null },
  config: { type: Object, default: () => ({}) },
  rules: { type: Array, default: () => [] },

  // R2.2 (MF-DS) : inside a filter line the label is said IN the field (placeholder + accessible name, calendar
  // icon), never above it — the field keeps the height and the top of its neighbours
  inlineLabel: { type: Boolean, default: false },
})

const model = defineModel({ type: String, default: '' })
const rawAttrs = useAttrs()

const attrs = computed(() => (props.inlineLabel && rawAttrs.label
  ? { prependInnerIcon: 'tabler-calendar', ...rawAttrs, label: undefined, placeholder: rawAttrs.placeholder || rawAttrs.label, 'aria-label': rawAttrs['aria-label'] || rawAttrs.label }
  : rawAttrs))

const { t, locale } = useI18n()
const L10N = { fr: French, ar: Arabic }
const lang = computed(() => String(locale.value || 'fr').slice(0, 2))

// keyboard : flatpickr ignores Escape while the person types in the field (allowInput) — close the calendar then too.
// A typed date outside the bounds (or unreadable) is silently cleared by flatpickr : say why instead.
const typedError = ref('')
const explainTyped = (fp, raw, format = null) => {
  if (!raw || fp.selectedDates.length)
    return
  const d = format ? fp.parseDate(raw, format) : (fp.parseDate(raw, fp.config.altFormat) || fp.parseDate(raw, fp.config.dateFormat))
  const iso = d ? fp.formatDate(d, fp.config.dateFormat) : null
  typedError.value = !iso ? t('validation.dateInvalid')
    : (props.min && isoDateBefore(iso, props.min)) ? t('validation.dateNotBefore', { date: readable(props.min) })
      : (props.max && isoDateBefore(props.max, iso)) ? t('validation.dateNotAfter', { date: readable(props.max) })
        : ''
}
const keyboardHelp = (_d, _s, fp) => {
  // native mobile input (phones) : same explanation when the device lets an out-of-bounds date through
  fp.mobileInput?.addEventListener('change', () => {
    const raw = fp.mobileInput.value
    setTimeout(() => explainTyped(fp, raw, fp.mobileFormatStr), 50)
  }, true) // capture : read the value before flatpickr clears a rejected one
  const input = fp._input
  if (!input)
    return
  input.addEventListener('keydown', e => {
    if (e.key === 'Escape' && fp.isOpen) {
      e.stopPropagation()
      fp.close()
    }
    if (e.key === 'Enter') {
      const raw = input.value.trim()
      setTimeout(() => explainTyped(fp, raw))
    }
  }, true)
  input.addEventListener('blur', () => {
    const raw = input.value.trim()
    setTimeout(() => explainTyped(fp, raw), 50)
  }, true)
}
watch(model, v => { if (v) typedError.value = '' })

const cfg = computed(() => {
  const c = dateFieldConfig({ mode: props.mode, lang: lang.value, l10n: L10N[lang.value], min: props.min, max: props.max, extra: props.config })

  return { ...c, onReady: [keyboardHelp, ...[].concat(c.onReady || [])] }
})

// the @core picker reads its config once : remount when the language or a bound changes
const key = computed(() => `${lang.value}|${props.mode}|${props.min || ''}|${props.max || ''}`)

const readable = iso => (iso ? new Date(`${iso.slice(0, 10)}T12:00:00`).toLocaleDateString(locale.value, { day: 'numeric', month: 'long', year: 'numeric' }) : '')
const allRules = computed(() => [
  ...props.rules,
  v => !v || !props.min || !isoDateBefore(v, props.min) || t('validation.dateNotBefore', { date: readable(props.min) }),
  v => !v || !props.max || !isoDateBefore(props.max, v) || t('validation.dateNotAfter', { date: readable(props.max) }),
])
</script>

<template>
  <AppDateTimePicker
    :key="key"
    v-bind="attrs"
    v-model="model"
    :config="cfg"
    :rules="allRules"
    :error-messages="typedError || undefined"
  />
</template>
