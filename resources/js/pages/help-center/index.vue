<script setup>
import AppAccessState from '@/components/app/AppAccessState.vue'
import { useHelpCenter } from '@/composables/useHelpCenter'
import HelpCenterFooter from './_HelpCenterFooter.vue'
import HelpCenterHeader from './_HelpCenterHeader.vue'
import HelpCenterKnowledgeBase from './_HelpCenterKnowledgeBase.vue'
import HelpCenterSearchResults from './_HelpCenterSearchResults.vue'

definePage({
  meta: {
    layout: 'blank',
    public: true,
  },
})

const { t } = useI18n()
const { data, searchResults, hasSupportModule, loading, fetchLanding, search, canContactSupport, loadError } = useHelpCenter()
const searchQuery = ref('')
const showResults = ref(false)

let debounceTimer = null

function onSearch(val) {
  searchQuery.value = val
  clearTimeout(debounceTimer)
  if (!val || val.length < 2) {
    searchResults.value = []
    showResults.value = false

    return
  }
  debounceTimer = setTimeout(async () => {
    await search(val)
    showResults.value = true
  }, 300)
}

// ADR-787 — un raccourci n'est proposé que si le serveur sert l'article (sujet ET article visibles
// pour cet utilisateur, dans cette société) : jamais de lien vers une aide refusée.
const visibleArticles = computed(() => {
  const set = new Set()
  const topics = [...(data.value?.groups || []).flatMap(g => g.published_topics || []), ...(data.value?.ungrouped_topics || [])]
  for (const tp of topics) for (const a of tp.top_articles || []) set.add(`${tp.slug}/${a.slug}`)

  return set
})
const reachable = items => items.filter(i => visibleArticles.value.has(`${i.topicSlug}/${i.articleSlug}`))

// ── Quick Actions by audience ──
const quickActions = computed(() => reachable(rawQuickActions.value).slice(0, 4))
const rawQuickActions = computed(() => {
  const audience = data.value?.audience
  if (audience === 'platform') {
    return [
      { icon: 'tabler-file-invoice', label: t('helpCenter.actions.fixInvoice'), topicSlug: 'facturation-revenus', articleSlug: 'emettre-avoir-appliquer-coupon', color: 'error' },
      { icon: 'tabler-building', label: t('helpCenter.actions.manageClient'), topicSlug: 'gestion-clients', articleSlug: 'consulter-detail-entreprise', color: 'primary' },
      { icon: 'tabler-alert-triangle', label: t('helpCenter.actions.resolveAlert'), topicSlug: 'operations-monitoring', articleSlug: 'centre-alertes', color: 'warning' },
      { icon: 'tabler-puzzle', label: t('helpCenter.actions.activateModule'), topicSlug: 'modules-catalogue', articleSlug: 'gerer-modules-entreprise', color: 'success' },
    ]
  }
  if (audience === 'company') {
    return [
      { icon: 'tabler-user-plus', label: t('helpCenter.actions.addMember'), topicSlug: 'membres', articleSlug: 'inviter-nouveau-membre', color: 'primary' },
      { icon: 'tabler-file-upload', label: t('helpCenter.actions.sendDocument'), topicSlug: 'documents', articleSlug: 'telecharger-gerer-document', color: 'success' },
      { icon: 'tabler-receipt', label: t('helpCenter.actions.understandInvoice'), topicSlug: 'facturation', articleSlug: 'comprendre-votre-facture', color: 'info' },
      { icon: 'tabler-puzzle', label: t('helpCenter.actions.activateModule'), topicSlug: 'modules', articleSlug: 'activer-un-module', color: 'warning' },
      // Espace salarié (ADR-787)
      { icon: 'tabler-clock', label: t('helpCenter.actions.myHours'), topicSlug: 'mon-espace-salarie', articleSlug: 'pointer-mes-heures', color: 'primary' },
      { icon: 'tabler-beach', label: t('helpCenter.actions.requestLeave'), topicSlug: 'mon-espace-salarie', articleSlug: 'demander-une-absence', color: 'success' },
      { icon: 'tabler-receipt', label: t('helpCenter.actions.myPayslips'), topicSlug: 'mon-espace-salarie', articleSlug: 'mes-documents-et-bulletins', color: 'info' },
      { icon: 'tabler-user-circle', label: t('helpCenter.actions.myAccount'), topicSlug: 'mon-espace-salarie', articleSlug: 'mon-compte-et-mes-coordonnees', color: 'warning' },
    ]
  }
  // public
  return [
    { icon: 'tabler-rocket', label: t('helpCenter.actions.discoverLeezr'), topicSlug: 'presentation', articleSlug: 'quest-ce-que-leezr', color: 'primary' },
    { icon: 'tabler-target', label: t('helpCenter.actions.isItForMe'), topicSlug: 'presentation', articleSlug: 'a-qui-sadresse-leezr', color: 'info' },
    { icon: 'tabler-layout-dashboard', label: t('helpCenter.actions.howItWorks'), topicSlug: 'presentation', articleSlug: 'comment-fonctionne-la-plateforme', color: 'success' },
    { icon: 'tabler-gift', label: t('helpCenter.actions.freeTrial'), topicSlug: 'tarification', articleSlug: 'la-periode-dessai-gratuite', color: 'warning' },
  ]
})

