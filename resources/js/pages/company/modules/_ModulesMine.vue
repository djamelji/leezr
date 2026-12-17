<script setup>
// R2.4 LEEZR ONE — « Mes modules » : what runs, what is left to configure, the capacity — the three dimensions (Formule ·
// Activation · État), « Alimente » = real relations only, no « dernière activité » (Q6). Reference : votre-leezr-light.html.
import { availability, contractedLabel, feeds, formatAmount, mineCounters, mineRows, operationalState, priceParts, primaryAction } from '@/core/modules/moduleCatalog'
import ModuleIdentity from './_ModuleIdentity.vue'

const props = defineProps({
  modules: { type: Array, default: () => [] },
  loading: { type: Boolean, default: false },
  failed: { type: Boolean, default: false },
  can: { type: Function, required: true },
  busyKey: { type: String, default: null },
  memberQuota: { type: Object, default: null },
  planKey: { type: String, default: null },
  currency: { type: String, default: null },
  name: { type: Function, required: true },
})

const emit = defineEmits(['action', 'details', 'deactivate', 'retry'])
const { t, locale } = useI18n()

const rows = computed(() => mineRows(props.modules))
const counters = computed(() => mineCounters(rows.value))
const toConfigure = computed(() => rows.value.filter(m => operationalState(m) === 'to_configure'))

const capacity = computed(() => {
  const q = props.memberQuota

  return props.can('billing.manage') && q && q.limit > 0 ? { used: q.current ?? 0, limit: q.limit, ratio: Math.min(1, (q.current ?? 0) / q.limit) } : null
})

const includedCount = computed(() => rows.value.filter(m => availability(m) === 'included').length)

const formula = m => {
  const a = availability(m)
  if (a === 'included') return { kind: 'included', label: t('modulesHub.availability.included') }
  if (a === 'option') {
    const contracted = contractedLabel(m, locale.value, props.currency)
    const p = priceParts(m)
    const amount = contracted || (p ? formatAmount(p.cents, p.currency, locale.value) : null)

    const perSeat = !contracted && p?.unit === 'seat_month'

    return { kind: 'option', label: amount ? t(perSeat ? 'modulesHub.mine.optionSeatPrice' : 'modulesHub.mine.optionPrice', { price: amount }) : t('modulesHub.availability.option') }
  }
  if (a === 'quote') return { kind: 'quote', label: t('modulesHub.availability.quote') }

  return null
}

const sub = m => {
  if (m.lifecycle) return t(`modulesHub.mine.lifecycle.${m.lifecycle.action}`, { date: m.lifecycle.effective_at ? new Date(m.lifecycle.effective_at).toLocaleDateString(locale.value) : '' })
  if (operationalState(m) === 'to_configure') return t('modulesHub.mine.toPrepare')
  if (operationalState(m) === 'unavailable') return t('modulesHub.mine.unavailableNote')
  if (!m.is_active && availability(m) === 'included') return t('modulesHub.availability.includedNote')
  if (m.lifecycle_state === 'archived') return t('modulesHub.mine.archived')

  return ''
}

const action = m => primaryAction(m, props.can)
const isPaid = m => !!m.list_price && (m.list_price.model === 'per_seat' || m.list_price.amount_cents > 0)
const canDeactivate = m => m.is_active && !m.lifecycle && m.display_state === 'active' && props.can('modules.manage')

const actionLabel = m => {
  const a = action(m)
  if (a?.key === 'activate' && (m.is_included || m.display_state === 'included' || m.reactivatable)) return t('modulesHub.action.putInService')

  return a ? t(`modulesHub.action.${a.key}`) : ''
}
</script>

