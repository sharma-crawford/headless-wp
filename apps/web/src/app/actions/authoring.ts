"use server";

import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";

import { isSwatch } from "@/lib/colours";
import { isRoomTheme } from "@/lib/room-themes";
import type {
  NodeType,
  ProgramFormat,
  QuizQuestion,
  QuizQuestionType,
  UploadedMedia,
} from "@/lib/types";
import {
  createNode,
  deleteNode,
  importProgram,
  reorderChildren,
  updateNode,
  uploadNodeMedia,
  requestUploadTicket,
  WordPressApiError,
} from "@/lib/wordpress";

type BuilderActionState = {
  error?: string;
};

const NODE_TYPES: NodeType[] = [
  "pcle_program",
  "pcle_unit",
  "pcle_module",
  "pcle_scenario",
  "pcle_quiz",
  "pcle_template",
  "pcle_event",
];

function readNodeType(value: FormDataEntryValue | null): NodeType | null {
  const candidate = String(value ?? "");
  return NODE_TYPES.includes(candidate as NodeType)
    ? (candidate as NodeType)
    : null;
}

function readId(value: FormDataEntryValue | null): number {
  const id = Number(value);
  return Number.isInteger(id) && id > 0 ? id : 0;
}

/**
 * Turns a refused write into something the author can act on.
 *
 * WordPress is the authority; these messages only translate its answer. A
 * failed save must never look like a successful one, which is why every
 * action returns the error rather than swallowing it.
 */
function describe(error: unknown): string {
  if (error instanceof WordPressApiError) {
    if (error.status === 401) {
      return "Your session expired. Sign in again and retry — nothing was saved.";
    }
    if (error.status === 403) {
      return "You do not have permission to change this programme.";
    }
    // Refusals worth reading as WordPress wrote them: they name what is in
    // the way, which a generic line here cannot.
    if (error.code === "pcle_webinar_shape") {
      return error.message;
    }
    if (error.status === 409) {
      return "That item still contains others. Confirm the deletion to remove them too.";
    }
  }

  return "That change could not be saved. Please try again.";
}

/**
 * Everything the builder shows is derived from the tree, and the tree appears
 * on more than one route, so a mutation revalidates the layout rather than
 * trying to name every page it touched.
 */
function refresh() {
  revalidatePath("/manage/builder", "layout");
}

