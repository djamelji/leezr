<script setup>
// Workforce 6.0 (proposal, docs/bmad/leezr-workforce-6/03, 06, 07, 08) — Company › Réglages › Intégrations.
// Prototype: fictitious data, nothing connected, devOnly. Shows: who is connected, what is shared, in which
// direction, how often, with which rights, last sync, how to fix an error, how to stop everything ; catalogue
// honest about verified capabilities ; API & service accounts ; supervision. Advanced mode reveals technical detail.
import LabBanner from '@/components/design-lab/LabBanner.vue'

definePage({ meta: { devOnly: true } })

const route = useRoute()
const tab = ref(route.query.tab || 'connections')
const advanced = ref(false)
const stopAll = ref(false)
const detail = ref(route.query.detail || null)

const connections = ref([
  {
    id: 'cabinet', name: 'Cabinet Durand & Associés', kind: 'Prestataire de paie (fichier + portail)', icon: 'tabler-building-bank', color: 'primary',
    status: 'active', last: 'Aujourd\'hui 08:12', next: 'Le 25 à 18:00',
    flows: [
      { label: 'Variables de paie', dir: 'out', master: 'Leezr', freq: 'Mensuelle, après gel', on: true },
      { label: 'Bulletins PDF', dir: 'in', master: 'Cabinet', freq: 'À réception', on: true },
      { label: 'Accusés et corrections', dir: 'in', master: 'Cabinet', freq: 'À réception', on: true },
    ],
    shared: ['Identité de travail', 'Matricule', 'Contrat (type, dates, temps)', 'Temps validés', 'Absences (catégorie)'],
    sensitive: [],
    tech: { auth: 'Utilisateur invité · rôle payroll_provider', scopes: ['payroll_variables:read', 'payroll_returns:write', 'documents.payslip:write'] },
  },
  {
    id: 'silae', name: 'Silae', kind: 'Logiciel de paie (API)', icon: 'tabler-calculator', color: 'info',
    status: 'error', last: 'Hier 18:00 · échec', next: 'Suspendu jusqu\'à correction',
    error: { title: '2 salariés sans matricule Silae', action: 'Rapprocher les 2 salariés', cause: 'Karim Mansour et Léa Roux n\'ont pas d\'identifiant chez Silae : leurs variables n\'ont pas été envoyées. Les 46 autres l\'ont été.' },
    flows: [
      { label: 'Variables de paie', dir: 'out', master: 'Leezr', freq: 'Mensuelle', on: true },
      { label: 'Salariés', dir: 'in', master: 'Silae', freq: 'Quotidienne (lecture)', on: true },
      { label: 'Bulletins', dir: 'in', master: 'Silae', freq: '—', on: false, unavailable: 'Non exposé par l\'API pour votre contrat' },
    ],
    shared: ['Identité de travail', 'Matricule', 'Temps validés', 'Absences (catégorie)'],
    sensitive: [],
    tech: { auth: 'Clé d\'abonnement + secret client · dossier 0412', scopes: ['payroll_variables:read', 'employees:read'] },
  },
  {
    id: 'erp', name: 'ERP Transport (API interne)', kind: 'Compte de service Leezr', icon: 'tabler-plug-connected', color: 'success',
    status: 'active', last: 'Il y a 4 min', next: 'Temps réel (webhooks)',
    flows: [
      { label: 'Plannings publiés', dir: 'out', master: 'Leezr', freq: 'Webhook à chaque publication', on: true },
      { label: 'Collaborateurs', dir: 'out', master: 'Leezr', freq: 'À la demande (API)', on: true },
    ],
    shared: ['Identité de travail', 'Plannings'],
    sensitive: [],
    tech: { auth: 'Clé API lzr_live_••••4f2a · expire le 01/06/2027', scopes: ['employees:read', 'schedules:read', 'events:read'] },
  },
  {
    id: 'caisse', name: 'Caisse de congés transport', kind: 'Via votre logiciel de paie', icon: 'tabler-beach', color: 'secondary',
    status: 'setup', last: '—', next: '—',
    info: 'Pas de connexion directe : la caisse reçoit la DSN de votre logiciel de paie. Leezr transmet les congés « caisse » séparément et le code caisse de vos contrats.',
    flows: [{ label: 'Congés caisse (distincts)', dir: 'out', master: 'Leezr', freq: 'Avec les variables', on: false }],
    shared: [],
    sensitive: [],
    tech: { auth: '—', scopes: [] },
  },
])

