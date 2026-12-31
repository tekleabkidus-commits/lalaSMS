import { defineConfig } from "vite";
export default defineConfig({
  server: {
    proxy: {
      "^/(console|csrf|login|logout|register|forgot|reset|api|app)(/|$|\\?)":
        "http://127.0.0.1:8100",
    },
  },
});
