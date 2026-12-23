/**
 * Shapes returned by the Platform CLE REST API (`platform-cle/v1`).
 *
 * These mirror the shaping helpers in the plugin's `includes/rest.php`. The
 * `content` fields carry HTML rendered by WordPress, authored by instructors
 * and administrators in wp-admin.
 */

import type { Swatch } from "@/lib/colours";
import type { RoomTheme } from "@/lib/room-themes";

type Progress = {
  completed: number;
  total: number;
  percentage: number;
};

/** A bare pointer to another post, used for breadcrumbs. */
type Ref = {
  id: number;
  title: string;
};

type ModuleSummary = {
  id: number;
  title: string;
  excerpt: string;
  completed: boolean;
  /** The colour it shows: its own, else the nearest ancestor's. */
  color: Swatch | null;
  /** Only ever true in an author's preview, which shows drafts. */
  draft?: boolean;
  /** Held until a date: a title and a date, nothing more. */
  coming_soon?: boolean;
  /** When a held item opens, ISO 8601 in the site's timezone. */
  releases_at?: string;
};

type SessionEvent = {
  id: number;
  title: string;
  /** ISO 8601, empty when the event has no date set. */
  starts_at: string;
  /** ISO 8601: the start plus its length. Empty without a date. */
  ends_at?: string;
  /** Minutes; an hour when nobody said. */
  duration?: number;
  /**
   * Where to join (Zoom, Teams…), or "". Only ever sent to a reader who
   * may see the session's programme.
   */
  join_url?: string;
  /** Pre-formatted in the site's own locale and timezone. */
  formatted: string;
};

type Unit = {
  id: number;
  title: string;
  excerpt: string;
  progress: Progress;
  /** The colour it shows: its own, else the programme's. */
  color: Swatch | null;
  modules: ModuleSummary[];
  events: SessionEvent[];
  /** Held until a date: listed as a card, with nothing inside. */
  coming_soon?: boolean;
  releases_at?: string;
};

type UnitDetail = Unit & {
  content: string;
  program: Ref | null;
};

/**
 * How a programme is shaped. A webinar is one video: a single unit and module
 * the app never shows as such, sending the participant straight to the module.
 */
/** A quiz opened for study: the questions with the key and the feedback showing. */
type QuizStudy = {
  id: number;
  title: string;
  questions: {
    key: string;
    type: string;
    prompt: string;
    help: string;
    feedback: string;
    choices: { key: string; text: string; correct: boolean }[];
  }[];
};

type ProgramFormat = "series" | "webinar";

type Program = {
  id: number;
  title: string;
  content: string;
  progress: Progress;
  format: ProgramFormat;
  /** How the programme's course room is dressed; set in the builder. */
  room_theme?: RoomTheme;
  color: Swatch | null;
  /** The cover's URL, or null. */
  cover?: string | null;
  /** Approved hours per jurisdiction. */
  credits?: CreditHours[];
  /** A webinar's one module, once published; 0 otherwise. */
  webinar_module: number;
  units: Unit[];
};

/** A practice scenario or a template hanging off a module. */
type ModuleResource = {
  id: number;
  title: string;
  content: string;
};

type ModuleDetail = {
  id: number;
  title: string;
  content: string;
  completed: boolean;
  /**
   * Whether this reader marks it themselves: staff, outside preview. A
   * participant's completions are marked by their instructor instead.
   */
  can_mark: boolean;
  unit: Ref | null;
  program: Ref | null;
  /** The programme's format — a webinar's module stands for the whole of it. */
  format: ProgramFormat;
  scenarios: ModuleResource[];
  templates: ModuleResource[];
  quizzes: QuizSummary[];
  /** The written text of the module's video, or "" when there is none. */
  transcript?: string;
};

/* ------------------------------------------------------------------ */
/* Quizzes, as a participant sees them                                 */
/* ------------------------------------------------------------------ */

