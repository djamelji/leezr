<script setup>
// R2.4 LEEZR ONE — « Découvrir » : the recommendation (real, Q5), the solutions (search, domains, sort, « afficher plus »),
// « En préparation » (Q3 : no price, no action). Prices = the server's `list_price` only (Q2). Sketch : catalogue-mobile.svg,
// catalogue-light.html (design branch). No third-party integration block (D-2).
import { availability, catalogueRows, domainFacets, paginate, priceParts, formatAmount, primaryAction, recommendation, sortModules } from '@/core/modules/moduleCatalog'
import ModuleIdentity from './_ModuleIdentity.vue'

const props = defineProps({
  modules: { type: Array, default: () => [] },
  upcoming: { type: Array, default: () => [] },
  loading: { type: Boolean, default: false },
  failed: { type: Boolean, default: false },
  can: { type: Function, required: true },
  busyKey: { type: String, default: null },
  jobdomainKey: { type: String, default: null },
  name: { type: Function, required: true },
  benefit: { type: Function, required: true },
})

const emit = defineEmits(['action', 'details', 'quote', 'retry'])
const { t, te, locale } = useI18n()

const query = ref('')
const domain = ref('all')
const sort = ref('recommended')
const pages = ref(1)

watch([query, domain, sort], () => { pages.value = 1 })

const rows = computed(() => catalogueRows(props.modules))

const searched = computed(() => {
  const q = query.value.trim().toLocaleLowerCase()

  return q ? rows.value.filter(m => `${props.name(m)} ${props.benefit(m)}`.toLocaleLowerCase().includes(q)) : rows.value
})

// facets are counted on the searched list ; the selected domain filters the rows (counts = rows shown before pagination)
const facets = computed(() => domainFacets(searched.value))
const filtered = computed(() => (domain.value === 'all' ? searched.value : searched.value.filter(m => m.domain === domain.value)))
const sorted = computed(() => sortModules(filtered.value.map(m => ({ ...m, name: props.name(m) })), sort.value))
const page = computed(() => paginate(sorted.value, pages.value))

const reco = computed(() => recommendation(props.modules, props.can))

const recoTitle = computed(() => {
  const k = `modulesHub.catalogue.banner.title_${props.jobdomainKey}`

  return te(k) ? t(k) : t('modulesHub.catalogue.banner.title')
})

const recoBody = computed(() => {
  const r = reco.value
  if (!r) return ''
  const req = (r.module.requires || []).map(k => props.modules.find(m => m.key === k)).filter(Boolean).map(m => props.name(m))

  return req.length
    ? t('modulesHub.catalogue.banner.bodyRequires', { benefit: props.benefit(r.module), modules: req.join(', ') }, req.length)
    : t('modulesHub.catalogue.banner.bodyTrade', { benefit: props.benefit(r.module) })
})

const sortItems = computed(() => ['recommended', 'name', 'price'].map(v => ({ value: v, title: t(`modulesHub.catalogue.sort.${v}`) })))

const price = m => {
  const p = priceParts(m)

  return p ? { ...p, label: formatAmount(p.cents, p.currency, locale.value) } : null
}

const action = m => primaryAction(m, props.can)
const isPaid = m => !!m.list_price && (m.list_price.model === 'per_seat' || m.list_price.amount_cents > 0)
const canQuote = m => isPaid(m) && props.can('billing.manage') && !props.can('modules.manage') // Q7 : no commitment

const actionLabel = m => {
  const a = action(m)
  if (!a) return ''
  if (a.key === 'activate' && (m.is_included || m.display_state === 'included' || m.reactivatable)) return t('modulesHub.action.putInService')

  return t(`modulesHub.action.${a.key}`)
}

const onRow = m => emit('details', m)
</script>

