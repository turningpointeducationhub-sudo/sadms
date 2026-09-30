import react from '@vitejs/plugin-react';
import path from 'node:path';
import { defineConfig } from 'vite';

export default defineConfig({
  plugins: [react()],
  resolve: {
    alias: {
      '@': path.resolve(__dirname, './src'),
      // The shared package is consumed as TypeScript source, so a change to a
      // contract shows up in both apps immediately with no build step.
      '@sfa/shared': path.resolve(__dirname, '../../packages/shared/src/index.ts'),
    },
  },
  server: {
    port: 5173,
    /*
     * Bind every interface, not just localhost.
     *
     * Vite's default is loopback-only, so the dev server is invisible to other
     * devices on the network — the API already listens on all interfaces, which
     * makes the failure look like a CORS or config problem rather than a
     * binding one. Set here rather than passed as `--host` because the flag has
     * to survive two levels of npm workspace forwarding, and silently does not.
     */
    host: true,
    strictPort: true,
  },
  build: {
    outDir: 'dist',
    sourcemap: true,
    rollupOptions: {
      output: {
        /*
         * Split the heavy, rarely-changing dependencies that the entry module
         * genuinely needs eagerly (App.tsx constructs the QueryClient and
         * mounts BrowserRouter at module scope) into their own vendor
         * chunks, so an application change does not invalidate them in
         * users' caches.
         *
         * recharts is deliberately NOT listed here any more. Every page that
         * uses it (Dashboard, Reports) is now behind React.lazy(), so it is
         * only ever a dependency of a dynamic import, never of the eager
         * entry — Vite's own dynamic-import chunking already gives it its
         * own chunk, fetched only when one of those pages actually renders.
         * Naming it in manualChunks defeated that: Vite unconditionally
         * <link rel="modulepreload">s every manualChunks-declared chunk from
         * index.html, which put the ~114KB gzipped chart library back on
         * every load — including a Retailer's, who never sees a chart.
         */
        manualChunks: {
          react: ['react', 'react-dom', 'react-router-dom'],
          query: ['@tanstack/react-query', 'axios'],
        },
      },
    },
  },
});
