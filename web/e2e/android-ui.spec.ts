import { test, expect, type Page } from "@playwright/test";
import { resolve, basename } from "node:path";

const sample = {
  ready: true,
  role: true,
  notifications: true,
  phoneAccess: true,
  started: true,
  paired: true,
  remote: false,
  local_pause: false,
  sub: 7,
  pace: 30,
  templates: [],
  preview: false,
  receipts: true,
  version: "0.3.0",
  name: "Office phone",
  last: "Now",
  lastAt: Date.now(),
  host: "https://example.invalid",
  sims: [
    { slot: 0, operator: "Ethio telecom", subscription: 7, signal: 4 },
    { slot: 1, operator: "Safaricom", subscription: 9, signal: 3 },
  ],
  battery: 89,
  temperature: 31,
  counts: {},
  recent: [],
  to: "",
  draft: "",
  dark: false,
  rows: [
    {
      id: 3,
      thread: 1,
      phone: "+12025550123",
      name: "Hana Bekele",
      body: '<img src=x onerror="alert(1)"> እሺ',
      date: Date.now(),
      type: 1,
      state: "RECEIVED",
      sub: 7,
      read: false,
    },
    {
      id: 2,
      thread: 2,
      phone: "+12025550124",
      name: "Dawit Alemu",
      body: "Confirmation",
      date: Date.now() - 30000,
      type: 5,
      state: "FAILED",
      sub: 9,
      parts: [{ sent: 4 }],
      retry: true,
    },
    {
      id: 1,
      thread: 3,
      phone: "+12025550125",
      name: "Meron",
      body: "Delivery",
      date: Date.now() - 60000,
      type: 2,
      state: "DELIVERED",
      sub: 7,
      parts: [{ sent: -1, delivery: 0 }],
      business: true,
    },
  ],
};
async function boot(page: Page, options = {}) {
  const errors: string[] = [];
  page.on("pageerror", (err) => errors.push(err.message));
  page.on("console", (msg) => {
    if (msg.type() === "error") errors.push(msg.text());
  });
  await page.setViewportSize({ width: 360, height: 740 });
  const url = "https://appassets.androidplatform.net/ui/";
  await page.route(url + "*", (route) =>
    route.fulfill({
      path: resolve(
        "../android/app/src/staging/assets/ui",
        basename(route.request().url()),
      ),
    }),
  );
  await page.goto(url + "index.html");
  await page.evaluate(
    (data) => {
      const channel = new MessageChannel();
      const w = window as any;
      w.commands = [];
      w.receiveFixture = (kind: string, value: any) =>
        channel.port1.postMessage(JSON.stringify({ kind, value }));
      channel.port1.onmessage = ({ data: raw }) => {
        const msg = JSON.parse(raw);
        w.commands.push(msg);
        if (msg.cmd === "init") w.receiveFixture("state", data);
        if (msg.cmd === "preview")
          w.receiveFixture("preview", {
            ...msg,
            count: 1,
            encoding: "Unicode",
          });
        if (msg.cmd === "queue")
          w.receiveFixture("queue", {
            jobs: [
              {
                name: "Appointments",
                id: 1,
                subscription: 7,
                segments: 1,
                campaign_id: 1,
              },
            ],
          });
        if (msg.cmd === "review")
          w.receiveFixture("review", [
            {
              id: 1,
              subscription: 7,
              phone: "+12025550123",
              body: "Monday appointment",
              segments: 1,
            },
          ]);
      };
      window.postMessage("init", location.origin, [channel.port2]);
    },
    { ...sample, ...options },
  );
  await page.locator("main").waitFor();
  return errors;
}
const command = (page: Page, cmd: string) =>
  page.evaluate(
    (c) => (window as any).commands.filter((m: any) => m.cmd === c),
    cmd,
  );
test("Android role onboarding and monitor mode", async ({ page }) => {
  const errors = await boot(page, {
    ready: false,
    role: false,
    paired: false,
    started: false,
    rows: [],
    name: "",
    host: "",
  });
  await page.getByText("Get started").click();
  await page.getByText("Continue in monitor mode").click();
  await page.getByText("Device pairing").click();
  await expect(page.getByLabel("Server address")).toBeVisible();
  expect(await command(page, "send")).toEqual([]);
  expect(errors).toEqual([]);
});
test("local SMS text stays inert and preview requires an explicit send", async ({
  page,
}) => {
  const errors = await boot(page);
  await expect(page.locator(".brand img")).toHaveAttribute(
    "src",
    "delivered.svg",
  );
  await expect(page.locator(".contact img")).toHaveCount(0);
  await expect(page.locator(".fab")).toHaveCSS(
    "background-color",
    "rgb(22, 40, 62)",
  );
  await page.getByPlaceholder("Search messages").fill("እሺ");
  await expect(page.locator(".contact:visible")).toHaveCount(1);
  await page.getByText("Hana Bekele").click();
  await page.getByText("Share business reply").click();
  await page.getByText("Cancel").click();
  expect(await command(page, "share")).toEqual([]);
  await page.getByLabel("Reply", { exact: true }).fill("አመሰግናለሁ");
  await page.getByLabel("Review message").click();
  await expect(page.getByText("Send this SMS?")).toBeVisible();
  expect(await command(page, "send")).toEqual([]);
  await page.getByText("Cancel").click();
  await page.getByText("Safaricom").click();
  await page.getByText("Review SMS").click();
  await page.getByText("Send SMS", { exact: true }).click();
  await expect
    .poll(() => command(page, "send"))
    .toEqual([
      {
        cmd: "send",
        to: "+12025550123",
        body: "አመሰግናለሁ",
        sub: 9,
        external: false,
      },
    ]);
  expect(errors).toEqual([]);
});
test("Android reports, retry drafts, theme and queue review", async ({
  page,
}) => {
  const errors = await boot(page);
  await page.getByText("Reports", { exact: true }).click();
  await page.getByText("Failed messages").click();
  await page.getByText("Dawit Alemu").click();
  await page.getByText("Create retry draft").click();
  await expect(page.getByLabel("SMS body")).toHaveValue("Confirmation");
  expect(await command(page, "send")).toEqual([]);
  await page.getByLabel("Back").click();
  for (let i = 0; i < 2; i++) await page.getByLabel("Back").click();
  await page.locator(".tabbar").getByText("Settings").click();
  await page.getByText("Appearance").click();
  await page.getByText("Dark", { exact: true }).click();
  await expect(page.locator("#app")).toHaveClass("dark");
  await page.getByLabel("Back").click();
  await page.locator(".tabbar").getByText("Campaigns").click();
  await page.getByText("Refresh queue").click();
  await page.getByText("Review 1 message").click();
  await expect(page.getByText("Monday appointment")).toBeVisible();
  expect(await command(page, "batch")).toEqual([]);
  await page.getByText("Send 1 message").click();
  await page.getByText("Pause batch").click();
  await page.getByText("Pause sending", { exact: true }).click();
  await expect.poll(() => command(page, "pause")).toHaveLength(1);
  expect(errors).toEqual([]);
});
