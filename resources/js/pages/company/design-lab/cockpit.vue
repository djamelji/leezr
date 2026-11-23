<script setup>
import LabBanner from '@/components/design-lab/LabBanner.vue'

// Workforce 6.0 (proposal, docs/bmad/leezr-workforce-6/05 §3, 16 §2, 17) — live HR cockpit.
// Prototype: fictitious data, NO server, NO realtime backend. A scripted SIMULATION plays events coming from
// employees' devices (WhatsApp, mobile, tablet), from the AI and from an external payroll connector; the
// manager acts in place (validate AI proposal, leave, expense). The honest live indicator, the offline queue
// and the resync are simulated too. Nothing here is presented as an existing backend feature.

definePage({ meta: { devOnly: true } })

const days = ['L', 'M', 'M', 'J', 'V', 'S', 'D']

const initial = () => ({
  planning: {
    rows: [
      { name: 'Luis', i: 'LU', cells: ['M', 'M', 'S', 'S', 'S', '–', '–'], h: 40 },
      { name: 'Iván', i: 'IV', cells: ['N', 'N', 'N', 'N', 'N', '–', '–'], h: 40 },
      { name: 'Omar', i: 'OM', cells: ['M', 'M', 'M', 'S', 'S', 'M', '–'], h: 48, over: true },
      { name: 'Sara', i: 'SA', cells: ['S', 'S', 'S', 'M', '–', '–', '–'], h: 32 },
    ],
    alert: null,
    status: 'ok',
  },
  signature: 'pending',
  leave: 'none',
  expense: 'none',
  presents: 41,
  punches: [
    { who: 'Ana Ruiz', ch: 'App · GPS', at: '07:00' },
    { who: 'Antonio Gil', ch: 'Borne · PIN', at: '06:02' },
  ],
  payroll: { remis: 0, status: 'waiting' },
  silae: { state: 'idle', last: 'hier 18:00' },
})

const st = ref(initial())
const feed = ref([])
const toast = ref({ show: false, text: '', color: 'success' })
const flashKey = ref(null)

const push = (text, origin, icon) => {
  feed.value.unshift({ text, origin, icon, at: new Date().toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }) })
}

const notify = (text, color = 'success') => {
  toast.value = { show: true, text, color }
}

const flash = k => {
  flashKey.value = k
  setTimeout(() => {
    if (flashKey.value === k) flashKey.value = null
  }, 2200)
}

// ── Honest connection state (simulated) ──
const conn = ref('live')
const queued = ref([])

const connView = computed(() => ({
  live: { text: 'En direct', color: 'success' },
  sync: { text: 'Synchronisation…', color: 'info' },
  offline: { text: 'Hors ligne · données possiblement périmées', color: 'error' },
})[conn.value])

const canAct = computed(() => conn.value === 'live')

const setConn = v => {
  if (v === 'live' && conn.value === 'offline') {
    conn.value = 'sync'
    setTimeout(() => {
      queued.value.splice(0).forEach(fn => fn())
      conn.value = 'live'
      notify('Resynchronisé : événements manqués appliqués dans l\'ordre', 'info')
    }, 1000)

    return
  }
  conn.value = v
}

const deliver = fn => (conn.value === 'live' ? fn() : queued.value.push(fn))

// ── Scripted events (each one = a domain event in the real design) ──
const events = [
  {
    key: 'whatsapp',
    label: 'Omar pointe par WhatsApp',
    run: () => {
      st.value.presents += 1
      st.value.punches.unshift({ who: 'Omar Ali', ch: 'WhatsApp', at: '07:58' })
      flash('time')
      push('Omar a commencé son service · 07:58', 'WhatsApp', 'tabler-brand-whatsapp')
    },
  },
  {
    key: 'ai',
    label: 'L\'IA détecte un dépassement',
    run: () => {
      st.value.planning.status = 'alert'
      st.value.planning.alert = 'Omar : 48 h planifiées sur 40. Proposition : Sara assure le samedi d\'Omar (vérifié par le serveur : conforme).'
      flash('planning')
      push('L\'IA détecte un dépassement du temps de travail : Omar, 48 h sur 40', 'IA', 'tabler-sparkles')
    },
  },
  {
    key: 'sign',
    label: 'Iván signe son contrat (mobile)',
    run: () => {
      st.value.signature = 'signed'
      flash('signature')
      push('Contrat d\'Iván signé avec horodatage', 'Mobile', 'tabler-signature')
      notify('Iván Soto a signé son contrat')
    },
  },
  {
    key: 'leave',
    label: 'Marta pose des congés (app)',
    run: () => {
      st.value.leave = 'pending'
      flash('leave')
      push('Marta demande des congés du 3 au 7 novembre', 'App', 'tabler-beach')
    },
  },
  {
    key: 'expense',
    label: 'Sara envoie une note de frais (photo)',
    run: () => {
      st.value.expense = 'pending'
      flash('expense')
      push('Sara envoie une note de repas · 23,40 € (photo du ticket)', 'App', 'tabler-receipt')
    },
  },
  {
    key: 'silae',
    label: 'Silae dépose les bulletins (connecteur)',
    run: () => {
      st.value.silae = { state: 'running', last: 'en cours' }
      flash('integrations')
      setTimeout(() => {
        st.value.payroll = { remis: 128, status: 'done' }
        st.value.silae = { state: 'ok', last: 'à l\'instant' }
        flash('payroll')
        push('Bulletins de paie d\'octobre remis · 128 portails actualisés', 'Silae', 'tabler-plug-connected')
        notify('128 bulletins déposés par Silae, rapprochés et publiés', 'info')
      }, 1100)
    },
  },
]

