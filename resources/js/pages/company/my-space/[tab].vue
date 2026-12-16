<script setup>
import AppPageHeader from '@/components/app/AppPageHeader.vue'

// ADR-769 (M7 LOT 3) — « Mon espace » : point d'entrée UNIQUE du self-service de la personne
// connectée, indépendant de son rôle administratif et des modules de l'entreprise. Chaque rubrique
// n'apparaît que si sa capacité existe réellement (réponse serveur `/profile/space`) ; aucun
// formulaire n'est dupliqué : documents, bulletins et signatures réutilisent les moteurs existants.
// ADR-947 — l'ancienne page « Mon activité » est fusionnée ici : quatre sections (Aujourd'hui · Mes absences ·
// Mes documents · Mon profil). Les deux natures de documents restent séparées : « À fournir » (pièces DEMANDÉES)
// et « Reçus » (documents ÉMIS par l'entreprise). Les anciennes adresses d'onglet restent valides.
import { useRoute, useRouter } from 'vue-router'
import AppSectionNavigation from '@/core/components/AppSectionNavigation.vue'
import AccountSettingsDocuments from '@/views/pages/account-settings/AccountSettingsDocuments.vue'
import MyPayslips from '@/views/pages/my-space/MyPayslips.vue'
import MySignatures from '@/views/pages/my-space/MySignatures.vue'
import MyExitDocuments from '@/views/pages/my-space/MyExitDocuments.vue'
import MyWork from '@/views/pages/my-space/MyWork.vue'
import MyHours from '@/views/pages/my-space/MyHours.vue'
import MyWorkIncidents from '@/pages/company/workforce/_MyWorkIncidents.vue'
import { usePersonalSpaceStore } from '@/modules/company/me/personal-space.store'
import { useAuthStore } from '@/core/stores/auth'
import { $api } from '@/utils/api'

definePage({ meta: { navActiveLink: 'company-my-space-tab' } })

const { t } = useI18n()
const route = useRoute('company-my-space-tab')
const router = useRouter()
const space = usePersonalSpaceStore()
const auth = useAuthStore()

// ── Sous-onglets de « Mes documents » (chacun par sa capacité ; adresses historiques conservées) ──
const DOC_TABS = [
  { value: 'documents', icon: 'tabler-upload', cap: 'documents' }, // À fournir — pièces demandées
  { value: 'received', icon: 'tabler-file-download', cap: 'hr_documents' }, // Reçus — documents émis
  { value: 'payslips', icon: 'tabler-receipt', cap: 'payslips' },
  { value: 'signatures', icon: 'tabler-writing-sign', cap: 'signatures' },
  { value: 'exit-documents', icon: 'tabler-file-certificate', cap: 'exit_documents' }, // ADR-943
  // EMP-FIX-01 — my professional incidents where « Aujourd'hui » is not offered : a former employee consults them (Option A,
  // read-only), a person on leave or suspended reads and answers them (R3, as the server allows)
  { value: 'work-incidents', icon: 'tabler-alert-triangle', show: () => space.can('work_incidents_readonly') || (space.can('work_incidents') && !space.can('employment')) },
]

const docTabs = computed(() => DOC_TABS.filter(x => (x.show ? x.show() : space.can(x.cap))))
const docBadge = v => ({ documents: space.counts.document_requests, signatures: space.counts.signatures_to_sign }[v] || 0)

// ── Sections (ordre ADR-947 ; la première disponible est la section par défaut) ──
const SECTIONS = [
  { value: 'today', icon: 'tabler-clock-play', available: () => space.can('employment') },
  { value: 'hours', icon: 'tabler-clock-hour-4', available: () => space.can('employment') }, // MF-2 (J-09) : mes heures
  { value: 'absences', icon: 'tabler-beach', available: () => space.can('employment') },
  { value: 'documents', icon: 'tabler-files', available: () => docTabs.value.length > 0 },
  { value: 'overview', icon: 'tabler-user', available: () => space.can('profile') }, // « Mon profil »
]

