<script setup>
import { useCatalogText } from '@/composables/useCatalogText'
import { $api } from '@/utils/api'
import { formatMoney } from '@/utils/money'

/*
 * MF-3B — the public offer, from the real catalogue only : the plans (/public/plans), the options a trade can add at
 * signup (/public/addons, the same commercial authority as the signup — MF-3A) and what the trade brings
 * (/public/plans/preview). No price, saving or promise is written here : each figure comes from the API.
 */
const props = defineProps({
  offer: { type: Object, required: true }, // { plans, jobdomains, billing_policy } from /public/plans
})

const { t } = useI18n()
const { dataText, moduleName, moduleDescription } = useCatalogText()

const yearly = ref(false)
const plans = computed(() => props.offer.plans || [])
const trade = computed(() => props.offer.jobdomains?.[0] ?? null)

// the yearly saving is DERIVED from the two real prices (never a marketing figure)
const yearlySaving = computed(() => {
  const paid = plans.value.find(p => p.price_monthly > 0 && p.price_yearly > 0)
  if (!paid) return null
  const months = Math.round(12 - paid.price_yearly / paid.price_monthly)

  return months > 0 ? months : null
})

const price = plan => (yearly.value ? plan.price_yearly : plan.price_monthly)
const euros = amount => formatMoney(Math.round(amount * 100))

const options = ref([])
const included = ref([])
const optionsPlan = computed(() => plans.value.find(p => p.is_popular) ?? plans.value.find(p => p.price_monthly > 0) ?? plans.value[0])

watch([trade, optionsPlan], async ([jd, plan]) => {
  if (!jd || !plan) return
  try {
    const [addons, preview] = await Promise.all([
      $api('/public/addons', { query: { jobdomain: jd.key, plan: plan.key } }),
      $api('/public/plans/preview', { query: { jobdomain: jd.key, plan: plan.key } }),
    ])

    options.value = addons.addons || []
    included.value = (preview.modules || []).filter(m => m.source === 'jobdomain')
  }
  catch { /* the plans stay readable without the options */ }
}, { immediate: true })

const optionPrice = o => {
  if (o.price > 0) return t('landing.pricing.perMonth', { price: formatMoney(o.price) })

  // OD-02 open : the per-employee price is announced (ADR-951) but not billed today — said as such, never as a charge
  if (o.seat_pricing) return t('register.addonNoChargeToday')

  return t('landing.pricing.free')
}

// the announced (not applied) per-employee rate, said under the description — never in the price column
const optionNote = o => (o.price > 0 || !o.seat_pricing) ? null
  : t('landing.pricing.announcedRate', { n: o.seat_pricing.included, price: formatMoney(o.seat_pricing.then_cents) })

const signupLink = plan => ({ path: '/register', query: { plan: plan.key, ...(yearly.value ? { interval: 'yearly' } : {}) } })
</script>

