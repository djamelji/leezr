<script setup>
// MF-6 — the platform's logos : one for light backgrounds, one for dark backgrounds. Every screen picks the one that
// fits its real background (BrandLogo) ; without a variant, the text wordmark. Shown here where they will live.
import { useBrandLogos, setBrandLogos } from '@/composables/useBrandLogos'
import { useAppToast } from '@/composables/useAppToast'
import { $platformApi } from '@/utils/platformApi'
import { buildPalette, contrast, isDarkColor, toHex } from '@/core/theme/palette'
import { useAppName } from '@/composables/useAppName'

const props = defineProps({
  brand: { type: String, required: true },
  palettes: { type: Object, required: true },
  status: { type: String, default: 'legacy' },
})

const { t } = useI18n()
const { toast } = useAppToast()
const logos = useBrandLogos()
const appName = computed(() => useAppName().value.toLowerCase())
const busy = ref(null)
const inputs = { light: ref(null), dark: ref(null) }

const light = computed(() => buildPalette('light', props.brand, props.palettes?.light, { status: props.status }))
const dark = computed(() => buildPalette('dark', props.brand, props.palettes?.dark, { status: props.status }))

// where the logo lives : each context's background decides the variant
const contexts = computed(() => [
  { key: 'header', bg: light.value.surface, text: light.value['on-surface'], primary: light.value.primary },
  { key: 'panel', bg: light.value.contrast, text: light.value['on-contrast'], primary: light.value.primary },
  { key: 'darkHeader', bg: dark.value.surface, text: dark.value['on-surface'], primary: dark.value.primary },
  { key: 'darkPanel', bg: dark.value.contrast, text: dark.value['on-contrast'], primary: dark.value.primary },
].map(c => ({ ...c, variant: isDarkColor(c.bg) ? 'dark' : 'light' }))) // the same rule as BrandLogo

// the image's main colour (opaque pixels), to estimate its contrast with each background
const inks = ref({ light: null, dark: null })

const measure = (variant, url) => {
  if (!url) {
    inks.value = { ...inks.value, [variant]: null }

    return
  }
  const img = new Image()

  img.onload = () => {
    const c = document.createElement('canvas')
    const w = c.width = Math.min(img.naturalWidth, 240)
    const h = c.height = Math.max(1, Math.round(img.naturalHeight * w / img.naturalWidth))
    const ctx = c.getContext('2d')

    ctx.drawImage(img, 0, 0, w, h)

    const d = ctx.getImageData(0, 0, w, h).data
    let r = 0, g = 0, b = 0, n = 0
    for (let i = 0; i < d.length; i += 4) {
      if (d[i + 3] > 200) { r += d[i]; g += d[i + 1]; b += d[i + 2]; n++ }
    }
    inks.value = { ...inks.value, [variant]: n ? toHex([r / n, g / n, b / n]) : null }
  }
  img.src = url
}

watch(() => logos.value.light, url => measure('light', url), { immediate: true })
watch(() => logos.value.dark, url => measure('dark', url), { immediate: true })

const ratioFor = ctx => {
  const ink = logos.value[ctx.variant] ? inks.value[ctx.variant] : null

  return ink ? contrast(ink, ctx.bg) : null
}

const upload = async (variant, file) => {
  if (!file)
    return
  busy.value = variant
  try {
    const body = new FormData()

    body.append('logo', file)

    const data = await $platformApi(`/theme/logos/${variant}`, { method: 'POST', body })

    setBrandLogos(data.logos)
    toast(t('platformSettings.theme.logos.saved'), 'success')
  }
  catch (error) {
    toast(error?.data?.errors?.logo?.[0] || error?.data?.message || t('platformSettings.theme.failedToSave'), 'error')
  }
  finally {
    busy.value = null
    if (inputs[variant].value)
      inputs[variant].value.value = ''
  }
}

const remove = async variant => {
  busy.value = variant
  try {
    const data = await $platformApi(`/theme/logos/${variant}`, { method: 'DELETE' })

    setBrandLogos(data.logos)
  }
  catch (error) {
    toast(error?.data?.message || t('platformSettings.theme.failedToSave'), 'error')
  }
  finally {
    busy.value = null
  }
}
</script>

