<script setup>
// ADR-918 (O4) + R2.5 — « Votre configuration » : what Leezr prepared before anything is created (one row per family the
// server preview really holds, its status derived from the preview — Q4 : no invented total), the convention to confirm
// when Leezr proposes ONE, then the offer (server prices, server currency) and its options, never pre-ticked.
// Q7 (final) : a failed preview blocks (retry offered) when a convention is at stake ; otherwise it is informative and the
// visitor may continue — the creation re-checks everything server-side.
import { amountLabel, preparedRows } from '@/core/registration/registrationFlow'
import { useCatalogText } from '@/composables/useCatalogText'
import { useWorldStore } from '@/core/stores/world'

const props = defineProps({
  preview: { type: Object, default: null },
  loading: { type: Boolean, default: false },
  failure: { type: String, default: null }, // previewFailureMode() : 'blocking' | 'informative' | null
  proposed: { type: Object, default: null }, // the convention Leezr proposes (one), to confirm here
  selectedAddons: { type: Array, default: () => [] },
  plans: { type: Array, default: () => [] },
  plansLoading: { type: Boolean, default: false },
})

const emit = defineEmits(['retry'])

const { t, locale } = useI18n()
const { moduleName, dataText } = useCatalogText()
const world = useWorldStore()

const confirmed = defineModel('confirmed', { type: Boolean, default: false })
const selectedPlan = defineModel('selectedPlan', { type: String })
const annualToggle = defineModel('annualToggle', { type: Boolean })

const prepared = computed(() => preparedRows(props.preview, { contractsIncluded: props.selectedAddons.includes('workforce_contract') }))

// convention items that need an optional module the client has not ticked (yet) — said, never ticked for him
const missingOptions = computed(() => (props.preview?.needs_options || []).filter(o => !props.selectedAddons.includes(o.key)))

const ICON = { functions: 'tabler-users', leave_types: 'tabler-beach', work: 'tabler-clock', contracts: 'tabler-signature' }
const WORK_UNIT = { daily_rest_min_hours: 'h', weekly_hours_max: 'h', min_duration_minutes: 'min' }

const head = (list, n = 3) => list.slice(0, n).join(', ') + (list.length > n ? ` +${list.length - n}` : '')

const detail = row => {
  if (row.key === 'leave_types')
    return t('register.r25.prepared.leaveDetail', { n: row.count, list: head(row.items, 2) }, row.count)
  if (row.key === 'work') {
    return row.items.map(k => {
      const w = props.preview.work[k]

      return w.flagged ? t('register.r25.prepared.toDecide', { label: t(`register.intelligent.workLabel.${k}`) }) : t(`register.intelligent.work.${k}`, { v: w.value ?? '—', u: WORK_UNIT[k] || '' })
    }).slice(0, 2).join(' · ')
  }

  // ADR-950.1 (B) : contract templates are only usable with the Contracts option — never announced as ready otherwise
  if (row.key === 'contracts')
    return t(props.selectedAddons.includes('workforce_contract') ? 'register.intelligent.contracts' : 'register.intelligent.contractsWithOption', { list: head(row.items) })

  return head(row.items, 4)
}

const planAmount = plan => amountLabel({ amount_cents: Math.round((annualToggle.value ? plan.price_yearly : plan.price_monthly) * 100), currency: world.currency }, locale.value)
</script>

