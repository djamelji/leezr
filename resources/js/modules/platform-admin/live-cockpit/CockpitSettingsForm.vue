<script setup>
/**
 * ADR-967.12 (Mission 2, LC-4) — the presentation settings of the Command Center, group by group : views, indicators,
 * behaviour (rotation, animations, wake lock), sounds, night. Used by the display profile editor and, one group at a
 * time, by the « custom for this screen » overrides of the Contenu page. Presentation only : nothing here grants an
 * indicator (the server keeps each screen within its own grant). Vuexy primitives only (VSwitch, VSlider,
 * AppTextField, AppAutocomplete, VList).
 */
import { CELEBRATION_TYPES, ORIENTATIONS, VIEW_KEYS } from './cockpitSettings'

const props = defineProps({
  groups: { type: Array, default: () => ['views', 'display', 'behaviour', 'sounds', 'night'] },
  metrics: { type: Array, default: () => [] }, // [{ key, family }] the indicators that can be arranged
  disabled: { type: Boolean, default: false },
})

const settings = defineModel({ type: Object, required: true })

const { t } = useI18n()

const has = g => props.groups.includes(g)

// ── ordered lists with show / hide (views, indicators) ───────────────────
const ordered = (order, all) => [...order.filter(k => all.includes(k)), ...all.filter(k => !order.includes(k))]

const viewList = computed(() => ordered(settings.value.views.order, VIEW_KEYS))
const metricKeys = computed(() => props.metrics.map(m => m.key))
const metricList = computed(() => ordered(settings.value.display.order, metricKeys.value))

const move = (group, list, i, delta) => {
  const next = [...list]
  const j = i + delta
  if (j < 0 || j >= next.length)
    return
  ;[next[i], next[j]] = [next[j], next[i]]
  settings.value = { ...settings.value, [group]: { ...settings.value[group], order: next } }
}

const toggle = (group, key, shown) => {
  const hidden = new Set(settings.value[group].hidden)

  shown ? hidden.delete(key) : hidden.add(key)
  settings.value = { ...settings.value, [group]: { ...settings.value[group], hidden: [...hidden] } }
}

const celebrates = type => (settings.value.celebrations?.types || []).includes(type)

const toggleCelebration = (type, on) => {
  const types = new Set(settings.value.celebrations?.types || [])

  on ? types.add(type) : types.delete(type)
  set('celebrations', 'types', CELEBRATION_TYPES.filter(k => types.has(k)))
}

const ORIENTATION_ICONS = { auto: 'tabler-rotate-rectangle', portrait: 'tabler-rectangle-vertical', landscape: 'tabler-rectangle' }

const orientationChoices = computed(() => ORIENTATIONS.map(o => ({
  value: o,
  title: t(`liveCockpit.profiles.orientation.${o}`),
  icon: { icon: ORIENTATION_ICONS[o], size: 28 },
})))

const set = (group, key, value) => {
  settings.value = { ...settings.value, [group]: { ...(settings.value[group] || {}), [key]: value } }
}

// ISO 4217 codes the browser knows (a currency the platform never received simply shows nothing)
const currencies = (() => {
  try {
    return Intl.supportedValuesOf('currency')
  }
  catch {
    return ['CAD', 'CHF', 'EUR', 'GBP', 'MAD', 'USD']
  }
})()

const timezones = (() => {
  try {
    return Intl.supportedValuesOf('timeZone')
  }
  catch {
    return ['Europe/Paris']
  }
})()
</script>

