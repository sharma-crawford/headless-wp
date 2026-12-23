import { cache } from "react";

import { getAuthToken, setAuthCookie, clearAuthCookie } from "@/lib/auth";
import { DEFAULT_SETTINGS, changesFromDefaults, mergeSettings } from "@/lib/colours";
import type { ColourSettings, Swatch } from "@/lib/colours";
import type {
  AuthoringProgram,
  Billing,
  BillingCheck,
  BillingSettings,
  CertificateResult,
  SearchResponse,
  SubscriberReport,
  Plan,
  Catalogue,
  CatalogueDetail,
  CatalogueProgram,
  QuizStudy,
  EnrollmentResult,
  People,
  Person,
  Me,
  ModuleDetail,
  ParticipantProgress,
  NodeDetail,
  UploadedMedia,
  NodeType,
  Program,
  ProgramFormat,
  ProgramReport,
  QuizForTaking,
  QuizQuestion,
  QuizResult,
  ReportCsv,
  TrainingProgram,
  Webinars,
  TreeNode,
  UnitDetail,
} from "@/lib/types";

const WORDPRESS_API_URL = process.env.WORDPRESS_API_URL;

/**
 * Where WordPress lives for a BROWSER, which is not always where it lives for
 * this server: in Docker the API is reached at http://wordpress/wp-json, a
 * hostname only the container network can resolve. Anything rendered as a link
 * has to use this instead, and simply not be offered when it is unset.
 */
const WORDPRESS_SITE_URL = process.env.WORDPRESS_SITE_URL ?? "";

class WordPressAuthError extends Error {
  constructor(message = "Invalid username or password.") {
    super(message);
    this.name = "WordPressAuthError";
  }
}

/** Too many wrong passwords: WordPress is refusing sign-in for this account for a while. */
class WordPressLockedError extends Error {
  constructor(message = "Too many wrong passwords. Try again in a few minutes.") {
    super(message);
    this.name = "WordPressLockedError";
  }
}

class WordPressApiError extends Error {
  status: number;
  /** WordPress's own error code, e.g. `pcle_quiz_required`. */
  code?: string;
  /** The `data` payload WordPress attached, when it sent one. */
  data?: unknown;
  /**
   * WordPress's own sentence for the refusal, when it wrote one — "Rank 2 is
   * already Plus". Shown to people only where the plugin's wording is meant
   * for them; elsewhere the app says it in its own words.
   */
  detail?: string;

  constructor(
    message: string,
    status: number,
    code?: string,
    data?: unknown,
    detail?: string
  ) {
    super(message);
    this.name = "WordPressApiError";
    this.status = status;
    this.code = code;
    this.data = data;
    this.detail = detail;
  }
}

type WordPressFetchOptions = RequestInit & {
  auth?: boolean;
};

