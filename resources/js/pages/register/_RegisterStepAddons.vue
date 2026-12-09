<script setup>
import { formatMoney } from '@/utils/money'
import { useCatalogText } from '@/composables/useCatalogText'

const props = defineProps({
  addons: { type: Array, required: true },
  loading: { type: Boolean, default: false },
})
const emit = defineEmits(['addonToggled'])
const { t } = useI18n()
const { moduleName, moduleDescription } = useCatalogText() // ADR-934.7 : same catalogue texts as the Modules page
const selectedAddons = defineModel('selectedAddons', { type: Array })

const toggleAddon = key => {
  const idx = selectedAddons.value.indexOf(key)

  if (idx >= 0)
    selectedAddons.value.splice(idx, 1)
  else
    selectedAddons.value.push(key)

  const addon = props.addons.find(a => a.key === key)

  emit('addonToggled', { key, action: idx >= 0 ? 'remove' : 'add', price: addon?.price || 0 })
}

// ADR-962.7 (H2) — the paid options are folded (none is ticked, the screen was 3 000 px long) ; open when one is chosen
const panel = ref(selectedAddons.value?.length ? ['options'] : [])

const addonsTotalPrice = computed(() => {
  return props.addons
    .filter(a => selectedAddons.value.includes(a.key))
    .reduce((sum, a) => sum + a.price, 0)
})
</script>

<template>
  <h4 class="text-h4 mb-1">
    {{ t('register.addonsTitle') }}
  </h4>
  <p class="text-body-1 mb-6">
    {{ t('register.addonsDescription') }}
  </p>

  <VSkeletonLoader
    v-if="loading"
    type="card, card"
  />

  <VExpansionPanels
    v-else-if="addons.length > 0"
    v-model="panel"
    variant="accordion"
    data-test="register-addons-panel"
  >
    <VExpansionPanel value="options">
      <VExpansionPanelTitle>
        {{ t('register.addonsFolded', { n: addons.length, selected: selectedAddons.length }) }}
      </VExpansionPanelTitle>
      <VExpansionPanelText>
        <VCard
          v-for="addon in addons"
          :key="addon.key"
          flat
          border
          class="mb-3 cursor-pointer"
          :class="selectedAddons.includes(addon.key) ? 'border-primary border-opacity-100' : ''"
          @click="toggleAddon(addon.key)"
        >
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <h6 class="text-h6">
                {{ moduleName(addon.key, addon.name) }}
              </h6>
              <p class="text-body-2 text-medium-emphasis mb-0">
                {{ moduleDescription(addon.key, addon.description) }}
              </p>
            </div>
            <div class="d-flex align-center gap-3">
              <!-- ADR-951 : 0 € today with a per-employee price is said as such, never shown as plainly free -->
              <span
                v-if="addon.seat_pricing && !addon.price"
                class="text-body-2 font-weight-medium text-end"
                data-test="register-addon-seat-pricing"
              >
                {{ t('register.addonSeatPricing', { n: addon.seat_pricing.included, price: formatMoney(addon.seat_pricing.then_cents) }) }}
                <span class="text-caption text-disabled ms-1">{{ t('common.exclTax') }}</span>
              </span>
              <span
                v-else
                class="text-body-1 font-weight-medium"
              >
                {{ formatMoney(addon.price) }}{{ t('common.perMonth') }}
                <span class="text-caption text-disabled ms-1">{{ t('common.exclTax') }}</span>
              </span>
              <VSwitch
                :model-value="selectedAddons.includes(addon.key)"
                @update:model-value="toggleAddon(addon.key)"
              />
            </div>
          </VCardText>
        </VCard>

        <div
          v-if="addonsTotalPrice > 0"
          class="text-end mt-4"
        >
          <span class="text-body-1">{{ t('register.addonsTotal') }} :</span>
          <span class="text-h6 text-primary ms-2">
            {{ formatMoney(addonsTotalPrice) }}{{ t('common.perMonth') }}
            <span class="text-caption text-disabled ms-1">{{ t('common.exclTax') }}</span>
          </span>
        </div>
      </VExpansionPanelText>
    </VExpansionPanel>
  </VExpansionPanels>

  <VAlert
    v-else
    type="info"
    variant="tonal"
  >
    {{ t('register.noAddonsAvailable') }}
  </VAlert>
</template>