/**
 * A choice on a quiz the reader is about to sit.
 *
 * Note what is missing: whether it is the right one. The endpoint behind these
 * types strips that before the response leaves WordPress, so there is nothing
 * for the browser to reveal — see `pcle_quiz_questions_for_taking()`.
 */
type QuizChoicePublic = {
  key: string;
  text: string;
};

type QuizQuestionPublic = {
  key: string;
  type: QuizQuestionType;
  prompt: string;
  help: string;
  required: boolean;
  choices: QuizChoicePublic[];
};

/** One past sitting, as listed on the quiz page. */
type QuizAttempt = {
  id: number;
  submitted_at: string;
  score: number;
  max_score: number;
  passed: boolean;
};

type QuizForTaking = {
  id: number;
  title: string;
  content: string;
  questions: QuizQuestionPublic[];
  pass_mark: number;
  /** Whether passing is required to complete the parent module. */
  required: boolean;
  /** Whether this reader has ever passed it. */
  passed: boolean;
  attempts: QuizAttempt[];
  module: Ref | null;
  program: Ref | null;
};

/**
 * How one question was marked.
 *
 * This is the *only* shape carrying `feedback` and `correct_keys`, and it only
 * exists in the response to a submission — answering is what unlocks it.
 */
type QuizQuestionResult = {
  key: string;
  type: QuizQuestionType;
  prompt: string;
  answered: boolean;
  feedback: string;
  scored: boolean;
  /** Scored questions only. */
  correct?: boolean;
  chosen?: string[];
  correct_keys?: string[];
  /** Free-text questions only. */
  response?: string;
};

type QuizResult = {
  attempt_id: number;
  score: number;
  max_score: number;
  percent: number;
  passed: boolean;
  questions: QuizQuestionResult[];
  module: {
    id: number;
    /** Quiz ids still standing between the reader and completing the module. */
    blockers: number[];
    completed: boolean;
  };
};

/** A quiz as it appears in its module's listing. */
type QuizSummary = {
  id: number;
  title: string;
  questions: number;
  required: boolean;
  passed: boolean;
};

/* ------------------------------------------------------------------ */
/* Cohort reports                                                      */
/* ------------------------------------------------------------------ */

/**
 * One participant's record in a cohort report.
 *
 * Deliberately raw. `undated` counts completions with no recorded date, and
 * `required_outstanding` counts required quizzes still unpassed — both are
 * reported rather than folded into a summary, because a compliance record that
 * quietly rounds them off overstates what is actually known.
 */
type ReportParticipant = {
  id: number;
  name: string;
  email: string;
  enrolled_at: string | null;
  /** How they are in the cohort: enrolled by hand, through a plan, or both. */
  access: "enrolled" | "plan" | "both";
  /** The plan that covers the programme for them, when there is one. */
  plan: string;
  completed: number;
  total: number;
  percent: number;
  finished: boolean;
  completed_at: string | null;
  undated: number;
  attended: number;
  sessions: number;
  quizzes_passed: number;
  quizzes: number;
  required_outstanding: number;
};

type ProgramReport = {
  program: Ref | null;
  credits: CreditHours[];
  participants: ReportParticipant[];
};

/** One module as the instructor marking a participant sees it. */
type ParticipantModule = {
  id: number;
  title: string;
  completed: boolean;
  /** Site-time MySQL datetime; null for completions from before dates were kept. */
  completed_at: string | null;
  /** The instructor who marked it; null when the participant did, before that moved to staff. */
  marked_by: Author | null;
  /** Required quizzes the participant has not passed. Marking is refused while any remain. */
  blockers: Ref[];
};

/** One participant's standing in a programme, module by module. */
type ParticipantProgress = {
  program: Ref | null;
  participant: { id: number; name: string; email: string };
  progress: Progress;
  units: { id: number; title: string; modules: ParticipantModule[] }[];
};

