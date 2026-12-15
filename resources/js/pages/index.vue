<script setup>
import NavbarThemeSwitcher from '@/layouts/components/NavbarThemeSwitcher.vue'
import LandingPricing from '@/components/landing/LandingPricing.vue'
import LandingProductPreview from '@/components/landing/LandingProductPreview.vue'
import { useAppName } from '@/composables/useAppName'
import { useAuthStore } from '@/core/stores/auth'
import { $api } from '@/utils/api'

/*
 * MF-3B — the public site, rebuilt : a B2B platform that adapts to each trade. Every offer figure comes from the
 * commercial authority (/public/plans, /public/addons — MF-3A) ; the product previews are drawn and captioned as
 * illustrative ; no testimonial, client logo or statistic is shown (none exists yet).
 */
definePage({
  meta: {
    layout: 'blank',
    public: true,
  },
})

usePublicTheme()

const { t, tm, rt } = useI18n()
const appName = useAppName()
const auth = useAuthStore()

const offer = ref({ plans: [], jobdomains: [], billing_policy: {} })

function setMeta(name, content) {
  let el = document.head.querySelector(`meta[name="${name}"]`)
  if (!el) {
    el = document.createElement('meta')
    el.setAttribute('name', name)
    document.head.appendChild(el)
  }
  el.setAttribute('content', content)
}

onMounted(async () => {
  document.title = t('landing.seo.title', { app: appName.value })
  setMeta('description', t('landing.seo.description'))
  try { offer.value = await $api('/public/plans') }
  catch { /* the page stays readable without the offer */ }
})

const tradeLabel = jd => (jd.key === 'logistique' ? t('landing.deliveryLogistics') : jd.label)

// « no credit card » only where it is true (a free plan, or a trial that does not ask for a payment method)
const noCardLine = computed(() => {
  const free = offer.value.plans.find(p => !p.price_monthly && !p.price_yearly)
  if (free) return t('landing.freePlanNoCard', { plan: free.name })
  const trial = offer.value.plans.some(p => p.trial_days > 0)

  return trial && offer.value.billing_policy?.trial_requires_payment_method === false ? t('landing.trialNoCard') : ''
})

const list = key => (tm(key) || []).map(x => rt(x))

const areas = [
  { key: 'team', icon: 'tabler-users' },
  { key: 'planning', icon: 'tabler-calendar-time' },
  { key: 'leave', icon: 'tabler-beach' },
  { key: 'payroll', icon: 'tabler-receipt' },
  { key: 'documents', icon: 'tabler-file-certificate' },
  { key: 'operations', icon: 'tabler-truck-delivery' },
]

const area = ref('team')
const steps = ['trade', 'prepared', 'team']
const faq = ['trial', 'options', 'change', 'payment', 'data', 'trade']

// light reveal on scroll ; nothing moves for people who ask for reduced motion
const vReveal = {
  mounted(el) {
    if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches || !('IntersectionObserver' in window)) return
    el.classList.add('reveal')

    const io = new IntersectionObserver(entries => entries.forEach(e => {
      if (e.isIntersecting) {
        el.classList.add('reveal-in')
        io.disconnect()
      }
    }), { threshold: 0.12 })

    io.observe(el)
  },
}
</script>

