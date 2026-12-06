import { defineConfig } from 'vite';
import path from 'node:path';

export default defineConfig({
  root: path.resolve('public'),
  base: '/assets/build/',
  publicDir: false,
  build: {
    outDir: path.resolve('public/assets/build'),
    emptyOutDir: true,
    manifest: true,
    rollupOptions: {
      input: {
        style: path.resolve('public/assets/css/style.css'),
        main: path.resolve('public/assets/js/core/main.js'),
        adminDashboard: path.resolve('public/assets/js/admin-dashboard.js'),
        chartTheme: path.resolve('public/assets/js/chart-theme.js'),
        csrf: path.resolve('public/assets/js/csrf.js'),
        realtime: path.resolve('public/assets/js/realtime.js'),
        notifications: path.resolve('public/assets/js/notifications.js'),
      },
    },
  },
});
