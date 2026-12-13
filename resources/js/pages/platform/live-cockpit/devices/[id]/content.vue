<script setup>
/**
 * LC-1.3 (ADR-967.9) — Platform › Live Cockpit › Appareils › fiche › Contenu : what a screen shows, on its own clean
 * URL (/platform/live-cockpit/devices/:id/content — owner's requirement : no query string, no dialog-only state).
 * Changes the APPLICATION and the granted content without re-pairing : the operator grants only what he holds ; a
 * fresh second factor is asked ONLY when the change extends access — another application or an added capability
 * (LC-2/LC-3, owner's UX correction ; the server decides it again on the locked row). Withdrawing needs none. The
 * DISPLAY card (order, hidden indicators, always within the grant) never asks for it. Every change is audited and the
 * device reads it at its next heartbeat (one-time-code field per Modern Web Guidance forms guide). Composed from presets : AppPageHeader, VCard (form card of
 * apps/user/view), AppSelect, the approval's CapabilityPicker.
 */
import { $platformApi } from '@/utils/platformApi'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import { errorKey, scrollToHash } from '@/modules/platform-admin/devices/presentation'
import CapabilityPicker from '../_CapabilityPicker.vue'
import LiveCockpitNav from '@/modules/platform-admin/live-cockpit/LiveCockpitNav.vue'
import DevicePresentationCard from '@/modules/platform-admin/live-cockpit/DevicePresentationCard.vue'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.devices',
    permission: 'manage_devices',
    navActiveLink: 'platform-live-cockpit-devices',
  },
})

const { t } = useI18n()
const route = useRoute('platform-live-cockpit-devices-id-content')
const router = useRouter()
const auth = usePlatformAuthStore()

const INTRINSIC = ['device.heartbeat', 'device.config.read']

const device = ref(null)
const applications = ref([])
const targetApplication = ref(null)
const selection = ref([])
const code = ref('')
const acting = ref(false)
const error = ref('')
const notFound = ref(false)
const loading = ref(true)

// display layout (LC-2/LC-3) : the granted indicators, in the operator's order, each shown or hidden
const layout = ref([]) // [{ key, shown }]
const layoutSaving = ref(false)
const layoutDone = ref(false)
const layoutError = ref('')

const sheet = computed(() => ({ name: 'platform-live-cockpit-devices-id', params: { id: route.params.id } }))

onMounted(async () => {
  try {
    const [d, a] = await Promise.all([
      $platformApi(`/devices/${route.params.id}`),
      $platformApi('/devices/applications').catch(() => ({ applications: [] })),
    ])

    device.value = d.device
    stepUpUntil.value = d.step_up_until ? new Date(d.step_up_until) : null
    applications.value = a.applications
    targetApplication.value = d.device.application
    selection.value = (d.device.capabilities || []).filter(c => !INTRINSIC.includes(c))
    buildLayout(d.device)
    await proposeFromProfile(d.device)
  }
  catch (e) {
    if (e?.response?.status === 404)
      notFound.value = true
  }
  finally {
    loading.value = false
  }

  // a shortcut from the device list (#device-content, #device-presentation) : its section once loaded
  scrollToHash(route.hash)
})

// Owner / ChatGPT (GO A) : the display profile and its indicators are chosen in ONE form and confirmed in ONE operation
// (the server records both atomically). Choosing a profile ticks the indicators it recommends that this operator may
// grant ; the profile itself grants nothing — the confirmation (with the second factor when access grows) does.
// A screen that shows nothing yet gets its current profile's indicators already ticked.
const proposedFrom = ref('')
const profiles = ref([])
const profile = ref(null) // public id or null (« Personnalisé »)
const savedProfile = ref(null)
let ticked = [] // what the last chosen profile ticked : replaced, never piled up, when another profile is chosen

const grantable = () => (applications.value.find(a => a.key === 'live_cockpit')?.capabilities || [])
  .filter(c => auth.hasPermission(c.permission)).map(c => c.key)

async function proposeFromProfile(d) {
  if (d.application !== 'live_cockpit')
    return
  try {
    const [pres, list] = await Promise.all([
      $platformApi(`/devices/${route.params.id}/presentation`),
      $platformApi('/live-cockpit/profiles'),
    ])

    profiles.value = list.profiles || []
    profile.value = pres.profile?.id || null
    savedProfile.value = profile.value
    if (selection.value.length)
      return
    const chosen = profiles.value.find(p => p.id === profile.value)
    const proposed = (chosen?.recommended || []).filter(k => grantable().includes(k))

    if (proposed.length) {
      selection.value = proposed
      ticked = proposed
      proposedFrom.value = chosen.name
    }
  }
  catch {
    // nothing proposed : the operator ticks as usual
  }
}