async function wordpressFetch(
  path: string,
  { auth = false, headers, ...options }: WordPressFetchOptions = {}
) {
  if (!WORDPRESS_API_URL) {
    throw new Error("WORDPRESS_API_URL is not configured.");
  }

  const requestHeaders = new Headers(headers);

  if (auth) {
    const token = await getAuthToken();

    if (!token) {
      throw new WordPressAuthError("Not authenticated.");
    }

    requestHeaders.set("Authorization", `Bearer ${token}`);
  }

  /*
   * Reads are tried up to three times. WordPress sits behind the host's bot
   * protection, which now and then answers a server's request with an HTML
   * "are you human" page and a 2xx status instead of JSON (in the logs as
   * "WordPress returned a malformed response"), and a busy host sometimes
   * answers 502/503/504. Both pass on a second try. Writes are tried once:
   * repeating one that may have gone through could do it twice.
   */
  const method = (options.method ?? "GET").toUpperCase();
  const attempts = method === "GET" ? 3 : 1;
  let lastFailure = "no answer";

  for (let attempt = 1; attempt <= attempts; attempt++) {
    if (attempt > 1) {
      await new Promise((resolve) => setTimeout(resolve, 250 * attempt * attempt));
    }

    let response: Response;
    try {
      response = await fetch(`${WORDPRESS_API_URL}${path}`, {
        ...options,
        headers: requestHeaders,
        cache: options.cache ?? "no-store",
        // Next.js reuses the answer to an identical GET within one page render,
        // which would hand every retry the same failed answer. A request with its
        // own signal is not reused, and gives a stuck call an end (20 seconds).
        signal: options.signal ?? AbortSignal.timeout(20_000),
      });
    } catch (error) {
      lastFailure = `could not connect (${error instanceof Error ? error.message : "unknown"})`;
      continue;
    }

    if ([502, 503, 504].includes(response.status) && attempt < attempts) {
      lastFailure = `status ${response.status}`;
      continue;
    }

    if (!response.ok) {
      /*
       * A refusal often carries the reason: which quiz is blocking a module,
       * which required questions were left blank. Reading it here is what lets
       * an action say something true to the participant instead of "try again".
       */
      let body: { code?: string; data?: unknown; message?: string } | null = null;

      try {
        body = (await response.json()) as { code?: string; data?: unknown; message?: string };
      } catch {
        body = null;
      }

      throw new WordPressApiError(
        response.status === 401 || response.status === 403
          ? "WordPress rejected the request as unauthorized."
          : `WordPress request to ${path} failed.`,
        response.status,
        body?.code,
        body?.data,
        typeof body?.message === "string" ? body.message : undefined
      );
    }

    const text = await response.text();

    try {
      return JSON.parse(text) as unknown;
    } catch {
      // Say what came back (the start of it, never headers or tokens), so the
      // next one is not a mystery. It is an HTML page, not account data.
      lastFailure = `status ${response.status}, ${response.headers.get("content-type") ?? "no content type"}, starts: ${text.slice(0, 120).replace(/\s+/g, " ")}`;
    }
  }

  console.error(`WordPress ${method} ${path} failed after ${attempts} ${attempts === 1 ? "try" : "tries"}: ${lastFailure}`);
  throw new Error(`WordPress returned a malformed response for ${path}.`);
}

async function login(username: string, password: string): Promise<void> {
  if (!WORDPRESS_API_URL) {
    throw new Error("WORDPRESS_API_URL is not configured.");
  }

  let response: Response;
  try {
    response = await fetch(`${WORDPRESS_API_URL}/jwt-auth/v1/token`, {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ username, password }),
      cache: "no-store",
    });
  } catch {
    throw new Error("WordPress is unavailable. Please try again later.");
  }

  if (response.status === 403 || response.status === 401 || response.status === 429) {
    // The JWT plugin prefixes the code ("[jwt_auth] pcle_login_locked"); the plugin's own wording is shown.
    const refusal = (await response.json().catch(() => null)) as { code?: string; message?: string } | null;

    if (refusal?.code?.includes("pcle_login_locked")) {
      throw new WordPressLockedError(refusal.message?.replace(/<[^>]*>/g, "").trim() || undefined);
    }

    throw new WordPressAuthError();
  }

  if (!response.ok) {
    throw new Error("WordPress login failed. Please try again later.");
  }

  let data: unknown;
  try {
    data = await response.json();
  } catch {
    throw new Error("WordPress returned a malformed login response.");
  }

  const token =
    typeof data === "object" && data !== null && "token" in data
      ? (data as { token: unknown }).token
      : undefined;

  if (typeof token !== "string" || token.length === 0) {
    throw new Error("WordPress login response did not include a token.");
  }

  await setAuthCookie(token);
}

async function logout(): Promise<void> {
  await clearAuthCookie();
}

/** The signed-in person's own account. */
type Account = {
  id: number;
  username: string;
  display_name: string;
  email: string;
};

async function getAccount(): Promise<Account> {
  return wordpressFetch("/platform-cle/v1/account", {
    auth: true,
  }) as Promise<Account>;
}

/**
 * The programmes on this reader's My Training, each with the colour they
 * chose for it and the colour it has otherwise. `shown` is false when an
 * administrator has hidden colours from participants.
 */
