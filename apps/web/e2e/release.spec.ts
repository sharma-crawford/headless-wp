import { expect, test } from "@playwright/test";

import { people } from "./support/people";
import { signIn } from "./support/session";
import { WordPress } from "./support/wordpress";

/**
 * Scheduled release: an author holds a module until a date, the participant
 * sees "Coming soon" with that date and nothing of the module, and clearing
 * the date opens it.
 */
test.describe("Scheduled release", () => {
  let wordpress: WordPress;
  let programme: { id: number; title: string };
  let unit: { id: number };
  let held: { id: number; title: string };
  let participantEmail: string;

  test.beforeAll(async () => {
    wordpress = await WordPress.asAdministrator();
    programme = await wordpress.createNode("pcle_program", "E2E Release Programme");
    unit = await wordpress.createNode("pcle_unit", "E2E Release Unit", programme.id);
    await wordpress.createNode("pcle_module", "E2E Open Module", unit.id);
    held = await wordpress.createNode("pcle_module", "E2E Held Module", unit.id);

    const tree = await wordpress.tree(programme.id);
    for (const node of tree.children![0].children!) {
      await wordpress.updateNode(node.id, {
        body: node.id === held.id ? "The held lesson text." : "The open lesson text.",
        status: "publish",
      });
    }
    await wordpress.updateNode(unit.id, { status: "publish" });
    await wordpress.updateNode(programme.id, { status: "publish" });

    participantEmail = await wordpress.emailOf(people.participant.username);
    await wordpress.enrol(programme.id, participantEmail);
  });

  test.afterAll(async () => {
    await wordpress.remove(programme.id, participantEmail);
    await wordpress.deleteNode(programme.id, true);
  });

  test("an author holds a module until a date", async ({ page }) => {
    await signIn(page, people.instructor);
    // Signing in lands on the front door; go on only once it has, or its redirect can land after us.
    await expect(page).toHaveURL(/\/$/);
    await page.goto(`/manage/builder/nodes/${held.id}`);

    // A date three days out, in the form's own "site clock" format.
    const when = new Date(Date.now() + 3 * 24 * 3600 * 1000);
    const pad = (n: number) => String(n).padStart(2, "0");
    const value = `${when.getFullYear()}-${pad(when.getMonth() + 1)}-${pad(when.getDate())}T09:00`;

    await page.getByLabel(/Opens on/).fill(value);
    await page.getByRole("button", { name: "Hold until this date" }).click();

    await expect(page.getByText(/Held until/).first()).toBeVisible();
    await expect(page.getByRole("button", { name: "Open now" })).toBeVisible();
  });

  test("the participant sees Coming soon, and cannot open it", async ({ page }) => {
    await signIn(page, people.participant);
    await expect(page).toHaveURL(/\/my-training$/);
    await page.goto(`/units/${unit.id}`);

    const main = page.getByRole("main");

    await expect(main.getByRole("link", { name: /E2E Open Module/ }).first()).toBeVisible();

    // The held one is named, dated and not a link, in the list and the outline.
    await expect(main.getByText("E2E Held Module").first()).toBeVisible();
    await expect(main.getByText("Coming soon").first()).toBeVisible();
    await expect(main.getByText(/Opens \w{3}, \w{3} \d+/).first()).toBeVisible();
    await expect(page.getByRole("link", { name: /E2E Held Module/ })).toHaveCount(0);
    await expect(page.getByText("The held lesson text.")).toHaveCount(0);

    await page.goto(`/modules/${held.id}`);
    await expect(page.getByText("The held lesson text.")).toHaveCount(0);
  });

  test("clearing the date opens it", async ({ page }) => {
    await signIn(page, people.instructor);
    // Signing in lands on the front door; go on only once it has, or its redirect can land after us.
    await expect(page).toHaveURL(/\/$/);
    await page.goto(`/manage/builder/nodes/${held.id}`);
    await page.getByRole("button", { name: "Open now" }).click();
    await expect(page.getByRole("button", { name: "Hold until this date" })).toBeVisible();

    // Now as the participant: a fresh sign-in, not the instructor's session.
    await page.context().clearCookies();
    await signIn(page, people.participant);
    await expect(page).toHaveURL(/\/my-training$/);
    await page.goto(`/modules/${held.id}`);
    await expect(page.getByText("The held lesson text.")).toBeVisible();
  });
});