const sections = computed(() => SECTIONS.filter(s => s.available())
  .map(s => ({ value: s.value, icon: s.icon, label: t(`mySpace.sections.${s.value}`), short: t(`mySpace.sectionsShort.${s.value}`) })))

const sectionOf = tab => (DOC_TABS.some(d => d.value === tab) ? 'documents' : tab)
const isAvailable = tab => (sectionOf(tab) === 'documents' ? docTabs.value.some(d => d.value === tab) : sections.value.some(s => s.value === tab))
const firstTabOf = section => (section === 'documents' ? docTabs.value[0]?.value : section)

const currentSection = computed({
  get: () => sectionOf(route.params.tab),
  set: section => router.push({ name: 'company-my-space-tab', params: { tab: firstTabOf(section) } }),
})

const currentDocTab = computed({
  get: () => route.params.tab,
  set: tab => router.push({ name: 'company-my-space-tab', params: { tab } }),
})

// Une rubrique n'est RENDUE que si sa capacité existe : en accès direct par URL à une rubrique
// indisponible, rien ne se monte (donc aucun appel API) avant le retour à la première section disponible.
const activeTab = computed(() => (isAvailable(route.params.tab) ? route.params.tab : null))

const ensureTab = () => {
  if (!isAvailable(route.params.tab) && sections.value.length)
    router.replace({ name: 'company-my-space-tab', params: { tab: firstTabOf(sections.value[0].value) }, query: route.query, hash: route.hash })
}

// ── À fournir : même composant et mêmes endpoints que l'ancien onglet des paramètres du compte ──
const documents = ref([])
const documentsLoading = ref(false)

const loadDocuments = async () => {
  if (!space.can('documents')) return
  documentsLoading.value = true
  try { documents.value = (await $api('/profile/documents')).documents || [] }
  catch { documents.value = [] }
  finally { documentsLoading.value = false }
}

onMounted(async () => {
  await space.load()
  ensureTab()
  if (route.params.tab === 'documents') loadDocuments()
})
watch(() => route.params.tab, tab => {
  if (!space.ready) return
  ensureTab()
  if (tab === 'documents' && !documents.value.length) loadDocuments()
})

// ── Mon profil : identité et sécurité dans « Mon compte », contrat si une fiche salarié existe ──
const firstName = computed(() => auth.user?.first_name || '')

const profileLinks = [
  { key: 'profile', icon: 'tabler-user', to: { name: 'account-settings-tab', params: { tab: 'account' } } },
  { key: 'security', icon: 'tabler-lock', to: { name: 'account-settings-tab', params: { tab: 'security' } } },
]
</script>