type MyColours = {
  shown: boolean;
  programs: { id: number; title: string; color: Swatch | null; program_color: Swatch | null }[];
};

async function getMyColours(): Promise<MyColours> {
  return wordpressFetch("/platform-cle/v1/me/colours", { auth: true }) as Promise<MyColours>;
}

/** "" clears it, so the programme shows its own colour again. */
async function setMyColour(programId: number, color: Swatch | ""): Promise<void> {
  await wordpressFetch(`/platform-cle/v1/me/colours/${programId}`, {
    auth: true,
    method: "PUT",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ color }),
  });
}

async function changeUsername(
  username: string,
  currentPassword: string
): Promise<Account> {
  return wordpressFetch("/platform-cle/v1/account/username", {
    auth: true,
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ username, current_password: currentPassword }),
  }) as Promise<Account>;
}

/**
 * Changes the password. Every token issued so far stops working, this
 * session's included — the caller signs in again with the new one.
 */
async function changePassword(
  currentPassword: string,
  newPassword: string
): Promise<void> {
  await wordpressFetch("/platform-cle/v1/account/password", {
    auth: true,
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({
      current_password: currentPassword,
      new_password: newPassword,
    }),
  });
}

/**
 * Asks for a set-password link by email. WordPress answers the same whether or
 * not the address has an account, so this says nothing about who does.
 */
async function requestPasswordReset(email: string): Promise<void> {
  await wordpressFetch("/platform-cle/v1/account/forgot", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ email }),
  });
}

/** Sets the password, given the login and one-time key from the emailed link. */
async function resetPassword(login: string, key: string, password: string): Promise<void> {
  await wordpressFetch("/platform-cle/v1/account/reset", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ login, key, password }),
  });
}

/** Whether the public may sign themselves up. Public: the sign-in page asks. */
async function getSignupOpen(): Promise<boolean> {
  try {
    const result = (await wordpressFetch("/platform-cle/v1/signup-settings")) as { open?: boolean };
    return Boolean(result.open);
  } catch {
    // Not knowing is closed: an offer to sign up that then fails is worse than no offer.
    return false;
  }
}

/** An administrator opens or closes public sign-up. */
async function setSignupOpen(open: boolean): Promise<void> {
  await wordpressFetch("/platform-cle/v1/signup-settings", {
    auth: true,
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ open }),
  });
}

/** Starts a sign-up: the plugin emails a link, and makes no account until it is followed. */
async function requestSignup(input: { email: string; name: string; plan: string; website: string }): Promise<void> {
  await wordpressFetch("/platform-cle/v1/account/signup", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(input),
  });
}

/** Follows the emailed link: makes the account and returns what the set-password page needs. */
async function verifySignup(key: string): Promise<{ login: string; key: string }> {
  return wordpressFetch("/platform-cle/v1/account/verify", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ key }),
  }) as Promise<{ login: string; key: string }>;
}

/** The signed-in person's subscription. */
/** A programme's certificate for the signed-in reader, or (staff) for a participant. */
async function getCertificate(programId: number, userId?: number): Promise<CertificateResult> {
  return wordpressFetch(`/platform-cle/v1/certificates/${programId}${userId ? `?user=${userId}` : ""}`, {
    auth: true,
  }) as Promise<CertificateResult>;
}

/** Searches the content the signed-in reader can open. */
async function searchContent(query: string): Promise<SearchResponse> {
  return wordpressFetch(`/platform-cle/v1/search?q=${encodeURIComponent(query)}`, { auth: true }) as Promise<SearchResponse>;
}

/** Active subscribers by month, for administrators. */
async function getSubscriberReport(): Promise<SubscriberReport> {
  return wordpressFetch("/platform-cle/v1/reports/subscribers", { auth: true }) as Promise<SubscriberReport>;
}

async function getSubscriberReportCsv(): Promise<ReportCsv> {
  return wordpressFetch("/platform-cle/v1/reports/subscribers/csv", { auth: true }) as Promise<ReportCsv>;
}

async function getBilling(): Promise<Billing> {
  return wordpressFetch("/platform-cle/v1/billing", { auth: true }) as Promise<Billing>;
}

