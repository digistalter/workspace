// Rundgang nach der ersten Anmeldung: hebt einen Bereich hervor, daneben eine Karte mit einem Satz
import { api, state } from './api'

export interface Step { path: string; sel: string; nsel?: string; msel?: string; mx?: string; mw?: number; up?: string; t: string; x: string; nt?: string; nx?: string; admin?: boolean; wide?: boolean; team?: boolean; single?: Partial<Step> }
export const STEPS: Step[] = [
  { path: '/kalender', sel: '.rail', t: 'Willkommen im Workspace', x: 'Links wechselst du zwischen den Bereichen.' },
  { path: '/kalender', sel: '.week .grid', nsel: '.fab', t: 'Woche', x: 'Klick auf eine freie Stelle legt einen Eintrag an. Ziehen verschiebt ihn.', nt: 'Kalender', nx: 'Hier legst du einen neuen Eintrag an.' },
  { path: '/kalender', sel: '.week .dh', nsel: '.agenda .ad', t: 'Homeoffice', x: 'Fahr über einen Tag, um Homeoffice einzutragen.', nx: 'Tipp neben einem Tag auf das Haus, um Homeoffice einzutragen.' },
  { path: '/kalender', sel: '.calside', msel: '.sidetoggle', wide: true, t: 'Seitenleiste', x: 'Hier blendest du die Kalender der anderen, Geburtstage und Feiertage ein und aus.', mx: 'Hier öffnest du die Seitenleiste: Kalender der anderen, Geburtstage und Feiertage ein- und ausblenden.',
    single: { x: 'Hier blendest du Geburtstage und Feiertage ein und aus.', mx: 'Hier öffnest du die Seitenleiste: Geburtstage und Feiertage ein- und ausblenden.' } },
  { path: '/mail', sel: '[data-tour="accounts"]', nsel: '.hb .ib', msel: '.hb .ib', mw: 1180, mx: 'Über das Menü oben links wechselst du Ordner und Postfächer.', t: 'E-Mail-Konten', x: 'Hier wechselst du zwischen deinen Postfächern oder fügst ein neues hinzu.', nx: 'Über das Menü oben links wechselst du Ordner und Postfächer.' },
  { path: '/mail', sel: '[data-tour="compose"]', nsel: '.fab', msel: '.hcompose', mw: 1180, t: 'Neue E-Mail', x: 'Beim Schreiben schlägt der Workspace Empfänger aus deinen Kontakten vor.' },
  { path: '/kontakte', sel: '.chead', t: 'Kontakte', x: 'Personen, mit denen du schreibst, landen von selbst hier. Mit „Für alle im Workspace“ teilst du einen Kontakt.', single: { x: 'Personen, mit denen du schreibst, landen von selbst hier.' } },
  { path: '/notizen', sel: '.notes .clist', t: 'Notizen', x: 'Private Notizen für dich oder geteilte fürs Team. Gespeichert wird beim Schreiben.', single: { x: 'Deine Notizen. Gespeichert wird beim Schreiben.' } },
  { path: '/einstellungen/kalender', sel: '.page', t: 'Einstellungen', x: 'Arbeitstage, Urlaubstage und Erinnerungen stellst du hier ein.' },
  { path: '/einstellungen/workspace', sel: '.seats', t: 'Dein Team', x: 'Hier lädst du die anderen in den Workspace ein.', admin: true, team: true },
  { path: '/einstellungen/workspace', sel: '.page [data-holiday]', up: '.group', t: 'Feiertage', x: 'Hier stellst du das Bundesland für die Feiertage ein.', admin: true },
]
export const narrow = () => window.matchMedia('(max-width: 760px)').matches
export const medium = (w = 1100) => !narrow() && window.matchMedia(`(max-width: ${w}px)`).matches
export const steps = () => STEPS.filter((s) => (!s.admin || state.me.role === 'admin') && (!s.wide || !narrow()) && (!s.team || !state.single)).map((s) => (state.single && s.single ? { ...s, ...s.single } : s))

export function startTour() { state.tour = 0 }
export async function endTour() {
  state.tour = null
  if (!state.me.tourSeen) { state.me.tourSeen = true; await api('POST', '/api/account/tour') }
}