const step = ref(0)
const playing = ref(false)
let timer = null

const next = () => {
  if (step.value >= events.length) return
  const e = events[step.value]

  step.value += 1
  deliver(e.run)
}

const play = () => {
  playing.value = true
  timer = setInterval(() => {
    if (step.value >= events.length) {
      clearInterval(timer)
      playing.value = false

      return
    }
    next()
  }, 1800)
}

const reset = () => {
  clearInterval(timer)
  playing.value = false
  step.value = 0
  st.value = initial()
  feed.value = []
  queued.value = []
  conn.value = 'live'
}

onBeforeUnmount(() => clearInterval(timer))

// ── Manager actions in place (each = the module's use case in the real design) ──
const validateAi = () => {
  if (!canAct.value) return
  const p = st.value.planning

  p.rows[2] = { ...p.rows[2], cells: ['M', 'M', 'M', 'S', 'S', '–', '–'], h: 40, over: false }
  p.rows[3] = { ...p.rows[3], cells: ['S', 'S', 'S', 'M', '–', 'M', '–'], h: 40 }
  p.status = 'ok'
  p.alert = null
  flash('planning')
  push('Dépassement résolu : Sara assure le samedi d\'Omar', 'Vous', 'tabler-circle-check')
  notify('Proposition validée · Omar et Sara sont notifiés')
}

const validateLeave = () => {
  if (!canAct.value) return
  st.value.leave = 'approved'
  flash('leave')
  push('Congés de Marta validés · planning et pré-paie actualisés', 'Vous', 'tabler-circle-check')
  notify('Congés validés · Marta est notifiée')
}

const validateExpense = () => {
  if (!canAct.value) return
  st.value.expense = 'approved'
  flash('expense')
  push('Note de frais de Sara validée', 'Vous', 'tabler-circle-check')
  notify('Note de frais validée · ajoutée à la pré-paie')
}

const allDone = computed(() => step.value >= events.length && st.value.planning.status === 'ok' && st.value.leave === 'approved' && st.value.expense === 'approved' && st.value.payroll.status === 'done')

const cellColor = c => ({ M: 'info', S: 'success', N: 'error' })[c] || null

const chip = (state, map) => map[state]
</script>