<template>
  <div class="landing-page">
    <!-- ─── Navigation ─────────────────────────────── -->
    <VAppBar
      flat
      class="landing-navbar"
    >
      <VContainer class="d-flex align-center">
        <RouterLink
          to="/"
          class="d-flex align-center text-decoration-none"
          :aria-label="appName"
        >
          <BrandLogo size="md" />
        </RouterLink>

        <nav
          class="d-none d-md-flex align-center gap-1 ms-8"
          :aria-label="t('landing.nav.aria')"
        >
          <VBtn
            variant="text"
            href="#fonctionnalites"
          >
            {{ t('landing.nav.features') }}
          </VBtn>
          <VBtn
            variant="text"
            href="#comment"
          >
            {{ t('landing.nav.how') }}
          </VBtn>
          <VBtn
            variant="text"
            href="#tarifs"
            data-test="landing-nav-pricing"
          >
            {{ t('landing.nav.pricing') }}
          </VBtn>
          <VBtn
            variant="text"
            href="#faq"
          >
            {{ t('landing.nav.faq') }}
          </VBtn>
        </nav>

        <VSpacer />

        <div class="d-flex align-center gap-2">
          <NavbarThemeSwitcher />
          <VBtn
            v-if="auth.isLoggedIn"
            color="primary"
            to="/home"
          >
            {{ t('landing.goToDashboard') }}
          </VBtn>
          <template v-else>
            <VBtn
              variant="text"
              to="/login"
              class="d-none d-sm-flex"
            >
              {{ t('landing.signIn') }}
            </VBtn>
            <VBtn
              color="primary"
              to="/register"
            >
              {{ t('landing.startFree') }}
            </VBtn>
          </template>
        </div>
      </VContainer>
    </VAppBar>

    <main>
      <!-- ─── Hero ───────────────────────────────────── -->
      <section class="hero-section">
        <VContainer>
          <VRow align="center">
            <VCol
              cols="12"
              md="6"
              class="text-center text-md-start"
            >
              <VChip
                color="primary"
                variant="tonal"
                label
                class="mb-6"
              >
                {{ t('landing.hero.eyebrow') }}
              </VChip>
              <h1 class="hero-title mb-6">
                {{ t('landing.hero.title') }}
              </h1>
              <p class="text-h6 font-weight-regular text-medium-emphasis mb-8 hero-lead">
                {{ t('landing.hero.lead') }}
              </p>
              <div class="d-flex gap-4 justify-center justify-md-start flex-wrap">
                <VBtn
                  v-if="auth.isLoggedIn"
                  color="primary"
                  size="large"
                  to="/home"
                >
                  {{ t('landing.goToDashboard') }}
                </VBtn>
                <template v-else>
                  <VBtn
                    color="primary"
                    size="large"
                    to="/register"
                    append-icon="tabler-arrow-right"
                    data-test="landing-hero-cta"
                  >
                    {{ t('landing.startFree') }}
                  </VBtn>
                  <VBtn
                    variant="outlined"
                    size="large"
                    href="#fonctionnalites"
                  >
                    {{ t('landing.hero.discover') }}
                  </VBtn>
                </template>
              </div>
              <div class="d-flex flex-wrap gap-x-6 gap-y-2 justify-center justify-md-start mt-6 text-body-2 text-medium-emphasis">
                <span
                  v-if="!auth.isLoggedIn && noCardLine"
                  class="d-flex align-center gap-1"
                >
                  <VIcon
                    icon="tabler-shield-check"
                    size="18"
                    color="success"
                  />{{ noCardLine }}
                </span>
                <span
                  v-for="jd in offer.jobdomains"
                  :key="jd.key"
                  class="d-flex align-center gap-1"
                  data-test="landing-hero-trade"
                >
                  <VIcon
                    icon="tabler-truck-delivery"
                    size="18"
                    color="primary"
                  />{{ t('landing.hero.availableFor', { trade: tradeLabel(jd).toLowerCase() }) }}
                </span>
              </div>
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <LandingProductPreview
                view="home"
                class="hero-preview"
              />
            </VCol>
          </VRow>
        </VContainer>
      </section>

      <!-- ─── Capabilities : one area at a time, with its preview ─── -->
      <section
        id="fonctionnalites"
        v-reveal
        class="py-16"
      >
        <VContainer>
          <div class="text-center mb-10">
            <h2 class="text-h3 font-weight-bold mb-3">
              {{ t('landing.areas.title') }}
            </h2>
            <p
              class="text-body-1 text-medium-emphasis mx-auto"
              style="max-inline-size: 620px;"
            >
              {{ t('landing.areas.lead') }}
            </p>
          </div>

          <VTabs
            v-model="area"
            align-tabs="center"
            show-arrows
            class="mb-8"
          >
            <VTab
              v-for="a in areas"
              :key="a.key"
              :value="a.key"
              :prepend-icon="a.icon"
              :data-test="`landing-area-${a.key}`"
            >
              {{ t(`landing.areas.${a.key}.tab`) }}
            </VTab>
          </VTabs>

          <VWindow v-model="area">
            <VWindowItem
              v-for="a in areas"
              :key="a.key"
              :value="a.key"
            >
              <VRow align="center">
                <VCol
                  cols="12"
                  md="5"
                >
                  <h3 class="text-h4 font-weight-bold mb-3">
                    {{ t(`landing.areas.${a.key}.title`) }}
                  </h3>
                  <p class="text-body-1 text-medium-emphasis mb-5">
                    {{ t(`landing.areas.${a.key}.desc`) }}
                  </p>
                  <div
                    v-for="point in list(`landing.areas.${a.key}.points`)"
                    :key="point"
                    class="d-flex align-start gap-3 mb-3"
                  >
                    <VAvatar
                      size="24"
                      color="success"
                      variant="tonal"
                    >
                      <VIcon
                        icon="tabler-check"
                        size="14"
                      />
                    </VAvatar>
                    <span class="text-body-1">{{ point }}</span>
                  </div>
                </VCol>
                <VCol
                  cols="12"
                  md="7"
                >
                  <LandingProductPreview :view="a.key" />
                </VCol>
              </VRow>
            </VWindowItem>
          </VWindow>
        </VContainer>
      </section>

      <!-- ─── How it works ───────────────────────────── -->
      <section
        id="comment"
        v-reveal
        class="py-16 bg-surface"
      >
        <VContainer>
          <h2 class="text-h3 font-weight-bold text-center mb-12">
            {{ t('landing.how.title') }}
          </h2>
          <VRow>
            <VCol
              v-for="(s, i) in steps"
              :key="s"
              cols="12"
              md="4"
            >
              <div class="d-flex flex-column align-center text-center px-4">
                <VAvatar
                  size="56"
                  color="primary"
                  class="mb-4 text-h5 font-weight-bold"
                >
                  {{ i + 1 }}
                </VAvatar>
                <h3 class="text-h5 font-weight-bold mb-2">
                  {{ t(`landing.how.${s}.title`) }}
                </h3>
                <p class="text-body-1 text-medium-emphasis mb-0">
                  {{ t(`landing.how.${s}.desc`) }}
                </p>
              </div>
            </VCol>
          </VRow>
        </VContainer>
      </section>

      <!-- ─── Offer : plans, the trade's included modules and options (real catalogue) ─── -->
      <div v-reveal>
        <LandingPricing :offer="offer" />
      </div>

      <!-- ─── FAQ ────────────────────────────────────── -->
      <section
        id="faq"
        v-reveal
        class="py-16 bg-surface"
      >
        <VContainer style="max-inline-size: 860px;">
          <h2 class="text-h3 font-weight-bold text-center mb-10">
            {{ t('landing.faq.title') }}
          </h2>
          <VExpansionPanels variant="accordion">
            <VExpansionPanel
              v-for="q in faq"
              :key="q"
              :data-test="`landing-faq-${q}`"
            >
              <VExpansionPanelTitle class="text-body-1 font-weight-medium">
                {{ t(`landing.faq.${q}.q`) }}
              </VExpansionPanelTitle>
              <VExpansionPanelText class="text-body-1 text-medium-emphasis">
                {{ t(`landing.faq.${q}.a`) }}
              </VExpansionPanelText>
            </VExpansionPanel>
          </VExpansionPanels>
        </VContainer>
      </section>

      <!-- ─── Final call to action ───────────────────── -->
      <section
        v-if="!auth.isLoggedIn"
        v-reveal
        class="py-16"
      >
        <VContainer>
          <VCard
            class="cta-card text-center pa-10"
            elevation="0"
          >
            <h2 class="text-h3 font-weight-bold mb-3 text-white">
              {{ t('landing.cta.title') }}
            </h2>
            <p class="text-body-1 mb-6 text-white">
              {{ noCardLine || t('landing.createInMinutes') }}
            </p>
            <VBtn
              size="large"
              color="surface"
              class="text-primary"
              to="/register"
            >
              {{ t('landing.createYourWorkspace') }}
            </VBtn>
          </VCard>
        </VContainer>
      </section>
    </main>

    <!-- ─── Footer ─────────────────────────────────── -->
    <footer class="landing-footer py-8">
      <VContainer class="d-flex flex-column flex-md-row align-center justify-space-between gap-4">
        <span class="text-body-2 text-medium-emphasis">© {{ new Date().getFullYear() }} {{ appName }}. {{ t('landing.allRightsReserved') }}</span>
        <nav
          class="d-flex flex-wrap gap-4 text-body-2"
          :aria-label="t('landing.nav.footerAria')"
        >
          <a href="#fonctionnalites">{{ t('landing.nav.features') }}</a>
          <a href="#tarifs">{{ t('landing.nav.pricing') }}</a>
          <a href="#faq">{{ t('landing.nav.faq') }}</a>
          <RouterLink to="/help-center">
            {{ t('landing.nav.help') }}
          </RouterLink>
          <RouterLink to="/login">
            {{ t('landing.signIn') }}
          </RouterLink>
        </nav>
      </VContainer>
    </footer>
  </div>