// ── Common Problems by audience ──
const commonProblems = computed(() => reachable(rawProblems.value))
const rawProblems = computed(() => {
  const audience = data.value?.audience
  if (audience === 'platform') {
    return [
      { icon: 'tabler-credit-card-off', label: t('helpCenter.problems.paymentFailed'), topicSlug: 'facturation-revenus', articleSlug: 'traiter-paiements-prelevements' },
      { icon: 'tabler-file-alert', label: t('helpCenter.problems.wrongInvoice'), topicSlug: 'facturation-revenus', articleSlug: 'emettre-avoir-appliquer-coupon' },
      { icon: 'tabler-user-off', label: t('helpCenter.problems.clientBlocked'), topicSlug: 'gestion-clients', articleSlug: 'cycle-vie-client' },
      { icon: 'tabler-urgent', label: t('helpCenter.problems.criticalAlert'), topicSlug: 'operations-monitoring', articleSlug: 'centre-alertes' },
      { icon: 'tabler-mail-off', label: t('helpCenter.problems.emailNotDelivered'), topicSlug: 'configuration-plateforme', articleSlug: 'configuration-email' },
    ]
  }
  if (audience === 'company') {
    return [
      { icon: 'tabler-lock-access', label: t('helpCenter.problems.cantLogin'), topicSlug: 'demarrage', articleSlug: 'premiers-pas-apres-inscription' },
      { icon: 'tabler-file-question', label: t('helpCenter.problems.dontUnderstandInvoice'), topicSlug: 'facturation', articleSlug: 'comprendre-votre-facture' },
      { icon: 'tabler-file-off', label: t('helpCenter.problems.documentWontSend'), topicSlug: 'documents', articleSlug: 'telecharger-gerer-document' },
      { icon: 'tabler-mail-off', label: t('helpCenter.problems.memberNoInvite'), topicSlug: 'membres', articleSlug: 'inviter-nouveau-membre' },
      { icon: 'tabler-puzzle-off', label: t('helpCenter.problems.moduleNotWorking'), topicSlug: 'modules', articleSlug: 'activer-un-module' },
      { icon: 'tabler-clock-off', label: t('helpCenter.problems.clockLeftOpen'), topicSlug: 'mon-espace-salarie', articleSlug: 'pointer-mes-heures' },
      { icon: 'tabler-lock', label: t('helpCenter.problems.profileLocked'), topicSlug: 'mon-espace-salarie', articleSlug: 'mon-compte-et-mes-coordonnees' },
    ]
  }

  // public — no problems section
  return []
})

function actionRoute(action) {
  return {
    name: 'help-center-topic-slug-article-slug',
    params: { topicSlug: action.topicSlug, articleSlug: action.articleSlug },
  }
}

onMounted(fetchLanding)
</script>

