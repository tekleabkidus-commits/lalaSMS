import { defineConfig } from "@playwright/test";
export default defineConfig({
  testDir: "./e2e",
  workers: 1,
  timeout: 120000,
  use: {
    baseURL: "http://127.0.0.1:5173",
    launchOptions: { executablePath: process.env.CHROMIUM_PATH },
  },
  webServer: [
    {
      command: "cd ../backend && PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8100 -t public",
      url: "http://127.0.0.1:8100/up",
      env: {
        APP_ENV: "testing",
        DB_URL: "",
        DB_DATABASE: "lala_browser",
        APP_CONFIG_CACHE: "bootstrap/cache/browser-only.php",
        CACHE_STORE: "array",
        SESSION_DRIVER: "database",
        QUEUE_CONNECTION: "sync",
      },
    },
    {
      command: "npm run dev -- --host 127.0.0.1 --strictPort",
      url: "http://127.0.0.1:5173",
    },
  ],
});
