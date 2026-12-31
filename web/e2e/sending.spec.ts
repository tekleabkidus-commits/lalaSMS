import {
  expect,
  test,
  type APIRequestContext,
  type Page,
} from "@playwright/test";
import { execSync } from "node:child_process";
import { readFileSync } from "node:fs";

const shots = process.env.SHOTS;
const shot = async (page: Page, name: string) => {
  if (shots)
    await page.screenshot({ path: `${shots}/${name}.png`, fullPage: true });
};
const env = {
  ...process.env,
  DB_URL: "",
  DB_DATABASE: "lala_browser",
  APP_ENV: "testing",
  APP_CONFIG_CACHE: "bootstrap/cache/browser-only.php",
  CACHE_STORE: "array",
};

/** Stands in for the Android app. */
class Phone {
  token = "";
  held: any[] = [];
  results: any[] = [];
  sent: string[] = [];
  fail = 0;
  timer?: NodeJS.Timeout;
  constructor(
    private api: APIRequestContext,
    private model: string,
    private sims: [string, string][],
  ) {}
  async connect(username: string, password: string) {
    const r = await this.api.post("/api/phone/connect", {
      data: {
        username,
        password,
        install: this.model.padEnd(20, "x"),
        model: this.model,
      },
    });
    expect(r.status()).toBe(200);
    this.token = (await r.json()).token;
    await this.sync();
  }
  async sync() {
    const results = this.results.splice(0);
    const r = await this.api.post("/api/phone/sync", {
      headers: { Authorization: "Bearer " + this.token },
      data: {
        version: "1",
        battery: 82,
        charging: true,
        local_pause: false,
        default_app: true,
        results,
        sims: this.sims.map(([operator, mccmnc], i) => ({
          sub: i + 1,
          slot: i,
          operator,
          mccmnc,
          ready: true,
          signal: 4 - i,
        })),
      },
    });
    if (r.status() !== 200)
      throw Error("sync " + r.status() + (await r.text()));
    for (const j of (await r.json()).jobs) {
      if (!this.fail) this.sent.push(j.to);
      this.results.push({
        id: j.id,
        lease: j.lease,
        ...(this.fail
          ? { state: "failed", code: this.fail }
          : { state: "sent", code: -1 }),
      });
    }
  }
  run() {
    this.timer = setInterval(() => this.sync().catch(() => {}), 700);
  }
  stop() {
    clearInterval(this.timer);
  }
}