<template>
  <div class="help-center-page">
    <HelpCenterHeader />

    <div v-if="data">
      <!-- Search hero -->
      <div style="position: relative;">
        <AppSearchHeader
          :subtitle="$t('documentation.heroSubtitle')"
          custom-class="rounded-0"
          :placeholder="$t('documentation.searchPlaceholder')"
          @update:model-value="onSearch"
        >
          <template #title>
            <h4
              class="text-h4 font-weight-medium"
              style="color: rgba(var(--v-theme-primary), 1);"
            >
              {{ $t('documentation.publicTitle') }}
            </h4>
          </template>
        </AppSearchHeader>

        <!-- Search results overlay -->
        <div
          v-if="showResults"
          class="search-results-overlay"
        >
          <VContainer>
            <HelpCenterSearchResults
              :results="searchResults"
              :query="searchQuery"
              :has-support-module="hasSupportModule"
              :common-problems="commonProblems"
              @select="showResults = false"
            />
          </VContainer>
        </div>
      </div>

      <!-- Quick Actions -->
      <div class="help-center-section bg-surface">
        <VContainer>
          <h5 class="text-h5 text-center mb-6">
            {{ $t('helpCenter.whatDoYouWant') }}
          </h5>
          <VRow class="justify-center">
            <VCol
              v-for="action in quickActions"
              :key="action.articleSlug"
              cols="6"
              sm="3"
            >
              <VCard
                :to="actionRoute(action)"
                class="text-center pa-4 h-100 quick-action-card"
                flat
                border
              >
                <VAvatar
                  :color="action.color"
                  variant="tonal"
                  size="48"
                  class="mb-3"
                >
                  <VIcon
                    :icon="action.icon"
                    size="24"
                  />
                </VAvatar>
                <div class="text-body-1 font-weight-medium">
                  {{ action.label }}
                </div>
              </VCard>
            </VCol>
          </VRow>
        </VContainer>
      </div>

      <!-- Common Problems -->
      <div
        v-if="commonProblems.length"
        class="help-center-section problems-section"
      >
        <VContainer>
          <div class="d-flex align-center justify-center gap-x-2 mb-6">
            <VIcon
              icon="tabler-alert-triangle"
              color="warning"
              size="28"
            />
            <h5 class="text-h5">
              {{ $t('helpCenter.commonProblems') }}
            </h5>
          </div>
          <VRow class="justify-center">
            <VCol
              v-for="problem in commonProblems"
              :key="problem.articleSlug"
              cols="12"
              sm="6"
              md="4"
            >
              <VCard
                :to="actionRoute(problem)"
                class="problem-card"
                flat
                border
              >
                <VCardText class="d-flex align-center gap-x-3 pa-3">
                  <VAvatar
                    color="warning"
                    variant="tonal"
                    size="36"
                  >
                    <VIcon
                      :icon="problem.icon"
                      size="20"
                    />
                  </VAvatar>
                  <span class="text-body-1 font-weight-medium">
                    {{ problem.label }}
                  </span>
                  <VSpacer />
                  <VIcon
                    icon="tabler-chevron-right"
                    size="18"
                    color="warning"
                  />
                </VCardText>
              </VCard>
            </VCol>
          </VRow>
        </VContainer>
      </div>

      <!-- Knowledge Base -->
      <div class="help-center-section">
        <VContainer>
          <h4 class="text-h4 text-center mb-6">
            {{ $t('documentation.knowledgeBase') }}
          </h4>
          <HelpCenterKnowledgeBase
            :groups="data.groups"
            :ungrouped-topics="data.ungrouped_topics"
          />
        </VContainer>
      </div>

      <!-- Still need help? -->
      <div class="help-center-section bg-surface">
        <HelpCenterFooter :can-contact-support="canContactSupport" />
      </div>
    </div>

    <div
      v-else-if="loading"
      class="text-center py-16"
    >
      <VProgressCircular
        indeterminate
        color="primary"
      />
    </div>
    <AppAccessState
      v-else-if="loadError"
      :icon="loadError === 'not_found' ? 'tabler-file-unknown' : 'tabler-cloud-off'"
      color="secondary"
      :title="t(loadError === 'not_found' ? 'helpCenter.notFoundTitle' : 'helpCenter.errorTitle')"
      :message="t(loadError === 'not_found' ? 'helpCenter.notFoundMessage' : 'helpCenter.errorMessage')"
      :actions="[{ label: t('helpCenter.backToHelp'), to: '/help-center', testid: 'help-back' }]"
      testid="help-load-error"
    />
  </div>
</template>

<style lang="scss">
.help-center-page {
  .search-header {
    background-size: cover !important;
    padding-block: 9.25rem 4.75rem !important;
  }

  .help-center-section {
    padding-block: 5.25rem;
  }

  .search-results-overlay {
    position: absolute;
    z-index: 10;
    inline-size: 100%;
  }

  .quick-action-card {
    cursor: pointer;
    transition: all 0.2s ease;

    &:hover {
      border-color: rgba(var(--v-theme-primary), 0.5) !important;
      transform: translateY(-2px);
    }
  }

  .problems-section {
    background: rgba(var(--v-theme-warning), 0.04);
  }

  .problem-card {
    cursor: pointer;
    transition: all 0.2s ease;
    border-color: rgba(var(--v-theme-warning), 0.3) !important;

    &:hover {
      border-color: rgba(var(--v-theme-warning), 0.7) !important;
      background: rgba(var(--v-theme-warning), 0.06);
    }
  }
}

@media (max-width: 960px) and (min-width: 600px) {
  .help-center-page {
    .v-container {
      padding-inline: 2rem !important;
    }
  }
}

@media (max-width: 599px) {
  .help-center-page {
    .search-header {
      padding-block: 7rem 2rem !important;
      padding-inline: 2rem !important;
    }

    .help-center-section {
      padding-block: 3.5rem;
    }
  }
}
</style>