/** Starts a subscription; returns the PayPal address to approve it at. */
async function startSubscription(plan: string): Promise<string> {
  const result = (await wordpressFetch("/platform-cle/v1/billing/subscribe", {
    auth: true,
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ plan }),
  })) as { approve_url: string };

  return result.approve_url;
}

/** Back from PayPal: reads the subscription and applies it. */
async function confirmSubscription(subscriptionId: string): Promise<{ active: boolean; billing: Billing }> {
  return wordpressFetch("/platform-cle/v1/billing/confirm", {
    auth: true,
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ subscription_id: subscriptionId }),
  }) as Promise<{ active: boolean; billing: Billing }>;
}

async function cancelSubscription(): Promise<Billing> {
  return wordpressFetch("/platform-cle/v1/billing/cancel", { auth: true, method: "POST" }) as Promise<Billing>;
}

async function getBillingSettings(): Promise<BillingSettings> {
  return wordpressFetch("/platform-cle/v1/billing/settings", { auth: true }) as Promise<BillingSettings>;
}

/** Asks PayPal, for real, whether the credentials, plans and webhook work. */
async function testBilling(): Promise<BillingCheck[]> {
  const result = (await wordpressFetch("/platform-cle/v1/billing/test", {
    auth: true,
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: "{}",
  })) as { checks: BillingCheck[] };

  return result.checks;
}

async function setBillingGrace(graceDays: number): Promise<BillingSettings> {
  return wordpressFetch("/platform-cle/v1/billing/settings", {
    auth: true,
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ grace_days: graceDays }),
  }) as Promise<BillingSettings>;
}

async function getMyTraining(): Promise<{ programs: TrainingProgram[] }> {
  return wordpressFetch("/platform-cle/v1/my-training", {
    auth: true,
  }) as Promise<{ programs: TrainingProgram[] }>;
}

/**
 * A programme as this reader sees it.
 *
 * `preview` asks the plugin to answer as a participant with nothing
 * recorded: no completions, no passes, every quiz gate closed. It is
 * honoured for teaching staff only, and it writes nothing — see
 * pcle_previewing_as_participant() in the plugin.
 */
/**
 * A quiz opened for study, with the right answers and feedback showing.
 * Only for learners who have the programme, and only when an author allowed
 * it on this quiz (403 otherwise).
 */
async function getQuizStudy(id: number): Promise<QuizStudy> {
  return wordpressFetch(`/platform-cle/v1/quizzes/${id}/study`, { auth: true }) as Promise<QuizStudy>;
}

async function getProgram(id: number, preview = false): Promise<Program> {
  return wordpressFetch(
    `/platform-cle/v1/programs/${id}${preview ? "?preview=1" : ""}`,
    { auth: true }
  ) as Promise<Program>;
}

/** Every plan, lowest rank first. Public: the Pricing page reads it. */
async function getPlans(): Promise<{ plans: Plan[] }> {
  /*
   * With a token when there is one, so an administrator also sees holders.
   * An expired token is refused even on a public route, and the Pricing
   * page must not break for it: ask again as nobody.
   */
  if (await getAuthToken()) {
    try {
      return (await wordpressFetch("/platform-cle/v1/plans", { auth: true })) as { plans: Plan[] };
    } catch {
      // Fall through.
    }
  }

  return wordpressFetch("/platform-cle/v1/plans") as Promise<{ plans: Plan[] }>;
}

type PlanInput = {
  paypal_plan_id?: string;
  name: string;
  rank: number;
  price: string;
  description: string;
  features: string[];
};

async function savePlan(input: PlanInput, id?: string): Promise<Plan> {
  return wordpressFetch(id ? `/platform-cle/v1/plans/${id}` : "/platform-cle/v1/plans", {
    auth: true,
    method: id ? "PATCH" : "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(input),
  }) as Promise<Plan>;
}

async function deletePlan(id: string): Promise<void> {
  await wordpressFetch(`/platform-cle/v1/plans/${id}`, { auth: true, method: "DELETE" });
}

