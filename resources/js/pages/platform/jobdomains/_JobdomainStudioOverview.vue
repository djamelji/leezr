<script setup>
import AppStatStrip from '@/components/app/AppStatStrip.vue'

// MF-4 — the trade studio's overview : how far the trade is from ready, computed from the backend (never ticked by
// hand), each missing step opening the section where it is done ; what a company created now receives ; the trade's
// commercial availability and the state of the official sources — the three banners of the former header, as states.
const props = defineProps({
  profile: { type: Object, required: true },
  readiness: { type: Object, default: null },
  steps: { type: Array, required: true },
  progress: { type: Object, default: null }, // server : state (incomplete / ready / complete), required {done,total}, commercial
  preview: { type: Object, default: null },
  canManage: { type: Boolean, default: false },
})

const emit = defineEmits(['go', 'preview', 'exceptions', 'toggle'])

const { t, locale } = useI18n()

const isReady = s => s.state === 'done' || s.state === 'optional'
const done = computed(() => props.steps.filter(isReady).length)
const required = computed(() => props.steps.length)
const prerequisites = computed(() => props.steps.filter(s => s.required))
const recommendations = computed(() => props.steps.filter(s => !s.required))
const reqDone = computed(() => prerequisites.value.filter(isReady).length)
const groups = computed(() => [
  { key: 'required', title: t('jdStudio.steps.required'), hint: t('jdStudio.steps.requiredHint'), items: prerequisites.value },
  { key: 'recommended', title: t('jdStudio.steps.recommended'), hint: t('jdStudio.steps.recommendedHint'), items: recommendations.value },
].filter(g => g.items.length))
const STATUS = { incomplete: { tone: 'warning', icon: 'tabler-tool' }, ready: { tone: 'success', icon: 'tabler-circle-check' }, complete: { tone: 'success', icon: 'tabler-rosette-discount-check' } }
const exceptions = computed(() => props.readiness?.exceptions || [])
const blocking = computed(() => exceptions.value.filter(e => e.severity === 'error').length)

const STATE = {
  done: { icon: 'tabler-circle-check-filled', color: 'success' },
  optional: { icon: 'tabler-circle-dashed-check', color: 'success' },
  partial: { icon: 'tabler-circle-half-2', color: 'warning' },
  draft: { icon: 'tabler-pencil', color: 'warning' },
  todo: { icon: 'tabler-circle-dashed', color: 'secondary' },
}

const facts = computed(() => [
  { key: 'progress', label: t('jdStudio.facts.prerequisites'), value: `${reqDone.value} / ${prerequisites.value.length}`, icon: 'tabler-route', tone: reqDone.value === prerequisites.value.length ? 'success' : 'warning',
    testid: 'jd-fact-progress' },
  { key: 'recommended', label: t('jdStudio.facts.recommendedLabel'), value: `${recommendations.value.filter(isReady).length} / ${recommendations.value.length}`, icon: 'tabler-bulb' },
  { key: 'companies', label: t('jdStudio.facts.companies'), value: props.readiness?.companies?.total ?? props.profile.compatibility?.companies ?? '—', icon: 'tabler-building' },
  { key: 'modules', label: t('jdStudio.facts.modules'), value: props.readiness?.modules?.start?.length ?? '—', icon: 'tabler-puzzle', sub: props.readiness ? t('jdStudio.facts.compatible', { n: props.readiness.modules.compatible }) : undefined },
  { key: 'exceptions', label: t('jdStudio.facts.exceptions'), value: exceptions.value.length, icon: 'tabler-alert-triangle', tone: blocking.value ? 'error' : (exceptions.value.length ? 'warning' : 'success') },
])

// what a company of this trade receives at creation (server preview, nothing written)
const receives = computed(() => {
  const p = props.preview
  if (!p) return []

  return [
    { key: 'modules', icon: 'tabler-puzzle', n: p.modules?.length || 0, go: 'modules' },
    { key: 'functions', icon: 'tabler-users-group', n: (p.job_functions || p.functions || []).length, go: 'functions' },
    { key: 'documents', icon: 'tabler-file-text', n: p.documents?.length || 0, go: 'file' },
    { key: 'fields', icon: 'tabler-forms', n: p.fields?.length || 0, go: 'file' },
    { key: 'contracts', icon: 'tabler-file-certificate', n: p.contracts?.length || 0, go: 'contracts' },
    { key: 'leave', icon: 'tabler-beach', n: p.leave_types?.length || 0, go: 'rules' },
  ]
})

const when = iso => (iso ? new Date(iso).toLocaleDateString(locale.value, { day: 'numeric', month: 'short', year: 'numeric' }) : '—')
const automation = computed(() => props.readiness?.automation || null)
</script>

