<script setup lang="ts">
import { computed } from 'vue'
import { artistsOf } from '@/lib/artists'
import { t } from '@/lib/i18n'
import type { Track } from '@/lib/types'

/** A song's artists, each linking to their page ("Vinak, Chvrsi" is two links). */
const props = defineProps<{ track: Track; linkClass?: string }>()
const emit = defineEmits<{ navigate: [] }>()
const names = computed(() => (props.track.kind === 'remote' ? artistsOf(props.track) : []))
</script>

<template>
  <span v-if="names.length" class="block truncate">
    <template v-for="(name, i) in names" :key="name">
      <template v-if="i">, </template>
      <RouterLink :to="{ name: 'artist', query: { name } }" :class="linkClass" @click="emit('navigate')">{{ name }}</RouterLink>
    </template>
  </span>
  <span v-else class="block truncate">{{ track.artist ?? t('track.unknownArtist') }}</span>
</template>
