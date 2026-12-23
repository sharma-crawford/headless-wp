import { expect, test } from "@playwright/test";

import { people } from "./support/people";
import { signIn } from "./support/session";

/**
 * The subscribers-by-month report: who may see it, and that it downloads. The
 * counting itself is covered by the plugin's tests, which write a known
 * history and check each month.
 */
test.describe("Subscriber report", () => {
  test("an administrator sees it and can download it", async ({ page }) => {
    await signIn(page, people.administrator);
    await expect(page).toHaveURL(/\/$/);
    await page.goto("/manage/reports/subscribers");

    await expect(page.getByRole("heading", { name: "Subscribers", exact: true })).toBeVisible();
    await expect(page.getByText("Download CSV")).toBeVisible();

    const csv = await page.request.get("/manage/reports/subscribers/csv");
    expect(csv.status()).toBe(200);
    expect(csv.headers()["content-type"]).toContain("text/csv");
    expect(await csv.text()).toMatch(/^Month,Active subscribers,Paying via PayPal,Granted by hand,Started,Ended/);
  });

  test("Billing leads to it", async ({ page }) => {
    await signIn(page, people.administrator);
    await expect(page).toHaveURL(/\/$/);
    await page.goto("/manage/billing");
    await page.getByText("Subscribers by month").click();
    await expect(page).toHaveURL(/\/manage\/reports\/subscribers$/);
  });

  test("a participant is refused, the page and the file both", async ({ page }) => {
    await signIn(page, people.participant);
    await expect(page).toHaveURL(/\/my-training$/);

    await page.goto("/manage/reports/subscribers");
    await expect(page.getByRole("heading", { name: "This report is an administrator's" })).toBeVisible();

    const csv = await page.request.get("/manage/reports/subscribers/csv");
    expect(csv.status()).toBe(403);
  });

  test("it is for signed-in people", async ({ page }) => {
    await page.goto("/manage/reports/subscribers");
    await expect(page).toHaveURL(/\/login$/);
  });
});