<template>
  <div
    class="lz-cat"
    data-test="r24-catalogue-root"
  >
    <!-- C2 — one real recommendation, or nothing (Q5) -->
    <section
      v-if="reco && !loading"
      class="lz-cat__banner"
      data-test="r24-catalogue-banner"
      :data-key="reco.module.key"
    >
      <div class="lz-cat__banner-text">
        <p class="lz-cat__eyebrow">
          {{ t('modulesHub.catalogue.banner.eyebrow') }}
        </p>
        <h2 class="lz-cat__banner-title">
          {{ recoTitle }}
        </h2>
        <p class="lz-cat__banner-body">
          {{ recoBody }}
        </p>
        <VBtn
          class="lz-cat__banner-cta"
          variant="flat"
          append-icon="tabler-arrow-right"
          data-test="r24-catalogue-banner-cta"
          @click="emit('details', reco.module)"
        >
          <span class="lz-ellipsis">{{ t('modulesHub.catalogue.banner.cta', { name: name(reco.module) }) }}</span>
        </VBtn>
      </div>
      <div
        class="lz-cat__hub"
        :class="`lz-cat__hub--${reco.hub.length}`"
        aria-hidden="true"
      >
        <svg
          class="lz-cat__hub-lines"
          viewBox="0 0 100 100"
          preserveAspectRatio="none"
        >
          <line
            v-for="(n, i) in reco.hub"
            :key="n.key"
            x1="50"
            y1="50"
            :x2="[14, 86, 14][i]"
            :y2="[16, 16, 84][i]"
          />
          <line
            class="lz-cat__hub-dash"
            x1="50"
            y1="50"
            x2="86"
            y2="84"
          />
        </svg>
        <span class="lz-cat__hub-core">l.</span>
        <span
          v-for="(n, i) in reco.hub"
          :key="n.key"
          class="lz-cat__node"
          :class="`lz-cat__node--${i}`"
        >
          <span class="lz-cat__node-tile"><VIcon
            :icon="n.icon_name || 'tabler-puzzle'"
            size="20"
          /></span>
          <span class="lz-cat__node-label">{{ name(n) }}</span>
        </span>
        <span class="lz-cat__node lz-cat__node--next">
          <span class="lz-cat__node-tile lz-cat__node-tile--next"><VIcon
            :icon="reco.module.icon_name || 'tabler-puzzle'"
            size="20"
          /></span>
          <span class="lz-cat__node-label">{{ name(reco.module) }}</span>
        </span>
      </div>
    </section>

    <!-- C3 — the solutions -->
    <!-- keyed on the load : the answer mounts a fresh block (the recommendation inserted above moves no box that was on screen) -->
    <section
      :key="loading ? 'loading' : 'ready'"
      class="lz-cat__solutions"
    >
      <div class="lz-cat__head">
        <h2 class="lz-cat__title">
          {{ t('modulesHub.catalogue.solutions') }}
        </h2>
        <!-- the count keeps its place while loading (no title rewrap, no shift when the answer arrives) -->
        <span
          class="lz-cat__count"
          :style="loading || failed ? { visibility: 'hidden' } : null"
          :aria-hidden="loading || failed ? 'true' : null"
        >{{ loading || failed ? t('modulesHub.catalogue.count', { n: 10 }, 10) : t('modulesHub.catalogue.count', { n: rows.length }, rows.length) }}</span>
      </div>
      <div
        class="lz-cat__search"
        data-test="r24-catalogue-search"
      >
        <VIcon
          icon="tabler-search"
          size="18"
        />
        <input
          v-model="query"
          type="search"
          :placeholder="t('modulesHub.catalogue.search')"
          :aria-label="t('modulesHub.catalogue.search')"
          data-test="modules-search"
        >
      </div>
      <div
        class="lz-cat__chips"
        role="group"
        :aria-label="t('modulesHub.catalogue.domains')"
        data-test="r24-catalogue-domains"
      >
        <button
          type="button"
          class="lz-cat__chip"
          :aria-pressed="domain === 'all'"
          data-test="r24-domain-all"
          @click="domain = 'all'"
        >
          {{ t('modulesHub.domain.all') }} <span class="lz-cat__chip-n">{{ searched.length }}</span>
        </button>
        <button
          v-for="f in facets"
          :key="f.key"
          type="button"
          class="lz-cat__chip"
          :aria-pressed="domain === f.key"
          :data-test="`r24-domain-${f.key}`"
          :data-count="f.count"
          @click="domain = f.key"
        >
          {{ t(`modulesHub.domain.${f.key}`) }} <span class="lz-cat__chip-n">{{ f.count }}</span>
        </button>
      </div>
      <div
        class="lz-cat__sort"
        data-test="r24-catalogue-sort"
      >
        <label
          for="lz-cat-sort"
          class="lz-cat__sort-label"
        >{{ t('modulesHub.catalogue.sortLabel') }}</label>
        <select
          id="lz-cat-sort"
          v-model="sort"
          class="lz-cat__select"
        >
          <option
            v-for="s in sortItems"
            :key="s.value"
            :value="s.value"
          >
            {{ s.title }}
          </option>
        </select>
      </div>

      <div
        class="lz-cat__list"
        :aria-busy="loading ? 'true' : 'false'"
        data-test="r24-catalogue-list"
      >
        <template v-if="loading">
          <div
            v-for="i in 6"
            :key="i"
            class="lz-cat__row lz-cat__row--skeleton"
          >
            <span class="lz-cat__sk lz-cat__sk--tile" />
            <span class="lz-cat__sk lz-cat__sk--text" />
          </div>
        </template>
        <div
          v-else-if="failed"
          class="lz-cat__state"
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
          v-else-if="!page.total"
          class="lz-cat__state"
          data-test="modules-empty"
        >
          <span>{{ query ? t('modulesHub.catalogue.noResult', { q: query }) : t('modulesHub.catalogue.empty') }}</span>
          <VBtn
            v-if="query || domain !== 'all'"
            variant="text"
            size="small"
            @click="query = ''; domain = 'all'"
          >
            {{ t('modulesHub.catalogue.reset') }}
          </VBtn>
        </div>
        <ul
          v-else
          class="lz-cat__rows"
          data-test="modules-grid"
        >
          <li
            v-for="m in page.visible"
            :key="m.key"
            class="lz-cat__row"
            data-test="r24-catalogue-row"
            :data-key="m.key"
            :data-purchasable="String(!!m.purchasable)"
            :data-paid="String(isPaid(m))"
          >
            <div
              :data-test="`module-card-${m.key}`"
              class="lz-cat__row-main"
              role="button"
              tabindex="0"
              @click="onRow(m)"
              @keydown.enter="onRow(m)"
            >
              <ModuleIdentity :module="m" />
              <span class="lz-cat__text">
                <span
                  class="lz-cat__name lz-ellipsis"
                  :title="name(m)"
                >{{ name(m) }}</span>
                <span
                  class="lz-cat__benefit"
                  :title="benefit(m)"
                >{{ benefit(m) }}</span>
              </span>
              <span
                v-if="m.domain"
                class="lz-cat__domain"
              >{{ t(`modulesHub.domain.${m.domain}`) }}</span>
              <span class="lz-cat__offer">
                <template v-if="availability(m) === 'option' && price(m)">
                  <span class="lz-cat__offer-kind">{{ t('modulesHub.availability.option') }}</span>
                  <span
                    class="lz-cat__price"
                    data-test="r24-price"
                    :data-amount-cents="m.list_price.amount_cents"
                  >{{ price(m).label }}</span>
                  <span class="lz-cat__offer-note">{{ price(m).unit === 'seat_month' ? t('modulesHub.price.perSeat', { n: price(m).included }) : t('modulesHub.price.perMonth') }}</span>
                </template>
                <template v-else-if="availability(m) === 'included'">
                  <span class="lz-cat__offer-kind lz-cat__offer-kind--included">{{ t('modulesHub.availability.included') }}</span>
                  <span class="lz-cat__offer-note">{{ t('modulesHub.availability.includedNote') }}</span>
                </template>
                <template v-else-if="availability(m) === 'upgrade'">
                  <span class="lz-cat__offer-kind">{{ t('modulesHub.availability.upgrade') }}</span>
                  <span
                    v-if="m.upgrade_target_plan"
                    class="lz-cat__offer-note"
                  >{{ t('modulesHub.availability.upgradeNote', { plan: m.upgrade_target_plan }) }}</span>
                </template>
                <template v-else-if="availability(m) === 'quote'">
                  <span class="lz-cat__offer-kind">{{ t('modulesHub.availability.quote') }}</span>
                </template>
                <template v-else-if="m.display_state === 'market_not_ready'">
                  <span class="lz-cat__offer-note">{{ t('modulesHub.availability.marketNotReady') }}</span>
                </template>
              </span>
            </div>
            <div class="lz-cat__act">
              <template v-if="action(m) && action(m).key !== 'details'">
                <VBtn
                  size="small"
                  :variant="action(m).key === 'activate' ? 'flat' : 'outlined'"
                  :color="action(m).key === 'activate' ? 'primary' : undefined"
                  :disabled="action(m).disabled"
                  :loading="busyKey === m.key"
                  :data-test="action(m).key === 'activate' ? `module-activate-${m.key}` : `module-${action(m).key}-${m.key}`"
                  :data-action="action(m).key"
                  class="lz-cat__btn"
                  @click.stop="emit('action', m, action(m).key)"
                >
                  {{ actionLabel(m) }}
                </VBtn>
              </template>
              <VBtn
                v-if="canQuote(m)"
                size="small"
                variant="text"
                data-test="r24-action-quote"
                @click.stop="emit('quote', m)"
              >
                {{ t('modulesHub.action.quote') }}
              </VBtn>
              <span
                v-if="action(m)?.disabled"
                class="lz-cat__reason"
                data-test="r24-action-reason"
              >{{ t(`modulesHub.reason.${action(m).reason}`) }}</span>
              <VIcon
                icon="tabler-chevron-right"
                size="18"
                class="lz-cat__chev lz-flip-rtl"
              />
            </div>
          </li>
        </ul>
        <div
          v-if="!loading && !failed && page.total"
          class="lz-cat__more"
        >
          <span data-test="r24-catalogue-shown">{{ t('modulesHub.catalogue.shown', { n: page.shown, total: page.total }) }}</span>
          <VBtn
            v-if="page.more"
            variant="outlined"
            size="small"
            data-test="r24-catalogue-more"
            @click="pages++"
          >
            {{ t('modulesHub.catalogue.more', { n: Math.min(6, page.total - page.shown) }) }}
          </VBtn>
        </div>
      </div>
    </section>

    <!-- C6 — « En préparation » : Platform's editorial choice, no price, no action (Q3) -->
    <section
      v-if="upcoming.length && !loading"
      class="lz-cat__upcoming"
      data-test="r24-upcoming"
    >
      <h2 class="lz-cat__up-title">
        {{ t('modulesHub.upcoming.title') }}
      </h2>
      <p class="lz-cat__up-lead">
        {{ t('modulesHub.upcoming.lead') }}
      </p>
      <ul class="lz-cat__up-list">
        <li
          v-for="u in upcoming"
          :key="u.key"
          class="lz-cat__up-row"
          data-test="r24-upcoming-row"
          :data-key="u.key"
        >
          <ModuleIdentity
            :module="u"
            small
          />
          <span class="lz-cat__text">
            <span class="lz-cat__name lz-ellipsis">{{ name(u) }}</span>
            <span
              class="lz-cat__benefit"
              :title="benefit(u)"
            >{{ benefit(u) }}</span>
          </span>
          <span class="lz-cat__up-state"><span class="lz-ring" />{{ t('modulesHub.upcoming.state') }}</span>
        </li>
      </ul>
    </section>

    <p
      v-if="!loading"
      class="lz-cat__foot"
    >
      {{ t('modulesHub.catalogue.footnote') }}
    </p>
  </div>
