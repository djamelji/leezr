<script setup>
// R2.5 LEEZR ONE — the company file (rail) : it fills while the visitor answers. Only what the visitor typed or the server
// returned (lookup, preview, plans) ; an empty fact says what is still to come, never an invented value (FRAMING §1 A).
import { initials } from '@/core/registration/registrationFlow'

const props = defineProps({
  facts: { type: Object, required: true },         // railFacts()
  companyName: { type: String, default: '' },
  jobdomainLabel: { type: String, default: '' },
  prepared: { type: Object, default: null },        // preparedRows() once the preview is loaded
  planLabel: { type: String, default: '' },          // « Pro · mensuel », once the offer step is reached
  adminName: { type: String, default: '' },
  compact: { type: Boolean, default: false },        // the phone's folded file
})

const { t } = useI18n()

const formatSiret = v => {
  const d = String(v || '').replace(/\D/g, '').slice(0, 14)

  return [d.slice(0, 3), d.slice(3, 6), d.slice(6, 9), d.slice(9)].filter(Boolean).join(' ')
}

const city = computed(() => props.facts.identity?.city || '')
const subtitle = computed(() => [props.jobdomainLabel, city.value].filter(Boolean).join(' · '))
const conv = computed(() => props.facts.convention)

const conventionValue = computed(() => {
  const c = conv.value.candidate
  if (conv.value.status === 'to_choose')
    return t('register.r25.rail.conventionPossible', { n: conv.value.count }, conv.value.count)
  if (conv.value.status === 'unknown' || conv.value.status === 'none')
    return t('register.r25.rail.conventionNational')

  return c ? c.name : ''
})

const preparedValue = computed(() => (props.prepared?.rows || []).map(r => t(`register.r25.prepared.rows.${r.key}`)).join(', '))
</script>

<template>
  <article
    class="lzr-file"
    :class="{ 'is-compact': compact }"
    :data-test="compact ? undefined : 'register-dossier'"
  >
    <header class="lzr-file__head">
      <span
        class="lzr-file__mark"
        :class="{ 'is-empty': !companyName }"
        aria-hidden="true"
      >{{ initials(companyName) }}</span>
      <span class="lzr-file__id">
        <span
          class="lzr-file__name"
          :class="{ 'is-empty': !companyName }"
        >{{ companyName || t('register.dossier.companyPlaceholder') }}</span>
        <span
          v-if="subtitle"
          class="lzr-file__sub"
        >{{ subtitle }}</span>
      </span>
    </header>

    <ul class="lzr-file__facts">
      <li
        class="lzr-fact is-set"
        :data-test="compact ? undefined : 'r25-rail-jobdomain'"
        :data-value="facts.jobdomain.value || ''"
        :data-origin="facts.jobdomain.origin"
      >
        <span class="lzr-fact__label">{{ t('register.r25.rail.jobdomain') }} · {{ t('register.r25.rail.chosenByYou') }}</span>
        <span class="lzr-fact__value">{{ jobdomainLabel || t('register.dossier.pending') }}</span>
      </li>

      <li
        class="lzr-fact"
        :class="{ 'is-set': facts.siret.status === 'found' }"
        :data-test="compact ? undefined : 'r25-rail-siret'"
        :data-status="facts.siret.status"
      >
        <span class="lzr-fact__label">SIRET · {{ t(`register.r25.rail.siret.${facts.siret.status}`) }}</span>
        <span
          v-if="facts.siret.value"
          class="lzr-fact__value is-num"
        ><bdi dir="ltr">{{ formatSiret(facts.siret.value) }}</bdi></span>
        <span
          v-else
          class="lzr-fact__value is-muted"
        >{{ t('register.r25.rail.optional') }}</span>
      </li>

      <li
        v-if="facts.naf.code"
        class="lzr-fact is-set"
        :data-test="compact ? undefined : 'r25-rail-naf'"
      >
        <span class="lzr-fact__label">{{ t('register.r25.rail.naf') }} · {{ t('register.r25.rail.found') }}</span>
        <span class="lzr-fact__value"><bdi class="is-num">{{ facts.naf.code }}</bdi><template v-if="facts.naf.label"> · {{ facts.naf.label }}</template></span>
      </li>

      <li
        v-if="conv.status !== 'pending'"
        class="lzr-fact"
        :class="{ 'is-set': conv.status === 'confirmed' }"
        :data-test="compact ? undefined : 'r25-rail-convention'"
        :data-status="conv.status"
      >
        <span class="lzr-fact__label">{{ t('register.r25.rail.convention') }} · {{ t(`register.r25.rail.conventionStatus.${conv.status}`) }}</span>
        <span
          class="lzr-fact__value"
          :class="{ 'is-muted': !conv.candidate }"
        >{{ conventionValue }}<span
          v-if="conv.candidate?.idcc"
          class="lzr-fact__aside"
        > · IDCC <bdi class="is-num">{{ String(conv.candidate.idcc).padStart(4, '0') }}</bdi></span></span>
      </li>

      <li
        class="lzr-fact"
        :class="{ 'is-set': !!prepared }"
        :data-test="compact ? undefined : 'r25-rail-prepared'"
      >
        <span class="lzr-fact__label">
          <template v-if="prepared">{{ t('register.r25.rail.prepared') }}<template v-if="prepared.toVerify"> · {{ t('register.r25.prepared.toReview', { n: prepared.toVerify }, prepared.toVerify) }}</template></template>
          <template v-else>{{ t('register.r25.rail.willPrepare') }}</template>
        </span>
        <span
          class="lzr-fact__value"
          :class="{ 'is-muted': !prepared }"
        >{{ prepared ? (preparedValue || t('register.r25.rail.nationalRules')) : t('register.r25.rail.willPrepareValue') }}</span>
      </li>

      <li
        v-if="planLabel"
        class="lzr-fact is-set"
        :data-test="compact ? undefined : 'r25-rail-plan'"
      >
        <span class="lzr-fact__label">{{ t('register.r25.rail.plan') }}</span>
        <span class="lzr-fact__value">{{ planLabel }}</span>
      </li>

      <li
        v-if="adminName"
        class="lzr-fact is-set"
        :data-test="compact ? undefined : 'r25-rail-admin'"
      >
        <span class="lzr-fact__label">{{ t('register.r25.rail.admin') }}</span>
        <span class="lzr-fact__value">{{ adminName }}</span>
      </li>
    </ul>
  </article>
</template>
