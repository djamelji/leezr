<script setup>
import AppAccessState from '@/components/app/AppAccessState.vue'

/**
 * ADR-962.6 (H1) — an unknown Platform address stays INSIDE the Platform layout (menu kept) : what happened and
 * a way to the cockpit, instead of the public 404 that dropped the operator out of the application.
 */
definePage({
  meta: {
    layout: 'platform',
    platform: true,
  },
})

const { t } = useI18n()
</script>

<template>
  <AppAccessState
    icon="tabler-map-question"
    color="secondary"
    :title="t('errorPage.pageNotFound')"
    :message="t('errorPage.inAppDescription')"
    :actions="[{ label: t('platformForbidden.home'), to: '/platform', testid: 'not-found-home' }]"
    testid="platform-not-found"
  />
</template>
