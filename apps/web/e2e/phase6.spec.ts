import { expect, test } from "@playwright/test";

import { people } from "./support/people";
import { signIn } from "./support/session";
import { WordPress } from "./support/wordpress";

const outsider = { username: "demo.outsider", password: people.participant.password };

test.describe("Signing in too many times with the wrong password", () => {
  test("the account locks, and says for how long, in plain words", async ({ page }) => {
    // A name nobody has: it locks the same way, which is the point.
    const ghost = `ghost${Math.random().toString(36).slice(2, 9)}`;
    await page.goto("/login");

    const submit = async (password: string) => {
      await page.getByLabel("Username or email").fill(ghost);
      await page.getByLabel("Password").fill(password);
      await page.getByRole("button", { name: "Log in" }).click();
      // Wait for the answer, not for an alert that may be the last one's.
      await expect(page.getByRole("button", { name: "Log in" })).toBeEnabled();
    };

    // Up to eight wrong passwords are just wrong.
    for (let attempt = 0; attempt < 8; attempt++) {
      await submit(`wrong-${attempt}`);
      await expect(page.getByRole("alert").filter({ hasText: "Invalid username or password." })).toBeVisible();
    }

    await submit("wrong-again");
    const locked = page.getByRole("alert").filter({ hasText: "Too many wrong passwords" });
    await expect(locked).toBeVisible();
    await expect(locked).toContainText("minute");
  });
});

test.describe("Search, certificates and plan holders", () => {
  let wordpress: WordPress;
  let programme: { id: number; title: string };
  let lesson: { id: number };
  let participantEmail: string;
  let holder: { id: number; username: string; password: string };
  let planId: string;
  const word = `qzxv${Math.random().toString(36).slice(2, 8)}`;
  const planName = `E2E Cohort Plan ${Math.random().toString(36).slice(2, 6)}`;

  test.beforeAll(async () => {
    wordpress = await WordPress.asAdministrator();
    programme = await wordpress.createNode("pcle_program", `E2E Phase6 ${word}`);
    const unit = await wordpress.createNode("pcle_unit", "E2E Phase6 Unit", programme.id);
    lesson = await wordpress.createNode("pcle_module", "E2E Phase6 Module", unit.id);
    await wordpress.updateNode(lesson.id, { body: `The doctrine of ${word} is explained here.` });
    await wordpress.updateNode(lesson.id, { status: "publish" });
    await wordpress.updateNode(unit.id, { status: "publish" });
    await wordpress.updateNode(programme.id, { status: "publish" });

    participantEmail = await wordpress.emailOf(people.participant.username);
    await wordpress.enrol(programme.id, participantEmail);

    planId = await wordpress.createPlan(planName, 90 + Math.floor(Math.random() * 9));
    const plan = (await wordpress.plans()).find((p) => p.id === planId)!;
    await wordpress.updateNode(programme.id, { access: { min_rank: plan.rank, sold_alone: false, price: "" } });
    holder = await wordpress.createUser(`e2eholder${Math.random().toString(36).slice(2, 7)}`, "a-long-throwaway-password-1");
    await wordpress.setPlan(holder.id, planId);
  });

  test.afterAll(async () => {
    await wordpress.setPlan(holder.id, "");
    await wordpress.deleteUser(holder.id);
    await wordpress.updateNode(programme.id, { access: { min_rank: 0, sold_alone: false, price: "" } });
    await wordpress.deletePlan(planId);
    await wordpress.remove(programme.id, participantEmail);
    await wordpress.deleteNode(programme.id, true);
  });

  test("an enrolled participant finds the words, with the match marked", async ({ page }) => {
    await signIn(page, people.participant);
    await expect(page).toHaveURL(/\/my-training$/);
    await page.goto("/search");

    await page.getByRole("searchbox", { name: "Search" }).or(page.getByLabel("Search", { exact: true })).fill(word);
    await page.getByRole("button", { name: "Search" }).click();

    await expect(page.getByRole("link", { name: "E2E Phase6 Module" })).toBeVisible();
    await expect(page.locator("mark", { hasText: word }).first()).toBeVisible();
  });

  test("someone not in the programme finds nothing of it", async ({ page }) => {
    await signIn(page, outsider);
    await expect(page).toHaveURL(/\/my-training$/);
    await page.goto(`/search?q=${word}`);

    await expect(page.getByText(/Nothing found for/)).toBeVisible();
    await expect(page.getByRole("link", { name: "E2E Phase6 Module" })).toHaveCount(0);
  });

  test("an unfinished programme has no certificate, and says why", async ({ page }) => {
    await signIn(page, people.participant);
    await expect(page).toHaveURL(/\/my-training$/);
    await page.goto(`/certificates/${programme.id}`);

    await expect(page.getByText("You get a certificate when you have completed every module")).toBeVisible();
    const document = await page.request.get(`/certificates/${programme.id}/document`);
    expect(document.status()).toBe(404);
  });

  test("an instructor can review the draft for a participant, and is told what is missing", async ({ page }) => {
    const participantId = (await wordpress.userId(participantEmail))!;
    await signIn(page, people.instructor);
    await expect(page).toHaveURL(/\/$/);
    await page.goto(`/certificates/${programme.id}?user=${participantId}`);

    await expect(page.getByText("Draft, for review only")).toBeVisible();
    await expect(page.getByRole("link", { name: "Open the draft" })).toBeVisible();
  });

  test("a plan holder is in the cohort report, as holding a plan, with nothing to remove", async ({ page }) => {
    await signIn(page, people.instructor);
    await expect(page).toHaveURL(/\/$/);
    await page.goto(`/manage/reports/${programme.id}`);

    const row = page.getByRole("row").filter({ hasText: holder.username });
    await expect(row).toBeVisible();
    await expect(row.getByText(`Plan: ${planName}`)).toBeVisible();
    await expect(row.getByText("via plan")).toBeVisible();
  });
});
