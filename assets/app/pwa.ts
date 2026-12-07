import { reactive } from 'vue'

// Workspace als App: Installieren (wo der Browser es anbietet), Erkennen, ob er als App läuft,
// und die Zahl ungelesener Mails am App-Symbol.
interface InstallPrompt extends Event { prompt(): Promise<void>; userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }> }

const standalone = () => window.matchMedia('(display-mode: standalone)').matches || window.matchMedia('(display-mode: minimal-ui)').matches || (navigator as any).standalone === true

export const pwa = reactive({
  prompt: null as InstallPrompt | null,
  app: standalone(),
  // Merkt sich die Installation, damit der Browser-Tab danach „Installiert“ zeigen kann
  installed: localStorage.getItem('ws.app') === '1',
})

export type Platform = 'ios' | 'android' | 'mac-safari' | 'firefox' | 'desktop'
export function platform(): Platform {
  const ua = navigator.userAgent
  const ios = /iPhone|iPad|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
  if (ios) return 'ios'
  if (/Android/.test(ua)) return 'android'
  if (/Firefox\//.test(ua)) return 'firefox'
  if (/Macintosh/.test(ua) && /Safari\//.test(ua) && !/Chrome|Chromium|Edg\//.test(ua)) return 'mac-safari'
  return 'desktop'
}

export function setupPwa() {
  if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js').catch(() => {})
  window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); pwa.prompt = e as InstallPrompt; pwa.installed = false; localStorage.removeItem('ws.app') })
  window.addEventListener('appinstalled', () => { pwa.prompt = null; pwa.installed = true; localStorage.setItem('ws.app', '1') })
  window.matchMedia('(display-mode: standalone)').addEventListener('change', () => { pwa.app = standalone() })
  if (pwa.app) {
    pwa.installed = true; localStorage.setItem('ws.app', '1')
    document.documentElement.classList.add('is-app')
    if (platform() === 'ios') document.documentElement.classList.add('is-ios-app')
  }
}

export async function install(): Promise<boolean> {
  const p = pwa.prompt
  if (!p) return false
  await p.prompt()
  const { outcome } = await p.userChoice
  pwa.prompt = null
  return outcome === 'accepted'
}

/** Ungelesene Mails am App-Symbol (Windows, macOS, ChromeOS, teils Android und iOS) */
export function badge(n: number) {
  const nav = navigator as any
  if (!nav.setAppBadge) return
  ;(n > 0 ? nav.setAppBadge(n) : nav.clearAppBadge()).catch(() => {})
}