/** Gives someone a plan ("" takes it away), optionally until a date. */
async function setPersonPlan(userId: number, plan: string, until: string): Promise<void> {
  await wordpressFetch(`/platform-cle/v1/people/${userId}/plan`, {
    auth: true,
    method: "PUT",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ plan, until }),
  });
}

/**
 * The public catalogue. No token: it is the one read that answers someone
 * signed out, and sending one would make it look like it needed it.
 */
async function getCatalogue(): Promise<Catalogue> {
  // The upstream host caches anonymous REST URLs even when our fetch uses
  // no-store and request revalidation headers. Bound that cache to a minute
  // so newly published programmes appear without a hosting-panel purge.
  const revision = Math.floor(Date.now() / 60_000);
  const catalogue = (await wordpressFetch(`/platform-cle/v1/catalogue?revision=${revision}`)) as Catalogue;

  return { ...catalogue, programs: catalogue.programs.map(withAccess) };
}

async function getCatalogueItem(id: number): Promise<CatalogueDetail> {
  const revision = Math.floor(Date.now() / 60_000);
  return withAccess(
    (await wordpressFetch(`/platform-cle/v1/catalogue/${id}?revision=${revision}`)) as CatalogueDetail
  );
}

/**
 * Fills in `access` when the plugin did not send it.
 *
 * The app deploys on every merge and the plugin deploys on its own, so for a
 * few minutes the app can be talking to a plugin from before plans existed.
 * "In no plan, not sold alone" is what that plugin means, and every screen
 * can then read `access` without asking whether it is there.
 */
function withAccess<T extends { access?: CatalogueProgram["access"] }>(program: T): T & {
  access: CatalogueProgram["access"];
} {
  return {
    ...program,
    access: program.access ?? { min_rank: 0, plan: null, sold_alone: false, price: "" },
  };
}

/** The webinars hub: upcoming sessions and on-demand webinars for this reader. */
async function getWebinars(): Promise<Webinars> {
  return wordpressFetch("/platform-cle/v1/webinars", {
    auth: true,
  }) as Promise<Webinars>;
}

async function getUnit(id: number, preview = false): Promise<UnitDetail> {
  return wordpressFetch(
    `/platform-cle/v1/units/${id}${preview ? "?preview=1" : ""}`,
    { auth: true }
  ) as Promise<UnitDetail>;
}

async function getModule(id: number, preview = false): Promise<ModuleDetail> {
  return wordpressFetch(
    `/platform-cle/v1/modules/${id}${preview ? "?preview=1" : ""}`,
    { auth: true }
  ) as Promise<ModuleDetail>;
}

/**
 * Records (or clears) completion of a module for the signed-in user.
 *
 * WordPress decides whether this is allowed — the endpoint requires access to
 * the module's programme, not merely a signed-in participant.
 */
async function setModuleCompletion(
  moduleId: number,
  completed: boolean
): Promise<void> {
  await wordpressFetch("/platform-cle/v1/progress", {
    auth: true,
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ module_id: moduleId, completed }),
  });
}

async function getQuiz(id: number, preview = false): Promise<QuizForTaking> {
  return wordpressFetch(
    `/platform-cle/v1/quizzes/${id}${preview ? "?preview=1" : ""}`,
    { auth: true }
  ) as Promise<QuizForTaking>;
}

/**
 * Sits a quiz.
 *
 * The answers go up as they were given; the marking comes back from the
 * server. Nothing here knows which answer is right, and that is the point —
 * the client is never sent enough to work it out.
 */
async function submitQuizAttempt(
  id: number,
  answers: Record<string, string | string[]>
): Promise<QuizResult> {
  return wordpressFetch(`/platform-cle/v1/quizzes/${id}/attempts`, {
    auth: true,
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ answers }),
  }) as Promise<QuizResult>;
}

async function getProgramReport(id: number): Promise<ProgramReport> {
  return wordpressFetch(`/platform-cle/v1/reports/programs/${id}`, {
    auth: true,
  }) as Promise<ProgramReport>;
}

