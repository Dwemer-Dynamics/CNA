import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';

// Fixed output names: ui/index.php links assets/app.js and assets/app.css directly
// when no manifest is present, and a relative base lets the build run at any URL path.
export default defineConfig({
  base: './',
  json: { stringify: true },
  server: { fs: { allow: ['..'] } },
  build: {
    outDir: fileURLToPath(new URL('../ui/dist', import.meta.url)),
    emptyOutDir: true,
    manifest: true,
    target: 'es2022',
    chunkSizeWarningLimit: 4096,
    rollupOptions: {
      output: {
        entryFileNames: 'assets/app.js',
        chunkFileNames: 'assets/[name].js',
        assetFileNames: (asset) =>
          asset.names.some((name) => name.endsWith('.css')) ? 'assets/app.css' : 'assets/[name][extname]',
      },
    },
  },
});
