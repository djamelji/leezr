<script setup>
import LabBanner from '@/components/design-lab/LabBanner.vue'

// Workforce 6.0 (proposal, docs/bmad/leezr-workforce-6/05 §1, 17 §1 §4 §5 §6) — live collaborative planning.
// Prototype: fictitious data, NO server, NO realtime backend. Every "remote" change is a local SIMULATION
// triggered from the clearly labelled simulation panel. Shows: honest live indicator (live / degraded /
// offline), another manager's presence and live change, version conflict, natural-language AI generation
// → server-side compliance → fix → publish, swap and leave approvals updating grid + coverage, notifications.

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
  tour: { label: 'Tournée', code: 'T', color: 'primary' },
  quay: { label: 'Quai', code: 'Q', color: 'info' },
  disp: { label: 'Exploitation', code: 'E', color: 'success' },
  prep: { label: 'Préparation', code: 'P', color: 'warning' },
}

const people = [
  { id: 'karim', name: 'Karim Mansour', i: 'KM', role: 'Chauffeur-livreur', contract: 35 },
  { id: 'lea', name: 'Léa Roux', i: 'LR', role: 'Chauffeur-livreur', contract: 35 },
  { id: 'jules', name: 'Jules Petit', i: 'JP', role: 'Chauffeur-livreur', contract: 35 },
  { id: 'antoine', name: 'Antoine Mercier', i: 'AM', role: 'Chauffeur-livreur', contract: 24 },
  { id: 'camille', name: 'Camille Laurent', i: 'CL', role: 'Préparatrice', contract: 35 },
  { id: 'alice', name: 'Alice Martin', i: 'AM', role: 'Dispatcheuse', contract: 35 },
]

function s(start, end, pos, extra = {}) {
  return { kind: 'shift', start, end, pos, draft: false, v: 12, ...extra }
}

const initialGrid = () => ({
  karim: { mon: s('06:00', '14:00', 'tour'), tue: s('06:00', '14:00', 'tour'), wed: { kind: 'rest' }, thu: s('06:00', '14:00', 'tour'), fri: s('14:00', '22:00', 'tour'), sun: { kind: 'rest' } },
  lea: { mon: { kind: 'leave', label: 'Congés payés', span: 3 }, thu: s('08:00', '16:00', 'tour'), fri: s('08:00', '16:00', 'tour') },
  jules: { mon: s('07:00', '15:00', 'tour', { draft: true }), tue: s('07:00', '15:00', 'tour', { draft: true }), wed: s('07:00', '15:00', 'quay', { draft: true }), thu: s('07:00', '15:00', 'tour', { swap: true }) },
  antoine: { tue: s('09:00', '17:00', 'tour'), wed: s('09:00', '17:00', 'tour'), fri: s('06:00', '12:00', 'tour'), sat: s('06:00', '12:00', 'tour') },
  camille: { mon: s('05:00', '12:00', 'prep'), tue: s('05:00', '12:00', 'prep'), wed: s('05:00', '12:00', 'prep'), thu: s('05:00', '12:00', 'prep'), fri: s('05:00', '12:00', 'prep') },
  alice: { mon: s('08:00', '17:00', 'disp'), tue: s('08:00', '17:00', 'disp'), wed: s('08:00', '17:00', 'disp'), thu: s('08:00', '17:00', 'disp'), fri: s('08:00', '16:00', 'disp', { warn: '44 h planifiées pour 35 h au contrat : heures supplémentaires à justifier (contrôle serveur)' }) },
})

const initialRequests = () => [
  { id: 'swap', icon: 'tabler-arrows-exchange', color: 'info', t: 'Échange de créneau', s: 'Jules ⇄ Antoine · jeu. 27 · accepté par Antoine' },
  { id: 'leave', icon: 'tabler-beach', color: 'secondary', t: 'Congé', s: 'Antoine · ven. 28' },
]

