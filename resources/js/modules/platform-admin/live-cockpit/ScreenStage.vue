<script setup>
/**
 * Owner on DEV (« l'aperçu est dégueulasse, tu connais la résolution de l'appareil ») — a screen shown at ITS real size
 * (CSS pixels, as the device reports them), scaled down to fit its column. The Command Center measures its own box,
 * so the preview IS the device's layout, not a shrunken page. Same stage as the profile editor's formats.
 */
const props = defineProps({
  width: { type: Number, required: true },
  height: { type: Number, required: true },
  maxHeight: { type: String, default: '34rem' }, // the stage never gets taller than this on a wide column
})

const stage = ref(null)
const scale = ref(0.35)
let observer = null

const measure = () => {
  if (stage.value)
    scale.value = stage.value.getBoundingClientRect().width / props.width
}

onMounted(() => {
  measure()
  if (typeof ResizeObserver === 'function' && stage.value) {
    observer = new ResizeObserver(measure)
    observer.observe(stage.value)
  }
})
watch(() => props.width, measure)
onBeforeUnmount(() => observer?.disconnect())
</script>

<template>
  <div
    ref="stage"
    class="screen-stage"
    :style="{ '--stage-scale': scale, '--stage-w': `${width}px`, '--stage-h': `${height}px`, aspectRatio: `${width} / ${height}`, maxInlineSize: `calc(${maxHeight} * ${width} / ${height})` }"
  >
    <div class="screen-stage__screen">
      <slot />
    </div>
  </div>
</template>

<style scoped>
.screen-stage {
  position: relative;
  overflow: hidden;
  border-radius: 0.5rem;
  background: #080b13;
  inline-size: 100%;
  margin-inline: auto;
}

.screen-stage__screen {
  position: absolute;
  top: 0;
  left: 0;
  block-size: var(--stage-h);
  inline-size: var(--stage-w);
  transform: scale(var(--stage-scale));
  transform-origin: 0 0;
}

.screen-stage__screen :deep(.command-center) {
  overflow: hidden;
  block-size: var(--stage-h);
  min-block-size: 0;
}
</style>
