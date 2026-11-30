"use client";

import { useRef, useState, useSyncExternalStore } from "react";
import dynamic from "next/dynamic";

import { Button } from "@pcle/ui/components/button";

import { parseBody, roundTrips, serializeBody } from "@/lib/body-syntax";
import type { PreservedRegion } from "@/lib/types";

import PlainBodyEditor from "./body-editor-plain";
import { AttachedNote, PreservedNote } from "./body-editor-parts";
import { useBodyUploads } from "./body-upload";

/**
 * The body field: a visual editor, with the plain text a click away.
 *
 * Both write the same text into a field called `name`, and the server still
 * builds the block markup from that text — see authoring-content.php, which is
 * emphatic that a client never sends HTML. Which editor is showing changes how
 * the text is typed, never what is posted.
 *
 * The visual editor is the default, but it is only ever used for a body it can
 * write back unchanged. One it cannot — the check is body-syntax.roundTrips —
 * opens in plain text with a note, so opening a page is never a way to rewrite
 * it.
 */

const RichBodyEditor = dynamic(() => import("./body-editor-rich"), {
  ssr: false,
  loading: () => (
    <div
      aria-busy="true"
      className="min-h-64 animate-pulse rounded-lg border border-input bg-zinc-50"
    />
  ),
});

type Mode = "rich" | "plain";

const PREFERENCE_KEY = "pcle.bodyEditor";

/*
 * Which editor the author last chose, kept in the browser so it holds from one
 * page to the next. Storage can be missing or refused (private windows), so
 * the choice is also held in memory and the toggle works either way.
 */
let preference: Mode | null = null;
const listeners = new Set<() => void>();

function readPreference(): Mode {
  if (preference) return preference;

  try {
    preference = localStorage.getItem(PREFERENCE_KEY) === "plain" ? "plain" : "rich";
  } catch {
    preference = "rich";
  }

  return preference;
}

function writePreference(mode: Mode) {
  preference = mode;

  try {
    localStorage.setItem(PREFERENCE_KEY, mode);
  } catch {
    // Held in memory for this visit.
  }

  listeners.forEach((listener) => listener());
}

function subscribe(listener: () => void) {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

/** Same words, whatever the spacing: what the server would read the same. */
function squash(text: string) {
  return text.replace(/\s+/g, " ").trim();
}

/**
 * Whether the visual editor can take this text on, rewriting at most its
 * spacing. Looser than roundTrips, which guards opening a stored body: this
 * is for text the author has just been typing, where a join of two plain
 * lines is harmless and the server reads it identically.
 */
function holdsWords(text: string) {
  return squash(serializeBody(parseBody(text))) === squash(text);
}

export default function BodyEditor({
  name = "body",
  defaultValue,
  preserved = [],
  nodeId,
  rows = 18,
  id = "node-body",
}: {
  name?: string;
  defaultValue: string;
  /**
   * The node files are attached to. Without it the attach button is not
   * offered at all, because there is nothing to attach them to.
   */
  nodeId?: number;
  /**
   * Regions of the body the authored syntax cannot spell. They appear in the
   * text as tokens; the note below the field says what each one is, because a
   * bare `[[block:2:9f1c…]]` in the middle of a draft is otherwise unreadable.
   */
  preserved?: PreservedRegion[];
  rows?: number;
  id?: string;
}) {
  // Server and first client render agree on "rich"; a stored "plain" takes
  // over straight after, without a hydration mismatch.
  const preferred = useSyncExternalStore(subscribe, readPreference, () => "rich" as Mode);

  const [opensAsRich] = useState(() => roundTrips(defaultValue));
  const [override, setOverride] = useState<Mode | null>(null);
  const [seed, setSeed] = useState(defaultValue);
  const [notice, setNotice] = useState<string | null>(
    opensAsRich ? null : "This body is shown as plain text, because the visual editor would change how it is laid out."
  );
  const [dropping, setDropping] = useState(false);

  const mode: Mode = override ?? (opensAsRich ? preferred : "plain");

  const latest = useRef(defaultValue);
  const insertRef = useRef<(token: string, filename: string) => void>(() => {});

  const uploads = useBodyUploads(nodeId, (token, filename) =>
    insertRef.current(token, filename)
  );

  function switchMode() {
    if (mode === "rich") {
      setSeed(latest.current);
      setOverride("plain");
      setNotice(null);
      writePreference("plain");
      return;
    }

    if (!holdsWords(latest.current)) {
      setNotice("The visual editor cannot show this text without changing it, so it stays as plain text.");
      return;
    }

    setSeed(serializeBody(parseBody(latest.current)));
    setOverride("rich");
    setNotice(null);
    writePreference("rich");
  }

  const modeSwitch = (
    <Button
      type="button"
      variant="ghost"
      size="sm"
      className="ml-auto text-zinc-600"
      onClick={switchMode}
    >
      {mode === "rich" ? "Edit as plain text" : "Visual editor"}
    </Button>
  );

  const shared = {
    id,
    name,
    seed,
    nodeId,
    preserved,
    rows,
    dropping,
    setDropping,
    uploading: uploads.uploading,
    uploadFiles: uploads.uploadFiles,
    setUploadError: uploads.setError,
    registerInsert: (insert: (token: string, filename: string) => void) => {
      insertRef.current = insert;
    },
    onText: (text: string) => {
      latest.current = text;
    },
    modeSwitch,
  };

  return (
    <div className="mt-1">
      {mode === "rich" ? (
        <RichBodyEditor
          key="rich"
          {...shared}
          onUnsupported={(reason) => {
            setSeed(latest.current);
            setOverride("plain");
            setNotice(reason);
          }}
        />
      ) : (
        <PlainBodyEditor key="plain" {...shared} />
      )}

      {nodeId !== undefined && (
        <p id={`${id}-drop-hint`} className="mt-1 text-xs text-zinc-500">
          {uploads.uploading
            ? "Attaching…"
            : "Drop a PDF, Word document or image on the text to attach it where you let go, or paste an image to attach it at the cursor."}
        </p>
      )}

      {notice && (
        <p className="mt-2 text-sm text-zinc-600" role="status">
          {notice}
        </p>
      )}

      {uploads.error && (
        <p className="mt-2 text-sm text-red-700" role="alert">
          {uploads.error}
        </p>
      )}

      <AttachedNote attached={uploads.attached} />
      <PreservedNote preserved={preserved} />
    </div>
  );
}