test("a tenant connects phones and sends to everyone", async ({
  page,
  playwright,
}) => {
  const errors: string[] = [];
  page.on("pageerror", (e) => errors.push(e.message));
  execSync("php artisan migrate:fresh --force", { cwd: "../backend", env });
  execSync("php artisan lala:bootstrap-owner", {
    cwd: "../backend",
    env: {
      ...env,
      LALA_BOOTSTRAP_EMAIL: "owner@example.com",
      LALA_BOOTSTRAP_PASSWORD: "platform password 1",
    },
  });
  const api = await playwright.request.newContext({
    baseURL: "http://127.0.0.1:8100",
    extraHTTPHeaders: { Accept: "application/json" },
  });
  const signIn = async (email: string, password: string) => {
    if (!(await page.getByLabel("Email").isVisible()))
      await page.getByRole("link", { name: "Login", exact: true }).click();
    await page.getByLabel("Email").fill(email);
    await page.getByLabel("Password").fill(password);
    await page.getByRole("button", { name: "Login", exact: true }).click();
  };

  await page.goto("/");
  await expect(page.getByRole("link", { name: "Download app" })).toBeVisible();
  await shot(page, "00-front");
  await page.getByRole("button", { name: "How-to video" }).click();
  await expect(page.locator("video")).toBeVisible();
  await expect
    .poll(() =>
      page.locator("video").evaluate((v: HTMLVideoElement) => v.readyState),
    )
    .toBeGreaterThan(0);
  await shot(page, "00-video");
  const [video] = await Promise.all([
    page.waitForEvent("download"),
    page
      .getByRole("dialog")
      .getByRole("link", { name: "Download video" })
      .click(),
  ]);
  expect(video.suggestedFilename()).toBe("LalaSMS how to install.mp4");
  await page.getByRole("button", { name: "Close" }).click();
  await signIn("owner@example.com", "not the password");
  await expect(page.getByRole("alert")).toHaveText(
    "Wrong email, password or code.",
  );
  await shot(page, "00-login");
  await signIn("owner@example.com", "platform password 1");
  await page.getByRole("button", { name: "New tenant" }).click();
  await page.getByLabel("Business name").fill("Yes Bet");
  await page.getByLabel("Owner's email").fill("yes@example.com");
  await page.getByLabel("Owner's password").fill("tenant password 1");
  await page.getByRole("button", { name: "Create tenant" }).click();
  await expect(page.getByText("yes@example.com")).toBeVisible();
  await shot(page, "01-tenants");
  await page.getByRole("link", { name: "Settings" }).click();
  await page.getByRole("button", { name: "Open registration" }).click();
  await page.getByLabel("New registration password").fill("OPEN SESAME");
  await page.getByRole("button", { name: "Save" }).click();
  await expect(page.locator(".code")).toHaveText("OPEN SESAME");
  await shot(page, "01-registration");
  await page.getByRole("button", { name: "Sign out" }).click();

  // A company makes its own account.
  await page.getByRole("link", { name: "Register", exact: true }).click();
  await page.getByLabel("Company name").fill("Selam Shop");
  await page.getByLabel("Email").fill("selam@example.com");
  await page.getByLabel("Your new password").fill("selam password 1");
  await page.getByLabel("Registration password").fill("guess");
  await page.getByRole("button", { name: "Create account" }).click();
  await expect(page.getByRole("alert")).toHaveText(
    "The registration password is not correct.",
  );
  await shot(page, "01-register");
  await page.getByLabel("Registration password").fill("OPEN SESAME");
  await page.getByRole("button", { name: "Create account" }).click();
  await expect(
    page.getByRole("heading", { name: "Connect your first phone" }),
  ).toBeVisible();
  await page.getByRole("link", { name: "Settings" }).click();
  await page.getByRole("button", { name: "Sign out" }).click();

  await signIn("yes@example.com", "tenant password 1");
  await expect(
    page.getByRole("heading", { name: "Connect your first phone" }),
  ).toBeVisible();
  await page.getByRole("button", { name: "Connect a phone" }).click();
  await page.getByRole("button", { name: "Connect a phone" }).click();
  const code = async (name: string) =>
    (await page.locator(".code", { hasText: name }).innerText())
      .replace(name, "")
      .trim();
  const username = await code("Username");
  const password = await code("Password");
  await shot(page, "02-connect");
  const a = new Phone(api, "Samsung A15", [
    ["Ethio telecom", "63601"],
    ["Safaricom Ethiopia", "63602"],
  ]);
  await a.connect(username, password);
  await expect(
    page.getByText("Samsung A15 is connected with 2 SIMs"),
  ).toBeVisible();
  const b = new Phone(api, "Tecno Spark 20", [["Ethio telecom", "63601"]]);
  const c = new Phone(api, "Redmi 13C", [["Safaricom Ethiopia", "63602"]]);
  await b.connect(username, password);
  await c.connect(username, password);
  a.run();
  b.run();
  c.run();
  await page.getByRole("button", { name: "Close" }).click();
  await expect(page.getByText("Redmi 13C")).toBeVisible();
  await shot(page, "03-phones");

  await page.getByRole("link", { name: "Numbers" }).click();
  await page.getByRole("button", { name: "New group" }).click();
  await page.getByLabel("Group name").fill("VIP players");
  const list = Array.from(
    { length: 180 },
    (_, i) => (i % 3 ? "09" : "07") + String(10000000 + i),
  );
  await page
    .getByLabel("Phone numbers")
    .fill(list.join("\n") + "\n0910000001\nhello");
  await expect(page.getByText("180 valid numbers")).toBeVisible();
  await shot(page, "04-group");
  await page.getByRole("button", { name: "Save 180 numbers" }).click();
  await expect(page.getByText("VIP players")).toBeVisible();

  await page.getByRole("button", { name: "Send SMS" }).click();
  await page
    .getByLabel("Message", { exact: true })
    .fill("ዛሬ ብቻ! 100 ብር ነፃ ቦነስ ይውሰዱ።");
  await expect(page.getByText("1 SMS per person")).toBeVisible();
  await page.getByRole("button", { name: /Only Ethio telecom/ }).click();
  await expect(page.getByRole("checkbox", { checked: true })).toHaveCount(2);
  await page.getByRole("button", { name: /All ready SIMs/ }).click();
  await expect(page.getByRole("checkbox", { checked: true })).toHaveCount(4);
  await shot(page, "05-send");
  await page.getByRole("button", { name: "Send to 180 numbers" }).click();
  await shot(page, "06-confirm");
  c.fail = 1; // This SIM ran out of balance.
  await page.getByRole("button", { name: "Send now" }).click();
  await expect(page.getByText(/a minute now/)).toBeVisible();
  await expect(page.getByText(/Check the SIM balance/).first()).toBeVisible({
    timeout: 20000,
  });
  await shot(page, "07-sending");
  await page.getByRole("link", { name: "Home" }).click();
  await expect(
    page.getByRole("heading", { name: "Needs attention" }),
  ).toBeVisible();
  await shot(page, "08-home");
  await page.goBack();
  await expect(page.getByText("Finished")).toBeVisible({ timeout: 40000 });
  await expect(page.getByRole("heading", { level: 1 })).toHaveText(
    "180 of 180 sent",
  );
  await shot(page, "09-finished");
  const everyone = [...a.sent, ...b.sent, ...c.sent];
  expect(everyone.length).toBe(180);
  expect(new Set(everyone).size).toBe(180);
  expect(c.sent.length).toBe(0);

  await page.getByRole("link", { name: "Settings" }).click();
  await page.getByRole("button", { name: "Stop at night" }).click();
  await expect(page.getByText("No SMS from")).toBeVisible();
  await page.getByRole("button", { name: "Send day and night" }).click();
  await expect(page.getByText("No SMS from")).toHaveCount(0);
  await shot(page, "10-settings");
  [a, b, c].forEach((p) => p.stop());

  await page.goto("/#/send");
  await page
    .getByLabel("Message", { exact: true })
    .fill("Your bonus is ready. Play today.");
  await page.getByRole("button", { name: "Save", exact: true }).click();
  await expect(page.getByText("Message saved")).toBeVisible();
  await page.getByRole("link", { name: "Reports" }).click();
  await expect(page.getByText("of 180 SMS sent")).toBeVisible();
  await expect(page.getByRole("cell", { name: "VIP players" })).toBeVisible();
  await shot(page, "11-reports");

  // The platform owner looks at everything and helps.
  await page.getByRole("link", { name: "Settings" }).click();
  await page.getByRole("button", { name: "Sign out" }).click();
  await signIn("owner@example.com", "platform password 1");
  await page.getByRole("link", { name: "Reports" }).click();
  await expect(page.getByRole("cell", { name: "Yes Bet" })).toBeVisible();
  await shot(page, "12-owner-reports");
  await page.getByLabel("Tenant", { exact: true }).selectOption("Yes Bet");
  await page.getByLabel("Contact group").selectOption("VIP players");
  await expect(page.getByText("of 180 SMS sent")).toBeVisible();
  await page.locator(".sendrow").click();
  await expect(page.getByRole("heading", { level: 1 })).toHaveText(
    "180 of 180 sent",
  );
  await page.getByRole("link", { name: "Messages" }).click();
  await expect(page.getByText("Your bonus is ready")).toBeVisible();
  await shot(page, "13-owner-messages");
  await page.getByRole("link", { name: "Problems" }).click();
  await expect(page.getByText("No phone connected")).toBeVisible();
  await shot(page, "14-owner-problems");
  await page.getByRole("link", { name: "Tenants" }).click();
  await page.getByRole("link", { name: /Selam Shop/ }).click();
  await page.getByRole("tab", { name: "Contact groups" }).click();
  await page.getByRole("button", { name: "New group" }).click();
  await page.getByLabel("Group name").fill("Customers");
  const [sample] = await Promise.all([
    page.waitForEvent("download"),
    page.getByRole("link", { name: "Sample Excel" }).click(),
  ]);
  expect(sample.suggestedFilename()).toBe("LalaSMS sample numbers.xlsx");
  await page.locator('input[type="file"]').setInputFiles({
    name: "sample.xlsx",
    mimeType:
      "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
    buffer: readFileSync(await sample.path()),
  });
  await expect(page.getByText("5 valid numbers")).toBeVisible();
  await expect(page.getByText("not valid")).toBeHidden();
  await shot(page, "15-new-group");
  await page.setViewportSize({ width: 390, height: 844 });
  await shot(page, "15-new-group-phone");
  await page.setViewportSize({ width: 1280, height: 800 });
  await page.locator('input[type="file"]').setInputFiles({
    name: "customers.csv",
    mimeType: "text/csv",
    buffer: Buffer.from("0911000001\n0911000002\n0711000003\n"),
  });
  await page.getByRole("button", { name: "Save 3 numbers" }).click();
  await expect(page.getByText("Customers")).toBeVisible();
  await shot(page, "15-owner-groups");
  const [file] = await Promise.all([
    page.waitForEvent("download"),
    page.getByRole("link", { name: "Download" }).click(),
  ]);
  expect(
    readFileSync(await file.path(), "utf8")
      .trim()
      .split("\n"),
  ).toEqual(["number", "251711000003", "251911000001", "251911000002"]);
  await page.getByRole("link", { name: /Customers/ }).click();
  await expect(page.getByText("0911 00 00 01")).toBeVisible();
  await page.getByRole("link", { name: "Numbers" }).click();
  await page.getByRole("button", { name: "Sign in to this account" }).click();
  await expect(page.getByText("You are in Selam Shop")).toBeVisible();
  await shot(page, "16-visiting");
  await page.getByRole("link", { name: "Numbers" }).click();
  await expect(page.getByText("Customers")).toBeVisible();
  await page.getByRole("button", { name: "Back to my account" }).click();
  await expect(page.getByRole("heading", { name: "Tenants" })).toBeVisible();
  if (shots) {
    await page.setViewportSize({ width: 390, height: 844 });
    for (const [path, name] of [
      ["settings", "o-settings"],
      ["", "o-tenants"],
      ["reports", "o-reports"],
      ["problems", "o-problems"],
      ["t/1", "o-tenant"],
      ["t/1/numbers", "o-groups"],
    ]) {
      await page.goto("/#/" + path);
      await page.waitForTimeout(900);
      expect(
        await page.evaluate(() => document.documentElement.scrollWidth),
      ).toBeLessThanOrEqual(390);
      await page.screenshot({ path: `${shots}/${name}.png` });
    }
    await page.setViewportSize({ width: 1280, height: 800 });
  }
  await page.goto("/#/settings");
  await page.getByRole("button", { name: "Sign out" }).click();
  if (shots) {
    await page.setViewportSize({ width: 390, height: 844 });
    for (const [path, name] of [
      ["", "f-front"],
      ["login", "f-login"],
      ["register", "f-register"],
    ]) {
      await page.goto("/#/" + path);
      await page.waitForTimeout(500);
      expect(
        await page.evaluate(() => document.documentElement.scrollWidth),
      ).toBeLessThanOrEqual(390);
      await page.screenshot({ path: `${shots}/${name}.png`, fullPage: true });
    }
    await page.goto("/#/");
  }
  await signIn("yes@example.com", "tenant password 1");
  await expect(
    page.getByRole("link", { name: "Send", exact: true }),
  ).toBeVisible();
  if (shots) {
    await page.setViewportSize({ width: 390, height: 844 });
    for (const [path, name] of [
      ["", "m-home"],
      ["send", "m-send"],
      ["phones", "m-phones"],
      ["reports", "m-reports"],
      ["reports/1", "m-report"],
      ["numbers", "m-numbers"],
    ]) {
      await page.goto("/#/" + path);
      await page.waitForTimeout(900);
      expect(
        await page.evaluate(() => document.documentElement.scrollWidth),
      ).toBeLessThanOrEqual(390);
      await page.screenshot({
        path: `${shots}/${name}.png`,
        fullPage: name === "m-send",
      });
    }
  }
  expect(errors).toEqual([]);
});