async function createNodeAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const type = readNodeType(formData.get("type"));
  const parentId = readId(formData.get("parent_id"));
  const title = String(formData.get("title") ?? "").trim();

  if (!type || !parentId) {
    return { error: "That item could not be placed." };
  }

  try {
    await createNode({ type, parentId, title });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

async function renameNodeAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const id = readId(formData.get("id"));
  const title = String(formData.get("title") ?? "").trim();

  if (!id) {
    return { error: "That item could not be identified." };
  }
  if (!title) {
    return { error: "A title is required." };
  }

  try {
    await updateNode(id, { title });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

async function setStatusAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const id = readId(formData.get("id"));
  const status = String(formData.get("status") ?? "");

  if (!id || !["draft", "publish"].includes(status)) {
    return { error: "That change could not be applied." };
  }

  try {
    await updateNode(id, { status });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

/** Saves the written text of a module's video. Empty removes it. */
async function saveTranscriptAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const id = readId(formData.get("id"));

  if (!id) {
    return { error: "That module could not be identified." };
  }

  try {
    await updateNode(id, { transcript: String(formData.get("transcript") ?? "") });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

/**
 * Holds a unit or module until a date, or opens it now.
 *
 * The date is the browser's datetime-local value, the site's own clock with no
 * zone: "2027-04-12T09:00". The server decides whether it is in the future.
 */
async function setReleaseAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const id = readId(formData.get("id"));
  const open = formData.get("intent") === "open";
  const releaseAt = String(formData.get("release_at") ?? "").trim();

  if (!id) {
    return { error: "That item could not be identified." };
  }

  if (!open && !releaseAt) {
    return { error: "Choose a date and time for it to open." };
  }

  try {
    await updateNode(id, { release_at: open ? "" : releaseAt });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

/**
 * Saves a node's title and body.
 *
 * The body is authored text, never HTML: the server escapes it and builds the
 * markup. A client that could send markup would be a way around the fact that
 * instructors do not hold unfiltered_html.
 */
async function saveBodyAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const id = readId(formData.get("id"));
  const title = String(formData.get("title") ?? "").trim();
  const body = String(formData.get("body") ?? "");

  if (!id) {
    return { error: "That item could not be identified." };
  }
  if (!title) {
    return { error: "A title is required." };
  }

  try {
    await updateNode(id, { title, body });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

/**
 * Creates a programme.
 *
 * A programme has no parent, so this is the one creation that is not made in
 * context — it is where a course starts.
 */
async function createProgramAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const title = String(formData.get("title") ?? "").trim();

  if (!title) {
    return { error: "A title is required." };
  }

  try {
    await createNode({ type: "pcle_program", parentId: 0, title });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

/** Turns CLE credit on or off for a programme. Entered hours are kept. */
async function setCleAction(_prev: BuilderActionState, formData: FormData): Promise<BuilderActionState> {
  const id = readId(formData.get("id"));

  if (!id) {
    return { error: "That programme could not be identified." };
  }

  try {
    await updateNode(id, { cle: formData.get("cle") === "on" });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

/**
 * Sets the approved credit hours for a programme.
 *
 * Not summable across jurisdictions, and the API rounds to the quarter hour —
 * both decisions live on the server, so this only forwards what was typed.
 */
async function saveCreditsAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const id = readId(formData.get("id"));

  if (!id) {
    return { error: "That programme could not be identified." };
  }

  const credits: Record<string, number> = {};

  for (const [key, value] of formData.entries()) {
    if (!key.startsWith("credit_")) {
      continue;
    }

    const jurisdiction = key.slice("credit_".length);
    const hours = Number(value);

    credits[jurisdiction] = Number.isFinite(hours) && hours > 0 ? hours : 0;
  }

  try {
    await updateNode(id, { credits });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

/**
 * A webinar's live session: date, length and join link, or "remove".
 *
 * The date comes from a datetime-local input in the site's timezone, which is
 * the format the plugin's sanitiser already accepts; nothing is converted.
 */
async function saveLiveAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const id = readId(formData.get("id"));

  if (!id) {
    return { error: "That webinar could not be identified." };
  }

  const remove = formData.get("intent") === "remove";
  const startsAt = String(formData.get("starts_at") ?? "").trim();
  const joinUrl = String(formData.get("join_url") ?? "").trim();
  const duration = Number(formData.get("duration") ?? 0);

  if (!remove && !startsAt) {
    return { error: "Choose a date and time for the session." };
  }

  if (!remove && joinUrl && !joinUrl.startsWith("https://")) {
    return { error: "The join link must start with https://" };
  }

  try {
    await updateNode(id, {
      live: remove
        ? { starts_at: "" }
        : {
            starts_at: startsAt,
            duration: Number.isFinite(duration) && duration > 0 ? duration : 0,
            join_url: joinUrl,
          },
    });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

/** A cover larger than this is refused before it is sent. */
const MAX_COVER_BYTES = 4 * 1024 * 1024;

/**
 * Sets, replaces or removes a programme's cover — the image the public
 * catalogue shows.
 *
 * Uploading attaches the image to the programme (protected, like every
 * upload) and then names it the cover, which is what makes it public: see
 * pcle_is_public_cover() in the plugin.
 */
async function saveCoverAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const id = readId(formData.get("id"));

  if (!id) {
    return { error: "That programme could not be identified." };
  }

  if (formData.get("intent") === "remove") {
    try {
      await updateNode(id, { cover: 0 });
    } catch (error) {
      return { error: describe(error) };
    }

    refresh();
    return {};
  }

  const file = formData.get("cover");

  if (!(file instanceof File) || file.size === 0) {
    return { error: "Choose an image for the cover." };
  }

  if (!file.type.startsWith("image/")) {
    return { error: "A cover must be an image: JPEG, PNG or WebP." };
  }

  if (file.size > MAX_COVER_BYTES) {
    return { error: "That image is larger than 4 MB. Export a smaller one." };
  }

  try {
    const media = await uploadNodeMedia(id, file);

    if (!media.is_image) {
      return { error: "That file is not an image WordPress can show." };
    }

    await updateNode(id, { cover: media.id });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

/** A programme's topics, as one comma-separated field. */
async function saveTopicsAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const id = readId(formData.get("id"));

  if (!id) {
    return { error: "That programme could not be identified." };
  }

  const topics = String(formData.get("topics") ?? "")
    .split(",")
    .map((topic) => topic.trim())
    .filter(Boolean);

  try {
    await updateNode(id, { topics });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

async function setFormatAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const id = readId(formData.get("id"));
  const format = String(formData.get("format") ?? "");

  if (!id || !["series", "webinar"].includes(format)) {
    return { error: "That change could not be applied." };
  }

  try {
    await updateNode(id, { format: format as ProgramFormat });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

async function setRoomThemeAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const id = readId(formData.get("id"));
  const theme = String(formData.get("room_theme") ?? "");

  if (!id || !isRoomTheme(theme)) {
    return { error: "That change could not be applied." };
  }

  try {
    await updateNode(id, { room_theme: theme });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

async function setSelfCompletionAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const id = readId(formData.get("id"));

  if (!id) {
    return { error: "That change could not be applied." };
  }

  try {
    await updateNode(id, { self_completion: formData.get("self_completion") !== null });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

/**
 * Gives an item its own colour, or clears it ("") so it inherits again.
 *
 * The name is checked here as well as on the server so a tampered form gets
 * a sentence back rather than a 400 described as a permissions problem.
 */
async function setColourAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const id = readId(formData.get("id"));
  const color = String(formData.get("color") ?? "");

  if (!id || (color !== "" && !isSwatch(color))) {
    return { error: "That colour could not be applied." };
  }

  try {
    await updateNode(id, { color });
  } catch (error) {
    return { error: describe(error) };
  }

  // Colours show beyond the builder: My Training, Reports, the Colours screen.
  revalidatePath("/", "layout");
  return {};
}

async function deleteNodeAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const id = readId(formData.get("id"));

  if (!id) {
    return { error: "That item could not be identified." };
  }

  // The server refuses a cascade that was not asked for; the confirmation
  // screen is what turns this on, so a stray click cannot take a unit's
  // contents with it.
  const cascade = formData.get("cascade") === "true";

  try {
    await deleteNode(id, cascade);
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

/**
 * Moves one item within its siblings.
 *
 * The form carries the already-computed resulting order, so this is one round
 * trip and the endpoint still receives the whole list it expects. Nothing here
 * has to re-derive what the page already knew.
 */
async function reorderAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const parentId = readId(formData.get("parent_id"));
  const childType = readNodeType(formData.get("child_type"));
  const ids = String(formData.get("ids") ?? "")
    .split(",")
    .map((value) => Number(value))
    .filter((value) => Number.isInteger(value) && value > 0);

  if (!parentId || !childType || ids.length === 0) {
    return { error: "That order could not be applied." };
  }

  try {
    await reorderChildren({ parentId, childType, ids });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}


/* ------------------------------------------------------------------ */
/* Quizzes                                                             */
/* ------------------------------------------------------------------ */

const QUESTION_TYPES: QuizQuestionType[] = ["single", "multiple", "text"];

function readQuestionType(value: FormDataEntryValue | null): QuizQuestionType {
  const candidate = String(value ?? "");
  return QUESTION_TYPES.includes(candidate as QuizQuestionType)
    ? (candidate as QuizQuestionType)
    : "single";
}

/**
 * Reads the whole quiz back out of one form.
 *
 * The fields are flat and indexed — `q.0.prompt`, `q.0.c.1.text` — rather than
 * a serialised blob in a hidden input, so the form degrades to something a
 * browser can submit on its own and every value stays inspectable.
 *
 * Indices are positions in this render, not identities. The `key` travels in
 * its own field precisely so that reordering or removing a question does not
 * silently reassign somebody's recorded answer to a different question.
 *
 * Nothing is validated here beyond shape. Which choice may be correct, how
 * many of them, what counts as a usable question — those rules live in the
 * plugin's sanitiser, and duplicating them here would create a second place
 * for them to drift.
 */
function readQuestions(formData: FormData): QuizQuestion[] {
  const positions = new Set<number>();

  for (const name of formData.keys()) {
    const match = /^q\.(\d+)\./.exec(name);
    if (match) {
      positions.add(Number(match[1]));
    }
  }

  return [...positions]
    .sort((a, b) => a - b)
    .map((i) => {
      const choicePositions = new Set<number>();

      for (const name of formData.keys()) {
        const match = new RegExp(`^q\\.${i}\\.c\\.(\\d+)\\.`).exec(name);
        if (match) {
          choicePositions.add(Number(match[1]));
        }
      }

      return {
        key: String(formData.get(`q.${i}.key`) ?? ""),
        type: readQuestionType(formData.get(`q.${i}.type`)),
        prompt: String(formData.get(`q.${i}.prompt`) ?? ""),
        help: String(formData.get(`q.${i}.help`) ?? ""),
        feedback: String(formData.get(`q.${i}.feedback`) ?? ""),
        // An unchecked box submits nothing, which is exactly "false".
        required: formData.get(`q.${i}.required`) !== null,
        choices: [...choicePositions]
          .sort((a, b) => a - b)
          .map((j) => ({
            key: String(formData.get(`q.${i}.c.${j}.key`) ?? ""),
            text: String(formData.get(`q.${i}.c.${j}.text`) ?? ""),
            correct: formData.get(`q.${i}.c.${j}.correct`) !== null,
          })),
      };
    });
}

/**
 * Placeholder text for something just added.
 *
 * Not decoration. The server drops a question with no prompt and a choice with
 * no text — correctly, since neither is answerable — so a genuinely blank
 * addition would be discarded on the very save that created it, and the button
 * would appear to do nothing. Adding something has to produce something.
 *
 * The same answer the authoring API already gives for a node created without a
 * name, which it stores as "(untitled)" rather than refusing.
 */
const NEW_QUESTION_PROMPT = "New question";
const NEW_CHOICE_TEXT = "New answer";

function blankChoice() {
  return { key: "", text: NEW_CHOICE_TEXT, correct: false };
}

function blankQuestion(): QuizQuestion {
  return {
    key: "",
    type: "single",
    prompt: NEW_QUESTION_PROMPT,
    help: "",
    feedback: "",
    required: false,
    // Two, because one option is not a question and the server enforces that.
    choices: [blankChoice(), blankChoice()],
  };
}

/**
 * Saves a quiz, and applies the one structural change the author asked for.
 *
 * Adding a question, removing a choice and saving are the same round trip:
 * the form carries the entire quiz, the button says what to do to it, and the
 * result is written back. That is why the editor needs no client-side state —
 * and why an author who has JavaScript disabled, or has not yet loaded it,
 * can still build a quiz.
 *
 * The cost is that a structural change is also a save. That is the right way
 * round: the alternative is holding unsaved edits in the page while adding a
 * question throws them away.
 */
async function saveQuizAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const id = readId(formData.get("id"));

  if (!id) {
    return { error: "That quiz could not be identified." };
  }

  const questions = readQuestions(formData);
  const intent = String(formData.get("intent") ?? "save");
  const [verb, first, second] = intent.split(".");

  if (verb === "add_question") {
    questions.push(blankQuestion());
  }

  if (verb === "remove_question") {
    questions.splice(Number(first), 1);
  }

  if (verb === "add_choice" && questions[Number(first)]) {
    questions[Number(first)].choices.push(blankChoice());
  }

  if (verb === "remove_choice" && questions[Number(first)]) {
    questions[Number(first)].choices.splice(Number(second), 1);
  }

  const title = String(formData.get("title") ?? "").trim();

  if (!title) {
    return { error: "A title is required." };
  }

  try {
    await updateNode(id, {
      title,
      questions,
      pass_mark: Number(formData.get("pass_mark") ?? 70),
      gates_completion: formData.get("gates_completion") !== null,
      study_mode: formData.get("study_mode") !== null,
    });
  } catch (error) {
    return { error: describe(error) };
  }

  refresh();
  return {};
}

/**
 * Attaches a file to a node and hands back the token for its body.
 *
 * Called imperatively rather than as a form action: the editor is already
 * inside the save form, and a nested submit would post the body too — saving a
 * half-written draft as a side effect of picking a file.
 *
 * Nothing is revalidated. The upload changes no rendered page until the author
 * puts the token in the body and saves, and refreshing the route here would
 * throw away whatever they have typed so far.
 */
async function uploadMediaAction(
  id: number,
  formData: FormData
): Promise<{ media?: UploadedMedia; error?: string }> {
  const file = formData.get("file");

  if (!(file instanceof File) || file.size === 0) {
    return { error: "Choose a file to attach." };
  }

  try {
    return { media: await uploadNodeMedia(id, file) };
  } catch (error) {
    return { error: describe(error) };
  }
}

/**
 * Asks for an address the browser can send one large file to directly.
 *
 * For files over what a request here may carry. The author's own right to edit
 * the node is checked by WordPress when the ticket is asked for and again when
 * it is used.
 */
async function requestUploadTicketAction(
  id: number
): Promise<{ url?: string; maxBytes?: number; error?: string }> {
  try {
    const ticket = await requestUploadTicket(id);
    return { url: ticket.url, maxBytes: ticket.max_bytes };
  } catch (error) {
    return { error: describe(error) };
  }
}

/** The most a backup file may be; see bodySizeLimit in next.config.ts. */
const MAX_BACKUP_BYTES = 4 * 1024 * 1024;

/**
 * Restores a programme backup as a new, draft programme, and opens it.
 *
 * The app does not look inside the file beyond parsing it: the plugin
 * decides whether it is a backup, whether it is a version it can read, and
 * whether everything in it may sit where it says. This turns its refusals
 * into sentences an author can act on.
 */
async function restoreProgramAction(
  _prev: BuilderActionState,
  formData: FormData
): Promise<BuilderActionState> {
  const file = formData.get("backup");

  if (!(file instanceof File) || file.size === 0) {
    return { error: "Choose a backup file to restore." };
  }

  if (file.size > MAX_BACKUP_BYTES) {
    return { error: "That file is larger than a programme backup can be." };
  }

  let backup: unknown;

  try {
    backup = JSON.parse(await file.text());
  } catch {
    return { error: "That file is not a programme backup." };
  }

  let restored: { id: number };

  try {
    restored = await importProgram(backup);
  } catch (error) {
    if (error instanceof WordPressApiError) {
      if (error.code === "pcle_backup_too_new") {
        return {
          error:
            "That backup was made by a newer version of the platform. It can be restored once this one is updated.",
        };
      }

      if (error.code === "pcle_backup_invalid") {
        return {
          error:
            "That file is not a programme backup this platform can read. Nothing was restored.",
        };
      }
    }

    return { error: describe(error) };
  }

  refresh();

  // Outside the try: redirect() works by throwing, and must not be caught.
  redirect(`/manage/builder/programs/${restored.id}`);
}

export {
  createNodeAction,
  restoreProgramAction,
  uploadMediaAction,
  requestUploadTicketAction,
  saveQuizAction,
  createProgramAction,
  saveBodyAction,
  saveCoverAction,
  saveCreditsAction,
  setCleAction,
  saveLiveAction,
  saveTopicsAction,
  setFormatAction,
  setRoomThemeAction,
  setSelfCompletionAction,
  setColourAction,
  renameNodeAction,
  setStatusAction,
  setReleaseAction,
  saveTranscriptAction,
  deleteNodeAction,
  reorderAction,
};
export type { BuilderActionState };
