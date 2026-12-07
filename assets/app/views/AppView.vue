<script setup lang="ts">
import { computed } from 'vue'
import Icon from '../components/Icon.vue'
import { state, toast } from '../api'
import { install, platform, pwa } from '../pwa'

// Als App installieren: mit Knopf, wo der Browser es erlaubt (Chrome, Edge, Android), sonst in wenigen Schritten.
// Deinstallieren lässt kein Browser per Knopf zu; dafür stehen die Schritte des jeweiligen Systems da.
const os = platform()
// Volle Fläche wie auf dem iPhone, abgerundet per CSS
const icon = computed(() => (document.querySelector('link[rel="apple-touch-icon"]') as HTMLLinkElement | null)?.href ?? '')
const status = computed(() => (pwa.app ? 'Läuft als App' : pwa.installed ? 'Auf diesem Gerät installiert' : 'Eigenes Fenster und eigenes Symbol, startet wie jedes Programm'))

async function go() { if (await install()) toast('Installiert') }

const steps = computed<string[] | null>(() => {
  if (pwa.app || pwa.installed || pwa.prompt) return null
  if (os === 'ios') return ['Tippe in Safari auf <b>Teilen</b>.', 'Wähle <b>Zum Home-Bildschirm</b>.', 'Tippe auf <b>Hinzufügen</b>.']
  if (os === 'mac-safari') return ['Wähle in der Menüleiste <b>Ablage</b>.', 'Klicke auf <b>Zum Dock hinzufügen …</b>', 'Bestätige mit <b>Hinzufügen</b>.']
  if (os === 'android') return ['Öffne das Menü des Browsers.', 'Wähle <b>App installieren</b> oder <b>Zum Startbildschirm hinzufügen</b>.']
  if (os === 'firefox') return null
  return ['Öffne das Menü des Browsers.', 'Wähle in Chrome <b>Streamen, speichern und teilen</b> und dann <b>Seite als App installieren</b>, in Edge <b>Apps</b> und dann <b>Diese Website als App installieren</b>.']
})
const remove = computed(() => {
  if (os === 'ios') return 'Halte das Symbol auf dem Home-Bildschirm gedrückt und wähle <b>App entfernen</b>.'
  if (os === 'android') return 'Halte das Symbol gedrückt und wähle <b>Deinstallieren</b>.'
  if (os === 'mac-safari') return 'Ziehe die App aus dem Dock und lege sie im Finder unter <b>Programme</b> in den Papierkorb.'
  return 'Öffne in der App oben rechts das Menü und wähle <b>Deinstallieren</b>.'
})
</script>

<template>
  <h2>App</h2>
  <div class="group">
    <div class="prow">
      <img class="appic" :src="icon" alt="" />
      <div class="w">{{ state.workspace }}<small>{{ status }}</small></div>
      <button v-if="pwa.prompt && !pwa.app" type="button" class="btn sug" @click="go"><Icon name="download" /> Installieren</button>
      <span v-else-if="pwa.app || pwa.installed" class="pill ok"><Icon name="check" /> Installiert</span>
    </div>
  </div>

  <template v-if="steps">
    <div class="gt">Installieren</div>
    <div class="group">
      <div v-for="(s, i) in steps" :key="i" class="prow"><span class="stepn">{{ i + 1 }}</span><div class="w" v-html="s"></div><Icon v-if="os === 'ios' && i === 0" name="share" /></div>
    </div>
  </template>
  <div v-else-if="os === 'firefox' && !pwa.app && !pwa.installed" class="group">
    <div class="prow"><div class="w">Firefox kann den Workspace nicht als App installieren<small>Öffne ihn dafür in Chrome oder Edge, auf dem Mac auch in Safari.</small></div></div>
  </div>

  <div class="gt">Deinstallieren</div>
  <div class="group">
    <div class="prow"><div class="w"><span v-html="remove"></span><small>Deine Daten bleiben im Workspace.</small></div></div>
  </div>
</template>
