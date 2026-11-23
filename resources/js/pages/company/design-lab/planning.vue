<script setup>
// Workforce 6.0 (proposal, docs/bmad/leezr-workforce-6/05-planning-cockpit-ux.md) — collaborative weekly planning.
// Prototype: fictitious data, nothing connected, devOnly. Shows: employees × days grid, colours by position,
// draft vs published, leave / rest banners, weekly totals vs contract, coverage row, live presence, version
// conflict (409) resolution, legal warnings computed server-side, AI suggestions (proposals only).
import LabBanner from '@/components/design-lab/LabBanner.vue'

definePage({ meta: { devOnly: true } })

const days = [
  { key: 'mon', label: 'Lun', date: 24 },
  { key: 'tue', label: 'Mar', date: 25 },
  { key: 'wed', label: 'Mer', date: 26 },
  { key: 'thu', label: 'Jeu', date: 27 },
  { key: 'fri', label: 'Ven', date: 28 },
  { key: 'sat', label: 'Sam', date: 29 },
  { key: 'sun', label: 'Dim', date: 30 },
]

const positions = {
  tour: { label: 'Tournée', color: 'primary' },
  quay: { label: 'Quai', color: 'info' },
  disp: { label: 'Exploitation', color: 'success' },
  prep: { label: 'Préparation', color: 'warning' },
}

const people = ref([
  { id: 'karim', name: 'Karim Mansour', i: 'KM', role: 'Chauffeur-livreur', contract: 35 },
  { id: 'lea', name: 'Léa Roux', i: 'LR', role: 'Chauffeur-livreur', contract: 35 },
  { id: 'jules', name: 'Jules Petit', i: 'JP', role: 'Chauffeur-livreur', contract: 35 },
  { id: 'antoine', name: 'Antoine Mercier', i: 'AM', role: 'Chauffeur-livreur', contract: 24 },
  { id: 'camille', name: 'Camille Laurent', i: 'CL', role: 'Préparatrice', contract: 35 },
  { id: 'alice', name: 'Alice Martin', i: 'AM', role: 'Dispatcheuse', contract: 35 },
])

// cell = { kind: 'shift'|'leave'|'rest', start, end, pos, draft, warn, swap, v }
const grid = ref({
  karim: { mon: s('06:00', '14:00', 'tour'), tue: s('06:00', '14:00', 'tour'), wed: { kind: 'rest' }, thu: s('06:00', '14:00', 'tour'), fri: s('14:00', '22:00', 'tour'), sun: { kind: 'rest' } },
  lea: { mon: { kind: 'leave', label: 'Congés payés', span: 3 }, thu: s('08:00', '16:00', 'tour'), fri: s('08:00', '16:00', 'tour') },
  jules: { mon: s('07:00', '15:00', 'tour', { draft: true }), tue: s('07:00', '15:00', 'tour', { draft: true }), wed: s('07:00', '15:00', 'quay', { draft: true }), thu: s('07:00', '15:00', 'tour', { swap: 'Échange proposé à Antoine' }) },
  antoine: { tue: s('09:00', '17:00', 'tour'), wed: s('09:00', '17:00', 'tour'), sat: s('06:00', '12:00', 'tour') },
  camille: { mon: s('05:00', '12:00', 'prep'), tue: s('05:00', '12:00', 'prep'), wed: s('05:00', '12:00', 'prep'), thu: s('05:00', '12:00', 'prep'), fri: s('05:00', '12:00', 'prep') },
  alice: { mon: s('08:00', '17:00', 'disp'), tue: s('08:00', '17:00', 'disp'), wed: s('08:00', '17:00', 'disp'), thu: s('08:00', '17:00', 'disp'), fri: s('08:00', '16:00', 'disp', { warn: '44 h planifiées pour 35 h au contrat : heures supplémentaires à justifier (contrôle serveur)' }) },
})

function s(start, end, pos, extra = {}) {
  return { kind: 'shift', start, end, pos, draft: false, v: 12, ...extra }
}

const coverageNeed = { mon: 2, tue: 3, wed: 2, thu: 4, fri: 2, sat: 1, sun: 0 }

const hours = c => {
  if (c?.kind !== 'shift') return 0
  const [h1, m1] = c.start.split(':').map(Number)
  const [h2, m2] = c.end.split(':').map(Number)

  return ((h2 * 60 + m2) - (h1 * 60 + m1)) / 60
}

