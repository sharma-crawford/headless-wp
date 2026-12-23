import { expect, test } from "@playwright/test";

import { people } from "./support/people";
import { signIn } from "./support/session";
import { WordPress } from "./support/wordpress";

/**
 * CLE credit is the exception: a programme carries none until its author says
 * so, and until then nothing about credit is asked for or shown.
 */
test.describe("CLE credit", () => {
  let wordpress: WordPress;
  let programme: { id: number; title: string };

  test.beforeAll(async () => {
    wordpress = await WordPress.asAdministrator();
    programme = await wordpress.createNode("pcle_program", "E2E CLE Programme");
  });

  test.afterAll(async () => {
    await wordpress.deleteNode(programme.id, true);
  });

  test("is off until the author turns it on, and off again hides it", async ({ page }) => {
    await signIn(page, people.instructor);
    await expect(page).toHaveURL(/\/$/);
    await page.goto(`/manage/builder/programs/${programme.id}?tab=details`);

    const section = page.locator("section", { hasText: "CLE credit" });
    const applies = page.getByLabel("CLE credit applies to this programme");
    await expect(applies).not.toBeChecked();
    await expect(section.getByRole("button", { name: "Save hours" })).toHaveCount(0);

    await applies.check();
    await section.getByRole("button", { name: "Save", exact: true }).click();
    await expect(section.getByRole("button", { name: "Save hours" })).toBeVisible();

    await applies.uncheck();
    await section.getByRole("button", { name: "Save", exact: true }).click();
    await expect(section.getByRole("button", { name: "Save hours" })).toHaveCount(0);
  });
});
