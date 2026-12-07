<script setup lang="ts">
import { onMounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import { api, bytes, toast, when } from '../api'

interface St { cron: string | null; backup: string | null; backupSize: number | null; backupCount: number; https: boolean; diskFree: number | null; dbSize: number; admins: number; cronUrl: string; version: string }
const s = ref<St | null>(null)
onMounted(async () => { s.value = await api<St>('GET', '/api/admin/status') })
const cronOk = (iso: string | null) => !!iso && Date.now() - new Date(iso).getTime() < 10 * 60000
const copy = (t: string) => { navigator.clipboard?.writeText(t); toast('Adresse kopiert') }
const backupOk = (iso: string | null) => !!iso && Date.now() - new Date(iso).getTime() < 36 * 3600000
</script>

<template>
  <h2>Status &amp; Sicherung</h2>
  <div v-if="s" class="group">
    <div class="prow"><Icon name="repeat" /><div class="w">Automatische Aufgaben<small>zuletzt gelaufen {{ when(s.cron) }}</small></div><span class="pill" :class="cronOk(s.cron) ? 'ok' : 'bad'">{{ cronOk(s.cron) ? 'Läuft' : 'Gestört' }}</span></div>
    <div v-if="!cronOk(s.cron)" class="prow cronfix"><div class="w">Der Cronjob beim Anbieter muss diese Adresse jede Minute aufrufen:<div class="inp mono small cronurl"><span>{{ s.cronUrl }}</span><button class="ib" type="button" title="Kopieren" @click="copy(s.cronUrl)"><Icon name="copy" /></button></div></div></div>
    <div class="prow"><Icon name="archive" /><div class="w">Letzte Sicherung<small>{{ s.backup ? when(s.backup) + ' · ' + bytes(s.backupSize) + ' · ' + (s.backupCount === 1 ? '1 Sicherung' : s.backupCount + ' Sicherungen') + ' vorhanden' : 'noch keine' }}</small></div><span class="pill" :class="backupOk(s.backup) ? 'ok' : 'warn'">{{ backupOk(s.backup) ? 'Aktuell' : 'Fehlt' }}</span></div>
    <div class="prow"><Icon name="lock" /><div class="w">Sichere Verbindung (HTTPS)</div><span class="pill" :class="s.https ? 'ok' : 'warn'">{{ s.https ? 'Aktiv' : 'Aus' }}</span></div>
    <div class="prow"><Icon name="gear" /><div class="w">Version<small>{{ s.version || 'Entwicklungsstand' }}</small></div></div>
    <div class="prow"><Icon name="status" /><div class="w">Speicher<small>{{ bytes(s.diskFree) }} frei · Workspace-Daten {{ bytes(s.dbSize) }}</small></div></div>
  </div>
</template>
