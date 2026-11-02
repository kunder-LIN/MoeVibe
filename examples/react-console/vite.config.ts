import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import { fileURLToPath } from 'node:url';
export default defineConfig({ plugins: [react()], resolve: { alias: { '@moevibe/site-bridge-react': fileURLToPath(new URL('../../packages/react/src/index.tsx', import.meta.url)) } }, server: { host: '127.0.0.1', proxy: { '/api': { target: 'http://127.0.0.1:3333', changeOrigin: false } } } });