</template>

<style scoped>
.lz-cat { display: flex; flex-direction: column; gap: 2rem; min-inline-size: 0; }
.lz-ellipsis { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

/* C2 — the contrasted band (the brand's ink), text + hub */
.lz-cat__banner {
  display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 20.5rem); gap: 2rem; align-items: center;
  padding: 2.5rem; border-radius: 22px;
  background: rgb(var(--v-theme-contrast)); color: rgb(var(--v-theme-on-contrast));
}
.lz-cat__banner-text { min-inline-size: 0; }
.lz-cat__eyebrow { margin: 0 0 .5rem; font-size: var(--lz-type-secondary-size); line-height: var(--lz-type-secondary-line); font-weight: 500; color: rgba(var(--v-theme-on-contrast), .72); color: color-mix(in srgb, rgb(var(--v-theme-primary)) 45%, rgb(var(--v-theme-on-contrast))); }
.lz-cat__banner-title { margin: 0; font-size: var(--lz-type-banner-size); line-height: var(--lz-type-banner-line); font-weight: 600; color: inherit; /* the theme colours headings for a light surface ; this one sits on the contrasted banner */ letter-spacing: -.02em; text-wrap: balance; overflow-wrap: anywhere; }
.lz-cat__banner-body { margin: .875rem 0 1.5rem; max-inline-size: 34rem; font-size: var(--lz-type-body-size); line-height: var(--lz-type-body-line); color: rgba(var(--v-theme-on-contrast), .78); overflow-wrap: anywhere; }
.lz-cat__banner-cta { max-inline-size: 100%; background: rgb(var(--v-theme-surface)) !important; color: rgb(var(--v-theme-on-surface)) !important; }
.lz-cat__hub { position: relative; block-size: 17rem; min-inline-size: 0; }
.lz-cat__hub-lines { position: absolute; inset: 0; inline-size: 100%; block-size: 100%; overflow: visible; }
.lz-cat__hub-lines line { stroke: rgba(var(--v-theme-on-contrast), .28); stroke-width: 1.2; vector-effect: non-scaling-stroke; }
.lz-cat__hub-lines .lz-cat__hub-dash { stroke: rgb(var(--v-theme-primary)); stroke-dasharray: 4 4; }
.lz-cat__hub-core {
  position: absolute; inset-block-start: 50%; inset-inline-start: 50%; transform: translate(-50%, -50%);
  display: grid; place-items: center; inline-size: 4.75rem; block-size: 4.75rem; border-radius: 16px;
  background: rgb(var(--v-theme-primary)); color: rgb(var(--v-theme-on-primary));
  font-family: var(--lz-font-wordmark); font-size: 2rem; font-weight: 700;
}
[dir="rtl"] .lz-cat__hub-core { transform: translate(50%, -50%); }
.lz-cat__node { position: absolute; display: flex; flex-direction: column; align-items: center; gap: .375rem; inline-size: 6.5rem; transform: translate(-50%, -50%); }
[dir="rtl"] .lz-cat__node { transform: translate(50%, -50%); }
.lz-cat__node--0 { inset-inline-start: 14%; inset-block-start: 16%; flex-direction: column-reverse; }
.lz-cat__node--1 { inset-inline-start: 86%; inset-block-start: 16%; flex-direction: column-reverse; }
.lz-cat__node--2 { inset-inline-start: 14%; inset-block-start: 84%; }
.lz-cat__node--next { inset-inline-start: 86%; inset-block-start: 84%; color: color-mix(in srgb, rgb(var(--v-theme-primary)) 55%, rgb(var(--v-theme-on-contrast))); }
.lz-cat__node-tile { display: grid; place-items: center; inline-size: 3.5rem; block-size: 3.5rem; border-radius: 12px; background: rgba(var(--v-theme-on-contrast), .1); border: 1px solid rgba(var(--v-theme-on-contrast), .14); }
.lz-cat__node-tile--next { background: transparent; border: 1.5px dashed rgb(var(--v-theme-primary)); }
.lz-cat__node-label { max-inline-size: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: var(--lz-type-component-size); color: rgba(var(--v-theme-on-contrast), .82); }
.lz-cat__node--next .lz-cat__node-label { color: inherit; }