</template>

<style lang="scss" scoped>
.landing-page {
  background: rgb(var(--v-theme-background));
  color: rgb(var(--v-theme-on-background));

  section[id] {
    scroll-margin-block-start: 72px;
  }
}

.landing-navbar {
  backdrop-filter: blur(10px);
  background: rgba(var(--v-theme-surface), 0.85) !important;
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.hero-section {
  background:
    radial-gradient(60% 60% at 85% 20%, rgba(var(--v-theme-primary), 0.16), transparent 70%),
    radial-gradient(50% 50% at 0% 100%, rgba(var(--v-theme-info), 0.1), transparent 70%);
  padding-block: calc(64px + 4rem) 5rem;
}

.hero-title {
  font-size: clamp(2.2rem, 5vw, 3.6rem);
  font-weight: 800;
  letter-spacing: -0.02em;
  line-height: 1.1;
}

.hero-lead {
  max-inline-size: 560px;

  @media (max-width: 959px) {
    margin-inline: auto;
  }
}

.hero-preview {
  @media (prefers-reduced-motion: no-preference) {
    animation: float-in 0.8s ease-out both;
  }
}

@keyframes float-in {
  from { opacity: 0; transform: translateY(24px); }
  to { opacity: 1; transform: none; }
}

.reveal {
  opacity: 0;
  transform: translateY(24px);
  transition: opacity 0.6s ease-out, transform 0.6s ease-out;
}

.reveal-in {
  opacity: 1;
  transform: none;
}

.cta-card {
  border-radius: 20px;
  background: linear-gradient(135deg, rgb(var(--v-theme-primary)), rgba(var(--v-theme-primary), 0.8)) !important;
  color: rgb(var(--v-theme-on-primary)) !important;
}

.landing-footer {
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));

  a {
    color: rgba(var(--v-theme-on-background), 0.7);
    text-decoration: none;

    &:hover {
      color: rgb(var(--v-theme-primary));
    }
  }
}
</style>