/**
 * The export rows, as the plugin composed them.
 *
 * Rows rather than a finished file: the plugin already decides the columns,
 * their order and their escaping, and a second implementation of that here
 * would be a second thing to keep in step.
 */
async function getProgramReportCsv(id: number): Promise<ReportCsv> {
  return wordpressFetch(`/platform-cle/v1/reports/programs/${id}/csv`, {
    auth: true,
  }) as Promise<ReportCsv>;
}

/**
 * One participant in a programme, module by module, for the instructor who
 * marks their completions.
 */
async function getParticipantProgress(
  programId: number,
  userId: number
): Promise<ParticipantProgress> {
  return wordpressFetch(
    `/platform-cle/v1/reports/programs/${programId}/participants/${userId}`,
    { auth: true }
  ) as Promise<ParticipantProgress>;
}

/**
 * Records — or takes back — a participant's completion of a module. Staff
 * only; the plugin refuses it while a required quiz is unpassed.
 */
async function setParticipantModuleCompletion(
  programId: number,
  userId: number,
  moduleId: number,
  completed: boolean
): Promise<ParticipantProgress> {
  return wordpressFetch(
    `/platform-cle/v1/reports/programs/${programId}/participants/${userId}/progress`,
    {
      auth: true,
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ module_id: moduleId, completed }),
    }
  ) as Promise<ParticipantProgress>;
}

/* ------------------------------------------------------------------ */
/* Participants                                                        */
/* ------------------------------------------------------------------ */

/**
 * Enrols a pasted list of addresses into a programme.
 *
 * The list goes over as the string it was pasted as. Splitting it here would
 * mean this and wp-admin each deciding what "a, b; c" means, and the plugin
 * already has an answer.
 *
 * `create` asks for accounts for the addresses that have none. It is a
 * request, not an instruction: the plugin honours it only for a reader who
 * may create users, and says in the result whether it did.
 */
async function enrollByEmail(
  programId: number,
  emails: string,
  create = false
): Promise<EnrollmentResult> {
  return wordpressFetch("/platform-cle/v1/enrollments", {
    auth: true,
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ program_id: programId, emails, create }),
  }) as Promise<EnrollmentResult>;
}

/**
 * Removes one participant from a programme.
 *
 * Parameters in the query string rather than a body: a DELETE body is legal
 * but not reliably forwarded, and a request whose parameters a proxy dropped
 * would arrive as a malformed request rather than as nothing.
 */
async function unenrollParticipant(
  programId: number,
  userId: number
): Promise<void> {
  const query = new URLSearchParams({
    program_id: String(programId),
    user_id: String(userId),
  });

  await wordpressFetch(`/platform-cle/v1/enrollments?${query}`, {
    auth: true,
    method: "DELETE",
  });
}

/* ------------------------------------------------------------------ */
/* People                                                              */
/* ------------------------------------------------------------------ */

/** Every account staff may see, with the roles the app may grant. */
async function getPeople(search = ""): Promise<People> {
  const query = search ? `?search=${encodeURIComponent(search)}` : "";

  return wordpressFetch(`/platform-cle/v1/people${query}`, {
    auth: true,
  }) as Promise<People>;
}

/**
 * Changes what someone may do.
 *
 * The refusals live in the plugin — your own role, an administrator's, a role
 * outside the grantable two — so this sends the request and reports what came
 * back rather than deciding anything.
 */
async function setPersonRole(id: number, role: string): Promise<Person> {
  return wordpressFetch(`/platform-cle/v1/people/${id}`, {
    auth: true,
    method: "PATCH",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ role }),
  }) as Promise<Person>;
}

/* ------------------------------------------------------------------ */
/* Authoring                                                           */
/* ------------------------------------------------------------------ */

/**
 * Who is signed in, and what they may do.
 *
 * The rest of the app assumes a participant; this is what lets it offer the
 * builder to the people who have one and nobody else.
 */
const getMe = cache(async (): Promise<Me> => {
  /*
   * Cached per request: the header asks for the reader's name and the
   * navigation asks for their role, and both render on every screen.
   */
  return wordpressFetch("/platform-cle/v1/me", { auth: true }) as Promise<Me>;
});