const total = p => days.reduce((n, d) => n + hours(grid.value[p.id]?.[d.key]), 0)
const coverage = d => people.value.filter(p => grid.value[p.id]?.[d]?.kind === 'shift' && grid.value[p.id][d].pos === 'tour').length
const drafts = computed(() => Object.values(grid.value).flatMap(r => Object.values(r)).filter(c => c?.draft).length)

const covered = d => {
  const have = coverage(d.key)
  const need = coverageNeed[d.key]
  if (!need) return { text: '–', color: 'secondary' }

  return have >= need
    ? { text: `${have}/${need}`, color: 'success', icon: 'tabler-check' }
    : { text: `${have}/${need}`, color: have === need - 1 ? 'warning' : 'error', icon: 'tabler-alert-triangle' }
}

// Leave banners span several days: skip the cells they cover.
const covers = (pid, dayIdx) => {
  for (let k = 0; k < dayIdx; k++) {
    const c = grid.value[pid]?.[days[k].key]
    if (c?.kind === 'leave' && k + c.span > dayIdx) return true
  }

  return false
}

// Drag & drop (local only : in the real lot, a PATCH with expected_version).
const dragging = ref(null)

const onDrop = (pid, day) => {
  if (!dragging.value) return
  const { from, fromDay } = dragging.value
  if (grid.value[pid]?.[day]) return
  const cell = grid.value[from][fromDay]

  grid.value[pid] = { ...(grid.value[pid] || {}), [day]: { ...cell, draft: true, v: cell.v + 1 } }
  delete grid.value[from][fromDay]
  dragging.value = null
}

// Presence + conflict (409) demo
const conflict = ref(false)
const conflictChoice = ref('theirs')

const suggestions = ref([
  { id: 1, text: 'Jeudi 27 : proposer Antoine Mercier sur Tournée 06:00–14:00', why: 'Disponible, compétence Tournée, 17 h/24 cette semaine. Règles respectées (vérifiées par le serveur).' },
  { id: 2, text: 'Mardi 25 : avancer Léa à 06:00 la semaine prochaine', why: 'Équilibre les heures de nuit sur 4 semaines.' },
])

const applySuggestion = sug => {
  if (sug.id === 1) grid.value.antoine = { ...grid.value.antoine, thu: s('06:00', '14:00', 'tour', { draft: true, ai: true }) }
  suggestions.value = suggestions.value.filter(x => x.id !== sug.id)
}

const mode = ref('week')
</script>

