<script setup>
// ADR-893.1 (Lot 3.1) — Planning, the templates list (management view).
// State and actions come from the planning page through the shared planning context (one engine, one store).
import { usePlanningCtx } from './planningContext'

const { can, formatMinutes, formatTime, isFavorite, openCreateTemplate, openDeleteTemplate, openEditTemplate, store, templateHeaders, templatesLoading, toggleFav } = usePlanningCtx()
</script>

<template>
  <VCard>
    <VDataTableServer
      :headers="templateHeaders"
      :items="store.allTemplates"
      :items-length="store.allTemplates.length"
      :loading="templatesLoading"
      :items-per-page="-1"
      class="text-no-wrap"
      hide-default-footer
    >
      <!-- Name -->
      <template #item.name="{ item }">
        <div class="d-flex align-center gap-3 py-2">
          <VAvatar
            :color="item.color || '#1976D2'"
            size="32"
            rounded
          >
            <VIcon
              icon="tabler-template"
              size="18"
              color="white"
            />
          </VAvatar>
          <span class="font-weight-medium">{{ item.name }}</span>
        </div>
      </template>

      <!-- Hours -->
      <template #item.hours="{ item }">
        {{ formatTime(item.start_time) }} - {{ formatTime(item.end_time) }}
      </template>

      <!-- Break -->
      <template #item.break_duration_minutes="{ item }">
        <span v-if="item.break_duration_minutes">
          {{ formatMinutes(item.break_duration_minutes) }}
        </span>
        <span
          v-else
          class="text-medium-emphasis"
        >-</span>
      </template>

      <!-- Location -->
      <template #item.location="{ item }">
        <span v-if="item.location?.name || item.work_location?.name">
          {{ item.location?.name || item.work_location?.name }}
        </span>
        <span
          v-else
          class="text-medium-emphasis"
        >-</span>
      </template>

      <!-- Color -->
      <template #item.color="{ item }">
        <VAvatar
          :color="item.color || '#1976D2'"
          size="24"
          rounded
        />
      </template>

      <!-- Active -->
      <template #item.is_active="{ item }">
        <VChip
          :color="item.is_active !== false ? 'success' : 'error'"
          size="small"
          variant="tonal"
        >
          {{ item.is_active !== false ? $t('common.active') : $t('common.inactive') }}
        </VChip>
      </template>

      <!-- Actions -->
      <template #item.actions="{ item }">
        <div class="d-flex gap-1">
          <VBtn
            :aria-label="store.isFavorite('schedule_template', item.id) ? $t('l7.a11y.unfavorite') : $t('l7.a11y.favorite')"
            icon
            variant="text"
            size="x-small"
            :color="store.isFavorite('schedule_template', item.id) ? 'warning' : 'default'"
            :data-test="`fav-schedule_template-${item.id}`"
            @click.stop="toggleFav('schedule_template', item.id)"
          >
            <VIcon
              :icon="store.isFavorite('schedule_template', item.id) ? 'tabler-star-filled' : 'tabler-star'"
              size="18"
            />
            <VTooltip
              activator="parent"
              :text="$t('planning.favorites.toggle')"
              location="top"
            />
          </VBtn>
          <VBtn
            :aria-label="$t('common.edit')"
            icon
            variant="text"
            size="x-small"
            color="primary"
            :data-test="`template-edit-${item.id}`"
            @click.stop="openEditTemplate(item)"
          >
            <VIcon
              icon="tabler-edit"
              size="18"
            />
            <VTooltip
              activator="parent"
              :text="$t('common.edit')"
              location="top"
            />
          </VBtn>
          <VBtn
            :aria-label="$t('common.delete')"
            :title="$t('common.delete')"
            icon
            variant="text"
            size="x-small"
            color="error"
            @click.stop="openDeleteTemplate(item)"
          >
            <VIcon
              icon="tabler-trash"
              size="18"
            />
            <VTooltip
              activator="parent"
              :text="$t('common.delete')"
              location="top"
            />
          </VBtn>
        </div>
      </template>

      <!-- Empty state -->
      <template #no-data>
        <div class="text-center pa-8">
          <VIcon
            icon="tabler-template"
            size="48"
            color="secondary"
            class="mb-4"
          />
          <h6 class="text-h6 mb-2">
            {{ $t('planning.templates.empty') }}
          </h6>
          <p class="text-body-1 text-medium-emphasis mb-4">
            {{ $t('planning.templates.emptyDescription') }}
          </p>
          <VBtn
            v-can="'workforce.planning_manage'"
            color="primary"
            prepend-icon="tabler-plus"
            @click="openCreateTemplate"
          >
            {{ $t('planning.templates.newTemplate') }}
          </VBtn>
        </div>
      </template>
    </VDataTableServer>
  </VCard>
</template>
