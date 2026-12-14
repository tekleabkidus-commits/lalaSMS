import { defineConfig } from "vite";
import tailwindcss from "@tailwindcss/vite";
export default defineConfig({
  plugins: [tailwindcss()],
  server: {
    proxy: {
      "^/(console|csrf|login|logout|forgot|reset|api)(/|$|\\?)":
        "http://127.0.0.1:8100",
    },
  },
});
