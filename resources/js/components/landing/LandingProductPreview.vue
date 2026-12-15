<script setup>
/*
 * MF-3B — an ILLUSTRATIVE preview of the Leezr workspace, drawn with the product's own components (never a screenshot
 * of a real account : no personal data, no figure presented as a fact). The caption says it is illustrative.
 * `view` picks the panel shown in the frame (hero : the home ; capabilities : one area each).
 */
const props = defineProps({
  view: { type: String, default: 'home' },
})

const { t, tm, rt } = useI18n()

const nav = computed(() => [
  { key: 'home', icon: 'tabler-smart-home' },
  { key: 'team', icon: 'tabler-users' },
  { key: 'planning', icon: 'tabler-calendar-time' },
  { key: 'leave', icon: 'tabler-beach' },
  { key: 'payroll', icon: 'tabler-receipt' },
  { key: 'documents', icon: 'tabler-file-text' },
  { key: 'operations', icon: 'tabler-truck-delivery' },
])

const list = key => (tm(`landing.preview.${key}`) || []).map(x => rt(x))

const days = computed(() => list('days'))

const week = [
  [1, 1, 1, 0, 1, 0, 0],
  [0, 1, 1, 1, 1, 0, 0],
  [1, 1, 0, 1, 1, 1, 0],
  [1, 0, 1, 1, 0, 1, 0],
]
</script>

<template>
  <figure
    class="product-preview"
    :aria-label="t('landing.preview.aria')"
  >
    <VCard
      class="product-frame"
      elevation="12"
    >
      <div class="frame-bar d-flex align-center gap-1 px-3">
        <span class="dot" />
        <span class="dot" />
        <span class="dot" />
        <span class="text-caption text-disabled ms-3">app.leezr.com</span>
      </div>
      <div class="d-flex">
        <nav
          class="frame-nav d-none d-sm-flex flex-column pa-3 gap-1"
          aria-hidden="true"
        >
          <div class="text-h6 font-weight-bold mb-2 px-2">
            leezr<span class="text-primary">.</span>
          </div>
          <div
            v-for="n in nav"
            :key="n.key"
            class="nav-item d-flex align-center gap-2 px-2 py-1 rounded"
            :class="{ 'nav-active text-white': n.key === view }"
          >
            <VIcon
              :icon="n.icon"
              size="16"
            />
            <span :class="['text-caption', { 'text-white': n.key === view }]">{{ t(`landing.preview.nav.${n.key}`) }}</span>
          </div>
        </nav>

        <div class="frame-body flex-grow-1 pa-4">
          <!-- Home : what is waiting, the day of the team -->
          <template v-if="view === 'home'">
            <div class="hello rounded-lg pa-4 mb-3 text-white">
              <div class="text-caption mb-1 text-white">
                {{ t('landing.preview.home.date') }}
              </div>
              <div class="text-h5 font-weight-bold mb-1 text-white">
                {{ t('landing.preview.home.hello') }}
              </div>
              <div class="text-body-2 text-white">
                {{ t('landing.preview.home.summary') }}
              </div>
            </div>
            <VRow dense>
              <VCol cols="7">
                <VCard
                  variant="outlined"
                  class="pa-3 h-100"
                >
                  <div class="text-caption font-weight-medium mb-2">
                    {{ t('landing.preview.home.todo') }}
                  </div>
                  <div
                    v-for="(item, i) in list('home.todoItems')"
                    :key="i"
                    class="d-flex align-center justify-space-between text-caption py-1"
                  >
                    <span class="d-flex align-center gap-2">
                      <VAvatar
                        size="20"
                        rounded
                        :color="['warning', 'info', 'primary', 'success'][i % 4]"
                        variant="tonal"
                      >
                        <VIcon
                          :icon="['tabler-clock-edit', 'tabler-beach', 'tabler-signature', 'tabler-truck'][i % 4]"
                          size="12"
                        />
                      </VAvatar>
                      {{ item }}
                    </span>
                    <VIcon
                      icon="tabler-chevron-right"
                      size="14"
                    />
                  </div>
                </VCard>
              </VCol>
              <VCol cols="5">
                <VCard
                  variant="outlined"
                  class="pa-3 h-100"
                >
                  <div class="text-caption font-weight-medium mb-2">
                    {{ t('landing.preview.home.today') }}
                  </div>
                  <div
                    v-for="(item, i) in list('home.todayItems')"
                    :key="i"
                    class="d-flex align-center gap-2 text-caption py-1"
                  >
                    <VBadge
                      dot
                      inline
                      :color="['success', 'warning', 'secondary'][i % 3]"
                    />
                    {{ item }}
                  </div>
                </VCard>
              </VCol>
            </VRow>
          </template>

          <!-- Planning : a week -->
          <template v-else-if="view === 'planning'">
            <div class="text-body-1 font-weight-medium mb-3">
              {{ t('landing.preview.planning.title') }}
            </div>
            <div class="planning-grid">
              <span />
              <span
                v-for="d in days"
                :key="d"
                class="text-caption text-center text-medium-emphasis"
              >{{ d }}</span>
              <template
                v-for="(row, r) in week"
                :key="r"
              >
                <span class="text-caption text-truncate">{{ list('planning.people')[r] }}</span>
                <span
                  v-for="(on, c) in row"
                  :key="c"
                  class="slot rounded"
                  :class="on ? `slot-on slot-${r % 3}` : ''"
                />
              </template>
            </div>
          </template>

          <!-- Generic area : a short list with statuses -->
          <template v-else>
            <div class="text-body-1 font-weight-medium mb-3">
              {{ t(`landing.preview.${props.view}.title`) }}
            </div>
            <VCard variant="outlined">
              <template
                v-for="(item, i) in list(`${props.view}.items`)"
                :key="i"
              >
                <VDivider v-if="i" />
                <div class="d-flex align-center justify-space-between pa-3 text-caption">
                  <span>{{ item }}</span>
                  <VChip
                    size="x-small"
                    label
                    :color="['success', 'warning', 'info'][i % 3]"
                  >
                    {{ list(`${props.view}.statuses`)[i % 3] }}
                  </VChip>
                </div>
              </template>
            </VCard>
          </template>
        </div>
      </div>
    </VCard>
    <figcaption class="text-caption text-disabled text-center mt-2">
      {{ t('landing.preview.caption') }}
    </figcaption>
  </figure>