const statusPill = s => ({
  active: { text: 'Connecté', color: 'success', icon: 'tabler-circle-check' },
  error: { text: 'Action requise', color: 'error', icon: 'tabler-alert-circle' },
  paused: { text: 'En pause', color: 'warning', icon: 'tabler-player-pause' },
  setup: { text: 'À configurer', color: 'secondary', icon: 'tabler-settings' },
})[s]

const dirIcon = d => ({ out: 'tabler-arrow-right', in: 'tabler-arrow-left', both: 'tabler-arrows-left-right' })[d]
const dirText = d => ({ out: 'Leezr → partenaire', in: 'Partenaire → Leezr', both: 'Dans les deux sens' })[d]

const catalogue = [
  { cat: 'Paie', items: [
    { name: 'Prestataire de paie (fichier + portail)', badge: 'Disponible', color: 'success', desc: 'Tout logiciel ou cabinet : export des variables, dépôt des bulletins, accusés.' },
    { name: 'Silae', badge: 'API vérifiée', color: 'success', desc: 'Variables (envoi), salariés (lecture). Bulletins : selon contrat.' },
    { name: 'ADP', badge: 'En qualification', color: 'warning', desc: 'Nécessite ADP API Central souscrit par votre entreprise.' },
    { name: 'Sage Paie', badge: 'Par fichier', color: 'info', desc: 'Pas d\'API publique vérifiée : export au format d\'import Sage.' },
  ] },
  { cat: 'Congés et SIRH', items: [
    { name: 'Lucca', badge: 'Sur demande', color: 'secondary', desc: 'Lecture des congés vers le planning.' },
  ] },
  { cat: 'Documents et communications', items: [
    { name: 'Signature électronique', badge: 'Disponible', color: 'success', desc: 'Prestataire externe via l\'adaptateur existant.' },
    { name: 'Recommandé électronique qualifié', badge: 'Bientôt', color: 'secondary', desc: 'Consentement du salarié requis, facturé à l\'envoi.' },
  ] },
  { cat: 'Universel', items: [
    { name: 'Import / export CSV', badge: 'Inclus', color: 'success', desc: 'Simulation avant import, détection des doublons.' },
    { name: 'SFTP planifié', badge: 'Pro', color: 'primary', desc: 'Dépôt d\'exports et relève de retours.' },
    { name: 'Webhooks', badge: 'Inclus', color: 'success', desc: 'Événements signés vers vos outils.' },
  ] },
]

const runs = [
  { when: 'Aujourd\'hui 08:12', conn: 'Cabinet Durand', flow: 'Bulletins PDF', res: '48 rapprochés · 0 en revue', color: 'success' },
  { when: 'Hier 18:00', conn: 'Silae', flow: 'Variables novembre', res: '46 envoyés · 2 en échec', color: 'error' },
  { when: 'Hier 06:00', conn: 'Silae', flow: 'Salariés (lecture)', res: '48 lus · 1 conflit', color: 'warning' },
  { when: 'Il y a 4 min', conn: 'ERP Transport', flow: 'Webhook shift.published', res: 'Livré (200) en 180 ms', color: 'success' },
]

const current = computed(() => connections.value.find(c => c.id === detail.value))
</script>

