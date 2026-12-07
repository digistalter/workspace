import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

// Die Oberfläche wird vor dem Hochladen gebaut. Auf dem Webspace liegen nur fertige Dateien in public/build.
export default defineConfig({
  plugins: [vue()],
  base: '/build/',
  // public/ liegt schon im Wurzelverzeichnis der Domain und wird nicht nach build kopiert
  publicDir: false,
  build: {
    outDir: 'public/build',
    emptyOutDir: true,
    manifest: true,
    assetsInlineLimit: 0,
    rollupOptions: {
      input: {
        app: 'assets/app/main.ts',
        auth: 'assets/auth.ts',
      },
    },
  },
})