</template>

<style lang="scss" scoped>
.product-preview {
  margin: 0;
}

.product-frame {
  overflow: hidden;
  border-radius: 14px;
}

.frame-bar {
  block-size: 28px;
  background: rgba(var(--v-theme-on-surface), 0.04);
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));

  .dot {
    border-radius: 50%;
    background: rgba(var(--v-theme-on-surface), 0.15);
    block-size: 8px;
    inline-size: 8px;
  }
}

.frame-nav {
  border-inline-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  inline-size: 150px;
}

.nav-item {
  color: rgba(var(--v-theme-on-surface), 0.7);
}

.nav-active {
  background: rgb(var(--v-theme-primary));
  color: rgb(var(--v-theme-on-primary));
}

.frame-body {
  min-block-size: 300px;
}

.hello {
  background: linear-gradient(135deg, rgb(var(--v-theme-primary)), rgba(var(--v-theme-primary), 0.75));
  color: rgb(var(--v-theme-on-primary));
}

.planning-grid {
  display: grid;
  align-items: center;
  gap: 6px;
  grid-template-columns: 70px repeat(7, 1fr);
}

.slot {
  background: rgba(var(--v-theme-on-surface), 0.05);
  block-size: 26px;
}

.slot-on.slot-0 { background: rgba(var(--v-theme-primary), 0.75); }
.slot-on.slot-1 { background: rgba(var(--v-theme-info), 0.75); }
.slot-on.slot-2 { background: rgba(var(--v-theme-success), 0.75); }
</style>