/**
 * What became of one pasted address.
 *
 * Named rather than counted, because "I pasted twelve and it enrolled nine"
 * is a question whoever pasted them has to be able to answer. `created` only
 * arrives from wp-admin today: the frontend never creates accounts.
 */
type EnrollmentOutcome =
  | "enrolled"
  | "already"
  | "created"
  | "unknown"
  | "invalid"
  | "failed";

type EnrollmentPerson = {
  email: string;
  outcome: EnrollmentOutcome;
  user_id: number;
  name: string;
};

type EnrollmentResult = {
  enrolled: number;
  created: number;
  skipped: number;
  /** Whether the request asked for accounts to be created. */
  create_requested: boolean;
  /**
   * Whether it was allowed to. Asking without the capability is not an
   * error — the rest of the list is still enrolled — so the answer travels
   * with the result rather than as a refusal.
   */
  create_permitted: boolean;
  people: EnrollmentPerson[];
};

/** The export, as the plugin decided its columns. */
type ReportCsv = {
  filename: string;
  rows: string[][];
};

/** An entry of the signed-in user's programme list. */
type TrainingProgram = {
  id: number;
  title: string;
  /**
   * Plain text for the card. Optional because the app can deploy before the
   * plugin that sends it does; a card without one simply has no summary.
   */
  excerpt?: string;
  progress: Progress;
  format: ProgramFormat;
  color: Swatch | null;
};

/** A published programme as the public catalogue shows it. */
type CatalogueProgram = {
  id: number;
  title: string;
  excerpt: string;
  format: ProgramFormat;
  color: Swatch | null;
  /** A URL a signed-out browser can load, or null. */
  cover: string | null;
  topics: string[];
  /** Only the jurisdictions it is accredited in. */
  credits: CreditHours[];
  units: number;
  modules: number;
  /** ISO 8601 of the next live session, or "". */
  next_live: string;
  access: ProgramAccess;
};

/**
 * One card in the Library: a WordPress programme, or one of the courses that is
 * still code (the nine law-school rooms, Immigration 101) until it moves to
 * WordPress. Those carry their own address and a note in place of unit counts.
 */
type LibraryProgram = CatalogueProgram & {
  /** Where the card goes, when it is not the course page. */
  href?: string;
  /** Marks a free course. */
  free?: boolean;
  /** A line in place of "N units · N modules". */
  note?: string;
};

type CatalogueDetail = CatalogueProgram & {
  /** Unit and module titles, nothing more. Empty for a webinar. */
  outline: { title: string; modules: string[] }[];
};

type Catalogue = {
  programs: CatalogueProgram[];
  /** Every topic in use, to filter by. */
  topics: string[];
};

export type {
  ChecklistItem,
  Cohort,
  Billing,
  BillingCheck,
  BillingSettings,
  CertificateResult,
  SearchResponse,
  SearchResult,
  SubscriberMonth,
  SubscriberReport,
  HeldPlan,
  Plan,
  ProgramAccess,
  Catalogue,
  CatalogueDetail,
  CatalogueProgram,
  LibraryProgram,
  QuizStudy,
  People,
  Person,
  GrantableRole,
  EnrollmentOutcome,
  EnrollmentPerson,
  EnrollmentResult,
  Progress,
  ProgramFormat,
  Ref,
  ReportParticipant,
  ProgramReport,
  ParticipantModule,
  ParticipantProgress,
  ReportCsv,
  QuizChoicePublic,
  QuizQuestionPublic,
  QuizAttempt,
  QuizForTaking,
  QuizQuestionResult,
  QuizResult,
  QuizSummary,
  ModuleSummary,
  SessionEvent,
  Unit,
  UnitDetail,
  Program,
  ModuleResource,
  ModuleDetail,
  TrainingProgram,
  WebinarLive,
  WebinarSession,
  Webinars,
};

/* ------------------------------------------------------------------ */
/* Authoring                                                           */
/* ------------------------------------------------------------------ */

