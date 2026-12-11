import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { fileURLToPath } from 'node:url'

// The bundle lands in public/console/, served by nginx without auth: it holds code, never data.
// The HTML is NOT this index.html: ConsoleController renders templates/admin/console.html.twig
// behind the admin login and reads .vite/manifest.json for the hashed file names.
export default defineConfig({
  plugins: [vue()],
  base: '/console/',
  build: {
    outDir: fileURLToPath(new URL('../../public/console', import.meta.url)),
    emptyOutDir: true,
    manifest: true,
    target: 'es2022',
    sourcemap: false,
  },
})