async function getAuthoringPrograms(): Promise<{
  programs: AuthoringProgram[];
}> {
  return wordpressFetch("/platform-cle/v1/authoring/programs", {
    auth: true,
  }) as Promise<{ programs: AuthoringProgram[] }>;
}

async function getProgramTree(id: number): Promise<TreeNode> {
  return wordpressFetch(`/platform-cle/v1/authoring/programs/${id}/tree`, {
    auth: true,
  }) as Promise<TreeNode>;
}

async function getNode(id: number): Promise<NodeDetail> {
  return wordpressFetch(`/platform-cle/v1/authoring/nodes/${id}`, {
    auth: true,
  }) as Promise<NodeDetail>;
}

/**
 * Attaches a file to one node.
 *
 * The FormData is passed through untouched: setting a Content-Type here would
 * be wrong, because only fetch knows the multipart boundary it generated.
 */
async function uploadNodeMedia(
  id: number,
  file: File
): Promise<UploadedMedia> {
  const body = new FormData();
  body.set("file", file);

  return wordpressFetch(`/platform-cle/v1/authoring/nodes/${id}/media`, {
    auth: true,
    method: "POST",
    body,
  }) as Promise<UploadedMedia>;
}

/**
 * A one-time address the browser can send a large file to directly.
 *
 * The web host caps a request at about 4 MB, so a song cannot come through
 * uploadNodeMedia(). The plugin hands out a short-lived address instead
 * (direct-upload.php); the file goes to WordPress without passing here.
 */
async function requestUploadTicket(
  id: number
): Promise<{ url: string; expires_in: number; max_bytes: number }> {
  return wordpressFetch(`/platform-cle/v1/authoring/nodes/${id}/upload-ticket`, {
    auth: true,
    method: "POST",
  }) as Promise<{ url: string; expires_in: number; max_bytes: number }>;
}

async function createNode(input: {
  type: NodeType;
  parentId: number;
  title: string;
}): Promise<TreeNode> {
  return wordpressFetch("/platform-cle/v1/authoring/nodes", {
    auth: true,
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({
      type: input.type,
      parent_id: input.parentId,
      title: input.title,
    }),
  }) as Promise<TreeNode>;
}

/**
 * A whole programme as a backup file's contents.
 *
 * Left as `unknown` on purpose: the app never reads inside a backup. It
 * carries the file from WordPress to the author and back, and the plugin is
 * the only thing that knows — and versions — what is in it.
 */
async function exportProgram(id: number): Promise<unknown> {
  return wordpressFetch(`/platform-cle/v1/authoring/programs/${id}/export`, {
    auth: true,
  });
}

/** Restores a backup as a new, draft programme. */
async function importProgram(
  backup: unknown
): Promise<{ id: number; title: string; items: number }> {
  return wordpressFetch("/platform-cle/v1/authoring/programs/import", {
    auth: true,
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(backup),
  }) as Promise<{ id: number; title: string; items: number }>;
}

/** Only the fields present are sent, so nothing unsent gets blanked. */
async function updateNode(
  id: number,
  changes: {
    title?: string;
    status?: string;
    /** Units and modules: a local date and time to hold it until, or "" to open it now. */
    release_at?: string;
    /** Modules: the text of the video, or "" to remove it. */
    transcript?: string;
    /** Authored text. The server builds the markup; we never send HTML. */
    body?: string;
    excerpt?: string;
    credits?: Record<string, number>;
    /** Programmes. Becoming a webinar reshapes it on the server, or is refused. */
    format?: ProgramFormat;
    /** Programmes. A slug from the plugin's short list; "default" clears it. */
    room_theme?: string;
    /** Programmes. 409 when the programme carries CLE credit hours. */
    self_completion?: boolean;
    cle?: boolean;
    /**
     * Webinars: their live session. Each field optional; starts_at "" removes
     * the session.
     */
    live?: { starts_at?: string; duration?: number; join_url?: string };
    /** Programmes: topic names, replacing the old ones. */
    topics?: string[];
    /** Programmes: an image attached to it, or 0 to clear the cover. */
    cover?: number;
    /** Programmes, administrators only: which plans open it, and its price alone. */
    access?: { min_rank?: number; sold_alone?: boolean; price?: string };
    /** A swatch name, or "" to clear it so the item inherits again. */
    color?: Swatch | "";
    /** Quizzes. The server sanitises and re-keys these; it owns the rules. */
    questions?: QuizQuestion[];
    pass_mark?: number;
    gates_completion?: boolean;
    study_mode?: boolean;
  }
): Promise<TreeNode> {
  return wordpressFetch(`/platform-cle/v1/authoring/nodes/${id}`, {
    auth: true,
    method: "PATCH",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(changes),
  }) as Promise<TreeNode>;
}

