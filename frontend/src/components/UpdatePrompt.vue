<script setup lang="ts">
import { Download, Sparkles } from 'lucide-vue-next'
import { onMounted, ref } from 'vue'
import { checkForUpdate, currentVersion, installUpdate, isSnoozed, latestRelease, snoozeUpdate, updateAvailable } from '@/lib/appUpdate'
import { isNative } from '@/lib/config'
import { bytes } from '@/lib/format'
import { t } from '@/lib/i18n'
import Modal from './Modal.vue'

/** Android app: when a newer version is out, offer it once the app opens. */
const open = ref(false)

onMounted(async () => {
  if (!isNative) return
  await checkForUpdate()
  open.value = updateAvailable.value && !isSnoozed()
})

function later() {
  snoozeUpdate()
  open.value = false
}
function install() {
  installUpdate()
  open.value = false
}
</script>

<template>
  <Modal :open="open" :title="t('update.title')" @close="later">
    <div v-if="latestRelease" class="space-y-4">
      <div class="flex items-center gap-4">
        <img src="/logo.png" class="size-14 rounded-[22%]" alt="" />
        <div class="min-w-0">
          <div class="flex items-center gap-1.5 text-xs font-semibold text-accent"><Sparkles class="size-3.5" />{{ t('update.kicker') }}</div>
          <div class="text-lg font-black" dir="ltr">{{ currentVersion }} → {{ latestRelease.version }}</div>
          <div v-if="latestRelease.size" class="text-xs text-muted">{{ bytes(latestRelease.size) }}</div>
        </div>
      </div>
      <p class="text-sm text-muted">{{ t('update.text', { v: latestRelease.version }) }}</p>
      <div v-if="latestRelease.notes" class="max-h-40 overflow-y-auto whitespace-pre-line rounded-2xl bg-fg/5 p-3 text-sm" dir="auto">{{ latestRelease.notes }}</div>
      <div class="flex gap-2">
        <button class="btn-primary flex-1" @click="install"><Download class="size-4" />{{ t('update.now') }}</button>
        <button class="btn-ghost" @click="later">{{ t('update.later') }}</button>
      </div>
    </div>
  </Modal>
</template>