<template>
  <div class="d-flex flex-column gap-6">
    <!-- views -->
    <section
      v-if="has('views')"
      data-test="settings-views"
    >
      <h3 class="text-h6 mb-1">
        {{ t('liveCockpit.profiles.views') }}
      </h3>
      <p class="text-body-2 text-medium-emphasis mb-2">
        {{ t('liveCockpit.profiles.viewsHint') }}
      </p>
      <VList
        density="compact"
        class="border rounded"
      >
        <VListItem
          v-for="(key, i) in viewList"
          :key="key"
          :data-test="`settings-view-${key}`"
        >
          <VListItemTitle>{{ t(`liveCockpit.command.views.${key}`) }}</VListItemTitle>
          <template #append>
            <div class="d-flex align-center gap-1">
              <VBtn
                icon="tabler-chevron-up"
                size="small"
                variant="text"
                :disabled="disabled || i === 0"
                :aria-label="t('liveCockpit.space.moveUp', { name: t(`liveCockpit.command.views.${key}`) })"
                :data-test="`settings-view-up-${key}`"
                @click="move('views', viewList, i, -1)"
              />
              <VBtn
                icon="tabler-chevron-down"
                size="small"
                variant="text"
                :disabled="disabled || i === viewList.length - 1"
                :aria-label="t('liveCockpit.space.moveDown', { name: t(`liveCockpit.command.views.${key}`) })"
                @click="move('views', viewList, i, 1)"
              />
              <VSwitch
                :model-value="!settings.views.hidden.includes(key)"
                :disabled="disabled"
                hide-details
                density="compact"
                class="ms-2"
                :aria-label="t('liveCockpit.space.shown', { name: t(`liveCockpit.command.views.${key}`) })"
                :data-test="`settings-view-shown-${key}`"
                @update:model-value="v => toggle('views', key, v)"
              />
            </div>
          </template>
        </VListItem>
      </VList>
    </section>

    <!-- indicators : order and hidden ones (each screen keeps only those it is granted) -->
    <section
      v-if="has('display') && metrics.length"
      data-test="settings-display"
    >
      <h3 class="text-h6 mb-1">
        {{ t('liveCockpit.profiles.indicators') }}
      </h3>
      <p class="text-body-2 text-medium-emphasis mb-2">
        {{ t('liveCockpit.profiles.indicatorsHint') }}
      </p>
      <VList
        density="compact"
        class="border rounded settings-metrics"
      >
        <VListItem
          v-for="(key, i) in metricList"
          :key="key"
          :data-test="`settings-metric-${key}`"
        >
          <VListItemTitle>{{ t(`liveCockpit.metrics.${key}.label`) }}</VListItemTitle>
          <template #append>
            <div class="d-flex align-center gap-1">
              <VBtn
                icon="tabler-chevron-up"
                size="small"
                variant="text"
                :disabled="disabled || i === 0"
                :aria-label="t('liveCockpit.space.moveUp', { name: t(`liveCockpit.metrics.${key}.label`) })"
                :data-test="`settings-metric-up-${key}`"
                @click="move('display', metricList, i, -1)"
              />
              <VBtn
                icon="tabler-chevron-down"
                size="small"
                variant="text"
                :disabled="disabled || i === metricList.length - 1"
                :aria-label="t('liveCockpit.space.moveDown', { name: t(`liveCockpit.metrics.${key}.label`) })"
                @click="move('display', metricList, i, 1)"
              />
              <VSwitch
                :model-value="!settings.display.hidden.includes(key)"
                :disabled="disabled"
                hide-details
                density="compact"
                class="ms-2"
                :aria-label="t('liveCockpit.space.shown', { name: t(`liveCockpit.metrics.${key}.label`) })"
                :data-test="`settings-metric-shown-${key}`"
                @update:model-value="v => toggle('display', key, v)"
              />
            </div>
          </template>
        </VListItem>
      </VList>
    </section>

    <!-- currencies (owner, multi-currency option A) : each currency on its own figure / graph ; none chosen = all -->
    <section
      v-if="has('display') || has('currencies')"
      data-test="settings-currencies"
    >
      <p class="text-body-1 mb-1">
        {{ t('liveCockpit.profiles.currencies.label') }}
      </p>
      <AppAutocomplete
        :model-value="settings.currencies?.selected || []"
        :items="currencies"
        multiple
        chips
        closable-chips
        :placeholder="t('liveCockpit.profiles.currencies.all')"
        :disabled="disabled"
        data-test="settings-currencies-selected"
        @update:model-value="v => set('currencies', 'selected', v || [])"
      />
      <p class="text-body-2 text-medium-emphasis mt-2 mb-0">
        {{ t('liveCockpit.profiles.currencies.hint') }}
      </p>
    </section>

    <!-- behaviour -->
    <section
      v-if="has('behaviour') || has('rotation')"
      data-test="settings-rotation"
    >
      <h3 class="text-h6 mb-2">
        {{ t('liveCockpit.profiles.behaviour') }}
      </h3>
      <VSwitch
        :model-value="settings.rotation.enabled"
        :label="t('liveCockpit.profiles.rotation')"
        :disabled="disabled"
        hide-details
        data-test="settings-rotation-enabled"
        @update:model-value="v => set('rotation', 'enabled', v)"
      />
      <VSlider
        v-if="settings.rotation.enabled"
        :model-value="settings.rotation.seconds"
        :min="5"
        :max="120"
        :step="5"
        :label="t('liveCockpit.profiles.rotationSeconds', { seconds: settings.rotation.seconds })"
        :disabled="disabled"
        thumb-label
        hide-details
        class="mt-2"
        data-test="settings-rotation-seconds"
        @update:model-value="v => set('rotation', 'seconds', v)"
      />
    </section>
    <section
      v-if="has('behaviour') || has('animations')"
      data-test="settings-animations"
    >
      <VSwitch
        :model-value="settings.animations.enabled"
        :label="t('liveCockpit.profiles.animations')"
        :disabled="disabled"
        hide-details
        data-test="settings-animations-enabled"
        @update:model-value="v => set('animations', 'enabled', v)"
      />
    </section>
    <section
      v-if="has('behaviour') || has('wake_lock')"
      data-test="settings-wake-lock"
    >
      <VSwitch
        :model-value="settings.wake_lock.enabled"
        :label="t('liveCockpit.profiles.wakeLock')"
        :disabled="disabled"
        hide-details
        data-test="settings-wake-lock-enabled"
        @update:model-value="v => set('wake_lock', 'enabled', v)"
      />
    </section>

    <!-- orientation : locked where the browser allows it (full screen), otherwise the Command Center turns a quarter -->
    <section
      v-if="has('behaviour') || has('orientation')"
      data-test="settings-orientation"
    >
      <p class="text-body-1 mb-1">
        {{ t('liveCockpit.profiles.orientation.label') }}
      </p>
      <!-- Vuexy custom radios : a labelled choice (Vuexy's VBtnToggle is made for square icon buttons) -->
      <CustomRadiosWithIcon
        :selected-radio="settings.orientation.mode"
        :radio-content="orientationChoices"
        :grid-column="{ cols: '12', sm: '4' }"
        :disabled="disabled"
        data-test="settings-orientation-mode"
        @update:selected-radio="v => set('orientation', 'mode', v)"
      />
      <p class="text-body-2 text-medium-emphasis mt-2 mb-0">
        {{ t('liveCockpit.profiles.orientation.hint') }}
      </p>
      <VSwitch
        :model-value="settings.orientation.rotate"
        :label="t('liveCockpit.profiles.orientation.rotate')"
        :disabled="disabled || settings.orientation.mode === 'auto'"
        hide-details
        data-test="settings-orientation-rotate"
        @update:model-value="v => set('orientation', 'rotate', v)"
      />
      <p class="text-body-2 text-medium-emphasis mb-0">
        {{ t('liveCockpit.profiles.orientation.rotateHint') }}
      </p>
    </section>

    <!-- sounds : off by default ; a screen asks for one tap before any sound (browser autoplay rule) -->
    <!-- celebrations : which events are staged and for how long — the screen must ALSO be allowed to receive them -->
    <section
      v-if="has('celebrations')"
      data-test="settings-celebrations"
    >
      <h3 class="text-h6 mb-1">
        {{ t('liveCockpit.profiles.celebrations.title') }}
      </h3>
      <p class="text-body-2 text-medium-emphasis mb-2">
        {{ t('liveCockpit.profiles.celebrations.hint') }}
      </p>
      <VSwitch
        v-for="c in CELEBRATION_TYPES"
        :key="c"
        :model-value="celebrates(c)"
        :label="t(`liveCockpit.profiles.celebrations.types.${c}`)"
        :disabled="disabled"
        hide-details
        density="compact"
        :data-test="`settings-celebration-${c}`"
        @update:model-value="v => toggleCelebration(c, v)"
      />
      <VSlider
        :model-value="settings.celebrations?.seconds ?? 6"
        :min="3"
        :max="20"
        :step="1"
        :label="t('liveCockpit.profiles.celebrations.seconds', { s: settings.celebrations?.seconds ?? 6 })"
        :disabled="disabled"
        thumb-label
        hide-details
        class="mt-2"
        data-test="settings-celebrations-seconds"
        @update:model-value="v => set('celebrations', 'seconds', v)"
      />
    </section>
    <section
      v-if="has('sounds')"
      data-test="settings-sounds"
    >
      <h3 class="text-h6 mb-1">
        {{ t('liveCockpit.profiles.sounds') }}
      </h3>
      <p class="text-body-2 text-medium-emphasis mb-2">
        {{ t('liveCockpit.profiles.soundsHint') }}
      </p>
      <VSwitch
        :model-value="settings.sounds.enabled"
        :label="t('liveCockpit.profiles.soundsEnabled')"
        :disabled="disabled"
        hide-details
        data-test="settings-sounds-enabled"
        @update:model-value="v => set('sounds', 'enabled', v)"
      />
      <VSlider
        v-if="settings.sounds.enabled"
        :model-value="settings.sounds.volume"
        :min="0"
        :max="100"
        :step="5"
        :label="t('liveCockpit.profiles.volume', { volume: settings.sounds.volume })"
        :disabled="disabled"
        thumb-label
        hide-details
        class="mt-2"
        data-test="settings-sounds-volume"
        @update:model-value="v => set('sounds', 'volume', v)"
      />
    </section>

    <!-- night -->
    <section
      v-if="has('night')"
      data-test="settings-night"
    >
      <h3 class="text-h6 mb-1">
        {{ t('liveCockpit.profiles.night') }}
      </h3>
      <p class="text-body-2 text-medium-emphasis mb-2">
        {{ t('liveCockpit.profiles.nightHint') }}
      </p>
      <VSwitch
        :model-value="settings.night.enabled"
        :label="t('liveCockpit.profiles.nightEnabled')"
        :disabled="disabled"
        hide-details
        data-test="settings-night-enabled"
        @update:model-value="v => set('night', 'enabled', v)"
      />
      <VRow
        v-if="settings.night.enabled"
        class="mt-2"
      >
        <VCol
          cols="6"
          md="3"
        >
          <AppTextField
            :model-value="settings.night.start"
            type="time"
            :label="t('liveCockpit.profiles.nightStart')"
            :disabled="disabled"
            data-test="settings-night-start"
            @update:model-value="v => set('night', 'start', v)"
          />
        </VCol>
        <VCol
          cols="6"
          md="3"
        >
          <AppTextField
            :model-value="settings.night.end"
            type="time"
            :label="t('liveCockpit.profiles.nightEnd')"
            :disabled="disabled"
            data-test="settings-night-end"
            @update:model-value="v => set('night', 'end', v)"
          />
        </VCol>
        <VCol
          cols="12"
          md="6"
        >
          <AppAutocomplete
            :model-value="settings.night.timezone"
            :items="timezones"
            :label="t('liveCockpit.profiles.timezone')"
            :disabled="disabled"
            data-test="settings-night-timezone"
            @update:model-value="v => v && set('night', 'timezone', v)"
          />
        </VCol>
        <VCol cols="12">
          <VSlider
            :model-value="settings.night.dim"
            :min="0"
            :max="90"
            :step="5"
            :label="t('liveCockpit.profiles.dim', { dim: settings.night.dim })"
            :disabled="disabled"
            thumb-label
            hide-details
            data-test="settings-night-dim"
            @update:model-value="v => set('night', 'dim', v)"
          />
        </VCol>
        <VCol
          cols="12"
          md="6"
        >
          <VSwitch
            :model-value="settings.night.animations"
            :label="t('liveCockpit.profiles.nightAnimations')"
            :disabled="disabled"
            hide-details
            data-test="settings-night-animations"
            @update:model-value="v => set('night', 'animations', v)"
          />
        </VCol>
        <VCol
          cols="12"
          md="6"
        >
          <VSwitch
            :model-value="settings.night.sounds"
            :label="t('liveCockpit.profiles.nightSounds')"
            :disabled="disabled"
            hide-details
            data-test="settings-night-sounds"
            @update:model-value="v => set('night', 'sounds', v)"
          />
        </VCol>
      </VRow>
    </section>
  </div>
</template>

<style scoped>
.settings-metrics {
  max-block-size: 24rem;
  overflow-y: auto;
}
</style>
