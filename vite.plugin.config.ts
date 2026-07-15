import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// Single-file ESM lib build. React / ReactDOM and the host-provided @vctrs/plugin-ui
// client kit come from the host at runtime (externalised, never bundled). axios (the
// kit's transitive dep) is bundled inline so the extracted plugin ships one self-
// contained dist/entry.js with only host-resolved bare imports.
export default defineConfig({
  plugins: [react()],
  build: {
    lib: {
      entry: 'ui/entry.tsx',
      formats: ['es'],
      fileName: () => 'entry.js',
    },
    outDir: 'dist',
    emptyOutDir: true,
    rollupOptions: {
      external: ['react', 'react-dom', 'react-dom/client', /^@vctrs\/plugin-ui/],
    },
  },
});