<template>
  <div>
    <LabBanner
      release="Workforce 6.0"
      name="Centre des intégrations"
      compare="/company/settings (nouvelle section Intégrations)"
    />

    <div class="d-flex flex-wrap align-center gap-3 mb-5">
      <div class="flex-grow-1">
        <h1 class="text-h3 font-weight-bold lz-title">
          Intégrations
        </h1>
        <div class="text-body-1 text-medium-emphasis">
          Qui est connecté à Leezr, ce qui est partagé, dans quel sens — et comment tout arrêter.
        </div>
      </div>
      <VSwitch
        v-model="advanced"
        label="Mode avancé"
        density="compact"
        hide-details
        color="primary"
        data-test="integrations-advanced"
      />
      <VBtn
        color="error"
        variant="tonal"
        prepend-icon="tabler-plug-connected-x"
        data-test="integrations-stop-all"
        @click="stopAll = true"
      >
        Tout arrêter
      </VBtn>
    </div>

    <div class="lz-summary mb-5">
      <div
        v-for="s in [
          { icon: 'tabler-plug-connected', color: 'success', value: 2, label: 'Connexions actives', hint: '1 à configurer' },
          { icon: 'tabler-alert-circle', color: 'error', value: 1, label: 'Action requise', hint: 'Silae · 2 salariés' },
          { icon: 'tabler-git-merge', color: 'warning', value: 1, label: 'Conflit à résoudre', hint: 'rien n\'a été écrasé' },
          { icon: 'tabler-refresh', color: 'info', value: 4, label: 'Synchronisations (24 h)', hint: '1 échec' },
        ]"
        :key="s.label"
        class="lz-summary__item"
      >
        <VAvatar
          :color="s.color"
          variant="tonal"
          rounded="lg"
        >
          <VIcon :icon="s.icon" />
        </VAvatar>
        <div>
          <div class="lz-summary__value">
            {{ s.value }}
          </div>
          <div class="text-body-2">
            {{ s.label }} <span class="text-medium-emphasis">· {{ s.hint }}</span>
          </div>
        </div>
      </div>
    </div>

    <VTabs
      v-model="tab"
      class="mb-4"
    >
      <VTab value="connections">
        Mes connexions
      </VTab>
      <VTab value="catalogue">
        Catalogue
      </VTab>
      <VTab value="api">
        API et automatisations
      </VTab>
      <VTab value="supervision">
        Supervision
      </VTab>
    </VTabs>

    <VWindow v-model="tab">
      <!-- Connections -->
      <VWindowItem value="connections">
        <div class="d-flex flex-column gap-4">
          <VCard
            v-for="c in connections"
            :key="c.id"
            class="lzr-card lzr-card--flat"
            :data-test="`connection-${c.id}`"
          >
            <VCardItem>
              <template #prepend>
                <VAvatar
                  :color="c.color"
                  variant="tonal"
                  rounded="lg"
                  size="44"
                >
                  <VIcon :icon="c.icon" />
                </VAvatar>
              </template>
              <VCardTitle class="d-flex align-center gap-2 flex-wrap">
                {{ c.name }}
                <VChip
                  size="small"
                  :color="statusPill(c.status).color"
                  variant="tonal"
                  :prepend-icon="statusPill(c.status).icon"
                >
                  {{ statusPill(c.status).text }}
                </VChip>
              </VCardTitle>
              <VCardSubtitle>{{ c.kind }} · Dernière synchronisation : {{ c.last }} · Prochaine : {{ c.next }}</VCardSubtitle>
              <template #append>
                <div class="d-flex gap-2">
                  <VBtn
                    size="small"
                    variant="text"
                    @click="detail = c.id"
                  >
                    Détails
                  </VBtn>
                  <VBtn
                    size="small"
                    variant="tonal"
                    :prepend-icon="c.status === 'setup' ? 'tabler-settings' : 'tabler-player-pause'"
                  >
                    {{ c.status === 'setup' ? 'Configurer' : 'Pause' }}
                  </VBtn>
                </div>
              </template>
            </VCardItem>

            <VCardText>
              <VAlert
                v-if="c.error"
                type="error"
                variant="tonal"
                density="compact"
                class="mb-3"
              >
                <strong>{{ c.error.title }}.</strong> {{ c.error.cause }}
                <template #append>
                  <VBtn
                    size="small"
                    color="error"
                    variant="flat"
                  >
                    {{ c.error.action }}
                  </VBtn>
                </template>
              </VAlert>
              <VAlert
                v-if="c.info"
                type="info"
                variant="tonal"
                density="compact"
                class="mb-3"
              >
                {{ c.info }}
              </VAlert>

              <div class="lz-flows">
                <div
                  v-for="f in c.flows"
                  :key="f.label"
                  class="lz-flow"
                  :class="{ 'lz-flow--off': !f.on }"
                >
                  <VIcon
                    :icon="dirIcon(f.dir)"
                    size="18"
                    :color="f.on ? 'primary' : undefined"
                  />
                  <div class="min-w-0">
                    <div class="text-body-2 font-weight-medium">
                      {{ f.label }}
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      {{ f.unavailable || `${dirText(f.dir)} · maître : ${f.master} · ${f.freq}` }}
                    </div>
                  </div>
                  <VSwitch
                    :model-value="f.on"
                    :disabled="!!f.unavailable"
                    density="compact"
                    hide-details
                    color="primary"
                    :aria-label="`Activer ${f.label}`"
                  />
                </div>
              </div>

              <div
                v-if="c.shared.length"
                class="mt-3 d-flex flex-wrap align-center gap-2"
              >
                <span class="text-caption text-medium-emphasis">Données partagées :</span>
                <VChip
                  v-for="d in c.shared"
                  :key="d"
                  size="x-small"
                  variant="outlined"
                >
                  {{ d }}
                </VChip>
                <VChip
                  size="x-small"
                  color="success"
                  variant="tonal"
                  prepend-icon="tabler-lock"
                >
                  Aucune donnée sensible
                </VChip>
              </div>

              <div
                v-if="advanced"
                class="lz-tech mt-3"
              >
                <div><span class="text-medium-emphasis">Authentification :</span> {{ c.tech.auth }}</div>
                <div v-if="c.tech.scopes.length">
                  <span class="text-medium-emphasis">Scopes :</span>
                  <code
                    v-for="s in c.tech.scopes"
                    :key="s"
                    class="ms-1"
                  >{{ s }}</code>
                </div>
              </div>
            </VCardText>
          </VCard>
        </div>
      </VWindowItem>

      <!-- Catalogue -->
      <VWindowItem value="catalogue">
        <VAlert
          type="info"
          variant="tonal"
          density="compact"
          class="mb-4"
        >
          Seules les capacités <strong>vérifiées</strong> pour votre marché et votre offre sont proposées. Une intégration « en qualification » n'est pas encore activable.
        </VAlert>
        <div
          v-for="g in catalogue"
          :key="g.cat"
          class="mb-5"
        >
          <div class="text-overline text-medium-emphasis mb-2">
            {{ g.cat }}
          </div>
          <VRow class="card-grid card-grid-sm">
            <VCol
              v-for="it in g.items"
              :key="it.name"
              cols="12"
              sm="6"
              lg="4"
            >
              <VCard class="lzr-card lzr-card--raised h-auto">
                <VCardItem>
                  <VCardTitle class="text-body-1 font-weight-medium">
                    {{ it.name }}
                  </VCardTitle>
                  <template #append>
                    <VChip
                      size="x-small"
                      :color="it.color"
                      variant="tonal"
                    >
                      {{ it.badge }}
                    </VChip>
                  </template>
                </VCardItem>
                <VCardText class="text-body-2 text-medium-emphasis">
                  {{ it.desc }}
                </VCardText>
              </VCard>
            </VCol>
          </VRow>
        </div>
      </VWindowItem>

      <!-- API & automations -->
      <VWindowItem value="api">
        <VRow>
          <VCol
            cols="12"
            lg="7"
          >
            <VCard class="lzr-card lzr-card--flat">
              <VCardItem>
                <VCardTitle>Comptes de service</VCardTitle>
                <VCardSubtitle>Accès machine à l'API Leezr · jamais un compte utilisateur</VCardSubtitle>
                <template #append>
                  <VBtn
                    size="small"
                    color="primary"
                    prepend-icon="tabler-key"
                  >
                    Créer un accès
                  </VBtn>
                </template>
              </VCardItem>
              <VTable density="comfortable">
                <thead>
                  <tr>
                    <th>Nom</th>
                    <th>Droits</th>
                    <th>Dernier appel</th>
                    <th />
                  </tr>
                </thead>
                <tbody>
                  <tr>
                    <td>
                      <div class="font-weight-medium">
                        ERP Transport
                      </div>
                      <div class="text-caption text-medium-emphasis">
                        Créé par Alice Martin · expire le 01/06/2027
                      </div>
                    </td>
                    <td>
                      <VChip
                        size="x-small"
                        variant="tonal"
                        class="me-1"
                      >
                        Collaborateurs · lecture
                      </VChip>
                      <VChip
                        size="x-small"
                        variant="tonal"
                      >
                        Plannings · lecture
                      </VChip>
                    </td>
                    <td class="text-body-2">
                      il y a 4 min
                    </td>
                    <td>
                      <VBtn
                        size="small"
                        variant="text"
                        color="error"
                      >
                        Révoquer
                      </VBtn>
                    </td>
                  </tr>
                  <tr>
                    <td>
                      <div class="font-weight-medium">
                        Script BI
                      </div>
                      <div class="text-caption text-warning">
                        Inactif depuis 94 jours
                      </div>
                    </td>
                    <td>
                      <VChip
                        size="x-small"
                        variant="tonal"
                      >
                        Temps validés · lecture
                      </VChip>
                    </td>
                    <td class="text-body-2">
                      22/08/2026
                    </td>
                    <td>
                      <VBtn
                        size="small"
                        variant="tonal"
                        color="error"
                      >
                        Révoquer
                      </VBtn>
                    </td>
                  </tr>
                </tbody>
              </VTable>
              <VCardText>
                <VAlert
                  type="warning"
                  variant="tonal"
                  density="compact"
                  icon="tabler-shield-lock"
                >
                  Les données <strong>sensibles</strong> (santé, numéro de sécurité sociale, IBAN, rémunération) ne sont jamais incluses par défaut. Les ouvrir exige un motif et chaque lecture est journalisée.
                </VAlert>
              </VCardText>
            </VCard>
          </VCol>
          <VCol
            cols="12"
            lg="5"
          >
            <VCard class="lzr-card lzr-card--flat mb-4">
              <VCardItem>
                <VCardTitle>Webhooks</VCardTitle>
                <VCardSubtitle>Événements signés envoyés à vos outils</VCardSubtitle>
              </VCardItem>
              <VList density="compact">
                <VListItem
                  title="https://erp.exemple.fr/leezr"
                  subtitle="shift.published · employee.updated · Dernier envoi : 200 (180 ms)"
                  prepend-icon="tabler-webhook"
                />
              </VList>
              <VCardText
                v-if="advanced"
                class="lz-tech"
              >
                Signature : <code>Leezr-Signature: t=…,v1=HMAC-SHA256</code> · tolérance 5 min · reprises 1, 5, 15, 60 min, puis file des rejets.
              </VCardText>
            </VCard>
            <VCard class="lzr-card lzr-card--flat">
              <VCardItem>
                <VCardTitle>Documentation</VCardTitle>
                <VCardSubtitle>API Leezr v1 · OpenAPI · bac à sable</VCardSubtitle>
              </VCardItem>
              <VCardText class="d-flex gap-2 flex-wrap">
                <VBtn
                  size="small"
                  variant="tonal"
                  prepend-icon="tabler-book"
                >
                  Référence de l'API
                </VBtn>
                <VBtn
                  size="small"
                  variant="text"
                  prepend-icon="tabler-flask"
                >
                  Bac à sable
                </VBtn>
              </VCardText>
            </VCard>
          </VCol>
        </VRow>
      </VWindowItem>

      <!-- Supervision -->
      <VWindowItem value="supervision">
        <VCard class="lzr-card lzr-card--flat mb-4">
          <VCardItem>
            <VCardTitle>Dernières synchronisations</VCardTitle>
          </VCardItem>
          <VTable density="comfortable">
            <thead>
              <tr>
                <th>Quand</th>
                <th>Connexion</th>
                <th>Flux</th>
                <th>Résultat</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="r in runs"
                :key="r.when + r.flow"
              >
                <td class="text-body-2">
                  {{ r.when }}
                </td>
                <td>{{ r.conn }}</td>
                <td>{{ r.flow }}</td>
                <td>
                  <VChip
                    size="small"
                    :color="r.color"
                    variant="tonal"
                  >
                    {{ r.res }}
                  </VChip>
                </td>
              </tr>
            </tbody>
          </VTable>
        </VCard>
        <VCard class="lzr-card lzr-card--flat">
          <VCardItem>
            <template #prepend>
              <VAvatar
                color="warning"
                variant="tonal"
                rounded="lg"
              >
                <VIcon icon="tabler-git-merge" />
              </VAvatar>
            </template>
            <VCardTitle>Conflit : Jules Petit · téléphone</VCardTitle>
            <VCardSubtitle>Modifié dans Leezr (Alice, 14:02) et chez Silae (14:05) depuis la dernière synchronisation · rien n'a été écrasé</VCardSubtitle>
          </VCardItem>
          <VCardText class="d-flex flex-wrap gap-2">
            <VBtn
              size="small"
              variant="tonal"
            >
              Garder Leezr (06 12 …)
            </VBtn>
            <VBtn
              size="small"
              variant="tonal"
            >
              Garder Silae (07 44 …)
            </VBtn>
            <VBtn
              size="small"
              variant="text"
            >
              Ignorer ce champ pour cette connexion
            </VBtn>
          </VCardText>
        </VCard>
      </VWindowItem>
    </VWindow>

    <!-- Detail drawer -->
    <VNavigationDrawer
      :model-value="!!current"
      location="end"
      temporary
      width="420"
      @update:model-value="v => !v && (detail = null)"
    >
      <div
        v-if="current"
        class="pa-5"
        data-test="connection-detail"
      >
        <div class="d-flex align-center gap-3 mb-4">
          <VAvatar
            :color="current.color"
            variant="tonal"
            rounded="lg"
          >
            <VIcon :icon="current.icon" />
          </VAvatar>
          <div>
            <div class="text-h6">
              {{ current.name }}
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ current.kind }}
            </div>
          </div>
        </div>
        <div class="text-overline text-medium-emphasis">
          Qui calcule quoi
        </div>
        <VList density="compact">
          <VListItem
            v-for="f in current.flows"
            :key="f.label"
            :title="f.label"
            :subtitle="`Système maître : ${f.master}`"
            :prepend-icon="dirIcon(f.dir)"
          />
        </VList>
        <div class="text-overline text-medium-emphasis mt-3">
          Journal
        </div>
        <div class="text-body-2">
          Connexion créée le 02/11/2026 par Alice Martin · 14 synchronisations · 0 donnée sensible lue.
        </div>
        <VDivider class="my-4" />
        <div class="d-flex flex-column gap-2">
          <VBtn
            variant="tonal"
            prepend-icon="tabler-player-pause"
          >
            Mettre en pause
          </VBtn>
          <VBtn
            color="error"
            variant="tonal"
            prepend-icon="tabler-plug-x"
          >
            Révoquer la connexion
          </VBtn>
          <div class="text-caption text-medium-emphasis">
            Révoquer détruit les accès et arrête les flux. L'historique et les identifiants de rapprochement sont conservés.
          </div>
        </div>
      </div>
    </VNavigationDrawer>

    <!-- Stop all -->
    <VDialog
      v-model="stopAll"
      max-width="520"
    >
      <VCard>
        <VCardItem>
          <VCardTitle>Arrêter toutes les intégrations ?</VCardTitle>
          <VCardSubtitle>3 connexions et 1 compte de service</VCardSubtitle>
        </VCardItem>
        <VCardText class="text-body-2">
          Tous les flux sont mis en pause immédiatement, les webhooks cessent d'être envoyés et les comptes de service sont suspendus. Rien n'est supprimé : vous pourrez reprendre connexion par connexion.
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="stopAll = false"
          >
            Annuler
          </VBtn>
          <VBtn
            color="error"
            @click="stopAll = false"
          >
            Tout mettre en pause
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped>
.lz-title { letter-spacing: -.03em; }
.lz-summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem; }
.lz-summary__item { display: flex; align-items: center; gap: .875rem; padding: 1rem 1.125rem; border-radius: 14px; background: rgb(var(--v-theme-surface)); border: 1px solid rgba(var(--v-border-color), .1); }
.lz-summary__value { font-size: 1.5rem; font-weight: 700; line-height: 1.1; }
.lz-flows { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: .75rem; }
.lz-flow { display: flex; align-items: center; gap: .75rem; padding: .625rem .75rem; border-radius: 10px; border: 1px solid rgba(var(--v-border-color), .1); }
.lz-flow > .min-w-0 { flex: 1; }
.lz-flow--off { opacity: .6; }
.lz-tech { font-size: .8125rem; padding: .625rem .75rem; border-radius: 8px; background: rgba(var(--v-theme-on-surface), .04); }
.min-w-0 { min-width: 0; }
</style>