async function deleteNode(id: number, cascade: boolean): Promise<void> {
  await wordpressFetch(
    `/platform-cle/v1/authoring/nodes/${id}?cascade=${cascade ? "1" : "0"}`,
    { auth: true, method: "DELETE" }
  );
}

/**
 * Sends the whole sibling list, which is what the endpoint expects: the list
 * is what changed, and sending it entire makes a retry harmless.
 */
async function reorderChildren(input: {
  parentId: number;
  childType: NodeType;
  ids: number[];
}): Promise<void> {
  await wordpressFetch("/platform-cle/v1/authoring/reorder", {
    auth: true,
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({
      parent_id: input.parentId,
      child_type: input.childType,
      ids: input.ids,
    }),
  });
}

/**
 * The site's colour settings, over the defaults.
 *
 * Once per request, however many components ask. Never throws: the root
 * layout draws every badge from this, and a WordPress that cannot be reached
 * should cost the site its custom colours, not its pages (the front door
 * already survives that, and this must not undo it).
 */
const getColourSettings = cache(async (): Promise<ColourSettings> => {
  try {
    return mergeSettings(await wordpressFetch("/platform-cle/v1/colour-settings"));
  } catch {
    return DEFAULT_SETTINGS;
  }
});

/**
 * Replaces what is stored with how these settings differ from the defaults.
 * The whole object each time, so the request says exactly what the site will
 * look like afterwards.
 */
async function saveColourSettings(settings: ColourSettings): Promise<void> {
  await wordpressFetch("/platform-cle/v1/colour-settings", {
    auth: true,
    method: "PUT",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(changesFromDefaults(settings)),
  });
}

export {
  WordPressLockedError,
  WORDPRESS_SITE_URL,
  wordpressFetch,
  login,
  logout,
  requestPasswordReset,
  resetPassword,
  getCertificate,
  searchContent,
  getSubscriberReport,
  getSubscriberReportCsv,
  getBilling,
  startSubscription,
  confirmSubscription,
  cancelSubscription,
  getBillingSettings,
  setBillingGrace,
  testBilling,
  getSignupOpen,
  setSignupOpen,
  requestSignup,
  verifySignup,
  getMyTraining,
  getProgram,
  getQuizStudy,
  getUnit,
  getModule,
  setModuleCompletion,
  getCatalogue,
  getCatalogueItem,
  getMe,
  getPlans,
  savePlan,
  deletePlan,
  setPersonPlan,
  getWebinars,
  getProgramReport,
  getProgramReportCsv,
  getParticipantProgress,
  setParticipantModuleCompletion,
  enrollByEmail,
  unenrollParticipant,
  getPeople,
  setPersonRole,
  getQuiz,
  submitQuizAttempt,
  getAuthoringPrograms,
  getNode,
  getProgramTree,
  exportProgram,
  importProgram,
  uploadNodeMedia,
  requestUploadTicket,
  createNode,
  updateNode,
  deleteNode,
  reorderChildren,
  getAccount,
  changeUsername,
  changePassword,
  getColourSettings,
  getMyColours,
  setMyColour,
  saveColourSettings,
  WordPressAuthError,
  WordPressApiError,
};

export type { Account, MyColours };