/* C3 */
.lz-cat__head { display: flex; align-items: baseline; justify-content: space-between; gap: 1rem; margin-block-end: 1rem; }
.lz-cat__title, .lz-cat__up-title { margin: 0; font-size: var(--lz-type-section-size); line-height: var(--lz-type-section-line); font-weight: 600; letter-spacing: -.01em; color: rgb(var(--v-theme-on-surface)); }
.lz-cat__count { flex: none; font-size: var(--lz-type-secondary-size); color: rgb(var(--v-theme-muted)); }
.lz-cat__search { display: flex; align-items: center; gap: .625rem; inline-size: min(100%, 20rem); block-size: 2.5rem; padding-inline: .875rem; border-radius: 10px; background: rgb(var(--v-theme-surface)); border: 1px solid rgba(var(--v-border-color), .14); color: rgb(var(--v-theme-muted)); }
.lz-cat__search input { flex: 1 1 auto; min-inline-size: 0; border: 0; outline: 0; background: transparent; font: inherit; font-size: var(--lz-type-body-size); color: rgb(var(--v-theme-on-surface)); }
.lz-cat__search:focus-within { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: 1px; }
.lz-cat__chips { display: flex; flex-wrap: wrap; gap: .5rem; margin-block: 1rem .75rem; }
.lz-cat__chip { display: inline-flex; align-items: center; gap: .375rem; block-size: 2.25rem; padding-inline: .875rem; border-radius: 999px; border: 1px solid rgba(var(--v-border-color), .14); background: rgb(var(--v-theme-surface)); font-size: var(--lz-type-body-size); font-weight: 500; color: rgb(var(--v-theme-on-surface)); white-space: nowrap; cursor: pointer; }
.lz-cat__chip[aria-pressed="true"] { background: rgb(var(--v-theme-contrast)); border-color: transparent; color: rgb(var(--v-theme-on-contrast)); }
.lz-cat__chip-n { font-size: var(--lz-type-caption-size); font-variant-numeric: tabular-nums; opacity: .72; }
.lz-cat__sort { display: flex; align-items: center; justify-content: flex-end; gap: .5rem; margin-block-end: .75rem; }
.lz-cat__sort-label { font-size: var(--lz-type-secondary-size); color: rgb(var(--v-theme-muted)); }
.lz-cat__select { block-size: 2.25rem; padding-inline: .75rem 1.75rem; border-radius: 10px; border: 1px solid rgba(var(--v-border-color), .14); background: rgb(var(--v-theme-surface)); color: rgb(var(--v-theme-on-surface)); font: inherit; font-size: var(--lz-type-body-size); font-weight: 500; }
.lz-cat__list { border-radius: 16px; background: rgb(var(--v-theme-surface)); border: 1px solid rgba(var(--v-border-color), .08); padding: .25rem 1.5rem; min-block-size: calc(6 * 6.25rem); }
.lz-cat__rows { list-style: none; margin: 0; padding: 0; }
.lz-cat__row { display: flex; align-items: center; gap: 1rem; min-block-size: 6.25rem; padding-block: 1rem; }
.lz-cat__row + .lz-cat__row { border-block-start: 1px solid rgba(var(--v-border-color), .1); }
.lz-cat__row-main { flex: 1 1 auto; min-inline-size: 0; display: grid; grid-template-columns: auto minmax(0, 1fr) 11rem 11rem; align-items: center; gap: 1.25rem; cursor: pointer; border-radius: 10px; }
.lz-cat__row-main:focus-visible { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: 4px; }
.lz-cat__text { display: flex; flex-direction: column; min-inline-size: 0; }
.lz-cat__name { font-size: var(--lz-type-component-size); line-height: var(--lz-type-component-line); font-weight: 600; color: rgb(var(--v-theme-on-surface)); }
.lz-cat__benefit { font-size: var(--lz-type-body-size); line-height: var(--lz-type-body-line); color: rgb(var(--v-theme-muted)); overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow-wrap: anywhere; }
.lz-cat__domain { justify-self: start; max-inline-size: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; padding: .125rem .5rem; border-radius: 6px; background: rgb(var(--v-theme-inset)); font-size: var(--lz-type-caption-size); font-weight: 500; color: rgb(var(--v-theme-on-surface)); }
.lz-cat__offer { display: flex; flex-direction: column; align-items: flex-end; text-align: end; min-inline-size: 0; }
.lz-cat__offer-kind { font-size: var(--lz-type-caption-size); color: rgb(var(--v-theme-muted)); }
.lz-cat__offer-kind--included { color: rgb(var(--v-theme-success)); font-weight: 500; }
.lz-cat__price { font-size: var(--lz-type-component-size); font-weight: 600; font-variant-numeric: tabular-nums; color: rgb(var(--v-theme-on-surface)); white-space: nowrap; }
.lz-cat__offer-note { font-size: var(--lz-type-caption-size); color: rgb(var(--v-theme-muted)); overflow-wrap: anywhere; }
.lz-cat__act { flex: none; display: flex; align-items: center; justify-content: flex-end; flex-wrap: wrap; gap: .5rem; max-inline-size: 13rem; }
.lz-cat__btn { max-inline-size: 100%; }
.lz-cat__btn.v-btn--variant-outlined { border-color: rgba(var(--v-border-color), .22); color: rgb(var(--v-theme-on-surface)); }
.lz-cat__reason { flex-basis: 100%; text-align: end; font-size: var(--lz-type-caption-size); color: rgb(var(--v-theme-muted)); }
.lz-cat__chev { color: rgb(var(--v-theme-muted)); }
.lz-cat__more { display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding-block: 1rem; border-block-start: 1px solid rgba(var(--v-border-color), .1); font-size: var(--lz-type-secondary-size); color: rgb(var(--v-theme-muted)); }
.lz-cat__state { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: .75rem; min-block-size: calc(6 * 6.25rem - .5rem); color: rgb(var(--v-theme-muted)); text-align: center; }
.lz-cat__row--skeleton { gap: 1.25rem; }
.lz-cat__sk { display: block; border-radius: 8px; background: rgba(var(--v-theme-on-surface), .08); }
.lz-cat__sk--tile { inline-size: 3.5rem; block-size: 3.5rem; border-radius: 12px; }
.lz-cat__sk--text { inline-size: 45%; block-size: 1rem; }

