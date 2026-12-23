import { expect, test } from "@playwright/test";

import { people } from "./support/people";
import { signIn } from "./support/session";
import { WordPress } from "./support/wordpress";

/**
 * A video is hosted elsewhere, so the platform keeps its words beside it: the
 * author writes the transcript in the builder, the checklist stops flagging the
 * video, and a participant reads it in a fold under the lesson.
 */
test.describe("Video transcripts", () => {
  let wordpress: WordPress;
  let programme: { id: number; title: string };
  let video: { id: number; title: string };
  let participantEmail: string;

  test.beforeAll(async () => {
    wordpress = await WordPress.asAdministrator();
    programme = await wordpress.createNode("pcle_program", "E2E Transcript Programme");
    const unit = await wordpress.createNode("pcle_unit", "E2E Transcript Unit", programme.id);
    video = await wordpress.createNode("pcle_module", "E2E Video Module", unit.id);

    // The author's own syntax for a video: "@ " and an address.
    await wordpress.updateNode(video.id, { body: "Watch this.\n\n@ https://www.youtube.com/watch?v=dQw4w9WgXcQ" });
    await wordpress.updateNode(video.id, { status: "publish" });
    await wordpress.updateNode(unit.id, { status: "publish" });
    await wordpress.updateNode(programme.id, { status: "publish" });

    participantEmail = await wordpress.emailOf(people.participant.username);
    await wordpress.enrol(programme.id, participantEmail);
  });

  test.afterAll(async () => {
    await wordpress.remove(programme.id, participantEmail);
    await wordpress.deleteNode(programme.id, true);
  });

  test("the checklist flags a video with no transcript, and the author writes one", async ({ page }) => {
    await signIn(page, people.instructor);
    await expect(page).toHaveURL(/\/$/);

    await page.goto(`/manage/builder/programs/${programme.id}`);
    await expect(page.getByText(/1 video has no transcript/)).toBeVisible();

    await page.goto(`/manage/builder/nodes/${video.id}`);
    await expect(page.getByText(/has a video and no transcript yet/)).toBeVisible();

    await page.getByLabel("Transcript", { exact: true }).fill("Welcome to the course.\n\nToday: the writ.");
    await page.getByRole("button", { name: "Save transcript" }).click();
    await expect(page.getByLabel("Transcript", { exact: true })).toHaveValue(/Today: the writ\./);

    await page.goto(`/manage/builder/programs/${programme.id}`);
    await expect(page.getByText(/Every video has a transcript/)).toBeVisible();
  });

  test("a participant reads it in a fold under the lesson", async ({ page }) => {
    await signIn(page, people.participant);
    await expect(page).toHaveURL(/\/my-training$/);
    await page.goto(`/modules/${video.id}`);

    const fold = page.locator("details").filter({ has: page.locator("summary", { hasText: /^Transcript$/ }) });
    await expect(fold).toBeVisible();
    await expect(fold.getByText("Welcome to the course.")).toBeHidden();

    await fold.getByText("Transcript", { exact: true }).click();
    await expect(fold.getByText("Welcome to the course.")).toBeVisible();
    await expect(fold.getByText("Today: the writ.")).toBeVisible();
  });
});
