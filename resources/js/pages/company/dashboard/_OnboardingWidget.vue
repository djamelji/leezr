<script setup>
/**
 * ADR-383: Onboarding widget — owner-only, dismissible, 6 steps.
 * Rendered OUTSIDE the dashboard grid — height adapts to content.
 * Recoverable: when dismissed, shows a slim banner to reopen (unless all completed).
 */
import congoImg from '@images/illustrations/congo-illustration.png'
import { useAuthStore } from '@/core/stores/auth'
import { $api } from '@/utils/api'

// ADR-962.7 (H2) — the setup decisions (absence policies, access to confirm, required documents) join THIS list : one
// start-up, one count. Each kind is one step ; it disappears from « À traiter » while this card is shown.
const props = defineProps({ extraSteps: { type: Array, default: () => [] } }) ;const emit = defineEmits(['state']) // ADR-857 : the workspace reads THIS checklist (never a second one)
const { t } = useI18n()
const auth = useAuthStore()

const steps = ref(null)

// ADR-962.7 — the next step to do is the hero's first action (the start-up and the hero never disagree)
const nextStep = () => {
  const s = allSteps.value.find(x => !x.completed && metaOf(x).to)
  
  return s ? { key: s.key, label: s.title || t(metaOf(s).label), icon: metaOf(s).icon, to: metaOf(s).to } : null
}

const emitState = () => emit('state', { done: completedCount.value, total: steps.value ? allSteps.value.length : 0, dismissed: dismissed.value, shown: showFull.value, next: nextStep() })

const allSteps = computed(() => [...(steps.value || []), ...props.extraSteps.map(x => ({ ...x, completed: false }))])
const loading = ref(true)
const dismissed = ref(false)

const completedCount = computed(() => allSteps.value.filter(s => s.completed).length)
const totalCount = computed(() => allSteps.value.length || 1)
const progress = computed(() => Math.round((completedCount.value / totalCount.value) * 100))
const allCompleted = computed(() => steps.value && completedCount.value === totalCount.value)

const stepMeta = {
  account_created: { icon: 'tabler-user-check', label: 'onboarding.steps.accountCreated.label', to: null },
  company_profile: { icon: 'tabler-building', label: 'onboarding.steps.companyProfile.label', to: '/company/profile/overview' },
  payment_method: { icon: 'tabler-wallet', label: 'onboarding.steps.paymentMethod.label', to: { name: 'company-billing-tab', params: { tab: 'payment-methods' } } },
  invite_member: { icon: 'tabler-users-plus', label: 'onboarding.steps.inviteMember.label', to: '/company/people?action=invite' },
  activate_module: { icon: 'tabler-puzzle', label: 'onboarding.steps.activateModule.label', to: '/company/modules' },
  first_document: { icon: 'tabler-file-upload', label: 'onboarding.steps.firstDocument.label', to: { name: 'company-documents-tab', params: { tab: 'overview' } } },

  // ADR-918 (O6) — what the collective agreement still needs, only when it applies
  confirm_convention: { icon: 'tabler-scale', label: 'onboarding.steps.confirmConvention.label', to: '/company/workforce/settings/convention' },
  convention_scope: { icon: 'tabler-category', label: 'onboarding.steps.conventionScope.label', to: '/company/workforce/settings/convention' },
  establishment_conventions: { icon: 'tabler-building-factory-2', label: 'onboarding.steps.establishmentConventions.label', to: '/company/workforce/organization/establishments' },

  // ADR-962.7 (H2) — first real use declared by each active module ; the server sends where it is done
  first_person: { icon: 'tabler-user-plus', label: 'onboarding.steps.firstPerson.label' },
  first_shipment: { icon: 'tabler-truck-delivery', label: 'onboarding.steps.firstShipment.label' },
}

// a step the server knows better (a module's first use) brings its own destination ; an unknown key still reads well
const camel = k => k.replace(/_([a-z])/g, (_, c) => c.toUpperCase())

const metaOf = step => ({
  icon: 'tabler-rocket',
  label: `onboarding.steps.${camel(step.key)}.label`,
  ...(stepMeta[step.key] || {}),
  ...(step.icon ? { icon: step.icon } : {}),
  ...(step.to ? { to: step.to } : {}),
})

// Show full widget when not dismissed and not all completed
const showFull = computed(() => auth.isOwner && !loading.value && !dismissed.value && !allCompleted.value)

watch(() => [completedCount.value, allSteps.value.length, dismissed.value, showFull.value], () => { if (steps.value) emitState() })

// Show reopen banner when dismissed but not all completed
const showReopenBanner = computed(() => auth.isOwner && !loading.value && dismissed.value && !allCompleted.value)