/** Who is signed in, and what the app should offer them. */
type Me = {
  id: number;
  display_name: string;
  roles: string[];
  can_author: boolean;
  is_admin: boolean;
  /** May create accounts — which teaching alone does not grant. */
  can_invite: boolean;
  /** The plan they hold today, or null. */
  plan: HeldPlan | null;
};

/* ------------------------------------------------------------------ */
/* Plans                                                               */
/* ------------------------------------------------------------------ */

/**
 * A plan: a ranked tier an administrator defines. It opens every programme
 * whose minimum rank is at or below its own.
 */
type Plan = {
  id: string;
  name: string;
  rank: number;
  /** As shown: "$199 a year". A label, not an amount. */
  price: string;
  description: string;
  features: string[];
  /** How many published programmes it opens. */
  programs: number;
  /** Administrators only: how many people hold it. */
  holders?: number;
  /** Whether it can be bought online: a PayPal plan is set and payments are configured. */
  purchasable?: boolean;
  /** Administrators only: PayPal's id for the billing plan this is sold as. */
  paypal_plan_id?: string;
};

/** What a reader may have of a programme's certificate. */
type CertificateResult = {
  /** available: a real one. draft: staff review only. not_finished / not_issuable: nothing to hand over. */
  status: "available" | "draft" | "not_finished" | "not_issuable";
  finished: boolean;
  /** Staff only: what is still missing before certificates can be issued. */
  blockers?: string[];
  html?: string;
};

/** One hit from searching the content a reader can open. */
type SearchResult = {
  id: number;
  type: "program" | "unit" | "module";
  title: string;
  /** A short piece of text around the match. */
  snippet: string;
  /** Where it matched: the title, the body, or a video's transcript. */
  in: "title" | "text" | "transcript";
  program: Ref | null;
  unit: Ref | null;
};

type SearchResponse = { query: string; results: SearchResult[]; limit: number };

/** One month of the subscriber report: who held a plan at the month's end. */
type SubscriberMonth = {
  /** 'YYYY-MM'. */
  month: string;
  /** The month still running: counted as of now. */
  partial: boolean;
  active: number;
  paid: number;
  manual: number;
  started: number;
  ended: number;
  by_plan: Record<string, number>;
};

type SubscriberReport = {
  months: SubscriberMonth[];
  plans: { id: string; name: string }[];
  /** The day the history begins; earlier months are not known. */
  since: string;
};

/** A person's subscription, as their billing page shows it. */
type Billing = {
  configured: boolean;
  subscribed: boolean;
  /** PayPal's word: ACTIVE, SUSPENDED, CANCELLED, EXPIRED, or "". */
  status: string;
  plan: { id: string; name: string } | null;
  /** The next charge date (or the end of what was paid), 'Y-m-d'. */
  paid_through: string;
  /** The last day the plan holds, grace included. */
  access_until: string;
  renews: boolean;
  /** Past the date a payment was due, held only by the grace period. */
  in_grace: boolean;
  payment_failed: boolean;
  grace_days: number;
  can_cancel: boolean;
};

/** What an administrator sees about payments. Never the credentials. */
/** One answer from asking PayPal whether the setup works. */
type BillingCheck = { ok: boolean; label: string; detail: string };

type BillingSettings = {
  grace_days: number;
  grace_max: number;
  grace_default: number;
  configured: boolean;
  webhook_ready: boolean;
  mode: "live" | "sandbox";
  webhook_url: string;
};

/** The plan someone holds. */
type HeldPlan = {
  id: string;
  name: string;
  rank: number;
  /** Last day, 'Y-m-d', or "" for no end. */
  until: string;
};

/** How a programme can be had. */
type ProgramAccess = {
  /** The lowest plan rank that opens it; 0 = in no plan. */
  min_rank: number;
  /** The cheapest plan that opens it, or null. */
  plan: { id: string; name: string; rank: number } | null;
  sold_alone: boolean;
  /** Its price on its own, as shown, or "". */
  price: string;
};