<template>
  <div>
    <LabBanner
      release="Workforce 6.0"
      name="Planning collaboratif"
      compare="/company/workforce/planning"
    />

    <!-- Header -->
    <div class="d-flex flex-wrap align-center gap-3 mb-4">
      <div class="flex-grow-1">
        <h1 class="text-h3 font-weight-bold lz-title">
          Planning <span class="text-medium-emphasis font-weight-regular">· Semaine 48</span>
        </h1>
        <div class="text-body-1 text-medium-emphasis">
          Du 24 au 30 novembre · Livraison
        </div>
      </div>
      <div class="d-flex align-center gap-1">
        <VBtn
          icon="tabler-chevron-left"
          variant="text"
          size="small"
          aria-label="Semaine précédente"
        />
        <VBtn
          variant="tonal"
          size="small"
        >
          Aujourd'hui
        </VBtn>
        <VBtn
          icon="tabler-chevron-right"
          variant="text"
          size="small"
          aria-label="Semaine suivante"
        />
      </div>
      <VBtnToggle
        v-model="mode"
        density="compact"
        variant="outlined"
        divided
        mandatory
      >
        <VBtn value="week">
          Semaine
        </VBtn>
        <VBtn value="day">
          Jour
        </VBtn>
        <VBtn value="posts">
          Postes
        </VBtn>
        <VBtn value="month">
          Mois
        </VBtn>
      </VBtnToggle>
    </div>

    <!-- Live bar: presence, drafts, publish -->
    <VCard class="lzr-card lzr-card--flat mb-4">
      <div class="d-flex flex-wrap align-center gap-3 pa-3">
        <div
          class="d-flex align-center gap-2"
          data-test="planning-presence"
        >
          <span class="lz-live" />
          <VAvatar
            size="28"
            color="info"
            variant="tonal"
          >
            NA
          </VAvatar>
          <span class="text-body-2"><strong>Nadia Amrani</strong> modifie aussi cette semaine</span>
        </div>
        <VSpacer />
        <VChip
          size="small"
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-pencil"
        >
          {{ drafts }} brouillons
        </VChip>
        <VBtn
          variant="text"
          size="small"
          prepend-icon="tabler-git-merge"
          data-test="planning-simulate-conflict"
          @click="conflict = true"
        >
          Simuler une modification concurrente
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-send"
        >
          Publier ({{ drafts }})
        </VBtn>
      </div>
    </VCard>

    <VRow>
      <VCol
        cols="12"
        lg="9"
      >
        <VCard class="lzr-card lzr-card--flat">
          <div
            class="lz-grid"
            data-test="planning-grid"
          >
            <!-- head -->
            <div class="lz-grid__head lz-grid__name">
              Collaborateur
            </div>
            <div
              v-for="d in days"
              :key="d.key"
              class="lz-grid__head"
              :class="{ 'lz-grid__head--weekend': ['sat', 'sun'].includes(d.key) }"
            >
              {{ d.label }} <strong>{{ d.date }}</strong>
            </div>
            <div class="lz-grid__head">
              Total
            </div>

            <!-- rows -->
            <template
              v-for="p in people"
              :key="p.id"
            >
              <div class="lz-grid__name">
                <VAvatar
                  size="32"
                  color="primary"
                  variant="tonal"
                >
                  {{ p.i }}
                </VAvatar>
                <div class="min-w-0">
                  <div class="text-body-2 font-weight-medium text-truncate">
                    {{ p.name }}
                  </div>
                  <div class="text-caption text-medium-emphasis text-truncate">
                    {{ p.role }}
                  </div>
                </div>
              </div>
              <template
                v-for="(d, di) in days"
                :key="d.key"
              >
                <div
                  v-if="!covers(p.id, di)"
                  class="lz-grid__cell"
                  :style="grid[p.id]?.[d.key]?.kind === 'leave' ? `grid-column: span ${grid[p.id][d.key].span}` : ''"
                  @dragover.prevent
                  @drop="onDrop(p.id, d.key)"
                >
                  <template v-if="grid[p.id]?.[d.key]">
                    <div
                      v-if="grid[p.id][d.key].kind === 'shift'"
                      class="lz-shift"
                      :class="[`lz-shift--${positions[grid[p.id][d.key].pos].color}`, { 'lz-shift--draft': grid[p.id][d.key].draft }]"
                      draggable="true"
                      @dragstart="dragging = { from: p.id, fromDay: d.key }"
                    >
                      <div class="lz-shift__time">
                        {{ grid[p.id][d.key].start }}–{{ grid[p.id][d.key].end }}
                      </div>
                      <div class="lz-shift__pos">
                        {{ positions[grid[p.id][d.key].pos].label }}
                        <VIcon
                          v-if="grid[p.id][d.key].ai"
                          icon="tabler-sparkles"
                          size="12"
                        />
                      </div>
                      <VTooltip
                        v-if="grid[p.id][d.key].warn"
                        location="top"
                        max-width="280"
                      >
                        <template #activator="{ props: tp }">
                          <VIcon
                            v-bind="tp"
                            icon="tabler-alert-triangle"
                            size="16"
                            color="warning"
                            class="lz-shift__flag"
                            aria-label="Contrôle légal"
                          />
                        </template>
                        {{ grid[p.id][d.key].warn }}
                      </VTooltip>
                      <VIcon
                        v-if="grid[p.id][d.key].swap"
                        icon="tabler-arrows-exchange"
                        size="16"
                        color="info"
                        class="lz-shift__flag"
                        :aria-label="grid[p.id][d.key].swap"
                      />
                    </div>
                    <div
                      v-else-if="grid[p.id][d.key].kind === 'leave'"
                      class="lz-band lz-band--leave"
                    >
                      <VIcon
                        icon="tabler-beach"
                        size="16"
                      /> {{ grid[p.id][d.key].label }}
                    </div>
                    <div
                      v-else
                      class="lz-band lz-band--rest"
                    >
                      Repos
                    </div>
                  </template>
                </div>
              </template>
              <div class="lz-grid__total">
                <div
                  class="text-body-2 font-weight-medium"
                  :class="total(p) > p.contract ? 'text-warning' : ''"
                >
                  {{ total(p) }} h<span class="text-medium-emphasis font-weight-regular">/{{ p.contract }}</span>
                </div>
                <VProgressLinear
                  :model-value="Math.min(100, total(p) / p.contract * 100)"
                  :color="total(p) > p.contract ? 'warning' : 'primary'"
                  height="4"
                  rounded
                />
              </div>
            </template>

            <!-- coverage -->
            <div class="lz-grid__name lz-grid__foot">
              <VIcon
                icon="tabler-shield-check"
                size="18"
              />
              <span class="text-body-2 font-weight-medium">Couverture Tournée</span>
            </div>
            <div
              v-for="d in days"
              :key="`c-${d.key}`"
              class="lz-grid__foot lz-grid__cov"
            >
              <VChip
                size="small"
                :color="covered(d).color"
                variant="tonal"
                :prepend-icon="covered(d).icon"
              >
                {{ covered(d).text }}
              </VChip>
            </div>
            <div class="lz-grid__foot" />
          </div>

          <div class="d-flex flex-wrap gap-4 pa-3 text-caption text-medium-emphasis">
            <span><span class="lz-key lz-shift--primary" /> Publié</span>
            <span><span class="lz-key lz-shift--primary lz-shift--draft" /> Brouillon</span>
            <span><VIcon
              icon="tabler-alert-triangle"
              size="14"
              color="warning"
            /> Contrôle légal (serveur)</span>
            <span><VIcon
              icon="tabler-arrows-exchange"
              size="14"
              color="info"
            /> Échange demandé</span>
            <span><VIcon
              icon="tabler-sparkles"
              size="14"
            /> Proposé par l'IA (brouillon)</span>
            <span>Glissez un créneau vers une case vide pour le déplacer.</span>
          </div>
        </VCard>
      </VCol>

      <!-- Side: AI suggestions + requests -->
      <VCol
        cols="12"
        lg="3"
      >
        <VCard
          class="lzr-card lzr-card--flat mb-4"
          data-test="planning-ai"
        >
          <VCardItem>
            <template #prepend>
              <VAvatar
                color="primary"
                variant="tonal"
                rounded="lg"
              >
                <VIcon icon="tabler-sparkles" />
              </VAvatar>
            </template>
            <VCardTitle>Suggestions</VCardTitle>
            <VCardSubtitle>Rien n'est publié sans vous</VCardSubtitle>
          </VCardItem>
          <VCardText class="d-flex flex-column gap-3">
            <div
              v-for="sug in suggestions"
              :key="sug.id"
              class="lz-sug"
            >
              <div class="text-body-2 font-weight-medium">
                {{ sug.text }}
              </div>
              <div class="text-caption text-medium-emphasis mb-2">
                {{ sug.why }}
              </div>
              <div class="d-flex flex-wrap gap-2">
                <VBtn
                  size="small"
                  variant="tonal"
                  color="primary"
                  @click="applySuggestion(sug)"
                >
                  Ajouter en brouillon
                </VBtn>
                <VBtn
                  size="small"
                  variant="text"
                  @click="suggestions = suggestions.filter(x => x.id !== sug.id)"
                >
                  Ignorer
                </VBtn>
              </div>
            </div>
            <div
              v-if="!suggestions.length"
              class="text-body-2 text-medium-emphasis"
            >
              Aucune suggestion en attente.
            </div>
          </VCardText>
        </VCard>

        <VCard class="lzr-card lzr-card--flat">
          <VCardItem>
            <VCardTitle>Demandes</VCardTitle>
            <VCardSubtitle>3 en attente cette semaine</VCardSubtitle>
          </VCardItem>
          <VList density="compact">
            <VListItem
              v-for="r in [
                { icon: 'tabler-arrows-exchange', color: 'info', t: 'Échange de shift', s: 'Jules ⇄ Antoine · jeu. 27' },
                { icon: 'tabler-beach', color: 'secondary', t: 'Congé', s: 'Camille · 22–26 déc.' },
                { icon: 'tabler-clock-edit', color: 'warning', t: 'Pointage', s: 'Karim · mar. 25 · +20 min' },
              ]"
              :key="r.t"
              :title="r.t"
              :subtitle="r.s"
            >
              <template #prepend>
                <VAvatar
                  :color="r.color"
                  variant="tonal"
                  size="32"
                >
                  <VIcon
                    :icon="r.icon"
                    size="18"
                  />
                </VAvatar>
              </template>
              <template #append>
                <VBtn
                  size="x-small"
                  variant="tonal"
                  color="success"
                >
                  Valider
                </VBtn>
              </template>
            </VListItem>
          </VList>
        </VCard>
      </VCol>
    </VRow>

    <!-- 409 conflict resolution -->
    <VDialog
      v-model="conflict"
      max-width="620"
    >
      <VCard data-test="planning-conflict">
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
          <VCardTitle>Ce créneau a changé pendant votre modification</VCardTitle>
          <VCardSubtitle>Karim Mansour · Lundi 24 · rien n'a été écrasé</VCardSubtitle>
        </VCardItem>
        <VCardText>
          <VTable density="compact">
            <thead>
              <tr>
                <th />
                <th>Nadia (enregistré à 10:42)</th>
                <th>Vous</th>
              </tr>
            </thead>
            <tbody>
              <tr>
                <td>Début</td>
                <td><strong>07:00</strong></td>
                <td><strong>05:30</strong></td>
              </tr>
              <tr>
                <td>Fin</td>
                <td>14:00</td>
                <td>14:00</td>
              </tr>
              <tr>
                <td>Poste</td>
                <td>Tournée</td>
                <td>Tournée</td>
              </tr>
            </tbody>
          </VTable>
          <VRadioGroup
            v-model="conflictChoice"
            class="mt-3"
          >
            <VRadio
              value="theirs"
              label="Garder la version de Nadia (07:00)"
            />
            <VRadio
              value="mine"
              label="Appliquer ma version (05:30) — Nadia sera prévenue"
            />
            <VRadio
              value="none"
              label="Annuler ma modification"
            />
          </VRadioGroup>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="conflict = false"
          >
            Fermer
          </VBtn>
          <VBtn
            color="primary"
            @click="conflict = false"
          >
            Confirmer
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped>
.lz-title { letter-spacing: -.03em; }
.lz-live { width: 8px; height: 8px; border-radius: 50%; background: rgb(var(--v-theme-success)); box-shadow: 0 0 0 4px rgba(var(--v-theme-success), .18); }
.lz-grid { display: grid; grid-template-columns: minmax(150px, 1.3fr) repeat(7, minmax(76px, 1fr)) minmax(70px, .6fr); overflow-x: auto; }
.lz-grid > div { border-bottom: 1px solid rgba(var(--v-border-color), .08); }
.lz-grid__head { padding: .625rem .5rem; font-size: .75rem; text-transform: uppercase; letter-spacing: .04em; color: rgba(var(--v-theme-on-surface), .6); text-align: center; }
.lz-grid__head--weekend, .lz-grid__head--weekend strong { color: rgba(var(--v-theme-on-surface), .45); }
.lz-grid__head.lz-grid__name { text-align: start; }
.lz-grid__name { display: flex; align-items: center; gap: .625rem; padding: .5rem .75rem; min-width: 0; }
.lz-grid__cell { padding: .3rem; min-height: 60px; border-inline-start: 1px solid rgba(var(--v-border-color), .06); }
.lz-grid__total { white-space: nowrap; font-size: .8125rem; padding: .5rem .5rem; display: flex; flex-direction: column; justify-content: center; gap: .25rem; }
.lz-grid__foot { background: rgba(var(--v-theme-on-surface), .02); }
.lz-grid__cov { display: flex; justify-content: center; align-items: center; padding: .5rem 0; }
.lz-shift { position: relative; height: 100%; border-radius: 8px; padding: .3rem .45rem; cursor: grab; border-inline-start: 3px solid currentColor; }
.lz-shift__time { font-size: .8125rem; font-weight: 600; color: rgba(var(--v-theme-on-surface), .9); }
.lz-shift__pos { font-size: .6875rem; color: rgba(var(--v-theme-on-surface), .65); display: flex; gap: .2rem; align-items: center; }
.lz-shift__flag { position: absolute; top: 4px; inset-inline-end: 4px; }
.lz-shift--primary { color: rgb(var(--v-theme-primary)); background: rgba(var(--v-theme-primary), .12); }
.lz-shift--info { color: rgb(var(--v-theme-info)); background: rgba(var(--v-theme-info), .12); }
.lz-shift--success { color: rgb(var(--v-theme-success)); background: rgba(var(--v-theme-success), .12); }
.lz-shift--warning { color: rgb(var(--v-theme-warning)); background: rgba(var(--v-theme-warning), .14); }
.lz-shift--draft { background-image: repeating-linear-gradient(135deg, transparent 0 6px, rgba(var(--v-theme-on-surface), .06) 6px 12px); border-inline-start-style: dashed; }
.lz-band { height: 100%; border-radius: 8px; display: flex; align-items: center; justify-content: center; gap: .35rem; font-size: .8125rem; }
.lz-band--leave { background: rgba(var(--v-theme-secondary), .12); color: rgba(var(--v-theme-on-surface), .75); }
.lz-band--rest { color: rgba(var(--v-theme-on-surface), .45); border: 1px dashed rgba(var(--v-border-color), .2); }
.lz-key { display: inline-block; width: 18px; height: 10px; border-radius: 3px; vertical-align: middle; margin-inline-end: .25rem; border-inline-start: 3px solid currentColor; }
.lz-sug { padding: .75rem; border-radius: 10px; border: 1px solid rgba(var(--v-border-color), .1); }
.min-w-0 { min-width: 0; }
</style>