<template>
  <div
    class="lz-mine"
    data-test="r24-mine-root"
  >
    <div
      v-if="!loading && (toConfigure.length || capacity)"
      class="lz-mine__top"
      :class="{ 'lz-mine__top--pair': toConfigure.length && capacity }"
    >
      <section
        v-if="toConfigure.length"
        class="lz-mine__card"
        data-test="r24-mine-setup"
      >
        <p class="lz-mine__eyebrow lz-mine__eyebrow--warn">
          <span class="lz-ring" />{{ t('modulesHub.mine.toConfigureCount', { n: toConfigure.length }, toConfigure.length) }}
        </p>
        <h2 class="lz-mine__card-title">
          {{ t('modulesHub.mine.notReady', { name: name(toConfigure[0]) }) }}
        </h2>
        <p class="lz-mine__card-body">
          {{ t('modulesHub.mine.notReadyBody') }}
        </p>
        <VBtn
          v-if="can('modules.manage')"
          color="primary"
          :to="`/company/modules/${toConfigure[0].key}`"
          data-test="modules-resume-setup"
        >
          <span class="lz-ellipsis">{{ t('modulesHub.mine.prepare', { name: name(toConfigure[0]) }) }}</span>
        </VBtn>
      </section>
      <section
        v-if="capacity"
        class="lz-mine__card"
        data-test="r24-mine-capacity"
      >
        <div class="lz-mine__cap-head">
          <h2 class="lz-mine__card-title">
            {{ t('modulesHub.mine.capacity') }}
          </h2>
          <RouterLink
            class="lz-mine__link"
            :to="{ name: 'company-billing-tab', params: { tab: 'plan' }, query: { change: '1' } }"
          >
            {{ t('modulesHub.mine.compare') }} <VIcon
              icon="tabler-arrow-right"
              size="16"
              class="lz-flip-rtl"
            />
          </RouterLink>
        </div>
        <p class="lz-mine__cap-figure">
          <strong>{{ capacity.used }}</strong> {{ t('modulesHub.mine.ofSeats', { n: capacity.limit }, capacity.limit) }}
        </p>
        <div
          class="lz-mine__gauge"
          role="meter"
          :aria-valuenow="capacity.used"
          aria-valuemin="0"
          :aria-valuemax="capacity.limit"
          :aria-label="t('modulesHub.mine.capacity')"
        >
          <span :style="{ inlineSize: `${capacity.ratio * 100}%` }" />
        </div>
        <p class="lz-mine__card-body">
          {{ t('modulesHub.mine.planLine', { plan: planKey || '', n: rows.length, included: includedCount }) }}
        </p>
      </section>
    </div>

    <section class="lz-mine__space">
      <div class="lz-mine__head">
        <h2 class="lz-mine__title">
          {{ t('modulesHub.mine.title') }} <span class="lz-mine__title-n">· {{ rows.length }}</span>
        </h2>
        <p
          v-if="!loading && !failed"
          class="lz-mine__counters"
        >
          <span
            v-for="k in ['in_service', 'to_configure', 'unavailable', 'not_activated']"
            :key="k"
            data-test="r24-mine-counter"
            :data-key="k"
            :data-count="counters[k]"
          >{{ t(`modulesHub.mine.counter.${k}`, { n: counters[k] }) }}</span>
        </p>
      </div>
      <p class="lz-mine__legend">
        <span class="lz-mine__chip lz-mine__chip--neutral">{{ t('modulesHub.mine.col.formula') }}</span>{{ t('modulesHub.mine.legend.formula') }}
        <span
          class="lz-mine__toggle lz-mine__toggle--on"
          aria-hidden="true"
        />{{ t('modulesHub.mine.legend.activation') }}
        <span class="lz-dot lz-dot--ok" /><strong class="lz-mine__ok">{{ t('modulesHub.mine.col.state') }}</strong> {{ t('modulesHub.mine.legend.state') }}
      </p>

      <div
        class="lz-mine__table"
        :aria-busy="loading ? 'true' : 'false'"
        data-test="modules-section-active"
      >
        <div
          class="lz-mine__row lz-mine__row--head"
          aria-hidden="true"
        >
          <span>{{ t('modulesHub.mine.col.module') }}</span>
          <span>{{ t('modulesHub.mine.col.formula') }}</span>
          <span>{{ t('modulesHub.mine.col.activation') }}</span>
          <span>{{ t('modulesHub.mine.col.state') }}</span>
          <span>{{ t('modulesHub.mine.col.feeds') }}</span>
          <span />
        </div>
        <template v-if="loading">
          <div
            v-for="i in 6"
            :key="i"
            class="lz-mine__row lz-mine__row--skeleton"
          >
            <span class="lz-mine__sk" />
          </div>
        </template>
        <div
          v-else-if="failed"
          class="lz-mine__state"
        >
          <span>{{ t('modulesHub.error') }}</span>
          <VBtn
            variant="outlined"
            size="small"
            data-test="r24-retry"
            @click="emit('retry')"
          >
            {{ t('modulesHub.retry') }}
          </VBtn>
        </div>
        <div
          v-else-if="!rows.length"
          class="lz-mine__state"
        >
          {{ t('modulesHub.mine.empty') }}
        </div>
        <div
          v-for="m in (loading || failed ? [] : rows)"
          :key="m.key"
          class="lz-mine__row"
          data-test="r24-mine-row"
          :data-key="m.key"
          :data-active="String(!!m.is_active)"
          :data-paid="String(isPaid(m))"
        >
          <div
            class="lz-mine__module"
            :data-test="`module-card-${m.key}`"
          >
            <ModuleIdentity
              :module="m"
              small
            />
            <span class="lz-mine__text">
              <span
                class="lz-mine__name lz-ellipsis"
                :title="name(m)"
              >{{ name(m) }}</span>
              <span
                v-if="sub(m)"
                class="lz-mine__sub"
              >{{ sub(m) }}</span>
            </span>
          </div>
          <div
            class="lz-mine__cell"
            :data-label="t('modulesHub.mine.col.formula')"
          >
            <span
              v-if="formula(m)"
              class="lz-mine__chip"
              :class="`lz-mine__chip--${formula(m).kind}`"
            >{{ formula(m).label }}</span>
            <span
              v-else
              class="lz-mine__none"
            >—</span>
          </div>
          <div
            class="lz-mine__cell"
            :data-label="t('modulesHub.mine.col.activation')"
          >
            <span
              class="lz-mine__toggle"
              :class="{ 'lz-mine__toggle--on': m.is_active }"
              aria-hidden="true"
            />
            <span>{{ m.is_active ? t('modulesHub.mine.activated') : t('modulesHub.mine.notActivated') }}</span>
          </div>
          <div
            class="lz-mine__cell"
            :data-label="t('modulesHub.mine.col.state')"
          >
            <template v-if="operationalState(m)">
              <span
                class="lz-dot"
                :class="`lz-dot--${operationalState(m)}`"
              />
              <span :class="`lz-mine__st lz-mine__st--${operationalState(m)}`">{{ t(`modulesHub.mine.state.${operationalState(m)}`) }}</span>
            </template>
            <span
              v-else
              class="lz-mine__none"
            >—</span>
          </div>
          <div
            class="lz-mine__cell lz-mine__feeds"
            :data-label="t('modulesHub.mine.col.feeds')"
          >
            <span
              v-for="f in feeds(m, modules).slice(0, 2)"
              :key="f.key"
              class="lz-mine__feed"
              :title="name(f)"
            >{{ name(f) }}</span>
            <span
              v-if="feeds(m, modules).length > 2"
              class="lz-mine__feed"
              :title="feeds(m, modules).slice(2).map(f => name(f)).join(', ')"
            >+{{ feeds(m, modules).length - 2 }}</span>
          </div>
          <div class="lz-mine__act">
            <VBtn
              v-if="action(m)"
              size="small"
              variant="outlined"
              class="lz-mine__btn"
              :disabled="action(m).disabled"
              :loading="busyKey === m.key"
              data-test="r24-primary-action"
              :data-action="action(m).key"
              @click="emit('action', m, action(m).key)"
            >
              {{ actionLabel(m) }}
            </VBtn>
            <IconBtn
              v-if="canDeactivate(m) || m.is_active || m.lifecycle_state === 'archived'"
              size="small"
              :aria-label="t('l6.modules.more', { module: name(m) })"
              :data-test="`module-more-${m.key}`"
            >
              <VIcon icon="tabler-dots-vertical" />
              <VMenu
                activator="parent"
                location="bottom end"
              >
                <VList density="compact">
                  <VListItem
                    prepend-icon="tabler-info-circle"
                    :title="t('modulesHub.action.details')"
                    :data-test="`module-details-${m.key}`"
                    @click="emit('details', m)"
                  />
                  <!-- ADR-807 : a module included by the business activity is not deactivated here -->
                  <VListItem
                    v-if="m.display_state === 'included' && m.is_active"
                    prepend-icon="tabler-lock"
                    disabled
                    :title="t('companyModules.includedLockedShort')"
                    :data-test="`module-included-locked-${m.key}`"
                  />
                  <VListItem
                    v-if="canDeactivate(m)"
                    prepend-icon="tabler-power"
                    base-color="error"
                    :title="t('companyModules.deactivate')"
                    :data-test="`module-deactivate-${m.key}`"
                    @click="emit('deactivate', m)"
                  />
                </VList>
              </VMenu>
            </IconBtn>
            <span
              v-if="action(m)?.disabled"
              class="lz-mine__reason"
              data-test="r24-action-reason"
            >{{ t(`modulesHub.reason.${action(m).reason}`) }}</span>
          </div>
        </div>
      </div>
    </section>
  </div>