/** An account, as a staff screen needs to see it. */
type Person = {
  id: number;
  name: string;
  email: string;
  role: string;
  role_label: string;
  /**
   * Whether this reader may change this person's role. Decided by the
   * plugin, which owns the rules — never your own, never an
   * administrator's, and only with the capability.
   */
  editable: boolean;
  plan: HeldPlan | null;
};

/** A role the app is allowed to grant. Administrator is never among them. */
type GrantableRole = {
  role: string;
  label: string;
};

type People = {
  people: Person[];
  roles: GrantableRole[];
};

/** The curriculum post types the builder manages. */
type NodeType =
  | "pcle_program"
  | "pcle_unit"
  | "pcle_module"
  | "pcle_scenario"
  | "pcle_quiz"
  | "pcle_template"
  | "pcle_event";

/** How a quiz question is answered, and whether the server can mark it. */
type QuizQuestionType = "single" | "multiple" | "text";

/**
 * One option of a choice question.
 *
 * `correct` is present only in the authoring shape. The endpoint a participant
 * reads strips it, along with the per-question feedback — see
 * `pcle_quiz_questions_for_taking()` in the plugin.
 */
type QuizChoice = {
  key: string;
  text: string;
  correct: boolean;
};

/** One question, as its author sees it. */
type QuizQuestion = {
  key: string;
  type: QuizQuestionType;
  prompt: string;
  help: string;
  /** Shown after answering, so it often gives the answer away. */
  feedback: string;
  required: boolean;
  choices: QuizChoice[];
};

/** A programme as it appears in the builder's list. */
/**
 * Somebody the builder names. `name` is null when the account has since been
 * deleted: the id survives on what they wrote, the person does not.
 */
type Author = {
  id: number;
  name: string | null;
};

/**
 * Who made an item and who last changed it. Dates are ISO 8601 in the site's
 * own time zone. `edited_by` is null for content last changed before editors
 * were recorded — the server will not guess.
 */
type Authorship = {
  created_by: Author | null;
  created_at: string | null;
  edited_by: Author | null;
  edited_at: string | null;
};

type AuthoringProgram = Authorship & {
  id: number;
  title: string;
  status: string;
  credits: CreditHours[];
  format: ProgramFormat;
  color: Swatch | null;
  units: number;
  modules: number;
  enrollees: number;
  /** The cover's URL, or null. */
  cover?: string | null;
  cohort?: Cohort;
  checklist?: ChecklistItem[];
};

/** Who is taking a programme and how far through it they are, on average. */
type Cohort = {
  /** Enrolled, or on a plan that opens it. */
  participants: number;
  /** Average progress, 0–100. */
  percent: number;
};

/**
 * One line of a programme's ready-to-publish checklist. Advice, not a gate:
 * publishing is never refused for an unticked line.
 */
type ChecklistItem = {
  key: string;
  label: string;
  done: boolean;
  /** The first item to open to fix it, or 0. */
  node_id: number;
};

type CreditHours = {
  jurisdiction: string;
  label: string;
  hours: number;
};

/**
 * One node of the curriculum tree.
 *
 * `allowed_children` comes from the server rather than being restated here,
 * so the add menu and any future drop rules cannot drift from what the API
 * will actually accept.
 */
