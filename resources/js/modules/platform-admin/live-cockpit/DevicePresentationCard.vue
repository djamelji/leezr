<script setup>
/**
 * ADR-967.12 (Mission 2, LC-4) — the presentation of ONE Live Cockpit screen : its display profile, then group by
 * group either the profile's value (inherited) or a value of its own (custom), which survives every later change of
 * the profile. Presentation only : no second factor, never an extra access (the indicators' order stays in the
 * « Disposition » card above, within the screen's grant). One VCard, VSelect + VSwitch per group + CockpitSettingsForm.
 */
import { $platformApi } from '@/utils/platformApi'
import { errorKey } from '@/modules/platform-admin/devices/presentation'
import CockpitSettingsForm from './CockpitSettingsForm.vue'
import { withDefaults } from './cockpitSettings'

const props = defineProps({
  deviceId: { type: String, required: true },
  editable: { type: Boolean, default: false },
})

const { t } = useI18n()

const GROUPS = ['views', 'rotation', 'animations', 'wake_lock', 'orientation', 'celebrations', 'sounds', 'night']

const loading = ref(true)
const unavailable = ref(false)
const profiles = ref([])
const profile = ref(null) // public id or null
const savedProfile = ref(null)
const inherited = ref(withDefaults({}))
const custom = ref({}) // group → true when the screen keeps its own value
const values = ref(withDefaults({}))
const saving = ref(false)
const done = ref(false)
const error = ref('')

const apply = p => {
  inherited.value = withDefaults(p.inherited)
  values.value = withDefaults(p.effective)
  custom.value = Object.fromEntries(GROUPS.map(g => [g, (p.overrides || []).includes(g)]))
  profile.value = p.profile?.id || null
  savedProfile.value = profile.value
}

onMounted(async () => {
  try {
    const [p, list] = await Promise.all([
      $platformApi(`/devices/${props.deviceId}/presentation`),
      $platformApi('/live-cockpit/profiles').catch(() => ({ profiles: [] })),
    ])

    profiles.value = list.profiles
    apply(p)
  }
  catch {
    unavailable.value = true
  }
  finally {
    loading.value = false
  }
})

const profileItems = computed(() => [{ title: t('liveCockpit.profiles.profileNone'), value: null }, ...profiles.value.map(p => ({ title: p.name, value: p.id }))])

// inherited groups show the value of the profile CHOSEN (even before saving)
const chosenBase = computed(() => {
  if (profile.value === savedProfile.value)
    return inherited.value
  const p = profiles.value.find(x => x.id === profile.value)

  return withDefaults(p?.settings || {})
})

const shown = computed({
  get: () => {
    const out = { ...values.value }
    for (const g of GROUPS) {
      if (!custom.value[g])
        out[g] = chosenBase.value[g]
    }

    return out
  },
  set: v => {
    for (const g of GROUPS) {
      if (JSON.stringify(v[g]) !== JSON.stringify(shown.value[g])) {
        values.value = { ...values.value, [g]: v[g] }
        custom.value = { ...custom.value, [g]: true } // touching a group makes it this screen's own
      }
    }
  },
})

const setCustom = (g, on) => {
  custom.value = { ...custom.value, [g]: on }
  if (on)
    values.value = { ...values.value, [g]: chosenBase.value[g] }
}

const save = async () => {
  saving.value = true
  done.value = false
  error.value = ''
  try {
    const body = { overrides: Object.fromEntries(GROUPS.map(g => [g, custom.value[g] ? values.value[g] : null])) }

    apply(await $platformApi(`/devices/${props.deviceId}/presentation`, { method: 'PUT', body }))
    done.value = true
  }
  catch (e) {
    error.value = t(errorKey(e))
  }
  finally {
    saving.value = false
  }
}
</script>

<template>
  <VCard
    v-if="!loading && !unavailable"
    class="mt-6"
    data-test="device-presentation"
  >
    <VCardItem>
      <VCardTitle>{{ t('liveCockpit.profiles.presentationTitle') }}</VCardTitle>
    </VCardItem>
    <VCardText>
      <p class="text-body-2 text-medium-emphasis">
        {{ t('liveCockpit.profiles.presentationHint') }}
      </p>
      <AppSelect
        v-model="profile"
        :items="profileItems"
        :label="t('liveCockpit.profiles.profileLabel')"
        :hint="t('liveCockpit.profiles.profileChosenWithContent')"
        persistent-hint
        disabled
        class="mb-6 presentation-profile"
        data-test="presentation-profile"
      />

      <div class="d-flex flex-wrap gap-x-6 mb-4">
        <VSwitch
          v-for="g in GROUPS"
          :key="g"
          :model-value="!!custom[g]"
          :label="t('liveCockpit.profiles.groups.' + g)"
          :disabled="!editable"
          hide-details
          density="compact"
          color="primary"
          :data-test="`presentation-custom-${g}`"
          @update:model-value="v => setCustom(g, v)"
        />
      </div>
      <p class="text-body-2 text-medium-emphasis mb-6">
        {{ t('liveCockpit.profiles.custom') }} : {{ GROUPS.filter(g => custom[g]).map(g => t('liveCockpit.profiles.groups.' + g)).join(', ') || '—' }}
        · {{ profile ? t('liveCockpit.profiles.inherited') : t('liveCockpit.profiles.inheritedDefault') }} : {{ GROUPS.filter(g => !custom[g]).map(g => t('liveCockpit.profiles.groups.' + g)).join(', ') || '—' }}
      </p>

      <CockpitSettingsForm
        v-model="shown"
        :groups="['views', 'behaviour', 'celebrations', 'sounds', 'night']"
        :disabled="!editable"
      />
    </VCardText>
    <VCardText v-if="editable">
      <VAlert
        v-if="error || done"
        :type="error ? 'error' : 'success'"
        variant="tonal"
        class="mb-4"
        role="status"
        data-test="presentation-saved"
      >
        {{ error || t('liveCockpit.profiles.presentationSaved') }}
      </VAlert>
      <VBtn
        :loading="saving"
        :disabled="saving"
        data-test="presentation-save"
        @click="save"
      >
        {{ t('liveCockpit.profiles.presentationSave') }}
      </VBtn>
    </VCardText>
  </VCard>
</template>

<style scoped>
.presentation-profile {
  max-inline-size: 28rem;
}
</style>