<template>
  <div data-test="jd-overview">
    <AppStatStrip
      :items="facts"
      class="mb-6"
      data-test="jd-facts"
    />

    <VRow>
      <VCol
        cols="12"
        lg="8"
      >
        <VCard data-test="jd-steps">
          <VCardItem>
            <VCardTitle>{{ t('jdStudio.steps.title') }}</VCardTitle>
            <VCardSubtitle class="text-wrap">
              {{ t('jdStudio.steps.subtitle') }}
            </VCardSubtitle>
            <template #append>
              <VProgressCircular
                :model-value="required ? (100 * done) / required : 0"
                :color="done === required ? 'success' : 'primary'"
                size="44"
                width="5"
                :aria-label="t('jdStudio.steps.progress', { done, total: required })"
              >
                <span class="text-caption font-weight-medium">{{ done }}/{{ required }}</span>
              </VProgressCircular>
            </template>
          </VCardItem>
          <VDivider />
          <!-- the trade's status : configured is not sold (signup stays a Platform decision) -->
          <div
            v-if="progress"
            class="d-flex align-start gap-3 px-6 py-4"
            :data-test="`jd-status-${progress.state}`"
          >
            <VIcon
              :icon="STATUS[progress.state].icon"
              :color="STATUS[progress.state].tone"
              size="22"
            />
            <div class="text-body-2">
              <div class="font-weight-medium">
                {{ t(`jdStudio.status.${progress.state}`) }}
              </div>
              <div class="text-medium-emphasis">
                {{ t(progress.commercial.signup_available ? 'jdStudio.status.offered' : 'jdStudio.status.notOffered') }}
              </div>
            </div>
          </div>
          <template
            v-for="g in groups"
            :key="g.key"
          >
            <VDivider />
            <div class="px-6 pt-4 pb-1">
              <div class="text-overline">
                {{ g.title }}
              </div>
              <div class="text-caption text-medium-emphasis">
                {{ g.hint }}
              </div>
            </div>
            <VList
              class="py-0"
              lines="two"
              :data-test="`jd-steps-${g.key}`"
            >
              <VListItem
                v-for="s in g.items"
                :key="s.key"
                class="py-3"
                :data-test="`jd-step-${s.key}`"
                :data-state="s.state"
              >
                <template #prepend>
                  <VIcon
                    :icon="STATE[s.state]?.icon || STATE.todo.icon"
                    :color="STATE[s.state]?.color || 'secondary'"
                    size="24"
                    class="me-1"
                  />
                </template>
                <VListItemTitle class="font-weight-medium">
                  {{ t(`jdStudio.section.${s.key}`) }}
                </VListItemTitle>
                <VListItemSubtitle class="text-wrap">
                  {{ s.detail }}
                </VListItemSubtitle>
                <template #append>
                  <VBtn
                    size="small"
                    :variant="isReady(s) ? 'text' : 'tonal'"
                    :color="isReady(s) ? undefined : 'primary'"
                    :data-test="`jd-step-go-${s.key}`"
                    @click="emit('go', s.key)"
                  >
                    {{ isReady(s) ? t('jdStudio.steps.open') : t('jdStudio.steps.complete') }}
                  </VBtn>
                </template>
              </VListItem>
            </VList>
          </template>
        </VCard>
      </VCol>

      <VCol
        cols="12"
        lg="4"
        class="d-flex flex-column gap-6"
      >
        <!-- what a company created now receives -->
        <VCard data-test="jd-receives">
          <VCardItem>
            <VCardTitle class="text-wrap">
              {{ t('jdStudio.receives.title') }}
            </VCardTitle>
            <VCardSubtitle class="text-wrap">
              {{ t('jdStudio.receives.subtitle') }}
            </VCardSubtitle>
          </VCardItem>
          <VCardText>
            <div
              v-if="!preview"
              class="text-body-2 text-medium-emphasis"
            >
              {{ t('jdStudio.receives.unavailable') }}
            </div>
            <div
              v-else
              class="jd-receives"
            >
              <button
                v-for="r in receives"
                :key="r.key"
                type="button"
                class="jd-receives__item"
                :data-test="`jd-receives-${r.key}`"
                @click="emit('go', r.go)"
              >
                <VIcon
                  :icon="r.icon"
                  size="18"
                  class="text-medium-emphasis"
                />
                <span class="text-body-1 font-weight-medium">{{ r.n }}</span>
                <span class="text-body-2 text-medium-emphasis text-truncate">{{ t(`jdStudio.receives.${r.key}`, r.n) }}</span>
              </button>
            </div>
          </VCardText>
          <VCardActions class="px-6 pb-5 pt-0">
            <VBtn
              block
              variant="tonal"
              prepend-icon="tabler-eye"
              data-test="jd-overview-preview"
              @click="emit('preview')"
            >
              {{ t('jdStudio.receives.open') }}
            </VBtn>
          </VCardActions>
        </VCard>

        <!-- commercial availability : a Platform decision, read here, changed in « Identité et offre » -->
        <VCard data-test="jd-availability">
          <VCardItem>
            <VCardTitle>{{ t('jdStudio.availability.title') }}</VCardTitle>
          </VCardItem>
          <VCardText class="d-flex flex-column gap-3">
            <div class="d-flex align-center gap-2">
              <VIcon
                :icon="profile.identity.is_active ? 'tabler-circle-check-filled' : 'tabler-circle-x'"
                :color="profile.identity.is_active ? 'success' : 'secondary'"
                size="20"
              />
              <span class="text-body-2 flex-grow-1">{{ t(profile.identity.is_active ? 'jdStudio.availability.active' : 'jdStudio.availability.inactive') }}</span>
            </div>
            <div class="d-flex align-center gap-2">
              <VIcon
                :icon="profile.identity.signup_available ? 'tabler-circle-check-filled' : 'tabler-circle-x'"
                :color="profile.identity.signup_available ? 'success' : 'secondary'"
                size="20"
              />
              <span class="text-body-2 flex-grow-1">{{ t(profile.identity.signup_available ? 'jdStudio.availability.signup' : 'jdStudio.availability.noSignup') }}</span>
            </div>
            <p class="text-caption text-medium-emphasis mb-0">
              {{ t('jdStudio.availability.hint') }}
            </p>
          </VCardText>
          <VCardActions class="px-6 pb-5 pt-0">
            <VBtn
              variant="text"
              size="small"
              data-test="jd-availability-edit"
              @click="emit('go', 'identity')"
            >
              {{ t('jdStudio.availability.edit') }}
            </VBtn>
          </VCardActions>
        </VCard>

        <!-- official sources and what needs a person : the former header banners, as states -->
        <VCard data-test="jd-sources">
          <VCardItem>
            <VCardTitle>{{ t('jdStudio.sources.title') }}</VCardTitle>
          </VCardItem>
          <VCardText class="d-flex flex-column gap-2">
            <div
              v-if="automation"
              class="d-flex align-start gap-2"
              :data-test="`jd-automation-${automation.state}`"
            >
              <VIcon
                :icon="automation.automatic ? 'tabler-refresh' : 'tabler-refresh-alert'"
                :color="automation.automatic ? 'success' : (automation.state === 'failing' ? 'error' : 'warning')"
                size="20"
              />
              <div class="text-body-2">
                {{ t(`jobdomainAuto.automation.${automation.state}`, { date: automation.last_success_at ? automation.last_success_at.slice(0, 10) : '—', h: automation.max_age_hours }) }}
                <div
                  v-if="automation.freshness"
                  class="text-caption text-medium-emphasis"
                  data-test="jd-source-freshness"
                >
                  {{ t('jdStudio.sources.edition', { e: automation.freshness.installed || automation.edition || '—', d: when(automation.freshness.checked_at) }) }}
                </div>
              </div>
            </div>
            <div class="d-flex align-center gap-2">
              <VIcon
                icon="tabler-alert-triangle"
                :color="blocking ? 'error' : (exceptions.length ? 'warning' : 'success')"
                size="20"
              />
              <span class="text-body-2 flex-grow-1">{{ exceptions.length ? t('jdStudio.sources.exceptions', exceptions.length) : t('jdStudio.sources.noException') }}</span>
            </div>
          </VCardText>
          <VCardActions
            v-if="exceptions.length"
            class="px-6 pb-5 pt-0"
          >
            <VBtn
              variant="tonal"
              size="small"
              :color="blocking ? 'error' : 'warning'"
              data-test="jd-open-exceptions"
              @click="emit('exceptions')"
            >
              {{ t('jdStudio.sources.review') }}
            </VBtn>
          </VCardActions>
        </VCard>
      </VCol>
    </VRow>
  </div>
</template>

<style scoped>
.jd-receives {
  display: grid;
  gap: 8px;
  grid-template-columns: minmax(0, 1fr);
}

.jd-receives__item {
  display: flex;
  align-items: center;
  gap: 8px;
  min-inline-size: 0;
  padding: 8px 10px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 8px;
  background: transparent;
  color: inherit;
  text-align: start;
  cursor: pointer;
}

.jd-receives__item:hover {
  background: rgba(var(--v-theme-on-surface), 0.04);
}

.jd-receives__item:focus-visible {
  outline: 2px solid rgb(var(--v-theme-primary));
  outline-offset: 2px;
}
</style>