type TreeNode = Authorship & {
  id: number;
  type: NodeType;
  title: string;
  status: string;
  menu_order: number;
  allowed_children: NodeType[];
  /** Its own colour only. Without one it shows its parent's; see TreeView. */
  color: Swatch | null;
  children: TreeNode[];
  /** Events only. */
  starts_at?: string;
  /** Units and modules: when a held one opens, or "" when it is not held. */
  release_at?: string;
  /** Modules: whether the body carries a video, and whether its text is written. */
  has_video?: boolean;
  has_transcript?: boolean;
  /** Scenarios only. */
  has_model_answer?: boolean;
  /** Quizzes only: how many questions have been written. */
  questions?: number;
  /** Quizzes only: whether passing is required to complete the module. */
  gates_completion?: boolean;
  /** Quizzes only: learners who have the programme may study it with the answers showing. */
  study_mode?: boolean;
  /** Programmes only. */
  credits?: CreditHours[];
  /** Programmes only. */
  format?: ProgramFormat;
  /** Programmes only: how the course room is dressed. */
  room_theme?: RoomTheme;
  /** Programmes only: learners mark their own modules complete (never with CLE credit hours). */
  self_completion?: boolean;
  /** Whether CLE credit applies to a programme. Off: nothing about credit is shown. */
  cle?: boolean;
  /** Events only: minutes. */
  duration?: number;
  /** Events only. */
  join_url?: string;
  /** Programmes only: topics, for the catalogue. */
  topics?: string[];
  /** Programmes only: the cover's URL, or null. */
  cover?: string | null;
  /** Programmes only: which plans open it, and its price alone. */
  access?: ProgramAccess;
  /** The programme at the root of a tree only: its checklist and cohort. */
  checklist?: ChecklistItem[];
  cohort?: Cohort;
  /** Webinar programmes only: the live session, or null when it has none. */
  live?: WebinarLive | null;
};

/** A webinar's live session as the builder edits it. */
type WebinarLive = {
  event_id: number;
  /** 'Y-m-d H:i:s' in the site's timezone, or "". */
  starts_at: string;
  duration: number;
  join_url: string;
};

/** A session on the webinars hub: the session, and which programme it is in. */
type WebinarSession = SessionEvent & {
  program: {
    id: number;
    title: string;
    format: ProgramFormat;
    color: Swatch | null;
  };
  /** Where "details" leads: the video page for a webinar, the unit for a series. */
  href: string;
};

type Webinars = {
  /** Soonest first, including any still running. */
  upcoming: WebinarSession[];
  /** Webinars with no session still to come. */
  on_demand: TrainingProgram[];
  /** The server's clock, ISO 8601. */
  now: string;
};

/** A file attached to a node through the builder. */
type UploadedMedia = {
  id: number;
  /** What to drop into the body — `[[media:12]]`. */
  token: string;
  filename: string;
  title: string;
  mime: string;
  is_image: boolean;
  url: string;
  /** True when it lives behind the per-programme download gate. */
  protected: boolean;
};

/** A region of the body the authored syntax cannot spell. */
type PreservedRegion = {
  /** The token standing in for it in `body`. */
  token: string;
  /** What it is, for the note beside the editor — "Table", "Image gallery". */
  label: string;
};

/**
 * One node opened for editing.
 *
 * `body` is the authored text, not HTML — the server turns it into block
 * markup. Anything the syntax cannot spell appears in it as a token, listed in
 * `preserved`: the author can move or delete one, and its content is copied
 * back from the stored post on save rather than round-tripped through here.
 *
 * `editable` is always true and kept only so older callers keep working.
 */
type NodeDetail = Omit<TreeNode, "questions"> & {
  /** Modules: the transcript of the video, or "". */
  transcript?: string;
  body: string;
  editable: boolean;
  preserved: PreservedRegion[];
  excerpt: string;
  rendered: string;
  parent: Ref | null;
  program: Ref | null;
  /** The colour it shows while it has none of its own. */
  inherited_color: Swatch | null;
  /**
   * Quizzes only. The tree carries a count; opening the node carries the
   * questions themselves, answers included, because this route is staff-only.
   */
  questions?: QuizQuestion[];
  pass_mark?: number;
  max_score?: number;
};

export type {
  Me,
  Author,
  Authorship,
  NodeType,
  QuizQuestionType,
  QuizChoice,
  QuizQuestion,
  AuthoringProgram,
  CreditHours,
  TreeNode,
  NodeDetail,
  PreservedRegion,
  UploadedMedia,
};
