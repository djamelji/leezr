<!--
  R2.2 LEEZR ONE — « where am I » : the context of the navigation (DESIGN-SYSTEM §3, maquettes accueil-*). Company : the
  current company and the role held in it ; when the account belongs to several companies the card is the company
  switch (the existing auth.switchCompany + reload, ADR-153 — no parallel mechanism). Platform : the operator space.
  `compact` : the monogram pill of the top bar (horizontal layout, phone) ; the collapsed rail hides the text by CSS.
-->
<script setup>
import { useAuthStore } from '@/core/stores/auth'
import { monogram } from '@/core/navigation/shellNav'

const props = defineProps({
  space: { type: String, default: 'company', validator: v => ['company', 'platform'].includes(v) },
  compact: { type: Boolean, default: false },
})

const emit = defineEmits(['switched'])

const { t } = useI18n()
const auth = props.space === 'company' ? useAuthStore() : null

const name = computed(() => props.space === 'platform' ? t('appShell.platformName') : (auth?.currentCompany?.name || ''))

const detail = computed(() => props.space === 'platform'
  ? t('appShell.platformSpace')
  : (auth?.currentCompany?.company_role?.name || t('appShell.companySpace')))

const initials = computed(() => monogram(name.value))
const canSwitch = computed(() => props.space === 'company' && (auth?.companies?.length || 0) > 1)

const switchCompany = id => {
  if (id === auth.currentCompanyId) return
  emit('switched', id)
  auth.switchCompany(id)
  window.location.reload()
}
</script>

<template>
  <div
    v-if="name"
    class="lz-ctx"
    :class="{ 'lz-ctx--compact': compact }"
    data-test="shell-context"
  >
    <VMenu
      v-if="canSwitch"
      location="bottom start"
      offset="6"
      max-width="320"
    >
      <template #activator="{ props: menuProps }">
        <button
          type="button"
          class="lz-ctx__card lz-ctx__card--action"
          :aria-label="`${name} · ${t('appShell.switchCompany')}`"
          data-test="shell-context-switch"
          v-bind="menuProps"
        >
          <span
            class="lz-ctx__mono"
            aria-hidden="true"
          >{{ initials }}</span>
          <span class="lz-ctx__text">
            <span class="lz-ctx__name">{{ name }}</span>
            <span class="lz-ctx__detail">{{ detail }}</span>
          </span>
          <VIcon
            class="lz-ctx__chevron"
            icon="tabler-selector"
            size="18"
            aria-hidden="true"
          />
        </button>
      </template>
      <VList
        density="comfortable"
        class="pa-1"
        :aria-label="t('appShell.switchCompany')"
      >
        <VListItem
          v-for="company in auth.companies"
          :key="company.id"
          :active="company.id === auth.currentCompanyId"
          :aria-current="company.id === auth.currentCompanyId ? 'true' : undefined"
          rounded="lg"
          :data-test="`shell-context-company-${company.id}`"
          @click="switchCompany(company.id)"
        >
          <template #prepend>
            <span
              class="lz-ctx__mono lz-ctx__mono--list me-3"
              aria-hidden="true"
            >{{ monogram(company.name) }}</span>
          </template>
          <VListItemTitle>{{ company.name }}</VListItemTitle>
          <VListItemSubtitle>{{ company.company_role?.name || company.role }}</VListItemSubtitle>
        </VListItem>
      </VList>
    </VMenu>
    <div
      v-else
      class="lz-ctx__card"
    >
      <span
        class="lz-ctx__mono"
        aria-hidden="true"
      >{{ initials }}</span>
      <span class="lz-ctx__text">
        <span class="lz-ctx__name">{{ name }}</span>
        <span class="lz-ctx__detail">{{ detail }}</span>
      </span>
    </div>
  </div>
</template>