/* C6 */
.lz-cat__upcoming { padding: 1.5rem; border-radius: 16px; background: rgb(var(--v-theme-inset)); }
.lz-cat__up-title { font-size: var(--lz-type-component-size); }
.lz-cat__up-lead { margin: .25rem 0 1rem; font-size: var(--lz-type-secondary-size); color: rgb(var(--v-theme-muted)); }
.lz-cat__up-list { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 22rem), 1fr)); gap: 1rem 2rem; }
.lz-cat__up-row { display: flex; align-items: center; gap: .875rem; min-inline-size: 0; }
.lz-cat__up-state { flex: none; display: inline-flex; align-items: center; gap: .375rem; font-size: var(--lz-type-secondary-size); color: rgb(var(--v-theme-muted)); }
.lz-ring { inline-size: 8px; block-size: 8px; border-radius: 50%; border: 1.5px solid currentcolor; }
.lz-cat__foot { margin: 0; font-size: var(--lz-type-secondary-size); color: rgb(var(--v-theme-muted)); }

@media (max-width: 1279px) {
  .lz-cat__row-main { grid-template-columns: auto minmax(0, 1fr) 10rem; }
  .lz-cat__domain { display: none; }
}
@media (max-width: 599px) {
  .lz-cat { gap: 1.5rem; }
  .lz-cat__banner { grid-template-columns: minmax(0, 1fr) 6.5rem; gap: .75rem; padding: 1.125rem 1rem; border-radius: 14px; }
  .lz-cat__banner-body { display: none; }
  .lz-cat__banner-cta { margin-block-start: 1rem; }
  .lz-cat__hub { block-size: 6.25rem; }
  .lz-cat__hub-core { inline-size: 2.25rem; block-size: 2.25rem; border-radius: 9px; font-size: 1.125rem; }
  .lz-cat__node { inline-size: auto; }
  .lz-cat__node-tile { inline-size: 1.625rem; block-size: 1.625rem; border-radius: 6px; }
  .lz-cat__node-tile :deep(.v-icon) { font-size: 14px; }
  .lz-cat__node-label { display: none; }
  .lz-cat__search { inline-size: 100%; }
  .lz-cat__chips { flex-wrap: nowrap; overflow-x: auto; scrollbar-width: none; margin-inline: -1rem; padding-inline: 1rem; }
  .lz-cat__list { padding-inline: 1rem; }
  .lz-cat__row { flex-wrap: wrap; gap: .5rem .75rem; min-block-size: 0; padding-block: .875rem; }
  .lz-cat__row-main { grid-template-columns: auto minmax(0, 1fr); gap: .25rem .75rem; }
  .lz-cat__offer { grid-column: 2; flex-direction: row; flex-wrap: wrap; align-items: baseline; justify-content: flex-start; gap: .375rem; text-align: start; }
  .lz-cat__act { flex-basis: 100%; max-inline-size: none; justify-content: flex-start; padding-inline-start: 3.25rem; }
  .lz-cat__chev { display: none; }
  .lz-cat__reason { text-align: start; }
  .lz-cat__more { flex-direction: column; align-items: stretch; text-align: center; }
}
</style>
