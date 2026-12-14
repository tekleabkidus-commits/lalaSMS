import { test, expect } from "@playwright/test";
import { randomUUID } from "node:crypto";
import { execFileSync } from "node:child_process";
test("sign-in identifies the timed-out step without resubmitting a password", async ({
  page,
}) => {
  let attempts = 0;
  await page.route("**/console/me", (route) => route.fulfill({ status: 401 }));
  await page.route("**/csrf", (route) => route.fulfill({ status: 504 }));
  await page.route("**/login", (route) => {
    attempts++;
    return route.fulfill({ status: 504 });
  });
  await page.goto("/");
  await page.getByLabel("Email address").fill("test@example.com");
  await page.getByLabel("Password", { exact: true }).fill(randomUUID());
  const submit = page.getByRole("button", { name: "Sign in" });
  await submit.click();
  await expect(page.getByRole("alert")).toContainText(
    "secure session timed out (504)",
  );
  expect(attempts).toBe(0);

  await page.route("**/csrf", (route) =>
    route.fulfill({ json: { token: "test" } }),
  );
  await submit.click();
  await expect(page.getByRole("alert")).toContainText(
    "Sign-in timed out (504)",
  );
  expect(attempts).toBe(1);
});

test("owner creates a tenant and tenant manages consent", async ({ page }) => {
  const email = randomUUID() + "@example.com",
    recipient = randomUUID() + "@example.com",
    password = randomUUID();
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
  run("artisan", "lala:owner", email);
  const button = (name: string) =>
    page.getByRole("button", { name, exact: true }).click();
  async function login(account: string) {
    await page.getByLabel("Email address").fill(account);
    await page.getByLabel("Password", { exact: true }).fill(password);
    await button("Sign in");
    await expect(page.getByRole("heading", { name: "Overview" })).toBeVisible();
  }
  await page.goto("/");
  await login(email);
  await button("Tenants");
  await button("Add tenant");
  const form = page.getByRole("dialog");
  await form.locator("[name=name]").fill("Tenant " + email);
  await form.locator("[name=email]").fill(recipient);
  await form.locator("[name=password]").fill(password);
  await button("Save");
  await expect(page.getByText("Tenant " + email)).toBeVisible();
  await button("Sign out");
  await login(recipient);
  await expect(page.getByRole("button", { name: "Tenants" })).toHaveCount(0);
  await button("Contacts");
  await button("Add contact");
  await form.locator("[name=phone]").fill("0911111111");
  await form.locator("[name=name]").fill("Ada");
  await button("Save");
  await button("Opt out");
  await form.locator("[name=source]").fill("Written request");
  await button("Save");
  await expect(form).toHaveCount(0);
  await button("Opt-outs");
  await expect(page.getByText("Written request")).toBeVisible();
  await page.setViewportSize({ width: 390, height: 844 });
  await button("Toggle menu");
  await expect(page.getByRole("heading", { name: "Opt-outs" })).toBeVisible();
});