<template>
  <h1 class="lzr-step-title">
    {{ t('register.r25.prepared.title') }}
  </h1>
  <p class="lzr-step-lead">
    {{ t('register.r25.prepared.lead') }}
  </p>

  <!-- the convention Leezr proposes : confirmed in one click, or applied later (national rules meanwhile) -->
  <section
    v-if="preview && proposed"
    class="lzr-panel lzr-proposed"
    data-test="register-convention-proposed"
  >
    <p class="lzr-panel__kicker">
      {{ t('register.r25.prepared.proposed') }}
    </p>
    <p class="lzr-proposed__name">
      {{ proposed.name }}<span
        v-if="proposed.idcc"
        class="lzr-option__aside"
      > · IDCC <bdi class="is-num">{{ String(proposed.idcc).padStart(4, '0') }}</bdi></span>
    </p>
    <VCheckbox
      v-model="confirmed"
      hide-details
      density="compact"
      data-test="register-convention-confirm"
    >
      <template #label>
        <span class="lzr-proposed__confirm">
          <span>{{ t('register.intelligent.confirmMine') }}</span>
          <small>{{ t('register.r25.prepared.withoutConfirmation') }}</small>
        </span>
      </template>
    </VCheckbox>
  </section>

  <!-- what Leezr prepared : one row per family, its status ; skeleton in the same shape while loading -->
  <section
    class="lzr-panel lzr-rows"
    data-test="r25-prepared"
    :aria-busy="loading ? 'true' : 'false'"
  >
    <template v-if="loading && !preview">
      <div
        v-for="i in 4"
        :key="i"
        class="lzr-row is-skeleton"
        aria-hidden="true"
      >
        <span class="lzr-row__icon" />
        <span class="lzr-row__text"><span class="lzr-skel" /><span class="lzr-skel is-short" /></span>
      </div>
    </template>
    <div
      v-else-if="failure && !preview"
      class="lzr-row"
      :role="failure === 'blocking' ? 'alert' : 'status'"
      data-test="r25-preview-failed"
      :data-mode="failure"
    >
      <span class="lzr-row__icon"><VIcon
        icon="tabler-info-circle"
        size="20"
      /></span>
      <span class="lzr-row__text">
        <span class="lzr-row__title">{{ t(failure === 'blocking' ? 'register.r25.prepared.failedBlockingTitle' : 'register.r25.prepared.failedTitle') }}</span>
        <span class="lzr-row__detail">{{ t(failure === 'blocking' ? 'register.r25.prepared.failedBlockingDetail' : 'register.r25.prepared.failedDetail') }}</span>
      </span>
      <button
        type="button"
        class="lzr-link"
        data-test="r25-preview-retry"
        @click="emit('retry')"
      >
        {{ t('register.r25.prepared.retry') }}
      </button>
    </div>
    <template v-else-if="preview">
      <div
        v-for="row in prepared.rows"
        :key="row.key"
        class="lzr-row"
        :data-test="`r25-prepared-${row.key}`"
        :data-status="row.status"
      >
        <span class="lzr-row__icon"><VIcon
          :icon="ICON[row.key]"
          size="20"
        /></span>
        <span class="lzr-row__text">
          <span class="lzr-row__title">{{ t(`register.r25.prepared.rows.${row.key}`) }}</span>
          <span class="lzr-row__detail">{{ detail(row) }}</span>
        </span>
        <span
          class="lzr-status"
          :class="`is-${row.status}`"
        >{{ t(`register.r25.prepared.status.${row.status}`) }}</span>
      </div>
      <div
        v-if="prepared.toVerify"
        class="lzr-row"
        data-test="register-to-verify"
      >
        <span class="lzr-row__icon"><VIcon
          icon="tabler-alert-circle"
          size="20"
        /></span>
        <span class="lzr-row__text">
          <span class="lzr-row__title">{{ t('register.r25.prepared.toVerifyTitle') }}</span>
          <span class="lzr-row__detail">{{ t('register.intelligent.toVerify', { n: prepared.toVerify }) }}</span>
        </span>
        <span class="lzr-status is-to_verify">{{ t('register.r25.prepared.toReview', { n: prepared.toVerify }, prepared.toVerify) }}</span>
      </div>
      <div
        v-if="!prepared.rows.length"
        class="lzr-row"
      >
        <span class="lzr-row__icon"><VIcon
          icon="tabler-scale"
          size="20"
        /></span>
        <span class="lzr-row__text">
          <span class="lzr-row__detail">{{ t('register.intelligent.noConvention') }}</span>
        </span>
      </div>
    </template>
  </section>

  <p
    v-if="preview && missingOptions.length"
    class="lzr-hint"
    data-test="register-needs-options"
  >
    {{ t('register.intelligent.needsOptions', { list: missingOptions.map(o => moduleName(o.key, o.name)).join(', ') }) }}
  </p>

  <!-- the offer : server prices in the server currency, the interval as a two-way choice -->
  <section
    class="lzr-offer"
    data-test="r25-offer"
  >
    <div class="lzr-offer__head">
      <h2 class="lzr-label">
        {{ t('register.r25.prepared.plan') }}
      </h2>
      <div
        class="lzr-seg"
        role="radiogroup"
        :aria-label="t('register.r25.prepared.interval')"
      >
        <label :class="{ 'is-on': !annualToggle }">
          <input
            type="radio"
            name="register-interval"
            :checked="!annualToggle"
            @change="annualToggle = false"
          >
          <span>{{ t('common.monthly') }}</span>
        </label>
        <label :class="{ 'is-on': annualToggle }">
          <input
            type="radio"
            name="register-interval"
            :checked="annualToggle"
            @change="annualToggle = true"
          >
          <span>{{ t('common.annually') }}</span>
        </label>
      </div>
    </div>

    <div
      v-if="plansLoading && !plans.length"
      class="lzr-plans"
      aria-hidden="true"
    >
      <span
        v-for="i in 3"
        :key="i"
        class="lzr-plan is-skeleton"
      ><span class="lzr-skel" /><span class="lzr-skel is-short" /></span>
    </div>
    <div
      v-else
      class="lzr-plans"
      role="radiogroup"
      :aria-label="t('register.r25.prepared.plan')"
    >
      <label
        v-for="plan in plans"
        :key="plan.key"
        class="lzr-plan"
        :class="{ 'is-selected': selectedPlan === plan.key }"
        :data-test="`register-plan-${plan.key}`"
      >
        <input
          v-model="selectedPlan"
          type="radio"
          name="register-plan"
          :value="plan.key"
          class="lzr-choice__input"
        >
        <span class="lzr-plan__top">
          <span
            class="lzr-choice__mark"
            aria-hidden="true"
          />
          <span class="lzr-plan__name">{{ plan.name }}</span>
        </span>
        <span class="lzr-plan__price is-num"><bdi>{{ planAmount(plan) }}</bdi></span>
        <span class="lzr-plan__per">{{ t(annualToggle ? 'register.r25.prepared.perYearExcl' : 'register.r25.prepared.perMonthExcl') }}</span>
        <span
          v-if="dataText(plan.description)"
          class="lzr-plan__desc"
        >{{ dataText(plan.description) }}</span>
        <span
          v-if="plan.trial_days > 0"
          class="lzr-plan__trial"
        >{{ t('companyPlan.freeTrialDays', { days: plan.trial_days }) }}</span>
      </label>
    </div>

    <slot name="options" />
  </section>
</template>
