<script setup>
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import DynamicFormRenderer from '@/core/components/DynamicFormRenderer.vue'
import { usePlatformUsersStore } from '@/modules/platform-admin/users/users.store'
import { usePlatformRolesStore } from '@/modules/platform-admin/roles/roles.store'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { useAppToast } from '@/composables/useAppToast'

const { t } = useI18n()

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.users',
    permission: 'manage_platform_users',
    navActiveLink: 'platform-access-tab',
  },
})

const route = useRoute()
const router = useRouter()
const usersStore = usePlatformUsersStore()
const rolesStore = usePlatformRolesStore()
const platformAuthStore = usePlatformAuthStore()
const { toast } = useAppToast()

const isLoading = ref(true)
const activeTab = ref('overview')
const baseFields = ref({})
const dynamicFields = ref([])
const dynamicForm = ref({})
const savingOverview = ref(false)
const savingDynamic = ref(false)

// Overview form
const form = ref({
  first_name: '',
  last_name: '',
  email: '',
  roles: [],
})

// Credential state
const showSetPasswordFields = ref(false)
const setPasswordForm = ref({ password: '', password_confirmation: '' })
const setPasswordLoading = ref(false)
const resetPasswordLoading = ref(false)
const isConfirmDialogVisible = ref(false)

// Permission + guards
const canManageCredentials = computed(() =>
  platformAuthStore.hasPermission('manage_platform_user_credentials'),
)

const isSuperAdmin = computed(() =>
  baseFields.value.roles?.some(r => r.key === 'super_admin'),
)

const isSelf = computed(() =>
  baseFields.value.id === platformAuthStore.user?.id,
)

const showCredentials = computed(() =>
  canManageCredentials.value && !isSuperAdmin.value && !isSelf.value,
)

// ADR-962.39 — roles are changed only by who may (same rule as the server) : `manage_roles` or super admin, never one's
// own roles (except super admin), the super admin role only by a super admin. Others read the roles, as chips.
const actorIsSuper = computed(() => platformAuthStore.isSuperAdmin)
const canChangeRoles = computed(() =>
  (actorIsSuper.value || platformAuthStore.hasPermission('manage_roles'))
  && (actorIsSuper.value || !isSelf.value)
  && (actorIsSuper.value || !isSuperAdmin.value),
)

// Roles options
const roleOptions = computed(() =>
  rolesStore.roles.filter(r => actorIsSuper.value || r.key !== 'super_admin').map(r => ({ title: r.name, value: r.id })),
)

onMounted(async () => {
  try {
    const [profile] = await Promise.all([
      usersStore.fetchPlatformUserProfile(route.params.id),
      // GET /roles = manage_roles : no avoidable 403 (it used to fail the whole page for a member manager)
      platformAuthStore.hasPermission('manage_roles') ? rolesStore.fetchRoles().catch(() => null) : null,
    ])

    applyProfile(profile)
  }
  catch {
    toast(t('platformUsers.failedToLoadProfile'), 'error')
    router.push('/platform/access/users')
  }
  finally {
    isLoading.value = false
  }
})

const applyProfile = profile => {
  baseFields.value = profile.base_fields || {}
  dynamicFields.value = profile.dynamic_fields || []

  form.value.first_name = baseFields.value.first_name || ''
  form.value.last_name = baseFields.value.last_name || ''
  form.value.email = baseFields.value.email || ''
  form.value.roles = baseFields.value.roles?.map(r => r.id) || []

  const df = {}
  for (const field of dynamicFields.value) {
    df[field.code] = field.value ?? null
  }
  dynamicForm.value = df
}