const chooseProfile = id => {
  profile.value = id
  proposedFrom.value = ''

  const chosen = profiles.value.find(p => p.id === id)
  const add = (chosen?.recommended || []).filter(k => grantable().includes(k) && !selection.value.includes(k))

  selection.value = [...selection.value.filter(k => !ticked.includes(k) || current.value.includes(k)), ...add]
  ticked = add
}

const profileItems = computed(() => [
  ...profiles.value.map(p => ({ title: p.name, value: p.id, subtitle: p.native ? t(`liveCockpit.profiles.native.${p.native}`) : '' })),
  { title: t('devices.pair.profileNone'), value: null, subtitle: t('devices.pair.profileNoneHint') },
])

const profileChanges = computed(() => profile.value !== savedProfile.value)
const showsProfile = computed(() => targetApplication.value === 'live_cockpit' && profiles.value.length > 0)

// another application : its own closed list (never carry a selection over)
watch(targetApplication, (to, from) => { if (from && to !== from) selection.value = [] })

const METRIC = 'cockpit.metric.'

function buildLayout(d) {
  const granted = (d.capabilities || []).filter(c => c.startsWith(METRIC)).map(c => c.slice(METRIC.length))
  const order = (d.display?.order || []).filter(k => granted.includes(k))
  const hidden = new Set(d.display?.hidden || [])

  layout.value = [...order, ...granted.filter(k => !order.includes(k))].map(key => ({ key, shown: !hidden.has(key) }))
}

const hasLayout = computed(() => device.value?.application === 'live_cockpit' && layout.value.length > 0)

const move = (i, by) => {
  const j = i + by
  if (j < 0 || j >= layout.value.length)
    return

  const list = [...layout.value]

  ;[list[i], list[j]] = [list[j], list[i]]
  layout.value = list
  layoutDone.value = false
}

const saveLayout = async () => {
  layoutSaving.value = true
  layoutError.value = ''
  layoutDone.value = false
  try {
    const r = await $platformApi(`/devices/${device.value.id}/display`, {
      method: 'PUT',
      body: { order: layout.value.map(l => l.key), hidden: layout.value.filter(l => !l.shown).map(l => l.key) },
    })

    device.value = { ...device.value, display: r.display, config_version: r.config_version }
    layoutDone.value = true
  }
  catch (e) {
    layoutError.value = t(errorKey(e))
  }
  finally {
    layoutSaving.value = false
  }
}

const applicationItems = computed(() => applications.value.map(a => ({ title: t(a.label), value: a.key })))
const applicationChanges = computed(() => !!targetApplication.value && targetApplication.value !== device.value?.application)
const declared = computed(() => applications.value.find(a => a.key === targetApplication.value)?.capabilities || [])
const editable = computed(() => device.value && device.value.status !== 'revoked')
const current = computed(() => (device.value?.capabilities || []).filter(c => !INTRINSIC.includes(c)))
const changed = computed(() => applicationChanges.value || (showsProfile.value && profileChanges.value) || selection.value.length !== current.value.length || selection.value.some(c => !current.value.includes(c)))

// a fresh second factor only when access is extended : another application, or a capability not held yet
const added = computed(() => selection.value.filter(c => !current.value.includes(c)))
const needsFactor = computed(() => applicationChanges.value || added.value.length > 0)

// the operator is told WHY a code is asked, and that ordinary arranging never asks for one (owner's feedback on DEV)
const factorReason = computed(() => applicationChanges.value ? t('liveCockpit.space.factorReasonApplication') : t('liveCockpit.space.factorReasonAdded', { count: added.value.length }))

// Mission 2 (owner) : a strong authentication passed less than 15 min ago in this session spares the code of an
// extension. The server decides (and re-checks rights) ; the page only stops asking while the proof is valid.
const stepUpUntil = ref(null)
const now = ref(Date.now())
const clock = setInterval(() => { now.value = Date.now() }, 15000)

onBeforeUnmount(() => clearInterval(clock))

