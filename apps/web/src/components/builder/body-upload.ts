"use client";

import { useEffect, useRef, useState, useTransition } from "react";

import { requestUploadTicketAction, uploadMediaAction } from "@/app/actions/authoring";

/**
 * Attaching files to a body, shared by the visual and the plain-text editor.
 *
 * Both put a `[[media:N]]` marker where the file goes; they differ only in how
 * a marker is inserted, which they hand over as `insert`.
 */

/**
 * What the server accepts, mirrored so a wrong file is refused before it is
 * sent rather than after a round trip. The server still decides: this list is
 * pcle_authoring_upload_types() in rest-authoring.php, which sniffs the real
 * type rather than trusting the name.
 */
export const ACCEPTED_EXTENSIONS = ["pdf", "doc", "docx", "jpg", "jpeg", "png", "gif", "webp", "mp3", "m4a"];

/**
 * The most one upload may be through this app: bodySizeLimit in next.config.ts,
 * less room for the rest of the request. A larger file is not refused; it goes
 * straight to WordPress by a one-time address (see sendDirect), and the server
 * says what its own limit is.
 */
const MAX_UPLOAD_BYTES = 4 * 1024 * 1024 - 64 * 1024;

/** Why this file will not be sent, or null if it may be. */
function refusal(file: File): string | null {
  const extension = file.name.split(".").pop()?.toLowerCase() ?? "";

  if (!ACCEPTED_EXTENSIONS.includes(extension)) {
    return `${file.name} is not a file the builder takes — PDF, Word, an image (JPG, PNG, GIF, WebP) or audio (MP3, M4A).`;
  }

  return null;
}

type SendResult = {
  media?: { token: string; filename: string };
  error?: string;
};

/** A file small enough to come through this app, which is most of them. */
async function sendThroughApp(nodeId: number, file: File): Promise<SendResult> {
  const body = new FormData();
  body.set("file", file);

  return uploadMediaAction(nodeId, body);
}

/**
 * A large file, sent from the browser straight to WordPress.
 *
 * The app asks for a one-time address (with the author's own credentials, on
 * the server), then the browser posts the file to it. The file never passes
 * through this app, so the 4 MB the host allows a request here does not apply;
 * WordPress's own limit does, and its refusal is passed on in its own words.
 */
async function sendDirect(nodeId: number, file: File): Promise<SendResult> {
  const ticket = await requestUploadTicketAction(nodeId);

  if (ticket.error || !ticket.url) {
    return { error: ticket.error ?? "The upload could not be started." };
  }

  if (ticket.maxBytes && file.size > ticket.maxBytes) {
    const megabytes = Math.floor(ticket.maxBytes / (1024 * 1024));
    return { error: `${file.name} is over the ${megabytes} MB this site accepts.` };
  }

  const body = new FormData();
  body.set("file", file);

  try {
    const response = await fetch(ticket.url, { method: "POST", body });
    const json = await response.json();

    if (!response.ok || !json.token) {
      return { error: json?.message ?? "The file could not be attached." };
    }

    return { media: { token: json.token, filename: json.filename } };
  } catch {
    return { error: "The file could not be sent. Check the connection and try again." };
  }
}

/** Whether a drag is carrying files, as opposed to text being moved about. */
export function carriesFiles(dataTransfer: DataTransfer | null) {
  return dataTransfer ? Array.from(dataTransfer.types).includes("Files") : false;
}

/**
 * The files a paste should attach, or none if it is text.
 *
 * Only a paste with no plain text in it. A screenshot, or "Copy image" in a
 * browser, carries the image alone. Copying from Word or a web page often
 * carries an image *as well as* the text — a picture of the selection — and
 * that author meant to paste words, not to upload a snapshot of them.
 *
 * Screenshots arrive named "image.png" every time; a name with the time in it
 * tells the author which marker is which in the list below the field.
 */
export function pastedFiles(clipboard: DataTransfer): File[] {
  if (clipboard.files.length === 0 || clipboard.types.includes("text/plain")) {
    return [];
  }

  const stamp = new Date().toISOString().slice(0, 19).replace(/[-:]/g, "").replace("T", "-");

  return Array.from(clipboard.files).map((file, index) => {
    if (!/^image\.\w+$/i.test(file.name)) {
      return file;
    }

    const extension = file.name.split(".").pop();
    const suffix = clipboard.files.length > 1 ? `-${index + 1}` : "";

    return new File([file], `pasted-image-${stamp}${suffix}.${extension}`, {
      type: file.type,
    });
  });
}

export type Attached = { token: string; name: string };

export type BodyUploads = {
  uploading: boolean;
  error: string | null;
  attached: Attached[];
  setError: (message: string | null) => void;
  /** Uploads each file in turn, calling `insert` with its marker as it lands. */
  uploadFiles: (files: File[]) => void;
};

/**
 * Uploads files one after another, each marker going in after the last.
 *
 * One at a time rather than all at once: the markers then land in the order
 * the files were given, and one refused file does not take the others with
 * it. What went wrong is listed per file, since "2 of 3 attached" is only
 * useful if it says which one did not.
 */
export function useBodyUploads(
  nodeId: number | undefined,
  insert: (token: string, filename: string) => void
): BodyUploads {
  const [uploading, startUpload] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [attached, setAttached] = useState<Attached[]>([]);

  // The editor that is showing changes when the author switches modes; an
  // upload that finishes afterwards should land in the one now on screen.
  const insertRef = useRef(insert);
  useEffect(() => {
    insertRef.current = insert;
  });

  /*
   * A file dropped just beside the field would otherwise be opened by the
   * browser in place of this page, taking an unsaved draft with it. Now that
   * dropping is how files get attached, a near miss has to be harmless.
   */
  useEffect(() => {
    if (nodeId === undefined) return;

    function swallow(event: DragEvent) {
      if (carriesFiles(event.dataTransfer)) {
        event.preventDefault();
      }
    }

    window.addEventListener("dragover", swallow);
    window.addEventListener("drop", swallow);

    return () => {
      window.removeEventListener("dragover", swallow);
      window.removeEventListener("drop", swallow);
    };
  }, [nodeId]);

  function uploadFiles(files: File[]) {
    if (!nodeId || files.length === 0) return;

    const problems = files.map(refusal).filter((problem) => problem !== null);
    const sendable = files.filter((file) => refusal(file) === null);

    setError(problems.length > 0 ? problems.join(" ") : null);

    if (sendable.length === 0) return;

    startUpload(async () => {
      const failed: string[] = [];

      for (const file of sendable) {
        const result =
          file.size > MAX_UPLOAD_BYTES
            ? await sendDirect(nodeId, file)
            : await sendThroughApp(nodeId, file);

        if (result.error || !result.media) {
          failed.push(`${file.name}: ${result.error ?? "it could not be attached."}`);
          continue;
        }

        const media = result.media;
        insertRef.current(media.token, media.filename);
        setAttached((current) => [
          ...current,
          { token: media.token, name: media.filename },
        ]);
      }

      if (failed.length > 0) {
        setError([...problems, ...failed].join(" "));
      }
    });
  }

  return { uploading, error, attached, setError, uploadFiles };
}