onMounted(async () => {
  if (!auth.isOwner) {
    loading.value = false

    return
  }

  try {
    const data = await $api('/dashboard/onboarding')

    if (data?.dismissed) {
      dismissed.value = true

      // Store steps even when dismissed (API now returns them)
      steps.value = data?.steps || []
    }
    else {
      steps.value = data?.steps || []
    }
  }
  catch {
    steps.value = []
  }
  finally {
    loading.value = false
    emitState()
  }
})

const dismissing = ref(false)

const dismiss = async () => {
  dismissing.value = true
  try {
    await $api('/dashboard/onboarding/dismiss', { method: 'POST' })
    dismissed.value = true
  }
  finally {
    dismissing.value = false
  }
}

const reopening = ref(false)

const reopen = async () => {
  reopening.value = true
  try {
    const data = await $api('/dashboard/onboarding/reopen', { method: 'POST' })

    steps.value = data?.steps || []
    dismissed.value = false
  }
  finally {
    reopening.value = false
  }
}
</script>

<template>
  <!-- Reopen banner — shown when dismissed but not all steps completed -->
  <VAlert
    v-if="showReopenBanner"
    type="info"
    variant="tonal"
    density="compact"
    class="mb-6"
    closable
  >
    <template #text>
      <div class="d-flex align-center justify-space-between flex-wrap gap-2">
        <span class="text-body-2">
          {{ t('onboarding.resumeHint') }}
        </span>
        <VBtn
          size="small"
          variant="tonal"
          color="info"
          prepend-icon="tabler-refresh"
          :loading="reopening"
          @click="reopen"
        >
          {{ t('onboarding.resumeSetup') }}
        </VBtn>
      </div>
    </template>
  </VAlert>

  <!-- Full onboarding widget -->
  <VCard
    v-if="showFull"
    class="mb-6 position-relative"
  >
    <!-- Dismiss button — top right of card -->
    <VBtn
      icon
      variant="text"
      size="x-small"
      :loading="dismissing"
      class="dismiss-btn"
      :aria-label="t('onboardingWidget.dismissAria')"
      @click="dismiss"
    >
      <VIcon
        icon="tabler-x"
        size="18"
      />
      <VTooltip activator="parent">
        {{ t('onboarding.dismiss') }}
      </VTooltip>
    </VBtn>

    <VRow no-gutters>
      <VCol
        cols="12"
        sm="8"
      >
        <VCardText>
          <h5 class="text-h5 mb-1">
            {{ t('onboarding.welcome', { name: auth.user?.first_name || auth.user?.display_name }) }}
          </h5>

          <p class="text-body-2 text-medium-emphasis mb-3">
            {{ t('onboarding.setupPrompt') }}
          </p>

          <div class="d-flex align-center gap-2 mb-3">
            <VProgressLinear
              :model-value="progress"
              color="primary"
              rounded
              height="6"
            />
            <VChip
              color="primary"
              size="x-small"
              variant="tonal"
            >
              {{ completedCount }}/{{ totalCount }}
            </VChip>
          </div>

          <VList
            density="compact"
            class="pa-0"
          >
            <VListItem
              v-for="step in allSteps"
              :key="step.key"
              :to="!step.completed && metaOf(step).to ? metaOf(step).to : undefined"
              :class="step.completed ? 'text-medium-emphasis' : ''"
              density="compact"
              class="px-0"
            >
              <template #prepend>
                <VIcon
                  :icon="step.completed ? 'tabler-circle-check-filled' : metaOf(step).icon"
                  :color="step.completed ? 'success' : 'default'"
                  size="18"
                  class="me-2"
                />
              </template>
              <VListItemTitle
                class="text-body-2"
                :class="step.completed ? 'text-decoration-line-through' : 'font-weight-medium'"
              >
                {{ step.title ? (step.count > 1 ? `${step.title} (${step.count})` : step.title) : t(metaOf(step).label) }}
              </VListItemTitle>
              <template
                v-if="!step.completed && metaOf(step).to"
                #append
              >
                <VIcon
                  icon="tabler-chevron-right"
                  size="14"
                />
              </template>
            </VListItem>
          </VList>
        </VCardText>
      </VCol>

      <!-- ADR-962.7 — on a phone the illustration gives its width back to the steps (they were cut off) -->
      <VCol
        cols="4"
        class="d-none d-sm-flex"
      >
        <VCardText class="pb-0 px-0 position-relative h-100">
          <VImg
            :src="congoImg"
            :height="$vuetify.display.smAndUp ? 147 : 125"
            class="congo-john-img w-100"
          />
        </VCardText>
      </VCol>
    </VRow>
  </VCard>
</template>

<style lang="scss" scoped>
.congo-john-img {
  position: absolute;
  inset-block-end: 0;
  inset-inline-end: 1.25rem;
}

.dismiss-btn {
  position: absolute;
  inset-block-start: 8px;
  inset-inline-end: 8px;
  z-index: 1;
}
</style>