const handleOverviewSave = async () => {
  savingOverview.value = true

  try {
    const data = await usersStore.updatePlatformUser(route.params.id, {
      first_name: form.value.first_name,
      last_name: form.value.last_name,
      email: form.value.email,
      ...(canChangeRoles.value ? { roles: form.value.roles } : {}),
    })

    toast(data.message, 'success')

    // Re-fetch full profile to get updated ReadModel
    const profile = await usersStore.fetchPlatformUserProfile(route.params.id)

    applyProfile(profile)
  }
  catch (error) {
    toast(error?.data?.message || t('platformUsers.failedToUpdateUser'), 'error')
  }
  finally {
    savingOverview.value = false
  }
}

const handleDynamicSave = async () => {
  savingDynamic.value = true

  try {
    const data = await usersStore.updatePlatformUser(route.params.id, {
      dynamic_fields: { ...dynamicForm.value },
    })

    toast(data.message, 'success')

    const profile = await usersStore.fetchPlatformUserProfile(route.params.id)

    applyProfile(profile)
  }
  catch (error) {
    toast(error?.data?.message || t('platformUsers.failedToUpdateCustomFields'), 'error')
  }
  finally {
    savingDynamic.value = false
  }
}

const confirmForceReset = () => {
  isConfirmDialogVisible.value = true
}

const handleConfirmReset = async confirmed => {
  isConfirmDialogVisible.value = false
  if (!confirmed) return

  resetPasswordLoading.value = true

  try {
    const data = await usersStore.resetPlatformUserPassword(route.params.id)

    toast(data.message, 'success')
  }
  catch (error) {
    toast(error?.data?.message || t('credentials.failedToSendReset'), 'error')
  }
  finally {
    resetPasswordLoading.value = false
  }
}

const handleSetPassword = async () => {
  setPasswordLoading.value = true

  try {
    const data = await usersStore.setPlatformUserPassword(route.params.id, {
      password: setPasswordForm.value.password,
      password_confirmation: setPasswordForm.value.password_confirmation,
    })

    toast(data.message, 'success')
    showSetPasswordFields.value = false
    setPasswordForm.value = { password: '', password_confirmation: '' }

    // Re-fetch to update status
    const profile = await usersStore.fetchPlatformUserProfile(route.params.id)

    applyProfile(profile)
  }
  catch (error) {
    toast(error?.data?.message || t('credentials.failedToSetPassword'), 'error')
  }
  finally {
    setPasswordLoading.value = false
  }
}

// ADR-861 (L7.7) — one browser-tab title per detail page
watchEffect(() => { if (baseFields.value?.display_name) document.title = `${baseFields.value.display_name} · ${t('l7.access.family')} · Leezr` })
</script>

