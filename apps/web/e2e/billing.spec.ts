import { expect, test } from "@playwright/test";

import { people } from "./support/people";
import { signIn } from "./support/session";

/**
 * Payments. PayPal itself is not reachable from the test run, so what is
 * checked here is everything around it: the administrator's settings, the
 * plan's PayPal field, and what a person sees on their billing page. The
 * subscription logic is covered, against a faked PayPal, by the plugin's tests.
 */
test.describe("Payments", () => {
  test("an administrator sets the grace period, and it is still there on reload", async ({ page }) => {
    await signIn(page, people.administrator);
    await expect(page).toHaveURL(/\/$/);
    await page.goto("/manage/billing");

    await expect(page.getByRole("heading", { name: "Payments (PayPal)" })).toBeVisible();
    const days = page.getByLabel("Grace period, in days");
    const before = await days.inputValue();

    await days.fill("21");
    await page.locator("section", { hasText: "Payments (PayPal)" }).getByRole("button", { name: "Save" }).click();
    await page.reload();
    await expect(page.getByLabel("Grace period, in days")).toHaveValue("21");

    // Put it back, so a later run starts from the same place.
    await page.getByLabel("Grace period, in days").fill(before);
    await page.locator("section", { hasText: "Payments (PayPal)" }).getByRole("button", { name: "Save" }).click();
    await page.reload();
    await expect(page.getByLabel("Grace period, in days")).toHaveValue(before);
  });

  test("a PayPal plan id that is not one is refused in plain words", async ({ page }) => {
    await signIn(page, people.administrator);
    await expect(page).toHaveURL(/\/$/);
    await page.goto("/manage/billing");

    const form = page.locator("section", { hasText: "New plan" });
    await form.getByLabel("Name").fill("E2E Bad PayPal");
    await form.getByLabel("Rank").fill("97");
    await form.getByLabel(/PayPal plan id/).fill("not-a-paypal-id");
    await form.getByRole("button", { name: "Create plan" }).click();

    await expect(page.getByText(/looks like P-/)).toBeVisible();
  });

  test("a signed-in person with no subscription sees that, and where to look", async ({ page }) => {
    await signIn(page, people.participant);
    await expect(page).toHaveURL(/\/my-training$/);
    await page.goto("/account/billing");

    await expect(page.getByRole("heading", { name: "Billing", exact: true })).toBeVisible();
    await expect(page.getByRole("heading", { name: "No subscription" })).toBeVisible();
    await expect(page.getByRole("link", { name: "See plans and pricing" })).toBeVisible();
    await expect(page.getByRole("button", { name: "Cancel subscription" })).toHaveCount(0);
  });

  test("the billing page is for signed-in people", async ({ page }) => {
    await page.goto("/account/billing");
    await expect(page).toHaveURL(/\/login$/);
  });

  test("coming back from PayPal with a subscription that is not yours is refused, not applied", async ({ page }) => {
    await signIn(page, people.participant);
    await expect(page).toHaveURL(/\/my-training$/);
    await page.goto("/account/billing?subscription_id=I-NOTMINE12345");

    await expect(page.getByText("We could not confirm that subscription with PayPal")).toBeVisible();
    await expect(page.getByRole("heading", { name: "No subscription" })).toBeVisible();
  });
});
