<script setup>
// MF-6 — light and dark palettes of the platform. Simple by default : the brand colour (chosen above) generates both
// palettes, the dark one with an accessible nuance ; per mode, the primary can be chosen. Advanced (optional) : every
// token per mode. Only what is chosen is stored ; « Automatique » means generated (resources/js/core/theme/palette.js).
import { PALETTE_TOKENS, buildPalette, isHex, paletteChecks } from '@/core/theme/palette'

const props = defineProps({
  brand: { type: String, required: true },
})

const palettes = defineModel({ type: Object, required: true })
const status = defineModel('status', { type: String, default: 'legacy' })

const { t } = useI18n()

const mode = ref('light')
const advanced = ref(Object.keys(palettes.value?.light || {}).some(k => k !== 'primary') || Object.keys(palettes.value?.dark || {}).some(k => k !== 'primary'))

const overrides = computed(() => palettes.value?.[mode.value] || {})
const palette = computed(() => buildPalette(mode.value, props.brand, overrides.value, { status: status.value }))
const accessibleStatus = computed({
  get: () => status.value === 'accessible',
  set: v => { status.value = v ? 'accessible' : 'legacy' },
})
const checks = computed(() => paletteChecks(palette.value))
const failing = computed(() => checks.value.filter(c => !c.pass))

const advancedTokens = PALETTE_TOKENS.filter(k => k !== 'primary')

const setToken = (token, value) => {
  const current = { ...(palettes.value?.[mode.value] || {}) }
  if (value && isHex(value))
    current[token] = value.toUpperCase()
  else
    delete current[token]
  palettes.value = { ...palettes.value, [mode.value]: current }
}

const resetMode = () => {
  palettes.value = { ...palettes.value, [mode.value]: {} }
}

const ratio = r => `${r.toFixed(2).replace('.', ',')} : 1`
</script>

<template>
  <section
    class="lzr-palettes"
    data-test="theme-palettes"
  >
    <div class="d-flex align-center justify-space-between flex-wrap gap-3 mb-1">
      <h6 class="text-h6">
        {{ t('platformSettings.theme.palettes.title') }}
      </h6>
      <VBtnToggle
        v-model="mode"
        mandatory
        density="compact"
        variant="outlined"
        divided
        data-test="theme-palettes-mode"
      >
        <VBtn
          value="light"
          class="px-4"
        >
          {{ t('platformSettings.theme.light') }}
        </VBtn>
        <VBtn
          value="dark"
          class="px-4"
        >
          {{ t('platformSettings.theme.dark') }}
        </VBtn>
      </VBtnToggle>
    </div>
    <p class="text-body-2 text-medium-emphasis mb-5">
      {{ t('platformSettings.theme.palettes.lead') }}
    </p>

    <div class="lzr-palettes__grid">
      <!-- the preview : the palette of the mode, as the product wears it (contrasted panel, surface, actions, states) -->
      <div
        class="lzr-palettes__preview"
        :style="{ background: palette.background, color: palette['on-background'] }"
        data-test="theme-palettes-preview"
        aria-hidden="true"
      >
        <div
          class="lzr-palettes__panel"
          :style="{ background: palette.contrast, color: palette['on-contrast'] }"
        >
          <strong>Leezr</strong>
          <span>{{ t('platformSettings.theme.palettes.previewPanel') }}</span>
        </div>
        <div
          class="lzr-palettes__surface"
          :style="{ background: palette.surface, color: palette['on-surface'], borderColor: `${palette.border}22` }"
        >
          <strong>{{ t('platformSettings.theme.palettes.previewTitle') }}</strong>
          <span :style="{ color: palette.primary }">{{ t('platformSettings.theme.palettes.previewLink') }}</span>
          <span class="lzr-palettes__states">
            <i
              v-for="k in ['success', 'info', 'warning', 'error']"
              :key="k"
              :style="{ background: palette[k] }"
            />
          </span>
          <span
            class="lzr-palettes__button"
            :style="{ background: palette.primary, color: palette['on-primary'] }"
          >{{ t('platformSettings.theme.palettes.previewAction') }}</span>
        </div>
      </div>

      <div>
        <!-- simple : the primary of this mode -->
        <div class="lzr-palettes__row">
          <label
            class="lzr-palettes__swatch"
            :style="{ background: palette.primary }"
          >
            <input
              type="color"
              :value="palette.primary"
              :aria-label="t('platformSettings.theme.palettes.tokens.primary')"
              data-test="theme-palettes-primary"
              @input="setToken('primary', $event.target.value)"
            >
          </label>
          <div class="flex-grow-1">
            <div class="text-body-1 font-weight-medium">
              {{ t('platformSettings.theme.palettes.tokens.primary') }}
            </div>
            <div class="text-body-2 text-medium-emphasis">
              {{ overrides.primary ? overrides.primary : t(`platformSettings.theme.palettes.auto.${mode}`) }}
            </div>
          </div>
          <VBtn
            v-if="overrides.primary"
            variant="text"
            size="small"
            @click="setToken('primary', null)"
          >
            {{ t('platformSettings.theme.palettes.backToAuto') }}
          </VBtn>
        </div>

        <VSwitch
          v-model="advanced"
          color="primary"
          :label="t('platformSettings.theme.palettes.advanced')"
          hide-details
          class="my-2"
          data-test="theme-palettes-advanced"
        />

        <div
          v-if="advanced"
          class="lzr-palettes__advanced"
        >
          <div
            v-for="token in advancedTokens"
            :key="token"
            class="lzr-palettes__row"
          >
            <label
              class="lzr-palettes__swatch lzr-palettes__swatch--small"
              :style="{ background: palette[token] }"
            >
              <input
                type="color"
                :value="palette[token]"
                :aria-label="t(`platformSettings.theme.palettes.tokens.${token}`)"
                :data-test="`theme-palettes-${token}`"
                @input="setToken(token, $event.target.value)"
              >
            </label>
            <div class="flex-grow-1 text-body-2">
              {{ t(`platformSettings.theme.palettes.tokens.${token}`) }}
              <span class="text-medium-emphasis"> · {{ overrides[token] || t('platformSettings.theme.palettes.automatic') }}</span>
            </div>
            <VBtn
              v-if="overrides[token]"
              variant="text"
              size="small"
              @click="setToken(token, null)"
            >
              {{ t('platformSettings.theme.palettes.backToAuto') }}
            </VBtn>
          </div>
          <VBtn
            variant="text"
            size="small"
            class="mt-1"
            :disabled="!Object.keys(overrides).length"
            @click="resetMode"
          >
            {{ t(`platformSettings.theme.palettes.resetMode.${mode}`) }}
          </VBtn>
        </div>

        <!-- WCAG AA : text 4.5 : 1, graphic states 3 : 1 -->
        <div
          class="lzr-palettes__checks"
          data-test="theme-palettes-checks"
        >
          <div class="text-body-2 font-weight-medium mb-1">
            {{ failing.length ? t('platformSettings.theme.palettes.checksFailing', { n: failing.length }) : t('platformSettings.theme.palettes.checksOk') }}
          </div>
          <VSwitch
            v-model="accessibleStatus"
            color="primary"
            :label="t('platformSettings.theme.palettes.accessibleStatus')"
            :hint="t('platformSettings.theme.palettes.accessibleStatusHint')"
            persistent-hint
            class="mb-3"
            data-test="theme-palettes-status"
          />
          <ul>
            <li
              v-for="c in checks"
              :key="c.key"
              :class="{ 'is-failing': !c.pass }"
            >
              <span
                class="lzr-palettes__pair"
                :style="{ background: c.bg }"
                aria-hidden="true"
              ><i :style="{ background: c.fg }" /></span>
              <span class="flex-grow-1">{{ t(`platformSettings.theme.palettes.checks.${c.key}`) }}</span>
              <span class="text-medium-emphasis">{{ ratio(c.ratio) }}</span>
              <VIcon
                :icon="c.pass ? 'tabler-check' : 'tabler-alert-triangle'"
                :color="c.pass ? 'success' : 'warning'"
                size="16"
                :aria-label="c.pass ? t('platformSettings.theme.palettes.pass') : t('platformSettings.theme.palettes.fail', { min: c.min })"
              />
            </li>
          </ul>
        </div>
      </div>
    </div>
  </section>
