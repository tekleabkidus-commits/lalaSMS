import { expect, test } from "@playwright/test";
import { randomUUID, randomInt } from "node:crypto";
import { execFileSync } from "node:child_process";

test("tenant enrolls a gateway and schedules independent messages in a named campaign", async ({
  page,
  request,
}) => {
  const platform = randomUUID() + "@example.invalid";
  const tenant = randomUUID() + "@example.invalid";
  const password = randomUUID();
  const device = "Office " + randomUUID().slice(0, 8);
  const sender = "+1202" + randomInt(1000000, 9999999);
  const run = (...args: string[]) =>
    execFileSync("php", args, {
      cwd: "../backend",
      env: {
        ...process.env,
        APP_ENV: "testing",
        DB_URL: "",
        DB_DATABASE: "lala_browser",
        APP_CONFIG_CACHE: "bootstrap/cache/browser-only.php",
        QUEUE_CONNECTION: "sync",
        CACHE_STORE: "array",
      },
      input: password + "\n",
    });
  run("artisan", "migrate", "--force");
  run("artisan", "lala:owner", platform);
  const dialog = page.getByRole("dialog");
  const button = (name: string) =>
    page.getByRole("button", { name, exact: true }).click();
  async function login(email: string) {
    await page.getByLabel("Email address").fill(email);
    await page.getByLabel("Password", { exact: true }).fill(password);
    await button("Sign in");
    await expect(page.getByRole("heading", { name: "Overview" })).toBeVisible();
  }
  const fill = (name: string, value: string) =>
    dialog.locator("[name=" + name + "]").fill(value);
  await page.goto("/");
  await login(platform);
  await button("Devices");
  await expect(page.getByRole("button", { name: "Enroll device" })).toHaveCount(
    0,
  );
  await button("Tenants");
  await button("Add tenant");
  await fill("name", "Office " + randomUUID().slice(0, 8));
  await fill("email", tenant);
  await fill("password", password);
  await button("Save");
  await expect(dialog).toHaveCount(0);
  await button("Sign out");
  await login(tenant);
  await button("Campaigns");
  await button("New campaign");
  await expect(dialog.locator("input,select,textarea")).toHaveCount(1);
  await fill("name", "Appointment reminders");
  await button("Create campaign");
  await expect(page.getByText("No messages yet")).toBeVisible();
  await button("Add message");
  await expect(page.getByText(/No approved sender/)).toBeVisible();
  await expect(page.getByRole("button", { name: "Save draft" })).toBeDisabled();

  await button("Devices");
  await button("Enroll device");
  await fill("name", device);
  await button("Save");
  const details = await dialog.locator("pre").innerText();
  expect(details).toContain(new URL(page.url()).origin);
  const code = details.trim().split("\n").pop();
  await button("Done");
  const pairing = await request.post("/api/gateway/enroll", { data: { code } });
  expect(pairing.ok()).toBeTruthy();
  const { credential } = await pairing.json();
  const sync = await request.post("/api/gateway/heartbeat", {
    headers: { Authorization: "Bearer " + credential },
    data: {
      version: "0.3.0",
      battery: 80,
      charging: false,
      local_pause: true,
      sims: [{ slot: 0, operator: "Test network", subscription: 7 }],
    },
  });
  expect(sync.ok()).toBeTruthy();
  await button("SIM cards");
  await expect(page.getByText("Test network")).toBeVisible();
  await expect(page.getByRole("button", { name: "Set policy" })).toHaveCount(0);
  await button("Sign out");
  await login(platform);
  await button("SIM cards");
  await page
    .getByRole("row")
    .filter({ hasText: device })
    .getByText("Set policy")
    .click();
  await expect(dialog.getByText(/automatically/)).toBeVisible();
  await fill("phone", sender);
  await fill("per_minute", "1");
  await fill("evidence", "Test fixture");
  await button("Save");
  await expect(page.getByText(sender)).toBeVisible();
  await button("Sign out");
  await login(tenant);

  await button("Contacts");
  await button("Add contact");
  await fill("name", "Hana");
  await fill("phone", "0911111111");
  await fill("group_name", "Appointments");
  await button("Save");
  await button("Record consent");
  await fill("source", "Test consent");
  await button("Save");
  await expect(dialog).toHaveCount(0);
  await button("Campaigns");
  await button("Open campaign");
  await button("Add message");
  const chooseSender = () =>
    page
      .locator("[name=assignment_id]")
      .selectOption({ label: sender + " · Test network" });
  await chooseSender();
  await page.getByLabel("Registered numbers").fill("0911111111");
  await page
    .locator("[name=body]")
    .fill("Hello {{name}}, your appointment is confirmed.");
  await expect(page.getByText(/GSM-7/)).toBeVisible();
  await button("Save draft");
  await expect(page.getByText("Draft", { exact: true })).toHaveCount(1);
  await button("Add message");
  await chooseSender();
  await button("Contact group");
  await page.locator("[name=group_name]").selectOption("Appointments");
  await page.locator("[name=body]").fill("Please arrive 10 minutes early.");
  await page.locator("[name=scheduled_at]").fill("2035-05-01T08:30");
  await button("Save draft");
  await expect(page.getByText("Draft", { exact: true })).toHaveCount(2);
  const followUp = page
    .locator(".campaign-send")
    .filter({ hasText: "Please arrive" });
  await followUp.getByText("Approve").click();
  await button("Confirm");
  await expect(followUp.getByText("Scheduled")).toBeVisible();
  await expect(page.getByText("Draft", { exact: true })).toHaveCount(1);
  await followUp.getByText("View recipients").click();
  await expect(page.getByText("Hana", { exact: true })).toBeVisible();
  await expect(page.locator("tbody tr")).toHaveCount(1);
  await button("Back to campaign");
  await expect(page.locator(".campaign-send")).toHaveCount(2);
  await button("All campaigns");
  await expect(page.locator("tbody tr")).toHaveCount(1);
  await button("Appointment reminders");
  await page.setViewportSize({ width: 390, height: 844 });
  await button("Toggle menu");
  await button("Add message");
  await expect(page.locator(".composer")).toBeVisible();
  expect(
    await page.evaluate(() => document.documentElement.scrollWidth),
  ).toBeLessThanOrEqual(390);
});
