<script setup>
// R2.5 — the administrator's account. The checklist mirrors the server's PasswordPolicy ; the known-leak check is the
// server's alone (« vérifié à l'envoi »), never shown as passed in the browser.
import { passwordChecks } from '@/core/registration/registrationFlow'

const { t } = useI18n()

defineProps({
  errorMessage: { type: String, default: '' },
  errors: { type: Object, default: () => ({}) },
  companyName: { type: String, default: '' },
})

const firstName = defineModel('firstName', { type: String })
const lastName = defineModel('lastName', { type: String })
const email = defineModel('email', { type: String })
const password = defineModel('password', { type: String })

const emit = defineEmits(['clearError', 'emailEdited'])

const isPasswordVisible = ref(false)
const checks = computed(() => passwordChecks(password.value))
const RULES = ['length', 'mixedCase', 'digit', 'symbol']
</script>

<template>
  <h1 class="lzr-step-title">
    {{ t('register.r25.account.title') }}
  </h1>
  <p class="lzr-step-lead">
    {{ companyName ? t('register.r25.account.lead', { company: companyName }) : t('register.r25.account.leadNoCompany') }}
  </p>

  <VAlert
    v-if="errorMessage"
    type="error"
    variant="tonal"
    class="mb-6"
    closable
    @click:close="emit('clearError')"
  >
    {{ errorMessage }}
  </VAlert>

  <div class="lzr-grid-2">
    <AppTextField
      v-model="firstName"
      autocomplete="given-name"
      :label="t('register.firstName')"
      :error-messages="errors.first_name"
    />
    <AppTextField
      v-model="lastName"
      autocomplete="family-name"
      :label="t('register.lastName')"
      :error-messages="errors.last_name"
    />
  </div>

  <AppTextField
    v-model="email"
    class="mt-5"
    :label="t('register.r25.account.email')"
    type="email"
    autocomplete="email"
    :error-messages="errors.email"
    @input="emit('emailEdited')"
  />
  <p
    v-if="errors.email"
    class="lzr-hint"
  >
    <RouterLink :to="{ name: 'login' }">
      {{ t('register.dossier.login') }}
    </RouterLink>
  </p>

  <AppTextField
    v-model="password"
    class="mt-5"
    :label="t('auth.password')"
    :type="isPasswordVisible ? 'text' : 'password'"
    autocomplete="new-password"
    :append-inner-icon="isPasswordVisible ? 'tabler-eye-off' : 'tabler-eye'"
    :error-messages="errors.password"
    @click:append-inner="isPasswordVisible = !isPasswordVisible"
  />

  <ul
    class="lzr-checks"
    data-test="r25-password-checks"
  >
    <li
      v-for="rule in RULES"
      :key="rule"
      :class="{ 'is-ok': checks[rule] }"
      :data-test="`r25-password-${rule}`"
    >
      <VIcon
        :icon="checks[rule] ? 'tabler-circle-check' : 'tabler-circle'"
        size="16"
      />
      <span>{{ t(`register.r25.account.rules.${rule}`) }}</span>
    </li>
    <li data-test="r25-password-leak">
      <VIcon
        icon="tabler-circle"
        size="16"
      />
      <span>{{ t('register.r25.account.rules.leak') }}</span>
    </li>
  </ul>
</template>
