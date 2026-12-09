<script setup>
import AppAccessState from '@/components/app/AppAccessState.vue'

/**
 * ADR-962.6 (H1) — an unknown Company address stays INSIDE the application (menu kept) : what happened and the
 * person's own home, instead of the public 404 that dropped them out of the application.
 */
definePage({})

const { t } = useI18n()
</script>

<template>
  <AppAccessState
    icon="tabler-map-question"
    color="secondary"
    :title="t('errorPage.pageNotFound')"
    :message="t('errorPage.inAppDescription')"
    :actions="[{ label: t('forbidden.goToDashboard'), to: '/home', testid: 'not-found-home' }]"
    testid="company-not-found"
  />
</template>