const grid = ref(initialGrid())
const requests = ref(initialRequests())
const coverageNeed = { mon: 2, tue: 3, wed: 2, thu: 4, fri: 3, sat: 1, sun: 0 }

const hours = c => {
  if (c?.kind !== 'shift') return 0
  const [h1, m1] = c.start.split(':').map(Number)
  const [h2, m2] = c.end.split(':').map(Number)

  return ((h2 * 60 + m2) - (h1 * 60 + m1)) / 60
}

const total = p => days.reduce((n, d) => n + hours(grid.value[p.id]?.[d.key]), 0)
const coverage = d => people.filter(p => grid.value[p.id]?.[d]?.kind === 'shift' && grid.value[p.id][d].pos === 'tour').length
const drafts = computed(() => Object.values(grid.value).flatMap(r => Object.values(r)).filter(c => c?.draft).length)

const covered = d => {
  const have = coverage(d.key)
  const need = coverageNeed[d.key]
  if (!need) return { text: '–', color: 'secondary' }

  return have >= need
    ? { text: `${have}/${need}`, color: 'success', icon: 'tabler-check' }
    : { text: `${have}/${need}`, color: have === need - 1 ? 'warning' : 'error', icon: 'tabler-alert-triangle' }
}

const covers = (pid, dayIdx) => {
  for (let k = 0; k < dayIdx; k++) {
    const c = grid.value[pid]?.[days[k].key]
    if (c?.kind === 'leave' && k + c.span > dayIdx) return true
  }

  return false
}

// ── Notifications (simulated) ──
const toast = ref({ show: false, text: '', color: 'success' })
const feed = ref([])

