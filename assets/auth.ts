// Gemeinsame Gestaltung für Anmeldung, Einladung und Installation (Seiten ohne Vue)
import './styles/app.css'
import './styles/app-extra.css'

// Dunkles Design folgt der Einstellung des Systems
const dark = window.matchMedia('(prefers-color-scheme: dark)')
const apply = () => {
  if (dark.matches) document.documentElement.setAttribute('data-theme', 'dark')
  else document.documentElement.removeAttribute('data-theme')
}
apply()
dark.addEventListener('change', apply)

// Schalter (class="sw") in Formularen: setzt ein verstecktes Feld
document.querySelectorAll<HTMLButtonElement>('button.sw[data-field]').forEach((b) => {
  b.addEventListener('click', (e) => {
    e.preventDefault()
    b.classList.toggle('on')
    const f = document.getElementById(b.dataset.field!) as HTMLInputElement | null
    if (f) f.value = b.classList.contains('on') ? '1' : ''
  })
})

// Kopieren-Knöpfe
document.querySelectorAll<HTMLElement>('[data-copy]').forEach((b) => {
  b.addEventListener('click', () => navigator.clipboard?.writeText(b.dataset.copy!))
})

// Installation: wartet auf den ersten Aufruf des Cronjobs und lädt dann neu
document.querySelectorAll<HTMLElement>('[data-poll]').forEach((el) => {
  const t = window.setInterval(async () => {
    try {
      const r = await fetch(el.dataset.poll!, { credentials: 'same-origin' })
      if ((await r.json()).ok) { window.clearInterval(t); location.reload() }
    } catch { /* erneut versuchen */ }
  }, 3000)
})

// Notfallcodes herunterladen oder drucken
document.querySelectorAll<HTMLElement>('[data-download]').forEach((b) => {
  b.addEventListener('click', () => {
    const a = document.createElement('a')
    a.href = URL.createObjectURL(new Blob([b.dataset.download! + '\n'], { type: 'text/plain' }))
    a.download = 'notfallcodes.txt'
    a.click()
  })
})
document.querySelectorAll<HTMLElement>('[data-print]').forEach((b) => b.addEventListener('click', () => window.print()))

// Passkey beim Anmelden: Optionen holen, bestätigen lassen, Antwort absenden
import { createPasskey, getPasskey } from './app/webauthn'
document.querySelectorAll<HTMLButtonElement>('[data-passkey-login]').forEach((b) => {
  const form = b.closest('form') as HTMLFormElement
  const run = async () => {
    const err = form.querySelector<HTMLElement>('[data-passkey-error]')
    try {
      b.disabled = true
      const o = await (await fetch(b.dataset.passkeyLogin!, { credentials: 'same-origin' })).json()
      form.querySelector<HTMLInputElement>('[data-passkey-code]')!.value = JSON.stringify(await getPasskey(o))
      form.submit()
    } catch { if (err) err.hidden = false; b.disabled = false }
  }
  b.addEventListener('click', run)
  if (!form.querySelector('.err:not([hidden])')) run()
})

// Passkey beim Einladen anlegen: Antwort in ein verstecktes Feld, dann absenden
document.querySelectorAll<HTMLButtonElement>('[data-passkey-create]').forEach((b) => {
  b.addEventListener('click', async () => {
    const form = b.closest('form') as HTMLFormElement
    const err = document.querySelector<HTMLElement>('[data-passkey-error]')
    try {
      b.disabled = true
      const o = await (await fetch(b.dataset.passkeyCreate!, { method: 'POST', credentials: 'same-origin' })).json()
      const f = document.createElement('input'); f.type = 'hidden'; f.name = 'passkey'; f.value = JSON.stringify(await createPasskey(o))
      form.querySelectorAll<HTMLInputElement>('[required]').forEach((i) => (i.required = false))
      form.appendChild(f); form.submit()
    } catch { if (err) err.hidden = false; b.disabled = false }
  })
})
