import { expect, test } from "@playwright/test";

import { people } from "./support/people";
import { openAccountMenu } from "./support/header";
import { signIn } from "./support/session";
import { WordPress } from "./support/wordpress";

test.describe("What each role is offered", () => {
  test("a participant is offered their training and nothing else", async ({
    page,
  }) => {
    await signIn(page, people.participant);

    const menu = await openAccountMenu(page);
    await expect(menu.getByRole("menuitem", { name: "My Training" })).toBeVisible();
    await expect(menu.getByRole("menuitem", { name: "Manage" })).toHaveCount(0);
  });

  test("an instructor is offered Manage, without the business pages", async ({ page }) => {
    await signIn(page, people.instructor);
    await page.goto("/manage/reports");

    const menu = await openAccountMenu(page);
    await expect(menu.getByRole("menuitem", { name: "Manage" })).toBeVisible();
    await page.keyboard.press("Escape");

    const sidebar = page.getByRole("navigation", { name: "Manage" });
    await expect(sidebar.getByRole("link", { name: "Build" })).toBeVisible();
    await expect(sidebar.getByRole("link", { name: "Reports" })).toHaveAttribute("aria-current", "page");
    for (const name of ["Billing", "Settings", "Subscribers"]) {
      await expect(sidebar.getByRole("link", { name })).toHaveCount(0);
    }
    /* Administration is WordPress, and teaching does not grant it. */
    await expect(sidebar.getByRole("link", { name: /Administration/ })).toHaveCount(0);
  });

  test("an administrator is offered the business pages and WordPress too", async ({ page }) => {
    await signIn(page, people.administrator);
    await page.goto("/manage/reports");

    const sidebar = page.getByRole("navigation", { name: "Manage" });
    for (const name of ["Billing", "Settings", "Subscribers", /Administration/]) {
      await expect(sidebar.getByRole("link", { name })).toBeVisible();
    }
  });

  test("the old addresses still arrive", async ({ page }) => {
    await signIn(page, people.administrator);
    await expect(page).toHaveURL(/\/$/);

    for (const [from, to] of [["/people", "/manage/people"], ["/plans", "/manage/billing"], ["/reports/subscribers", "/manage/reports/subscribers"]]) {
      await page.goto(from);
      await expect(page).toHaveURL(new RegExp(`${to}$`));
    }
  });
});

test.describe("The three views of one programme", () => {
  test("the cohort report reaches the builder and comes back", async ({
    page,
  }) => {
    const wordpress = await WordPress.asAdministrator();
    const programme = await wordpress.firstProgramme();

    await signIn(page, people.instructor);
    await page.goto(`/manage/reports/${programme.id}`);

    /*
     * The same programme has three screens, and until they were linked an
     * instructor reading a report had to return to the menu and find the
     * programme again by name.
     */
    await page.getByRole("button", { name: "Open in builder" }).click();
    await expect(page).toHaveURL(new RegExp(`/manage/builder/programs/${programme.id}$`));

    await page.getByRole("button", { name: "Cohort report" }).click();
    await expect(page).toHaveURL(new RegExp(`/manage/reports/${programme.id}$`));
  });

  test("the cohort report reaches the participant's view", async ({ page }) => {
    const wordpress = await WordPress.asAdministrator();
    const programme = await wordpress.firstProgramme();

    await signIn(page, people.instructor);
    await page.goto(`/manage/reports/${programme.id}`);

    await page.getByRole("button", { name: "View as participant" }).click();
    await expect(page).toHaveURL(new RegExp(`/programs/${programme.id}$`));
  });
});