<template>
  <section
    class="lzr-logos"
    data-test="theme-logos"
  >
    <h6 class="text-h6 mb-1">
      {{ t('platformSettings.theme.logos.title') }}
    </h6>
    <p class="text-body-2 text-medium-emphasis mb-5">
      {{ t('platformSettings.theme.logos.lead') }}
    </p>

    <div class="lzr-logos__slots">
      <div
        v-for="variant in ['light', 'dark']"
        :key="variant"
        class="lzr-logos__slot"
        :data-test="`theme-logo-${variant}`"
      >
        <div
          class="lzr-logos__stage"
          :style="{ background: variant === 'light' ? light.surface : dark.surface, color: variant === 'light' ? light['on-surface'] : dark['on-surface'] }"
        >
          <img
            v-if="logos[variant]"
            :src="logos[variant]"
            :alt="t(`platformSettings.theme.logos.${variant}`)"
          >
          <span
            v-else
            class="lzr-logos__wordmark"
          >{{ appName }}<span :style="{ color: variant === 'light' ? light.primary : dark.primary }">.</span></span>
        </div>
        <div class="d-flex align-center justify-space-between flex-wrap gap-2 mt-2">
          <div>
            <div class="text-body-1 font-weight-medium">
              {{ t(`platformSettings.theme.logos.${variant}`) }}
            </div>
            <div class="text-body-2 text-medium-emphasis">
              {{ logos[variant] ? t('platformSettings.theme.logos.custom') : t('platformSettings.theme.logos.default') }}
            </div>
          </div>
          <div class="d-flex gap-1">
            <VBtn
              variant="outlined"
              size="small"
              :loading="busy === variant"
              :data-test="`theme-logo-${variant}-upload`"
              @click="inputs[variant].value?.click()"
            >
              {{ logos[variant] ? t('platformSettings.theme.logos.replace') : t('platformSettings.theme.logos.upload') }}
            </VBtn>
            <VBtn
              v-if="logos[variant]"
              variant="text"
              size="small"
              :disabled="busy === variant"
              @click="remove(variant)"
            >
              {{ t('platformSettings.theme.logos.backToDefault') }}
            </VBtn>
          </div>
          <input
            :ref="el => { inputs[variant].value = el }"
            type="file"
            accept="image/png,image/webp"
            class="d-none"
            :aria-label="t(`platformSettings.theme.logos.${variant}`)"
            :data-test="`theme-logo-${variant}-file`"
            @change="upload(variant, $event.target.files?.[0])"
          >
        </div>
      </div>
    </div>
    <p class="text-body-2 text-medium-emphasis mt-3 mb-5">
      {{ t('platformSettings.theme.logos.format') }}
    </p>

    <!-- where it lives : the variant each background takes, and its contrast -->
    <div class="text-body-2 font-weight-medium mb-2">
      {{ t('platformSettings.theme.logos.inContext') }}
    </div>
    <div
      class="lzr-logos__contexts"
      data-test="theme-logos-contexts"
    >
      <div
        v-for="ctx in contexts"
        :key="ctx.key"
        class="lzr-logos__context"
      >
        <div
          class="lzr-logos__context-stage"
          :style="{ background: ctx.bg, color: ctx.text }"
        >
          <img
            v-if="logos[ctx.variant]"
            :src="logos[ctx.variant]"
            alt=""
          >
          <span
            v-else
            class="lzr-logos__wordmark lzr-logos__wordmark--small"
          >{{ appName }}<span :style="{ color: ctx.primary }">.</span></span>
        </div>
        <div class="lzr-logos__caption d-flex align-center gap-1 mt-1">
          <span class="flex-grow-1">{{ t(`platformSettings.theme.logos.contexts.${ctx.key}`) }}</span>
          <template v-if="ratioFor(ctx) !== null">
            <span class="text-medium-emphasis">{{ ratioFor(ctx).toFixed(1).replace('.', ',') }} : 1</span>
            <VIcon
              :icon="ratioFor(ctx) >= 3 ? 'tabler-check' : 'tabler-alert-triangle'"
              :color="ratioFor(ctx) >= 3 ? 'success' : 'warning'"
              size="14"
              :aria-label="ratioFor(ctx) >= 3 ? t('platformSettings.theme.palettes.pass') : t('platformSettings.theme.palettes.fail', { min: 3 })"
            />
          </template>
        </div>
      </div>
    </div>
  </section>
</template>

<style lang="scss" scoped>
.lzr-logos__slots {
  display: grid;
  gap: 16px;
  grid-template-columns: repeat(2, minmax(0, 1fr));

  @media (max-width: 599px) { grid-template-columns: 1fr; }
}

.lzr-logos__stage,
.lzr-logos__context-stage {
  display: grid;
  border-radius: 10px;
  outline: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  place-items: center;

  img { max-block-size: 100%; max-inline-size: 80%; object-fit: contain; }
}

.lzr-logos__stage {
  block-size: 96px;
  padding: 20px;

  img { block-size: 42px; }
}

.lzr-logos__contexts {
  display: grid;
  gap: 12px;
  grid-template-columns: repeat(4, minmax(0, 1fr));

  @media (max-width: 959px) { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}

.lzr-logos__context-stage {
  block-size: 56px;
  padding: 12px;

  img { block-size: 24px; }
}

.lzr-logos__caption {
  color: rgba(var(--v-theme-on-surface), 0.78);
  font-size: 0.8125rem;
}

.lzr-logos__wordmark {
  font-size: 34px;
  font-weight: 700;
  line-height: 1;

  &--small { font-size: 20px; }
}
</style>