<template>
  <section
    id="tarifs"
    class="py-16"
    data-test="landing-pricing"
  >
    <VContainer>
      <div class="text-center mb-10">
        <VChip
          color="primary"
          size="small"
          label
          class="mb-4"
        >
          {{ t('landing.pricing.badge') }}
        </VChip>
        <h2 class="text-h3 font-weight-bold mb-2">
          {{ t('landing.pricing.title') }}
        </h2>
        <p
          class="text-body-1 text-medium-emphasis mx-auto mb-6"
          style="max-inline-size: 560px;"
        >
          {{ t('landing.pricing.subtitle') }}
        </p>

        <div class="d-flex align-center justify-center gap-3">
          <span :class="yearly ? 'text-medium-emphasis' : 'font-weight-medium'">{{ t('landing.pricing.monthly') }}</span>
          <VSwitch
            v-model="yearly"
            hide-details
            density="compact"
            :aria-label="t('landing.pricing.yearlyToggle')"
            data-test="landing-pricing-yearly"
          />
          <span :class="yearly ? 'font-weight-medium' : 'text-medium-emphasis'">{{ t('landing.pricing.yearly') }}</span>
          <VChip
            v-if="yearlySaving"
            color="success"
            size="small"
            label
          >
            {{ t('landing.pricing.saving', { n: yearlySaving }) }}
          </VChip>
        </div>
      </div>

      <VRow
        class="mb-12"
        justify="center"
      >
        <VCol
          v-for="plan in plans"
          :key="plan.key"
          cols="12"
          md="4"
        >
          <VCard
            :elevation="plan.is_popular ? 6 : 1"
            class="h-100 d-flex flex-column"
            :class="[plan.is_popular ? 'border-primary border-opacity-100 border' : '']"
            :data-test="`landing-plan-${plan.key}`"
          >
            <VCardText class="pa-6 flex-grow-1 d-flex flex-column">
              <div class="d-flex align-center justify-space-between mb-2">
                <h3 class="text-h4 font-weight-bold">
                  {{ plan.name }}
                </h3>
                <VChip
                  v-if="plan.is_popular"
                  color="primary"
                  size="small"
                  label
                >
                  {{ t('landing.pricing.popular') }}
                </VChip>
              </div>
              <p class="text-body-2 text-medium-emphasis mb-6">
                {{ dataText(plan.description) }}
              </p>

              <div class="d-flex align-baseline gap-1 mb-1">
                <span class="text-h2 font-weight-bold text-primary">{{ euros(price(plan)) }}</span>
                <span class="text-body-1 text-medium-emphasis">{{ yearly ? t('landing.pricing.perYear') : t('landing.pricing.perMonthShort') }} {{ t('landing.pricing.excl') }}</span>
              </div>
              <div
                class="text-body-2 text-medium-emphasis mb-6"
                style="min-block-size: 1.5rem;"
              >
                <template v-if="plan.trial_days > 0">
                  <VIcon
                    icon="tabler-gift"
                    size="16"
                    class="me-1"
                  />{{ t('landing.pricing.trial', { n: plan.trial_days }) }}
                </template>
                <template v-else-if="!plan.price_monthly">
                  {{ t('landing.pricing.freeForever') }}
                </template>
              </div>

              <VList
                density="compact"
                class="pa-0 mb-6 flex-grow-1"
                bg-color="transparent"
              >
                <VListItem
                  v-for="feature in plan.feature_labels"
                  :key="feature"
                  class="px-0"
                  min-height="32"
                >
                  <template #prepend>
                    <VIcon
                      icon="tabler-check"
                      color="success"
                      size="18"
                      class="me-2"
                    />
                  </template>
                  <span class="text-body-2">{{ dataText(feature) }}</span>
                </VListItem>
              </VList>

              <VBtn
                :variant="plan.is_popular ? 'elevated' : 'tonal'"
                color="primary"
                block
                :to="signupLink(plan)"
                :data-test="`landing-plan-cta-${plan.key}`"
              >
                {{ plan.trial_days > 0 ? t('landing.pricing.startTrial') : t('landing.pricing.start') }}
              </VBtn>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>

      <VRow v-if="trade && (included.length || options.length)">
        <VCol
          cols="12"
          md="4"
        >
          <h3 class="text-h5 font-weight-bold mb-2">
            {{ trade.key === 'logistique' ? t('landing.forLogistics') : t('landing.pricing.forTrade', { trade: dataText(trade.label) }) }}
          </h3>
          <p class="text-body-2 text-medium-emphasis mb-4">
            {{ t('landing.pricing.includedIntro') }}
          </p>
          <div class="d-flex flex-wrap gap-2">
            <VChip
              v-for="m in included"
              :key="m.key"
              color="success"
              variant="tonal"
              size="small"
              label
              prepend-icon="tabler-check"
            >
              {{ moduleName(m.key, m.name) }}
            </VChip>
          </div>
        </VCol>
        <VCol
          cols="12"
          md="8"
        >
          <VCard data-test="landing-options">
            <VCardItem>
              <VCardTitle>{{ t('landing.pricing.optionsTitle') }}</VCardTitle>
              <VCardSubtitle class="text-wrap">
                {{ t('landing.pricing.optionsSubtitle', { plan: optionsPlan?.name }) }}
              </VCardSubtitle>
            </VCardItem>
            <VList class="py-0">
              <template
                v-for="(o, i) in options"
                :key="o.key"
              >
                <VDivider v-if="i" />
                <VListItem :data-test="`landing-option-${o.key}`">
                  <div class="d-flex flex-column flex-sm-row justify-space-between gap-1 gap-sm-4">
                    <div>
                      <div class="text-body-1 font-weight-medium">
                        {{ moduleName(o.key, o.name) }}
                      </div>
                      <div class="text-body-2 text-medium-emphasis">
                        {{ moduleDescription(o.key, o.description) }}
                      </div>
                      <div
                        v-if="optionNote(o)"
                        class="text-body-2 text-medium-emphasis"
                        :data-test="`landing-option-note-${o.key}`"
                      >
                        {{ optionNote(o) }}
                      </div>
                      <div
                        v-if="o.requires?.length"
                        class="text-body-2 text-primary"
                      >
                        {{ t('landing.pricing.requires', { modules: o.requires.map(k => moduleName(k)).join(', ') }) }}
                      </div>
                    </div>
                    <div
                      class="text-body-2 font-weight-medium text-sm-end text-no-wrap flex-shrink-0"
                    >
                      {{ optionPrice(o) }}
                    </div>
                  </div>
                </VListItem>
              </template>
            </VList>
          </VCard>
        </VCol>
      </VRow>
    </VContainer>
  </section>
</template>
