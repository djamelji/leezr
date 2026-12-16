<script setup>
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { monogram } from '@/core/navigation/shellNav'

const { t } = useI18n()
const platformAuth = usePlatformAuthStore()

const userData = computed(() => platformAuth.user)
const initials = computed(() => monogram(platformAuth.user?.display_name || [platformAuth.user?.first_name, platformAuth.user?.last_name].filter(Boolean).join(' ')))

const logout = async () => {
  await platformAuth.logout()
  window.location.href = '/platform/login'
}
</script>

<template>
  <!-- R2.2 LEEZR ONE : the same account button as Company ; the operator's shield stays in the menu header -->
  <button
    v-if="userData"
    type="button"
    class="lz-account"
    :aria-label="t('appShell.account')"
    data-test="shell-account"
  >
    <VAvatar
      size="48"
      class="lz-account__avatar"
    >
      <span aria-hidden="true">{{ initials || '·' }}</span>
    </VAvatar>

    <VMenu
      activator="parent"
      width="240"
      location="bottom end"
      offset="12px"
    >
      <VList>
        <VListItem>
          <div class="d-flex gap-2 align-center">
            <VListItemAction>
              <VAvatar
                color="error"
                variant="tonal"
              >
                <VIcon icon="tabler-user-shield" />
              </VAvatar>
            </VListItemAction>

            <div>
              <h6 class="text-h6 font-weight-medium">
                {{ userData.display_name }}
              </h6>
              <VListItemSubtitle class="text-disabled">
                Platform Admin
              </VListItemSubtitle>
            </div>
          </div>
        </VListItem>

        <VDivider class="my-2" />

        <VListItem
          :to="{ name: 'platform-account-tab', params: { tab: 'account' } }"
          prepend-icon="tabler-settings"
        >
          <VListItemTitle>{{ t('platformAccount.myAccount') }}</VListItemTitle>
        </VListItem>

        <VDivider class="my-2" />

        <div class="px-4 py-2">
          <VBtn
            block
            size="small"
            color="error"
            append-icon="tabler-logout"
            @click="logout"
          >
            {{ t('common.logout') }}
          </VBtn>
        </div>
      </VList>
    </VMenu>
  </button>
</template>