<template>
  <div>
    <!-- ADR-861 (L7.7) : shared page header (way back, identity chips) -->
    <AppPageHeader
      :back="{ to: '/platform/access/users', label: t('l7.access.family') }"
      :eyebrow="t('l7.user.eyebrow')"
      :title="baseFields.display_name || t('l7.user.eyebrow')"
      :description="baseFields.email || ''"
      data-test="pu-header"
    >
      <template
        v-if="!isLoading && baseFields.id"
        #meta
      >
        <VChip
          v-for="role in baseFields.roles"
          :key="role.key"
          :color="role.key === 'super_admin' ? 'error' : 'primary'"
          size="small"
          variant="tonal"
          label
        >
          {{ role.name }}
        </VChip>
        <VChip
          :color="baseFields.status === 'active' ? 'success' : 'warning'"
          size="small"
          variant="tonal"
          label
        >
          {{ baseFields.status === 'active' ? t('common.active') : t('members.invitedStatus') }}
        </VChip>
      </template>
    </AppPageHeader>

    <!-- Loading -->
    <VProgressLinear
      v-if="isLoading"
      indeterminate
    />

    <!-- Tabs -->
    <template v-if="!isLoading">
      <VTabs
        v-model="activeTab"
        class="mb-6"
      >
        <VTab value="overview">
          <VIcon
            icon="tabler-user"
            class="me-2"
          />
          {{ t('members.overview') }}
        </VTab>
        <VTab
          v-if="dynamicFields.length"
          value="custom-fields"
        >
          <VIcon
            icon="tabler-forms"
            class="me-2"
          />
          {{ t('members.customFields') }}
        </VTab>
        <VTab
          v-if="showCredentials"
          value="credentials"
        >
          <VIcon
            icon="tabler-key"
            class="me-2"
          />
          {{ t('credentials.title') }}
        </VTab>
      </VTabs>

      <VWindow v-model="activeTab">
        <!-- Tab: Overview -->
        <VWindowItem value="overview">
          <VCard>
            <VCardText>
              <VForm @submit.prevent="handleOverviewSave">
                <VRow>
                  <VCol
                    cols="12"
                    md="6"
                  >
                    <AppTextField
                      v-model="form.first_name"
                      :label="t('platformUsers.firstName')"
                      :placeholder="t('platformUsers.firstName')"
                    />
                  </VCol>
                  <VCol
                    cols="12"
                    md="6"
                  >
                    <AppTextField
                      v-model="form.last_name"
                      :label="t('platformUsers.lastName')"
                      :placeholder="t('platformUsers.lastName')"
                    />
                  </VCol>
                  <VCol
                    cols="12"
                    md="6"
                  >
                    <AppTextField
                      v-model="form.email"
                      :label="t('common.email')"
                      type="email"
                      :placeholder="t('common.email')"
                    />
                  </VCol>
                  <VCol
                    cols="12"
                    md="6"
                  >
                    <AppSelect
                      v-if="canChangeRoles"
                      v-model="form.roles"
                      :items="roleOptions"
                      :label="t('Roles')"
                      :placeholder="t('platformUsers.selectRoles')"
                      multiple
                      chips
                      closable-chips
                      data-test="user-roles-select"
                    />
                    <div
                      v-else
                      data-test="user-roles-readonly"
                    >
                      <div class="text-body-2 mb-2">
                        {{ t('Roles') }}
                      </div>
                      <div class="d-flex flex-wrap gap-2 mb-1">
                        <VChip
                          v-for="role in baseFields.roles"
                          :key="role.id"
                          size="small"
                          label
                        >
                          {{ role.name }}
                        </VChip>
                      </div>
                      <div class="text-caption text-medium-emphasis">
                        {{ t(isSelf ? 'platformUsers.rolesOwnHint' : 'platformUsers.rolesReadonlyHint') }}
                      </div>
                    </div>
                  </VCol>
                  <VCol cols="12">
                    <VBtn
                      type="submit"
                      :loading="savingOverview"
                    >
                      {{ t('common.saveChanges') }}
                    </VBtn>
                  </VCol>
                </VRow>
              </VForm>
            </VCardText>
          </VCard>
        </VWindowItem>

        <!-- Tab: Custom Fields -->
        <VWindowItem value="custom-fields">
          <VCard>
            <VCardText>
              <VForm @submit.prevent="handleDynamicSave">
                <VRow>
                  <DynamicFormRenderer
                    v-model="dynamicForm"
                    :fields="dynamicFields"
                  />
                  <VCol cols="12">
                    <VBtn
                      type="submit"
                      :loading="savingDynamic"
                    >
                      {{ t('platformUsers.saveCustomFields') }}
                    </VBtn>
                  </VCol>
                </VRow>
              </VForm>
            </VCardText>
          </VCard>
        </VWindowItem>

        <!-- Tab: Credentials -->
        <VWindowItem value="credentials">
          <VCard>
            <VCardText>
              <div class="d-flex flex-column gap-4">
                <!-- Force reset -->
                <div>
                  <h6 class="text-h6 mb-2">
                    {{ t('credentials.forceReset') }}
                  </h6>
                  <p class="text-body-2 text-disabled mb-3">
                    {{ t('credentials.forceResetDescription') }}
                  </p>
                  <VBtn
                    prepend-icon="tabler-mail-forward"
                    variant="outlined"
                    color="warning"
                    :loading="resetPasswordLoading"
                    @click="confirmForceReset"
                  >
                    {{ t('credentials.sendResetEmail') }}
                  </VBtn>
                </div>

                <VDivider />

                <!-- Set password -->
                <div>
                  <h6 class="text-h6 mb-2">
                    {{ t('credentials.setPasswordManually') }}
                  </h6>
                  <p class="text-body-2 text-disabled mb-3">
                    {{ t('credentials.setPasswordDescription') }}
                  </p>

                  <VBtn
                    v-if="!showSetPasswordFields"
                    prepend-icon="tabler-key"
                    variant="outlined"
                    color="info"
                    @click="showSetPasswordFields = true"
                  >
                    {{ t('credentials.setPassword') }}
                  </VBtn>

                  <template v-if="showSetPasswordFields">
                    <VRow>
                      <VCol
                        cols="12"
                        md="6"
                      >
                        <AppTextField
                          v-model="setPasswordForm.password"
                          :label="t('credentials.newPassword')"
                          type="password"
                          :placeholder="t('credentials.minChars')"
                        />
                      </VCol>
                      <VCol
                        cols="12"
                        md="6"
                      >
                        <AppTextField
                          v-model="setPasswordForm.password_confirmation"
                          :label="t('credentials.confirmPassword')"
                          type="password"
                          :placeholder="t('credentials.repeatPassword')"
                        />
                      </VCol>
                      <VCol cols="12">
                        <div class="d-flex gap-2">
                          <VBtn
                            color="info"
                            :loading="setPasswordLoading"
                            @click="handleSetPassword"
                          >
                            {{ t('credentials.savePassword') }}
                          </VBtn>
                          <VBtn
                            variant="tonal"
                            color="secondary"
                            @click="showSetPasswordFields = false; setPasswordForm = { password: '', password_confirmation: '' }"
                          >
                            {{ t('common.cancel') }}
                          </VBtn>
                        </div>
                      </VCol>
                    </VRow>
                  </template>
                </div>

                <!-- Guards info -->
                <VAlert
                  v-if="isSuperAdmin"
                  type="warning"
                  variant="tonal"
                  density="compact"
                >
                  {{ t('platformUsers.superAdminNotModifiable') }}
                </VAlert>
                <VAlert
                  v-if="isSelf"
                  type="info"
                  variant="tonal"
                  density="compact"
                >
                  {{ t('platformUsers.useAccountSettings') }}
                </VAlert>
              </div>
            </VCardText>
          </VCard>
        </VWindowItem>
      </VWindow>
    </template>

    <!-- Confirm Dialog for Force Reset -->
    <VDialog
      v-model="isConfirmDialogVisible"
      max-width="500"
    >
      <VCard class="text-center px-10 py-6">
        <VCardText>
          <VBtn
            aria-hidden="true" tabindex="-1"
            icon
            variant="outlined"
            color="warning"
            class="my-4"
            style="block-size: 88px; inline-size: 88px; pointer-events: none;"
          >
            <span class="text-5xl">!</span>
          </VBtn>

          <h6 class="text-lg font-weight-medium">
            {{ t('credentials.confirmResetTitle', { name: baseFields.display_name }) }}
          </h6>
          <p class="text-body-2 text-disabled mt-2">
            {{ t('credentials.confirmResetMessage') }}
          </p>
        </VCardText>

        <VCardText class="d-flex align-center justify-center gap-2">
          <VBtn
            variant="elevated"
            color="warning"
            @click="handleConfirmReset(true)"
          >
            {{ t('credentials.confirm') }}
          </VBtn>

          <VBtn
            color="secondary"
            variant="tonal"
            @click="handleConfirmReset(false)"
          >
            {{ t('common.cancel') }}
          </VBtn>
        </VCardText>
      </VCard>
    </VDialog>
  </div>
</template>