</template>

<style lang="scss" scoped>
.lzr-palettes__grid {
  display: grid;
  gap: 24px;
  grid-template-columns: minmax(260px, 2fr) 3fr;

  @media (max-width: 959px) { grid-template-columns: 1fr; }
}

.lzr-palettes__preview {
  display: grid;
  overflow: hidden;
  align-self: start;
  border-radius: 12px;
  grid-template-columns: 2fr 3fr;
  min-block-size: 220px;
  outline: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.lzr-palettes__panel,
.lzr-palettes__surface {
  display: flex;
  flex-direction: column;
  padding: 16px;
  font-size: 0.8125rem;
  gap: 8px;
}

.lzr-palettes__surface {
  border: 1px solid;
  border-radius: 10px;
  margin: 16px;
}

.lzr-palettes__states {
  display: flex;
  gap: 6px;

  i { border-radius: 50%; block-size: 10px; inline-size: 10px; }
}

.lzr-palettes__button {
  align-self: start;
  padding: 6px 12px;
  border-radius: 6px;
  margin-block-start: auto;
  font-weight: 500;
}

.lzr-palettes__row {
  display: flex;
  align-items: center;
  gap: 12px;
  padding-block: 6px;
}

.lzr-palettes__swatch {
  position: relative;
  flex: none;
  border-radius: 8px;
  block-size: 36px;
  cursor: pointer;
  inline-size: 36px;
  outline: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));

  &--small { block-size: 24px; inline-size: 24px; border-radius: 6px; }

  &:has(:focus-visible) { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: 2px; }

  input { position: absolute; block-size: 100%; cursor: pointer; inline-size: 100%; inset: 0; opacity: 0; }
}

.lzr-palettes__checks {
  padding-block-start: 12px;
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  margin-block-start: 12px;

  ul { padding: 0; margin: 0; list-style: none; }

  li {
    display: flex;
    align-items: center;
    font-size: 0.8125rem;
    gap: 10px;
    padding-block: 3px;
  }

  li.is-failing { font-weight: 500; }
}

.lzr-palettes__pair {
  display: inline-grid;
  flex: none;
  border-radius: 4px;
  block-size: 18px;
  inline-size: 26px;
  outline: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  place-items: center;

  i { border-radius: 50%; block-size: 8px; inline-size: 8px; }
}
</style>
