<script setup>
// ADR-962.62 (H5.3c) — Gouvernance › Marchés : the list of markets (territorial and regulatory frame), readable by
// view_markets / manage_markets / publish_market_rules ; writing (create, import / export, default, activation) stays
// manage_markets inside the list. Was Paramètres › International › Marchés (redirected).
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import TabMarkets from '../international/_TabMarkets.vue'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.markets',
    anyPermission: ['manage_markets', 'view_markets', 'publish_market_rules'],
  },
})

const { t } = useI18n()
</script>

<template>
  <div>
    <AppPageHeader
      :eyebrow="t('markets.governanceEyebrow')"
      :title="t('markets.title')"
      :description="t('markets.governanceHint')"
      data-test="markets-header"
    />
    <TabMarkets />
  </div>
</template>