<template>
  <div data-test="my-space">
    <AppPageHeader
      :eyebrow="t('l7.family.me')"
      :title="t('mySpace.title')"
      :description="t('mySpace.subtitle')"
    />

    <VSkeletonLoader
      v-if="space.loading && !space.ready"
      type="article, list-item-two-line@3"
    />
    <VAlert
      v-else-if="space.failed"
      type="error"
      variant="tonal"
    >
      {{ t('mySpace.loadError') }}
      <template #append>
        <VBtn
          size="small"
          variant="text"
          @click="space.load(true)"
        >
          {{ t('common.retry') }}
        </VBtn>
      </template>
    </VAlert>

    <template v-else-if="space.ready">
      <AppSectionNavigation
        v-if="sections.length > 1"
        v-model="currentSection"
        :sections="sections"
        class="mb-5"
      />

      <!-- ═══ Aujourd'hui · Mes absences : l'ancienne page « Mon activité », par partie ═══ -->
      <MyWork
        v-if="activeTab === 'today'"
        part="today"
        data-test="my-space-today"
      />
      <MyHours
        v-else-if="activeTab === 'hours'"
        data-test="my-space-hours"
      />
      <MyWork
        v-else-if="activeTab === 'absences'"
        part="absences"
        data-test="my-space-absences"
      />

      <!-- ═══ Mes documents : À fournir · Reçus · Bulletins · Signatures · Fin de contrat ═══ -->
      <template v-else-if="sectionOf(activeTab) === 'documents'">
        <VTabs
          v-if="docTabs.length > 1"
          v-model="currentDocTab"
          show-arrows
          class="mb-4"
          data-test="my-space-doc-tabs"
        >
          <VTab
            v-for="d in docTabs"
            :key="d.value"
            :value="d.value"
            :prepend-icon="d.icon"
            :data-test="`my-space-doc-tab-${d.value}`"
          >
            {{ t(`mySpace.docTabs.${d.value}`) }}
            <VChip
              v-if="docBadge(d.value)"
              color="warning"
              size="x-small"
              label
              class="ms-2"
            >
              {{ docBadge(d.value) }}
            </VChip>
          </VTab>
        </VTabs>

        <template v-if="activeTab === 'documents'">
          <VSkeletonLoader
            v-if="documentsLoading && !documents.length"
            type="table-row@4"
          />
          <VCard v-else-if="!documents.length">
            <VCardText class="text-center text-medium-emphasis py-10">
              <VIcon
                icon="tabler-file-off"
                size="44"
                class="text-disabled mb-3"
              />
              <div class="text-body-1 mb-1">
                {{ t('mySpace.documents.emptyTitle') }}
              </div>
              <div class="text-body-2">
                {{ t('mySpace.documents.emptyHint') }}
              </div>
            </VCardText>
          </VCard>
          <AccountSettingsDocuments
            v-else
            :documents="documents"
            @refresh="loadDocuments(); space.load(true)"
          />
        </template>
        <MyWork
          v-else-if="activeTab === 'received'"
          part="received"
        />
        <VCard v-else-if="activeTab === 'payslips'">
          <VCardText><MyPayslips /></VCardText>
        </VCard>
        <VCard v-else-if="activeTab === 'signatures'">
          <VCardText><MySignatures /></VCardText>
        </VCard>
        <VCard v-else-if="activeTab === 'exit-documents'">
          <VCardText><MyExitDocuments /></VCardText>
        </VCard>
        <MyWorkIncidents
          v-else-if="activeTab === 'work-incidents'"
          empty-state
        />
      </template>

      <!-- ═══ Mon profil ═══ -->
      <div
        v-else-if="activeTab === 'overview'"
        class="d-flex flex-column gap-6"
        data-test="my-space-profile"
      >
        <VCard>
          <VList
            lines="two"
            class="py-2"
            role="navigation"
            :aria-label="t('mySpace.sections.overview')"
          >
            <VListItem
              v-for="e in profileLinks"
              :key="e.key"
              :to="e.to"
              :data-test="`my-space-entry-${e.key}`"
            >
              <template #prepend>
                <VAvatar
                  color="secondary"
                  variant="tonal"
                  rounded
                >
                  <VIcon :icon="e.icon" />
                </VAvatar>
              </template>
              <VListItemTitle class="font-weight-medium">
                {{ t(`mySpace.entries.${e.key}.title`) }}
              </VListItemTitle>
              <VListItemSubtitle>
                {{ t(`mySpace.entries.${e.key}.hint`) }}
              </VListItemSubtitle>
              <template #append>
                <VIcon
                  icon="tabler-chevron-right"
                  size="18"
                  class="text-disabled"
                />
              </template>
            </VListItem>
          </VList>
          <VCardText
            v-if="!space.hasEmployee && firstName"
            class="text-body-2 text-medium-emphasis pt-0"
            data-test="my-space-no-employee"
          >
            {{ t('mySpace.noEmployee') }}
          </VCardText>
        </VCard>
        <MyWork
          v-if="space.can('employment')"
          part="contract"
        />
      </div>
    </template>
  </div>
</template>