const notify = (text, color = 'success') => {
  toast.value = { show: true, text, color }
  feed.value.unshift({ text, at: new Date().toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit', second: '2-digit' }) })
}

// ── Honest live indicator (simulated connection state) ──
const conn = ref('live') // live | sync | degraded | offline
const lastSync = ref(0)
const pendingRemote = ref([])
let syncTick = null

const connView = computed(() => ({
  live: { text: 'En direct', color: 'success' },
  sync: { text: 'Synchronisation…', color: 'info' },
  degraded: { text: `Actualisé il y a ${lastSync.value} s`, color: 'warning' },
  offline: { text: 'Hors ligne · données possiblement périmées', color: 'error' },
})[conn.value])

const canCommit = computed(() => conn.value === 'live')

const setConn = state => {
  if (state === 'live' && conn.value !== 'live') {
    conn.value = 'sync'
    setTimeout(() => {
      pendingRemote.value.splice(0).forEach(fn => fn())
      conn.value = 'live'
      notify('Synchronisé : les changements manqués ont été appliqués', 'info')
    }, 900)

    return
  }
  conn.value = state
  lastSync.value = 0
}

onMounted(() => {
  syncTick = setInterval(() => {
    if (conn.value === 'degraded' || conn.value === 'offline')
      lastSync.value += 1
  }, 1000)
})
onBeforeUnmount(() => clearInterval(syncTick))

// ── Flash of a cell changed by someone ──
const flash = ref({})

const flashCell = (pid, day, by) => {
  flash.value = { ...flash.value, [`${pid}.${day}`]: by }
  setTimeout(() => {
    const f = { ...flash.value }

    delete f[`${pid}.${day}`]
    flash.value = f
  }, 3500)
}

// ── Simulation: another manager (Nadia) acts ──
const nadiaFocus = ref('karim.mon')

const remote = fn => {
  if (conn.value === 'live') fn()
  else pendingRemote.value.push(fn)
}

const simulateNadiaMove = () => remote(() => {
  const c = grid.value.karim.mon

  grid.value.karim.mon = { ...c, start: '07:00', v: c.v + 1 }
  nadiaFocus.value = 'karim.mon'
  flashCell('karim', 'mon', 'Nadia')
  notify('Nadia a modifié le créneau de Karim (lun. 07:00–14:00)', 'info')
})

// ── Conflict (409) demo: I edit Karim/mon from a stale version ──
const conflict = ref(false)
const conflictChoice = ref('theirs')

const editKarimMonday = () => {
  if (!canCommit.value) return
  if (grid.value.karim.mon.start !== '07:00') simulateNadiaMove()
  conflict.value = true
}

const resolveConflict = () => {
  if (conflictChoice.value === 'mine') {
    const c = grid.value.karim.mon

    grid.value.karim.mon = { ...c, start: '05:30', v: c.v + 1 }
    notify('Votre version est appliquée · Nadia est prévenue', 'success')
  }
  else {
    notify(conflictChoice.value === 'theirs' ? 'Version de Nadia conservée · rien n\'est perdu' : 'Modification annulée', 'info')
  }
  conflict.value = false
}

// ── Drag & drop (local only : in the real lot, a versioned PATCH) ──
const dragging = ref(null)

const onDrop = (pid, day) => {
  if (!dragging.value || !canCommit.value) return
  const { from, fromDay } = dragging.value
  if (grid.value[pid]?.[day]) return
  const cell = grid.value[from][fromDay]

  grid.value[pid] = { ...(grid.value[pid] || {}), [day]: { ...cell, draft: true, v: cell.v + 1 } }
  delete grid.value[from][fromDay]
  dragging.value = null
  notify('Créneau déplacé (brouillon) · visible en direct par Nadia', 'success')
}

// ── Detail on click ──
const detail = ref(null)

const openDetail = (p, d) => {
  detail.value = { p, d, c: grid.value[p.id][d.key] }
}

// ── Requests: swap + leave approvals ──
const approve = r => {
  if (!canCommit.value) return
  if (r.id === 'swap') {
    const c = grid.value.jules.thu

    grid.value.antoine = { ...grid.value.antoine, thu: { ...c, swap: false, v: c.v + 1 } }
    delete grid.value.jules.thu
    flashCell('antoine', 'thu', 'vous')
    notify('Échange validé · Jules et Antoine sont notifiés · planning mis à jour', 'success')
  }
  if (r.id === 'leave') {
    grid.value.antoine = { ...grid.value.antoine, fri: { kind: 'leave', label: 'Congé', span: 1 } }
    flashCell('antoine', 'fri', 'vous')
    notify('Congé validé · Antoine est notifié · couverture de vendredi recalculée', 'success')
  }
  requests.value = requests.value.filter(x => x.id !== r.id)
}

// ── AI: natural language → model → draft → server check → fix → publish ──
const ai = ref({ open: false, thinking: false, text: 'Semaine 48 à Lyon : 2 chauffeurs le matin du lundi au vendredi, 1 le samedi matin ; Karim jamais de nuit ; respecter 11 h de repos.' })

const aiModel = [
  { k: 'Site', v: 'Lyon · Livraison' },
  { k: 'Lun → Ven', v: '2 × Tournée 06:00–14:00' },
  { k: 'Samedi', v: '1 × Tournée 06:00–12:00' },
  { k: 'Contrainte', v: 'Karim : pas de nuit' },
  { k: 'Règle', v: 'Repos minimal 11 h (votre réglage)' },
]

const aiAlert = ref(null)

const aiGenerate = () => {
  ai.value.thinking = true
  setTimeout(() => {
    grid.value.antoine = { ...grid.value.antoine, mon: s('13:00', '23:00', 'tour', { draft: true, ai: true }), tue: s('09:00', '17:00', 'tour', { draft: true, ai: true }) }
    aiAlert.value = { text: 'Antoine : 10 h de repos entre lun. 23:00 et mar. 09:00, sous le minimum de 11 h que vous avez fixé', fix: 'Décaler Antoine à 10:00 mardi (contrôle serveur : conforme)' }
    ai.value = { ...ai.value, open: false, thinking: false }
    notify('Brouillon généré · 1 alerte de conformité détectée par le serveur', 'warning')
  }, 1200)
}

const applyFix = () => {
  grid.value.antoine.tue = s('10:00', '17:00', 'tour', { draft: true, ai: true })
  aiAlert.value = null
  notify('Correction appliquée en brouillon · planning conforme à vos règles', 'success')
}

// ── Publish ──
const publishDialog = ref(false)

const publish = () => {
  Object.values(grid.value).forEach(r => Object.values(r).forEach(c => {
    if (c?.draft) c.draft = false
  }))
  publishDialog.value = false
  notify('Semaine publiée · 4 salariés notifiés sur leur mobile', 'success')
}

const reset = () => {
  grid.value = initialGrid()
  requests.value = initialRequests()
  aiAlert.value = null
  feed.value = []
  conn.value = 'live'
}

const mode = ref('week')
</script>

<template>
  <div>
    <LabBanner
      release="Workforce 6.0"
      name="Planning vivant"
      compare="/company/workforce/planning"
    />

    <!-- Simulation panel : clearly identified, nothing here exists in the backend -->
    <VCard
      class="lzr-card lzr-card--flat mb-4 lz-sim"
      data-test="planning-sim-panel"
    >
      <div class="d-flex flex-wrap align-center gap-2 pa-3">
        <VChip
          color="warning"
          variant="flat"
          size="small"
          prepend-icon="tabler-player-play"
        >
          Simulation
        </VChip>
        <span class="text-body-2 text-medium-emphasis me-2">Ces boutons simulent d'autres personnes et le réseau. Aucun serveur n'est appelé.</span>
        <VBtn
          size="small"
          variant="tonal"
          data-test="sim-nadia"
          @click="simulateNadiaMove"
        >
          Nadia modifie un créneau
        </VBtn>
        <VBtn
          size="small"
          variant="tonal"
          data-test="sim-conflict"
          @click="editKarimMonday"
        >
          J'édite le même créneau
        </VBtn>
        <VBtn
          size="small"
          :variant="(conn === 'sync' ? 'live' : conn) === 'live' ? 'flat' : 'outlined'"
          :color="(conn === 'sync' ? 'live' : conn) === 'live' ? 'secondary' : undefined"
          data-test="sim-net-live"
          @click="setConn('live')"
        >
          Réseau OK
        </VBtn>
        <VBtn
          size="small"
          :variant="(conn === 'sync' ? 'live' : conn) === 'degraded' ? 'flat' : 'outlined'"
          :color="(conn === 'sync' ? 'live' : conn) === 'degraded' ? 'secondary' : undefined"
          data-test="sim-net-degraded"
          @click="setConn('degraded')"
        >
          Dégradé
        </VBtn>
        <VBtn
          size="small"
          :variant="(conn === 'sync' ? 'live' : conn) === 'offline' ? 'flat' : 'outlined'"
          :color="(conn === 'sync' ? 'live' : conn) === 'offline' ? 'secondary' : undefined"
          data-test="sim-net-offline"
          @click="setConn('offline')"
        >
          Coupé
        </VBtn>
        <VSpacer />
        <VBtn
          size="small"
          variant="text"
          prepend-icon="tabler-refresh"
          @click="reset"
        >
          Réinitialiser
        </VBtn>
      </div>
    </VCard>

    <!-- Header -->
    <div class="d-flex flex-wrap align-center gap-3 mb-4">
      <div class="flex-grow-1">
        <h1 class="text-h3 font-weight-bold lz-title">
          Planning <span class="text-medium-emphasis font-weight-regular">· Semaine 48</span>
        </h1>
        <div class="text-body-1 text-medium-emphasis">
          Du 24 au 30 novembre · Lyon · Équipe Livraison
        </div>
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

    <!-- Live bar -->
    <VCard class="lzr-card lzr-card--flat mb-4">
      <div class="d-flex flex-wrap align-center gap-3 pa-3">
        <div
          class="d-flex align-center gap-2"
          data-test="live-indicator"
        >
          <span
            class="lz-dot"
            :class="`lz-dot--${connView.color}`"
          />
          <span
            class="text-body-2 font-weight-medium"
            :class="`text-${connView.color}`"
          >{{ connView.text }}</span>
        </div>
        <VDivider
          vertical
          class="mx-1"
        />
        <div
          class="d-flex align-center gap-2"
          data-test="planning-presence"
        >
          <VAvatar
            size="28"
            color="info"
            variant="tonal"
          >
            NA
          </VAvatar>
          <span class="text-body-2"><strong>Nadia Amrani</strong> consulte cette semaine</span>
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
          variant="tonal"
          color="primary"
          prepend-icon="tabler-sparkles"
          data-test="ai-open"
          @click="ai.open = true"
        >
          Générer avec l'IA
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-send"
          :disabled="!canCommit || !drafts"
          data-test="publish"
          @click="publishDialog = true"
        >
          Publier ({{ drafts }})
        </VBtn>
      </div>
      <VAlert
        v-if="conn === 'offline' || conn === 'degraded'"
        :type="conn === 'offline' ? 'error' : 'warning'"
        variant="tonal"
        density="compact"
        class="mx-3 mb-3"
        data-test="stale-banner"
      >
        {{ conn === 'offline' ? 'Connexion perdue : les données affichées peuvent être périmées. Publier et valider sont désactivés jusqu\'à la resynchronisation.' : 'Mode dégradé : la vue est actualisée périodiquement, pas en direct. Publier et valider restent désactivés.' }}
      </VAlert>
    </VCard>

    <VAlert
      v-if="aiAlert"
      type="warning"
      variant="tonal"
      class="mb-4"
      icon="tabler-alert-triangle"
      data-test="ai-alert"
    >
      <strong>Contrôle de conformité (serveur)</strong> · {{ aiAlert.text }}
      <div class="mt-2 d-flex flex-wrap align-center gap-2">
        <VChip
          size="small"
          color="primary"
          variant="tonal"
          prepend-icon="tabler-sparkles"
        >
          Proposition
        </VChip>
        <span class="text-body-2">{{ aiAlert.fix }}</span>
        <VBtn
          size="small"
          color="primary"
          data-test="ai-apply-fix"
          @click="applyFix"
        >
          Appliquer en brouillon
        </VBtn>
      </div>
    </VAlert>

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
            <div class="lz-grid__head lz-grid__name">
              Collaborateur
            </div>
            <div
              v-for="d in days"
              :key="d.key"
              class="lz-grid__head"
            >
              {{ d.label }} <strong>{{ d.date }}</strong>
            </div>
            <div class="lz-grid__head">
              Heures
            </div>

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
                  :class="{ 'lz-grid__cell--focus': nadiaFocus === `${p.id}.${d.key}` }"
                  :style="grid[p.id]?.[d.key]?.kind === 'leave' ? `grid-column: span ${grid[p.id][d.key].span}` : ''"
                  @dragover.prevent
                  @drop="onDrop(p.id, d.key)"
                >
                  <span
                    v-if="nadiaFocus === `${p.id}.${d.key}`"
                    class="lz-focus-tag"
                  >NA</span>
                  <template v-if="grid[p.id]?.[d.key]">
                    <button
                      v-if="grid[p.id][d.key].kind === 'shift'"
                      type="button"
                      class="lz-shift"
                      :class="[`lz-shift--${positions[grid[p.id][d.key].pos].color}`, { 'lz-shift--draft': grid[p.id][d.key].draft, 'lz-shift--flash': flash[`${p.id}.${d.key}`] }]"
                      :draggable="canCommit"
                      :aria-label="`${p.name}, ${d.label} ${grid[p.id][d.key].start}–${grid[p.id][d.key].end}`"
                      :data-test="`shift-${p.id}-${d.key}`"
                      @dragstart="dragging = { from: p.id, fromDay: d.key }"
                      @click="openDetail(p, d)"
                    >
                      <span class="lz-shift__code">{{ positions[grid[p.id][d.key].pos].code }}</span>
                      <span class="lz-shift__time">{{ grid[p.id][d.key].start }}</span>
                      <VIcon
                        v-if="grid[p.id][d.key].ai"
                        icon="tabler-sparkles"
                        size="12"
                        class="lz-shift__flag"
                      />
                      <VIcon
                        v-if="grid[p.id][d.key].warn"
                        icon="tabler-alert-triangle"
                        size="14"
                        color="warning"
                        class="lz-shift__flag"
                      />
                      <VIcon
                        v-if="grid[p.id][d.key].swap"
                        icon="tabler-arrows-exchange"
                        size="14"
                        color="info"
                        class="lz-shift__flag"
                      />
                      <span
                        v-if="flash[`${p.id}.${d.key}`]"
                        class="lz-shift__by"
                      >par {{ flash[`${p.id}.${d.key}`] }}</span>
                    </button>
                    <div
                      v-else-if="grid[p.id][d.key].kind === 'leave'"
                      class="lz-band lz-band--leave"
                      :class="{ 'lz-shift--flash': flash[`${p.id}.${d.key}`] }"
                      :data-test="`leave-${p.id}-${d.key}`"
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
                <span :class="total(p) > p.contract ? 'text-warning font-weight-bold' : 'font-weight-medium'">{{ total(p) }} h</span><span class="text-medium-emphasis">/{{ p.contract }}</span>
                <VProgressLinear
                  :model-value="Math.min(100, total(p) / p.contract * 100)"
                  :color="total(p) > p.contract ? 'warning' : 'primary'"
                  height="4"
                  rounded
                />
              </div>
            </template>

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
              :data-test="`coverage-${d.key}`"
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
            <span>T Tournée · Q Quai · P Préparation · E Exploitation</span>
            <span>Clic : heures détaillées · glisser vers une case vide : déplacer</span>
          </div>
        </VCard>
      </VCol>

      <VCol
        cols="12"
        lg="3"
      >
        <VCard
          class="lzr-card lzr-card--flat mb-4"
          data-test="planning-requests"
        >
          <VCardItem>
            <VCardTitle>Demandes</VCardTitle>
            <VCardSubtitle>{{ requests.length }} à valider</VCardSubtitle>
          </VCardItem>
          <VList density="compact">
            <VListItem
              v-for="r in requests"
              :key="r.id"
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
                  :disabled="!canCommit"
                  :data-test="`approve-${r.id}`"
                  @click="approve(r)"
                >
                  Valider
                </VBtn>
              </template>
            </VListItem>
            <VListItem
              v-if="!requests.length"
              title="Tout est traité"
              prepend-icon="tabler-circle-check"
            />
          </VList>
        </VCard>

        <VCard
          class="lzr-card lzr-card--flat"
          data-test="planning-feed"
        >
          <VCardItem>
            <VCardTitle>Activité</VCardTitle>
            <VCardSubtitle>Notifications simulées</VCardSubtitle>
          </VCardItem>
          <VCardText class="d-flex flex-column gap-2">
            <div
              v-for="(f, i) in feed.slice(0, 6)"
              :key="i"
              class="text-body-2"
            >
              <span class="text-medium-emphasis">{{ f.at }}</span> · {{ f.text }}
            </div>
            <div
              v-if="!feed.length"
              class="text-body-2 text-medium-emphasis"
            >
              Rien pour l'instant.
            </div>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <!-- Shift detail -->
    <VDialog
      :model-value="!!detail"
      max-width="420"
      @update:model-value="v => !v && (detail = null)"
    >
      <VCard
        v-if="detail"
        data-test="shift-detail"
      >
        <VCardItem>
          <VCardTitle>{{ detail.p.name }} · {{ detail.d.label }} {{ detail.d.date }}</VCardTitle>
          <VCardSubtitle>{{ positions[detail.c.pos].label }} · {{ detail.c.draft ? 'Brouillon' : 'Publié' }} · version {{ detail.c.v }}</VCardSubtitle>
        </VCardItem>
        <VCardText>
          <div class="text-h5 mb-2">
            {{ detail.c.start }} – {{ detail.c.end }}
          </div>
          <div class="text-body-2 text-medium-emphasis">
            Site Lyon · pause 30 min · {{ hours(detail.c) }} h
          </div>
          <VAlert
            v-if="detail.c.warn"
            type="warning"
            variant="tonal"
            density="compact"
            class="mt-3"
          >
            {{ detail.c.warn }}
          </VAlert>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn @click="detail = null">
            Fermer
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- AI: natural language -->
    <VDialog
      v-model="ai.open"
      max-width="640"
    >
      <VCard data-test="ai-dialog">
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
          <VCardTitle>Décrivez la semaine dont vous avez besoin</VCardTitle>
          <VCardSubtitle>L'IA prépare un brouillon ; le serveur vérifie vos règles ; vous publiez.</VCardSubtitle>
        </VCardItem>
        <VCardText>
          <AppTextarea
            v-model="ai.text"
            rows="3"
            auto-grow
            label="Votre besoin"
          />
          <div class="text-overline text-medium-emphasis mt-4">
            Modèle compris (modifiable)
          </div>
          <div class="d-flex flex-wrap gap-2">
            <VChip
              v-for="m in aiModel"
              :key="m.k"
              size="small"
              variant="outlined"
            >
              <strong class="me-1">{{ m.k }} :</strong> {{ m.v }}
            </VChip>
          </div>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="ai.open = false"
          >
            Annuler
          </VBtn>
          <VBtn
            color="primary"
            :loading="ai.thinking"
            data-test="ai-generate"
            @click="aiGenerate"
          >
            Générer le brouillon
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Publish preview -->
    <VDialog
      v-model="publishDialog"
      max-width="480"
    >
      <VCard>
        <VCardItem>
          <VCardTitle>Publier la semaine 48 ?</VCardTitle>
          <VCardSubtitle>{{ drafts }} créneaux · 4 salariés seront prévenus sur leur mobile</VCardSubtitle>
        </VCardItem>
        <VCardText class="text-body-2">
          La publication vérifie que rien n'a changé depuis cet aperçu. Si un collègue a modifié un créneau entre-temps, un nouvel aperçu vous est présenté.
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="publishDialog = false"
          >
            Annuler
          </VBtn>
          <VBtn
            color="primary"
            data-test="publish-confirm"
            @click="publish"
          >
            Publier
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- 409 conflict -->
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
                <th>Nadia (à l'instant)</th>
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
            color="primary"
            data-test="conflict-confirm"
            @click="resolveConflict"
          >
            Confirmer
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <VSnackbar
      v-model="toast.show"
      :color="toast.color"
      location="bottom end"
      timeout="3500"
      data-test="toast"
    >
      {{ toast.text }}
    </VSnackbar>
  </div>
</template>

<style scoped>
.lz-title { letter-spacing: -.03em; }
.lz-sim { border: 1px dashed rgba(var(--v-theme-warning), .6) !important; }
.lz-dot { width: 9px; height: 9px; border-radius: 50%; display: inline-block; }
.lz-dot--success { background: rgb(var(--v-theme-success)); box-shadow: 0 0 0 4px rgba(var(--v-theme-success), .18); }
.lz-dot--info { background: rgb(var(--v-theme-info)); animation: lz-pulse 1s infinite; }
.lz-dot--warning { background: rgb(var(--v-theme-warning)); }
.lz-dot--error { background: rgb(var(--v-theme-error)); }
@keyframes lz-pulse { 50% { opacity: .3; } }
.lz-grid { display: grid; grid-template-columns: minmax(150px, 1.3fr) repeat(7, minmax(70px, 1fr)) minmax(70px, .6fr); overflow-x: auto; }
.lz-grid > div { border-bottom: 1px solid rgba(var(--v-border-color), .08); }
.lz-grid__head { padding: .625rem .5rem; font-size: .75rem; text-transform: uppercase; letter-spacing: .04em; color: rgba(var(--v-theme-on-surface), .6); text-align: center; }
.lz-grid__head.lz-grid__name { text-align: start; }
.lz-grid__name { display: flex; align-items: center; gap: .625rem; padding: .5rem .75rem; min-width: 0; }
.lz-grid__cell { position: relative; padding: .3rem; min-height: 54px; border-inline-start: 1px solid rgba(var(--v-border-color), .06); }
.lz-grid__cell--focus { box-shadow: inset 0 0 0 2px rgba(var(--v-theme-info), .7); border-radius: 8px; }
.lz-focus-tag { position: absolute; top: -6px; inset-inline-end: 2px; z-index: 1; font-size: .625rem; font-weight: 700; padding: 0 .3rem; border-radius: 6px; background: rgb(var(--v-theme-info)); color: #fff; }
.lz-grid__total { padding: .5rem; display: flex; flex-direction: column; justify-content: center; gap: .25rem; white-space: nowrap; font-size: .8125rem; }
.lz-grid__foot { background: rgba(var(--v-theme-on-surface), .02); }
.lz-grid__cov { display: flex; justify-content: center; align-items: center; padding: .5rem 0; }
.lz-shift { position: relative; width: 100%; height: 100%; min-height: 46px; border-radius: 10px; padding: .25rem .4rem; cursor: pointer; display: flex; flex-direction: column; align-items: center; justify-content: center; border: 0; font: inherit; transition: transform .15s, box-shadow .3s; }
.lz-shift:hover { transform: translateY(-1px); }
.lz-shift__code { font-size: 1rem; font-weight: 700; line-height: 1; }
.lz-shift__time { font-size: .6875rem; color: rgba(var(--v-theme-on-surface), .7); }
.lz-shift__flag { position: absolute; top: 3px; inset-inline-end: 3px; }
.lz-shift__by { position: absolute; bottom: -8px; inset-inline-start: 50%; transform: translateX(-50%); font-size: .625rem; padding: 0 .35rem; border-radius: 6px; background: rgb(var(--v-theme-info)); color: #fff; white-space: nowrap; }
.lz-shift--primary { color: rgb(var(--v-theme-primary)); background: rgba(var(--v-theme-primary), .14); }
.lz-shift--info { color: rgb(var(--v-theme-info)); background: rgba(var(--v-theme-info), .14); }
.lz-shift--success { color: rgb(var(--v-theme-success)); background: rgba(var(--v-theme-success), .14); }
.lz-shift--warning { color: rgb(var(--v-theme-warning)); background: rgba(var(--v-theme-warning), .16); }
.lz-shift--draft { background-image: repeating-linear-gradient(135deg, transparent 0 6px, rgba(var(--v-theme-on-surface), .07) 6px 12px); outline: 1px dashed currentColor; outline-offset: -1px; }
.lz-shift--flash { box-shadow: 0 0 0 3px rgba(var(--v-theme-info), .55); }
.lz-band { height: 100%; min-height: 46px; border-radius: 10px; display: flex; align-items: center; justify-content: center; gap: .35rem; font-size: .8125rem; }
.lz-band--leave { background: rgba(var(--v-theme-secondary), .14); color: rgba(var(--v-theme-on-surface), .75); }
.lz-band--rest { color: rgba(var(--v-theme-on-surface), .45); border: 1px dashed rgba(var(--v-border-color), .2); }
.lz-key { display: inline-block; width: 18px; height: 10px; border-radius: 3px; vertical-align: middle; margin-inline-end: .25rem; }
.min-w-0 { min-width: 0; }
</style>