<template>
  <div>
    <LabBanner
      release="Workforce 6.0"
      name="Cockpit RH vivant"
      compare="/company/home (accueil) et /company/workforce"
    />

    <VCard
      class="lzr-card lzr-card--flat mb-4 lz-sim"
      data-test="cockpit-sim-panel"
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
        <span class="text-body-2 text-medium-emphasis me-2">Événements fictifs venant des appareils des salariés, de l'IA et d'un connecteur. Aucun serveur n'est appelé.</span>
        <VBtn
          size="small"
          color="primary"
          variant="tonal"
          :disabled="playing || step >= events.length"
          prepend-icon="tabler-player-play"
          data-test="sim-play"
          @click="play"
        >
          Lancer le scénario
        </VBtn>
        <VBtn
          size="small"
          variant="tonal"
          :disabled="playing || step >= events.length"
          data-test="sim-next"
          @click="next"
        >
          Étape suivante{{ step < events.length ? ` : ${events[step].label}` : '' }}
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

    <div class="d-flex flex-wrap align-center gap-3 mb-1">
      <h1 class="text-h3 font-weight-bold lz-title flex-grow-1">
        Tableau de bord RH
      </h1>
      <VChip
        variant="tonal"
        prepend-icon="tabler-map-pin"
      >
        Lyon · Livraison
      </VChip>
      <VChip
        variant="tonal"
        color="success"
      >
        Aujourd'hui
      </VChip>
    </div>
    <div class="d-flex flex-wrap align-center gap-3 mb-4">
      <span class="text-body-1 text-medium-emphasis">Ce qui se passe dans votre équipe</span>
      <span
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
        <span
          v-if="queued.length"
          class="text-caption text-medium-emphasis"
        >({{ queued.length }} événement(s) en attente de resynchronisation)</span>
      </span>
    </div>

    <VAlert
      v-if="conn === 'offline'"
      type="error"
      variant="tonal"
      density="compact"
      class="mb-4"
      data-test="stale-banner"
    >
      Connexion perdue : ces informations peuvent être périmées. Les validations sont désactivées jusqu'à la resynchronisation.
    </VAlert>

    <VRow>
      <VCol
        cols="12"
        lg="8"
      >
        <VCard
          class="lzr-card lzr-card--flat"
          data-test="cockpit-rows"
        >
          <!-- Planning -->
          <div
            class="lz-row"
            :class="{ 'lz-row--flash': flashKey === 'planning' }"
            data-test="row-planning"
          >
            <VAvatar
              color="primary"
              variant="tonal"
              rounded="lg"
            >
              <VIcon icon="tabler-calendar" />
            </VAvatar>
            <div class="flex-grow-1 min-w-0">
              <div class="d-flex flex-wrap align-center gap-2 mb-2">
                <span class="text-body-1 font-weight-bold">Planning · semaine 48</span>
                <VChip
                  size="x-small"
                  color="primary"
                  variant="flat"
                  prepend-icon="tabler-sparkles"
                >
                  IA
                </VChip>
                <VSpacer />
                <VChip
                  size="small"
                  :color="st.planning.status === 'ok' ? 'success' : 'warning'"
                  variant="tonal"
                  data-test="planning-status"
                >
                  {{ st.planning.status === 'ok' ? 'Conforme à vos règles' : '1 alerte' }}
                </VChip>
              </div>
              <div class="lz-mini">
                <span />
                <span
                  v-for="(d, i) in days"
                  :key="i"
                  class="lz-mini__h"
                >{{ d }}</span>
                <span class="lz-mini__h">Heures</span>
                <template
                  v-for="r in st.planning.rows"
                  :key="r.name"
                >
                  <span class="lz-mini__n"><VAvatar
                    size="22"
                    color="secondary"
                    variant="tonal"
                    class="me-1"
                  >{{ r.i }}</VAvatar>{{ r.name }}</span>
                  <span
                    v-for="(c, i) in r.cells"
                    :key="i"
                    class="lz-mini__c"
                    :class="cellColor(c) ? `lz-mini__c--${cellColor(c)}` : ''"
                  >{{ c }}</span>
                  <span
                    class="lz-mini__t"
                    :class="r.over ? 'text-warning font-weight-bold' : ''"
                  >{{ r.h }} h</span>
                </template>
              </div>
              <VAlert
                v-if="st.planning.alert"
                type="warning"
                variant="tonal"
                density="compact"
                class="mt-3"
              >
                {{ st.planning.alert }}
                <template #append>
                  <VBtn
                    size="small"
                    color="primary"
                    :disabled="!canAct"
                    data-test="validate-ai"
                    @click="validateAi"
                  >
                    Valider la proposition
                  </VBtn>
                </template>
              </VAlert>
            </div>
          </div>

          <!-- Signature -->
          <div
            class="lz-row"
            :class="{ 'lz-row--flash': flashKey === 'signature' }"
            data-test="row-signature"
          >
            <VAvatar
              color="info"
              variant="tonal"
              rounded="lg"
            >
              <VIcon icon="tabler-signature" />
            </VAvatar>
            <span class="text-body-1 font-weight-bold">Signature électronique</span>
            <span class="text-body-2 text-medium-emphasis flex-grow-1">Contrat · Iván Soto</span>
            <VChip
              size="small"
              variant="tonal"
              v-bind="chip(st.signature, { pending: { color: 'warning', text: 'À signer' }, signed: { color: 'success', text: 'Signé' } })"
            >
              {{ st.signature === 'signed' ? 'Signé' : 'À signer' }}
            </VChip>
          </div>

          <!-- Leave -->
          <div
            class="lz-row"
            :class="{ 'lz-row--flash': flashKey === 'leave' }"
            data-test="row-leave"
          >
            <VAvatar
              color="secondary"
              variant="tonal"
              rounded="lg"
            >
              <VIcon icon="tabler-beach" />
            </VAvatar>
            <span class="text-body-1 font-weight-bold">Congés</span>
            <div class="d-flex gap-1 flex-grow-1 flex-wrap">
              <span
                v-for="n in 10"
                :key="n"
                class="lz-day"
                :class="{ 'lz-day--pending': st.leave === 'pending' && n >= 3 && n <= 7, 'lz-day--on': st.leave === 'approved' && n >= 3 && n <= 7 }"
              >{{ n }}</span>
            </div>
            <VBtn
              v-if="st.leave === 'pending'"
              size="small"
              color="success"
              variant="tonal"
              :disabled="!canAct"
              data-test="validate-leave"
              @click="validateLeave"
            >
              Valider
            </VBtn>
            <VChip
              v-else
              size="small"
              variant="tonal"
              :color="st.leave === 'approved' ? 'success' : 'secondary'"
            >
              {{ st.leave === 'approved' ? 'Validés' : 'Aucune demande' }}
            </VChip>
          </div>

          <!-- Expenses -->
          <div
            class="lz-row"
            :class="{ 'lz-row--flash': flashKey === 'expense' }"
            data-test="row-expense"
          >
            <VAvatar
              color="warning"
              variant="tonal"
              rounded="lg"
            >
              <VIcon icon="tabler-receipt" />
            </VAvatar>
            <span class="text-body-1 font-weight-bold">Notes de frais</span>
            <span class="text-body-2 text-medium-emphasis flex-grow-1">{{ st.expense === 'none' ? '—' : 'Note de repas · 23,40 € · Sara' }}</span>
            <VBtn
              v-if="st.expense === 'pending'"
              size="small"
              color="success"
              variant="tonal"
              :disabled="!canAct"
              data-test="validate-expense"
              @click="validateExpense"
            >
              Valider
            </VBtn>
            <VChip
              v-else
              size="small"
              variant="tonal"
              :color="st.expense === 'approved' ? 'success' : 'secondary'"
            >
              {{ st.expense === 'approved' ? 'Validée' : 'Rien à vérifier' }}
            </VChip>
          </div>

          <!-- Time -->
          <div
            class="lz-row"
            :class="{ 'lz-row--flash': flashKey === 'time' }"
            data-test="row-time"
          >
            <VAvatar
              color="success"
              variant="tonal"
              rounded="lg"
            >
              <VIcon icon="tabler-clock" />
            </VAvatar>
            <div class="flex-grow-1 min-w-0">
              <div class="d-flex align-center gap-2">
                <span class="text-body-1 font-weight-bold">Gestion des temps</span>
                <span
                  class="text-h6"
                  data-test="presents"
                >{{ st.presents }}/45</span>
                <span class="text-body-2 text-medium-emphasis">présents</span>
                <VSpacer />
                <VChip
                  size="small"
                  variant="tonal"
                  :color="conn === 'live' ? 'success' : 'secondary'"
                >
                  {{ conn === 'live' ? 'En direct' : 'Non à jour' }}
                </VChip>
              </div>
              <div class="d-flex flex-wrap gap-2 mt-2">
                <VChip
                  v-for="p in st.punches.slice(0, 4)"
                  :key="p.who + p.at"
                  size="small"
                  variant="outlined"
                  :prepend-icon="p.ch.startsWith('WhatsApp') ? 'tabler-brand-whatsapp' : p.ch.startsWith('Borne') ? 'tabler-device-tablet' : 'tabler-device-mobile'"
                >
                  {{ p.who }} · {{ p.ch }} · {{ p.at }}
                </VChip>
              </div>
            </div>
          </div>

          <!-- Payroll -->
          <div
            class="lz-row"
            :class="{ 'lz-row--flash': flashKey === 'payroll' }"
            data-test="row-payroll"
          >
            <VAvatar
              color="primary"
              variant="tonal"
              rounded="lg"
            >
              <VIcon icon="tabler-file-invoice" />
            </VAvatar>
            <span class="text-body-1 font-weight-bold">Paie</span>
            <div class="flex-grow-1 d-flex align-center gap-3">
              <VProgressLinear
                :model-value="st.payroll.remis / 128 * 100"
                color="primary"
                height="6"
                rounded
                style="max-inline-size: 180px;"
              />
              <span
                class="text-body-1"
                data-test="payslips"
              ><strong>{{ st.payroll.remis }}</strong> remis</span>
            </div>
            <VChip
              size="small"
              variant="tonal"
              :color="st.payroll.status === 'done' ? 'success' : 'secondary'"
            >
              Octobre{{ st.payroll.status === 'done' ? ' · via Silae' : '' }}
            </VChip>
          </div>

          <!-- Integrations -->
          <div
            class="lz-row"
            :class="{ 'lz-row--flash': flashKey === 'integrations' }"
            data-test="row-integrations"
          >
            <VAvatar
              color="secondary"
              variant="tonal"
              rounded="lg"
            >
              <VIcon icon="tabler-plug-connected" />
            </VAvatar>
            <span class="text-body-1 font-weight-bold">Intégrations</span>
            <span class="text-body-2 text-medium-emphasis flex-grow-1">Silae · dernière synchronisation {{ st.silae.last }}</span>
            <VChip
              size="small"
              variant="tonal"
              :color="st.silae.state === 'running' ? 'info' : 'success'"
            >
              {{ st.silae.state === 'running' ? 'Synchronisation…' : 'Opérationnel' }}
            </VChip>
          </div>

          <div
            v-if="allDone"
            class="pa-4 text-center text-success font-weight-medium"
            data-test="all-done"
          >
            <VIcon
              icon="tabler-circle-check"
              class="me-1"
            />Aujourd'hui, tout est à jour · Lyon
          </div>
        </VCard>
      </VCol>

      <VCol
        cols="12"
        lg="4"
      >
        <VCard
          class="lzr-card lzr-card--flat"
          data-test="cockpit-feed"
        >
          <VCardItem>
            <VCardTitle>Activité du jour</VCardTitle>
            <VCardSubtitle>Tous les appareils · événements simulés</VCardSubtitle>
          </VCardItem>
          <VList density="compact">
            <VListItem
              v-for="(f, i) in feed"
              :key="i"
              :title="f.text"
              :subtitle="`${f.at} · ${f.origin}`"
              lines="two"
            >
              <template #prepend>
                <VAvatar
                  size="32"
                  variant="tonal"
                  :color="f.origin === 'IA' ? 'primary' : f.origin === 'Silae' ? 'info' : f.origin === 'Vous' ? 'success' : 'secondary'"
                >
                  <VIcon
                    :icon="f.icon"
                    size="18"
                  />
                </VAvatar>
              </template>
            </VListItem>
            <VListItem
              v-if="!feed.length"
              title="Lancez la simulation pour voir l'activité arriver."
              prepend-icon="tabler-player-play"
            />
          </VList>
        </VCard>
      </VCol>
    </VRow>

    <VSnackbar
      v-model="toast.show"
      :color="toast.color"
      location="bottom end"
      timeout="3000"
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
.lz-dot--error { background: rgb(var(--v-theme-error)); }
@keyframes lz-pulse { 50% { opacity: .3; } }
.lz-row { display: flex; flex-wrap: wrap; align-items: center; gap: .875rem; padding: .875rem 1.125rem; border-bottom: 1px solid rgba(var(--v-border-color), .08); transition: background-color .6s; }
.lz-row--flash { background: rgba(var(--v-theme-primary), .07); }
.lz-mini { display: grid; grid-template-columns: minmax(84px, 1.4fr) repeat(7, minmax(26px, 1fr)) minmax(48px, .8fr); gap: .25rem; align-items: center; }
.lz-mini__h { font-size: .6875rem; text-align: center; color: rgba(var(--v-theme-on-surface), .55); }
.lz-mini__n { font-size: .8125rem; display: flex; align-items: center; }
.lz-mini__c { text-align: center; font-size: .75rem; font-weight: 700; border-radius: 6px; padding: .2rem 0; background: rgba(var(--v-theme-on-surface), .05); color: rgba(var(--v-theme-on-surface), .45); transition: background-color .4s; }
.lz-mini__c--info { background: rgba(var(--v-theme-info), .18); color: rgb(var(--v-theme-info)); }
.lz-mini__c--success { background: rgba(var(--v-theme-success), .18); color: rgb(var(--v-theme-success)); }
.lz-mini__c--error { background: rgba(var(--v-theme-error), .16); color: rgb(var(--v-theme-error)); }
.lz-mini__t { text-align: end; font-size: .8125rem; }
.lz-day { inline-size: 26px; block-size: 26px; display: inline-flex; align-items: center; justify-content: center; border-radius: 6px; font-size: .75rem; color: rgba(var(--v-theme-on-surface), .6); }
.lz-day--pending { outline: 1px dashed rgb(var(--v-theme-warning)); color: rgb(var(--v-theme-warning)); }
.lz-day--on { background: rgb(var(--v-theme-warning)); color: #fff; }
.min-w-0 { min-width: 0; }
.lz-row > .min-w-0 { flex: 1 1 0; }
</style>
