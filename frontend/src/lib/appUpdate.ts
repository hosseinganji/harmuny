import { computed, ref } from 'vue'
import { apiBase } from './config'

/**
 * The Android app updates by installing a newer APK. The server tells which version is the newest (it keeps
 * a copy of the APK too, as GitHub is slow or blocked in Iran).
 */
export interface AppRelease {
  version: string
  notes: string | null
  published_at: string | null
  size: number
  url: string
}

export const currentVersion = __APP_VERSION__
export const latestRelease = ref<AppRelease | null>(null)
export const checkingUpdate = ref(false)
export const updateAvailable = computed(() => !!latestRelease.value && isNewer(latestRelease.value.version, currentVersion))

/** Whether version a is newer than b ("1.14.0" > "1.13.2"). */
export function isNewer(a: string, b: string): boolean {
  const [x, y] = [a, b].map((v) => v.split('.').map((n) => parseInt(n, 10) || 0))
  for (let i = 0; i < Math.max(x.length, y.length, 3); i++) if ((x[i] ?? 0) !== (y[i] ?? 0)) return (x[i] ?? 0) > (y[i] ?? 0)
  return false
}

export async function checkForUpdate(): Promise<AppRelease | null> {
  if (!navigator.onLine) return latestRelease.value
  checkingUpdate.value = true
  try {
    const res = await fetch(`${apiBase()}/api/app/android`, { cache: 'no-store', headers: { Accept: 'application/json' } })
    if (res.ok) latestRelease.value = (await res.json()) ?? null
  } catch {
    // Offline or the server is unreachable: keep what we knew.
  } finally {
    checkingUpdate.value = false
  }
  return latestRelease.value
}

/** Download the new APK. It opens in the browser, which downloads it; opening the file installs it. */
export function installUpdate() {
  const url = latestRelease.value?.url
  if (url) location.href = url
}

// "Later" quiets the prompt for this version for a day.
const SNOOZE_KEY = 'smp.update.snooze'
export function snoozeUpdate() {
  if (latestRelease.value) localStorage.setItem(SNOOZE_KEY, JSON.stringify({ v: latestRelease.value.version, until: Date.now() + 24 * 3600 * 1000 }))
}
export function isSnoozed(): boolean {
  try {
    const s = JSON.parse(localStorage.getItem(SNOOZE_KEY) ?? 'null')
    return !!s && s.v === latestRelease.value?.version && s.until > Date.now()
  } catch {
    return false
  }
}
