import { expect, test } from "@playwright/test";

import { people } from "./support/people";
import { signIn } from "./support/session";
import { WordPress } from "./support/wordpress";

/**
 * Self sign-up. The link in the email carries a one-time key that only arrives
 * by mail (and is stored hashed), so making the account from it is covered by
 * the plugin's own tests; these check what a person can see: the door being
 * shut, an administrator opening it, the form, and the link being no good.
 */
test.describe("Signing up for an account", () => {
  let wordpress: WordPress;

  test.beforeAll(async () => {
    wordpress = await WordPress.asAdministrator();
  });

  test.afterAll(async () => {
    await wordpress.setSignupOpen(false);
  });

  test("while it is closed, the page says so and sign-in offers no way in", async ({ page }) => {
    await wordpress.setSignupOpen(false);

    await page.goto("/signup");
    await expect(page.getByRole("heading", { name: "Sign-up is not open" })).toBeVisible();

    await page.goto("/login");
    await expect(page.getByRole("link", { name: /Create an account/ })).toHaveCount(0);
  });

  test("an administrator opens it from Settings, and it can be closed again", async ({ page }) => {
    await wordpress.setSignupOpen(false);
    await signIn(page, people.administrator);
    await expect(page).toHaveURL(/\/$/);

    await page.goto("/manage/settings");
    await page.getByRole("button", { name: "Open sign-up" }).click();
    await expect(page.getByRole("button", { name: "Close sign-up" })).toBeVisible();

    await page.getByRole("button", { name: "Close sign-up" }).click();
    await expect(page.getByRole("button", { name: "Open sign-up" })).toBeVisible();
  });

  test("once open, sign-in links to it and the form asks for a link by email", async ({ page }) => {
    await wordpress.setSignupOpen(true);

    await page.goto("/login");
    await page.getByRole("link", { name: /Create an account/ }).click();
    await expect(page).toHaveURL(/\/signup$/);

    await page.getByLabel("Your name").fill("E2E Signup");
    await page.getByLabel("Email address").fill(`test+e2e-signup-${Date.now()}@example.test`);
    await page.getByRole("button", { name: "Send me the link" }).click();

    await expect(page.getByRole("heading", { name: "Check your email" })).toBeVisible();
    await expect(page.getByText("We have sent a link to confirm your address")).toBeVisible();
  });

  test("an address that is not one is refused in plain words", async ({ page }) => {
    await wordpress.setSignupOpen(true);

    await page.goto("/signup");
    // The browser would stop a malformed address first; this checks the server's answer.
    await page.locator("form").evaluate((form: HTMLFormElement) => {
      form.noValidate = true;
    });
    await page.getByLabel("Email address").fill("not an email");
    await page.getByRole("button", { name: "Send me the link" }).click();

    await expect(page.getByRole("alert").filter({ hasText: "does not look like an email" })).toBeVisible();
  });

  test("a confirmation link with nothing in it says so", async ({ page }) => {
    await page.goto("/verify-email");
    await expect(page.getByRole("heading", { name: "This link is not complete" })).toBeVisible();
  });

  test("a confirmation link that is no good is refused, and opening it alone does nothing", async ({ page }) => {
    await page.goto("/verify-email?key=notarealkeynotarealkeynotarealkey");
    await expect(page.getByRole("heading", { name: "Confirm your email" })).toBeVisible();

    await page.getByRole("button", { name: "Confirm my email" }).click();
    await expect(page.getByRole("alert").filter({ hasText: "expired or was already used" })).toBeVisible();
    await expect(page.getByRole("link", { name: "Start again" })).toBeVisible();
  });
});