</template>

<style scoped>
.lz-mine { display: flex; flex-direction: column; gap: 2.5rem; min-inline-size: 0; }
.lz-ellipsis { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.lz-mine__top { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1.5rem; }
.lz-mine__top--pair { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.lz-mine__card { min-inline-size: 0; padding: 1.5rem; border-radius: 16px; background: rgb(var(--v-theme-surface)); border: 1px solid rgba(var(--v-border-color), .08); }
.lz-mine__eyebrow { display: flex; align-items: center; gap: .5rem; margin: 0 0 .75rem; font-size: var(--lz-type-body-size); }
.lz-mine__eyebrow--warn { color: rgb(var(--v-theme-warning-darken-1)); }
.lz-mine__card-title { margin: 0; font-size: var(--lz-type-component-size); line-height: var(--lz-type-component-line); font-weight: 600; color: rgb(var(--v-theme-on-surface)); overflow-wrap: anywhere; }
.lz-mine__card-body { margin: .375rem 0 1.25rem; font-size: var(--lz-type-body-size); line-height: var(--lz-type-body-line); color: rgb(var(--v-theme-muted)); overflow-wrap: anywhere; }
.lz-mine__card .v-btn { max-inline-size: 100%; }
.lz-mine__cap-head { display: flex; align-items: baseline; justify-content: space-between; gap: 1rem; flex-wrap: wrap; }
.lz-mine__link { display: inline-flex; align-items: center; gap: .25rem; font-size: var(--lz-type-body-size); font-weight: 500; color: rgb(var(--v-theme-primary)); text-decoration: none; }
.lz-mine__cap-figure { margin: 1rem 0 .75rem; font-size: var(--lz-type-component-size); color: rgb(var(--v-theme-muted)); }
.lz-mine__cap-figure strong { font-size: var(--lz-type-kpi-size); line-height: 1; font-weight: 600; font-variant-numeric: tabular-nums; color: rgb(var(--v-theme-on-surface)); }
.lz-mine__gauge { block-size: 6px; border-radius: 3px; background: rgb(var(--v-theme-inset)); overflow: hidden; }
.lz-mine__gauge span { display: block; block-size: 100%; border-radius: 3px; background: rgb(var(--v-theme-warning-darken-1)); }

.lz-mine__head { display: flex; align-items: baseline; justify-content: space-between; gap: .5rem 1.5rem; flex-wrap: wrap; }
.lz-mine__title { margin: 0; font-size: var(--lz-type-section-size); line-height: var(--lz-type-section-line); font-weight: 600; letter-spacing: -.01em; color: rgb(var(--v-theme-on-surface)); }
.lz-mine__title-n { font-size: var(--lz-type-body-size); font-weight: 500; color: rgb(var(--v-theme-muted)); }
.lz-mine__counters { display: flex; flex-wrap: wrap; gap: .25rem; margin: 0; font-size: var(--lz-type-secondary-size); color: rgb(var(--v-theme-muted)); }
.lz-mine__counters span + span::before { content: "·"; margin-inline-end: .25rem; }
.lz-mine__legend { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; margin: .75rem 0 1rem; font-size: var(--lz-type-secondary-size); color: rgb(var(--v-theme-muted)); }
.lz-mine__legend .lz-mine__toggle, .lz-mine__legend .lz-dot { margin-inline-start: 1rem; }
.lz-mine__ok { font-weight: 500; color: rgb(var(--v-theme-success-darken-1)); }

.lz-mine__table { border-radius: 16px; background: rgb(var(--v-theme-surface)); border: 1px solid rgba(var(--v-border-color), .08); min-block-size: calc(6 * 4.75rem + 3rem); }
.lz-mine__row { display: grid; grid-template-columns: minmax(0, 1.6fr) minmax(0, 1.2fr) minmax(0, .8fr) minmax(0, .85fr) minmax(0, 1.25fr) 9.5rem; align-items: center; gap: 1rem; min-block-size: 4.75rem; padding: .75rem 1rem; }
.lz-mine__row + .lz-mine__row { border-block-start: 1px solid rgba(var(--v-border-color), .1); }
.lz-mine__row--head { min-block-size: 3rem; font-size: var(--lz-type-body-size); color: rgb(var(--v-theme-muted)); }
.lz-mine__module { display: flex; align-items: center; gap: .875rem; min-inline-size: 0; }
.lz-mine__text { display: flex; flex-direction: column; min-inline-size: 0; }
.lz-mine__name { font-size: var(--lz-type-component-size); font-weight: 600; color: rgb(var(--v-theme-on-surface)); }
.lz-mine__sub { font-size: var(--lz-type-secondary-size); line-height: var(--lz-type-secondary-line); color: rgb(var(--v-theme-muted)); overflow-wrap: anywhere; }
.lz-mine__cell { display: flex; align-items: center; gap: .5rem; min-inline-size: 0; font-size: var(--lz-type-body-size); color: rgb(var(--v-theme-on-surface)); }
.lz-mine__chip { display: inline-block; max-inline-size: 100%; overflow-wrap: anywhere; padding: .125rem .625rem; border-radius: 12px; border: 1px solid rgba(var(--v-border-color), .2); font-size: var(--lz-type-secondary-size); font-weight: 500; color: rgb(var(--v-theme-on-surface)); }
.lz-mine__chip--included { border-color: rgb(var(--v-theme-success-darken-1)); color: rgb(var(--v-theme-success-darken-1)); }
.lz-mine__chip--quote { border-style: dashed; }
.lz-mine__chip--neutral { margin-inline-end: .25rem; }
.lz-mine__toggle { position: relative; flex: none; inline-size: 1.75rem; block-size: 1rem; border-radius: 999px; background: rgba(var(--v-theme-on-surface), .14); }
.lz-mine__toggle::after { content: ""; position: absolute; inset-block-start: 2px; inset-inline-start: 2px; inline-size: 12px; block-size: 12px; border-radius: 50%; background: rgb(var(--v-theme-surface)); }
.lz-mine__toggle--on { background: rgb(var(--v-theme-contrast)); }
.lz-mine__toggle--on::after { inset-inline-start: auto; inset-inline-end: 2px; }
.lz-dot { flex: none; inline-size: 8px; block-size: 8px; border-radius: 50%; }
.lz-dot--ok, .lz-dot--in_service { background: rgb(var(--v-theme-success-darken-1)); }
.lz-dot--to_configure { border: 1.5px solid rgb(var(--v-theme-warning-darken-1)); }
.lz-dot--unavailable { border: 1.5px solid rgb(var(--v-theme-error)); }
.lz-ring { inline-size: 8px; block-size: 8px; border-radius: 50%; border: 1.5px solid currentcolor; }
.lz-mine__st--in_service { color: rgb(var(--v-theme-success-darken-1)); }
.lz-mine__st--to_configure { color: rgb(var(--v-theme-warning-darken-1)); }
.lz-mine__st--unavailable { color: rgb(var(--v-theme-error)); }
.lz-mine__none { color: rgb(var(--v-theme-muted)); }
.lz-mine__feeds { flex-wrap: wrap; gap: .375rem; }
.lz-mine__feed { max-inline-size: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; padding: .125rem .5rem; border-radius: 999px; background: rgb(var(--v-theme-inset)); font-size: var(--lz-type-caption-size); font-weight: 500; }
.lz-mine__btn.v-btn--variant-outlined { border-color: rgba(var(--v-border-color), .22); color: rgb(var(--v-theme-on-surface)); }
.lz-mine__act { display: flex; align-items: center; justify-content: flex-end; flex-wrap: wrap; gap: .25rem; }
.lz-mine__reason { flex-basis: 100%; max-inline-size: 11rem; text-align: end; font-size: var(--lz-type-caption-size); color: rgb(var(--v-theme-muted)); }
.lz-mine__state { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: .75rem; min-block-size: calc(6 * 4.75rem); color: rgb(var(--v-theme-muted)); }
.lz-mine__sk { display: block; grid-column: 1 / -1; inline-size: 40%; block-size: 1rem; border-radius: 6px; background: rgba(var(--v-theme-on-surface), .08); }

@media (max-width: 1279px) {
  .lz-mine__row { grid-template-columns: minmax(0, 1.5fr) minmax(0, 1.1fr) minmax(0, .8fr) minmax(0, .9fr) 9.5rem; }
  .lz-mine__feeds, .lz-mine__row--head span:nth-child(5) { display: none; }
}
@media (max-width: 599px) {
  .lz-mine { gap: 1.75rem; }
  .lz-mine__top--pair { grid-template-columns: minmax(0, 1fr); }
  .lz-mine__card { padding: 1.125rem; }
  .lz-mine__row--head { display: none; }
  .lz-mine__table { min-block-size: 0; }
  .lz-mine__row { grid-template-columns: minmax(0, 1fr); gap: .5rem; padding: 1rem; }
  .lz-mine__feeds { display: none; }
  .lz-mine__module { grid-column: 1 / -1; }
  .lz-mine__cell { grid-column: 1; }
  .lz-mine__cell::before { content: attr(data-label); flex: none; inline-size: 5.5rem; margin-inline-end: .5rem; font-size: var(--lz-type-caption-size); color: rgb(var(--v-theme-muted)); }
  .lz-mine__act { grid-column: 1; justify-content: flex-start; padding-inline-start: 6rem; }
  .lz-mine__reason { max-inline-size: none; text-align: start; }
  .lz-mine__legend { display: none; }
}
</style>
