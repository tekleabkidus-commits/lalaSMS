# Web console

Run `npm ci` then `npm run dev -- --host 127.0.0.1` alongside [the Laravel API](../README.md). Vite proxies same-origin requests to port 8100. Run `npm test`, `npm run build` and `npm run e2e`. Browser tests launch separate servers and require the isolated lala_browser database. Search and CSV export operate on the current page.