const recentProof = computed(() => !!stepUpUntil.value && stepUpUntil.value.getTime() - now.value > 30000)
const asksCode = computed(() => needsFactor.value && !recentProof.value)
const recentUntil = computed(() => stepUpUntil.value?.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' }) || '')
const codeValid = computed(() => /^(?:\d{6}|[\da-z]{4}-[\da-z]{4})$/i.test(code.value))
// owner on DEV : the code field is ALWAYS there when access grows (never hidden by a recent proof, which only makes it
// optional) — a code typed is sent and verified
const canSave = computed(() => !acting.value && editable.value && changed.value && (!asksCode.value || codeValid.value) && (!code.value || codeValid.value))

const save = async () => {
  acting.value = true
  error.value = ''
  try {
    await $platformApi(`/devices/${device.value.id}/capabilities`, {
      method: 'PUT',
      body: { capabilities: selection.value, ...(needsFactor.value && code.value ? { code: code.value } : {}), ...(applicationChanges.value ? { application_key: targetApplication.value } : {}),
        ...(showsProfile.value && profileChanges.value ? { profile: profile.value } : {}) },
    })

    // back to the sheet ; the confirmation travels in the history state, never in the URL
    await router.push({ ...sheet.value, state: { done: 'capabilities' } })
  }
  catch (e) {
    if (e?.response?._data?.error === 'fresh_factor_required')
      stepUpUntil.value = null // the window closed meanwhile : ask for the code now
    error.value = t(errorKey(e))
    code.value = ''
  }
  finally {
    acting.value = false
  }
}
</script>

<template>
  <section>
    <AppPageHeader
      :back="{ to: sheet, label: device?.name || t('devices.title') }"
      :title="t('devices.actions.capabilitiesTitle')"
      :description="device ? t('devices.actions.capabilitiesHint', { name: device.name }) : ''"
    />
    <LiveCockpitNav class="mb-6" />

    <VProgressLinear
      v-if="loading"
      indeterminate
    />
    <VAlert
      v-else-if="notFound || !device"
      type="warning"
      variant="tonal"
    >
      {{ t('devices.notFound') }}
    </VAlert>
    <VCard
      v-else
      id="device-content"
      data-test="device-content-form"
    >
      <VCardText>
        <!-- inside the card : the card stays the v-else of the states above (never hidden by this notice) -->
        <VAlert
          v-if="proposedFrom"
          type="info"
          variant="tonal"
          class="mb-4"
          data-test="content-proposed"
        >
          {{ t('devices.content.proposed', { profile: proposedFrom }) }}
        </VAlert>
        <VForm @submit.prevent="save">
          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                v-model="targetApplication"
                :label="t('devices.pair.application')"
                :items="applicationItems"
                :disabled="!editable"
                data-test="capabilities-application"
              />
            </VCol>
            <VCol
              v-if="applicationChanges"
              cols="12"
            >
              <VAlert
                type="warning"
                variant="tonal"
                density="compact"
                data-test="capabilities-application-change"
              >
                {{ t('liveCockpit.space.applicationChange') }}
              </VAlert>
            </VCol>
            <VCol
              v-if="showsProfile"
              cols="12"
              md="6"
            >
              <AppSelect
                :model-value="profile"
                :items="profileItems"
                :item-props="i => ({ title: i.title, subtitle: i.subtitle })"
                :label="t('devices.content.profile')"
                :hint="t('devices.content.profileHint')"
                persistent-hint
                :disabled="!editable"
                data-test="content-profile"
                @update:model-value="chooseProfile"
              />
            </VCol>
            <VCol
              v-if="showsProfile && added.length"
              cols="12"
            >
              <p
                class="text-body-2 mb-0"
                data-test="content-new-access"
              >
                {{ t('devices.content.newAccess', { count: added.length }) }} :
                {{ added.map(k => t(declared.find(c => c.key === k)?.label || k)).join(', ') }}
              </p>
            </VCol>
            <VCol cols="12">
              <CapabilityPicker
                v-model="selection"
                :capabilities="declared"
                :can-grant="p => auth.hasPermission(p)"
              />
            </VCol>
            <VCol
              v-if="needsFactor"
              cols="12"
              md="8"
              lg="6"
            >
              <VAlert
                type="info"
                variant="tonal"
                density="compact"
                class="mb-3"
                data-test="capabilities-factor-reason"
              >
                <div>{{ factorReason }}</div>
                <div
                  v-if="recentProof"
                  data-test="capabilities-factor-recent"
                >
                  {{ t('liveCockpit.space.factorRecent', { time: recentUntil }) }}
                </div>
                <div class="text-medium-emphasis">
                  {{ t('liveCockpit.space.factorNever') }}
                </div>
              </VAlert>
              <template v-if="needsFactor">
                <div
                  id="content-otp-hint"
                  class="text-body-2 mb-2"
                >
                  {{ recentProof ? t('devices.secondFactor.optional') : (auth.twoFactorEnabled ? t('devices.secondFactor.hint') : t('devices.secondFactor.notEnabled')) }}
                </div>
                <AppTextField
                  v-model="code"
                  :label="t('devices.secondFactor.label')"
                  type="text"
                  inputmode="numeric"
                  autocomplete="one-time-code"
                  maxlength="9"
                  aria-describedby="content-otp-hint"
                  style="letter-spacing: 4px; max-inline-size: 18rem;"
                  data-test="action-otp"
                />
              </template>
            </VCol>
          </VRow>
          <VAlert
            v-if="error"
            type="error"
            variant="tonal"
            class="mt-4"
            role="alert"
          >
            {{ error }}
          </VAlert>
          <div class="d-flex flex-wrap gap-4 mt-6">
            <VBtn
              type="submit"
              :loading="acting"
              :disabled="!canSave"
              data-test="action-confirm"
            >
              {{ t('devices.actions.capabilities') }}
            </VBtn>
            <span
              v-if="changed && !needsFactor"
              class="text-body-2 text-medium-emphasis align-self-center"
              data-test="capabilities-no-factor"
            >{{ t('liveCockpit.space.noFactorNeeded') }}</span>
            <VBtn
              color="secondary"
              variant="tonal"
              :to="sheet"
            >
              {{ t('common.cancel') }}
            </VBtn>
          </div>
        </VForm>
      </VCardText>
    </VCard>

    <!-- display layout : order and hidden indicators, within the grant — no second factor (LC-2/LC-3) -->
    <VCard
      v-if="!loading && hasLayout && !applicationChanges"
      class="mt-6"
      data-test="device-display-layout"
    >
      <VCardItem>
        <VCardTitle>{{ t('liveCockpit.space.layoutTitle') }}</VCardTitle>
        <VCardSubtitle class="text-wrap">
          {{ t('liveCockpit.space.layoutHint') }}
        </VCardSubtitle>
      </VCardItem>
      <VList
        density="compact"
        :aria-label="t('liveCockpit.space.layoutTitle')"
      >
        <VListItem
          v-for="(item, i) in layout"
          :key="item.key"
          :data-test="`layout-${item.key}`"
        >
          <template #prepend>
            <span class="text-body-2 text-medium-emphasis me-4">{{ i + 1 }}</span>
          </template>
          <VListItemTitle :class="{ 'text-disabled': !item.shown }">
            {{ t(`liveCockpit.metrics.${item.key}.label`) }}
          </VListItemTitle>
          <template #append>
            <VBtn
              icon="tabler-arrow-up"
              variant="text"
              size="small"
              :disabled="i === 0"
              :aria-label="t('liveCockpit.space.moveUp', { name: t(`liveCockpit.metrics.${item.key}.label`) })"
              :data-test="`layout-up-${item.key}`"
              @click="move(i, -1)"
            />
            <VBtn
              icon="tabler-arrow-down"
              variant="text"
              size="small"
              :disabled="i === layout.length - 1"
              :aria-label="t('liveCockpit.space.moveDown', { name: t(`liveCockpit.metrics.${item.key}.label`) })"
              :data-test="`layout-down-${item.key}`"
              @click="move(i, 1)"
            />
            <VSwitch
              v-model="item.shown"
              hide-details
              density="compact"
              class="ms-2"
              :aria-label="t('liveCockpit.space.shown', { name: t(`liveCockpit.metrics.${item.key}.label`) })"
              :data-test="`layout-shown-${item.key}`"
              @update:model-value="layoutDone = false"
            />
          </template>
        </VListItem>
      </VList>
      <VCardText>
        <VAlert
          v-if="layoutError"
          type="error"
          variant="tonal"
          class="mb-4"
          role="alert"
        >
          {{ layoutError }}
        </VAlert>
        <div class="d-flex flex-wrap align-center gap-4">
          <VBtn
            :loading="layoutSaving"
            data-test="layout-save"
            @click="saveLayout"
          >
            {{ t('liveCockpit.space.layoutSave') }}
          </VBtn>
          <span
            v-if="layoutDone"
            role="status"
            class="text-success text-body-2"
            data-test="layout-saved"
          >{{ t('liveCockpit.space.layoutSaved') }}</span>
        </div>
      </VCardText>
    </VCard>

    <!-- ADR-967.12 : profile and presentation (no second factor) -->
    <DevicePresentationCard
      v-if="!loading && device?.application === 'live_cockpit' && !applicationChanges"
      id="device-presentation"
      :device-id="String(route.params.id)"
      :editable="editable && auth.hasPermission('manage_devices')"
    />
  </section>
</template>
