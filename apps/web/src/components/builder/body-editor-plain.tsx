"use client";

import { useEffect, useRef } from "react";
import {
  BoldIcon,
  Heading2Icon,
  Heading3Icon,
  ImageIcon,
  ItalicIcon,
  KeyRoundIcon,
  LinkIcon,
  ListIcon,
  Loader2Icon,
  PaperclipIcon,
  QuoteIcon,
  VideoIcon,
} from "lucide-react";

import { cn } from "@pcle/ui/lib/utils";
import {
  ButtonGroup,
  ButtonGroupSeparator,
} from "@pcle/ui/components/button-group";

import { ACCEPTED_EXTENSIONS, carriesFiles, pastedFiles } from "./body-upload";
import { ToolButton, type EditorProps } from "./body-editor-parts";

/**
 * The body field as plain text, with the formatting applied for you.
 *
 * What is stored is plain text, and the server builds the block markup from
 * it — see authoring-content.php, which is emphatic that a client never sends
 * HTML, because instructors do not hold `unfiltered_html` and an authoring API
 * must not become the way around that. This is the editor that shows that text
 * as it is; the visual editor (body-editor-rich.tsx) writes the same text.
 *
 * The buttons insert the syntax, and the tooltips still name it, so anyone who
 * would rather type it can.
 */

/**
 * Block markers the toggles recognise, so switching between them is clean.
 *
 * "! " is the model answer. The image marker "![" is deliberately not here:
 * it has no space after the bang, so it cannot be mistaken for one, and it is
 * not a line prefix anything toggles into.
 */
const BLOCK_MARKERS = /^(#{2,3} |- |> |! )/;

/**
 * Where in the text a drop at this point lands.
 *
 * Chrome and Firefox can answer this for a textarea; Safari cannot yet, and
 * gets the caret where it already was. Either way the marker lands somewhere
 * sensible and the author can move it.
 */
function offsetAtPoint(textarea: HTMLTextAreaElement, x: number, y: number) {
  const caretAt = (
    document as Document & {
      caretPositionFromPoint?: (x: number, y: number) => { offsetNode: Node; offset: number } | null;
    }
  ).caretPositionFromPoint;

  const position = caretAt?.call(document, x, y);

  return position && position.offsetNode === textarea ? position.offset : null;
}

/**
 * Is this text already wrapped in the marker?
 *
 * The single "*" of italic has to not match the "**" of bold, or toggling
 * italic on bold text would quietly demote it.
 */
function isWrapped(text: string, marker: string) {
  if (text.length < marker.length * 2) return false;
  if (!text.startsWith(marker) || !text.endsWith(marker)) return false;
  if (marker === "*" && text.startsWith("**")) return false;
  return true;
}

export default function PlainBodyEditor({
  id,
  name,
  seed,
  nodeId,
  rows,
  dropping,
  setDropping,
  uploading,
  uploadFiles,
  setUploadError,
  registerInsert,
  onText,
  modeSwitch,
}: EditorProps) {
  const ref = useRef<HTMLTextAreaElement>(null);
  const fileRef = useRef<HTMLInputElement>(null);

  /** Uncontrolled on purpose: the form posts the textarea, not React state. */
  function notify(textarea: HTMLTextAreaElement) {
    textarea.dispatchEvent(new Event("input", { bubbles: true }));
    textarea.focus();
  }

  /**
   * Prefixes every line the selection touches, or strips the prefix if they
   * all already have it. Any other block marker is replaced rather than
   * stacked, so a heading can become a list without becoming "- ## ".
   */
  function applyBlock(prefix: string) {
    const textarea = ref.current;
    if (!textarea) return;

    const { selectionStart, selectionEnd, value } = textarea;
    const start = value.lastIndexOf("\n", selectionStart - 1) + 1;
    const lineEnd = value.indexOf("\n", selectionEnd);
    const end = lineEnd === -1 ? value.length : lineEnd;

    const lines = value.slice(start, end).split("\n");
    const allPrefixed = lines.every((line) => line.startsWith(prefix));

    const next = lines
      .map((line) => {
        const bare = line.replace(BLOCK_MARKERS, "");
        return allPrefixed ? bare : prefix + bare;
      })
      .join("\n");

    textarea.setRangeText(next, start, end, "select");
    notify(textarea);
  }

  /** Wraps the selection, or unwraps it when it is already wrapped. */
  function applyInline(marker: string) {
    const textarea = ref.current;
    if (!textarea) return;

    const { selectionStart, selectionEnd, value } = textarea;
    const selected = value.slice(selectionStart, selectionEnd);
    const before = value.slice(selectionStart - marker.length, selectionStart);
    const after = value.slice(selectionEnd, selectionEnd + marker.length);

    if (isWrapped(selected, marker)) {
      /*
       * Applying a marker leaves the markers inside the selection, so this is
       * the case a second click actually hits — without it, pressing bold
       * twice produced ****text**** rather than undoing itself.
       */
      textarea.setRangeText(
        selected.slice(marker.length, selected.length - marker.length),
        selectionStart,
        selectionEnd,
        "select"
      );
    } else if (before === marker && after === marker) {
      // Markers outside the selection: the reader selected the inner text.
      textarea.setRangeText(
        selected,
        selectionStart - marker.length,
        selectionEnd + marker.length,
        "select"
      );
    } else if (selected) {
      textarea.setRangeText(
        marker + selected + marker,
        selectionStart,
        selectionEnd,
        "select"
      );
    } else {
      // Nothing selected: leave the cursor between the markers, ready to type.
      textarea.setRangeText(marker + marker, selectionStart, selectionEnd, "end");
      const caret = selectionStart + marker.length;
      textarea.setSelectionRange(caret, caret);
    }

    notify(textarea);
  }

  /** Inserts a link and selects the URL, which is the part still to be filled. */
  function applyLink() {
    const textarea = ref.current;
    if (!textarea) return;

    const { selectionStart, selectionEnd, value } = textarea;
    const label = value.slice(selectionStart, selectionEnd) || "link text";
    const placeholder = "https://";

    textarea.setRangeText(
      `[${label}](${placeholder})`,
      selectionStart,
      selectionEnd,
      "end"
    );

    const urlStart = selectionStart + label.length + 3;
    textarea.setSelectionRange(urlStart, urlStart + placeholder.length);
    notify(textarea);
  }

  /**
   * Inserts a marker that takes a URL, and selects the URL for typing over.
   *
   * Images and embeds are both "a line naming a location", so they differ only
   * in what surrounds the address.
   */
  function applyUrlBlock(before: string, after: string) {
    const textarea = ref.current;
    if (!textarea) return;

    const { selectionStart, selectionEnd, value } = textarea;
    const placeholder = "https://";

    // Start on a line of its own: both markers are whole-line constructs.
    const atLineStart =
      selectionStart === 0 || value[selectionStart - 1] === "\n";
    const lead = atLineStart ? "" : "\n";
    const snippet = `${lead}${before}${placeholder}${after}`;

    textarea.setRangeText(snippet, selectionStart, selectionEnd, "end");

    const urlStart = selectionStart + lead.length + before.length;
    textarea.setSelectionRange(urlStart, urlStart + placeholder.length);
    notify(textarea);
  }

  /**
   * Drops text at the caret as its own paragraph.
   *
   * Blank lines on both sides: the parser treats a marker as its own block
   * either way, but butted against the next sentence it reads as though it
   * belongs to it, and the author has to fix the spacing by hand.
   */
  function insertLine(text: string) {
    const textarea = ref.current;
    if (!textarea) return;

    const { selectionStart, selectionEnd, value } = textarea;
    const before = value.slice(0, selectionStart);
    const after = value.slice(selectionEnd);

    const lead = before === "" || before.endsWith("\n\n") ? "" : before.endsWith("\n") ? "\n" : "\n\n";
    const trail = after === "" ? "" : after.startsWith("\n\n") ? "" : after.startsWith("\n") ? "\n" : "\n\n";

    textarea.setRangeText(
      `${lead}${text}${trail}`,
      selectionStart,
      selectionEnd,
      "end"
    );
    notify(textarea);
  }

  /** The wrapper puts upload markers in through this, on their own line. */
  useEffect(() => {
    registerInsert((token) => insertLine(token));
  });

  /**
   * The paperclip's file picker.
   *
   * The input is cleared afterwards so that picking the same file twice still
   * fires a change event — otherwise a failed upload could not be retried
   * without choosing a different file first.
   */
  function onFileChosen(event: React.ChangeEvent<HTMLInputElement>) {
    const files = Array.from(event.target.files ?? []);
    event.target.value = "";
    uploadFiles(files);
  }

  /*
   * Dropping files on the body attaches them, exactly as the paperclip does.
   * Only a drag carrying files is taken over: dragging a selection of text
   * from one place in the body to another keeps working as it always has.
   */
  function onDragOver(event: React.DragEvent<HTMLTextAreaElement>) {
    if (!carriesFiles(event.dataTransfer)) return;

    event.preventDefault();
    event.dataTransfer.dropEffect = uploading ? "none" : "copy";
    setDropping(true);
  }

  function onDragLeave() {
    setDropping(false);
  }

  /**
   * Pasting an image attaches it at the caret, as dropping does at the pointer.
   * Text pastes as it always has.
   */
  function onPaste(event: React.ClipboardEvent<HTMLTextAreaElement>) {
    const files = pastedFiles(event.clipboardData);

    if (files.length === 0) return;

    event.preventDefault();

    if (uploading) {
      setUploadError("Still attaching the last file — paste again in a moment.");
      return;
    }

    uploadFiles(files);
  }

  function onDrop(event: React.DragEvent<HTMLTextAreaElement>) {
    if (!carriesFiles(event.dataTransfer)) return;

    event.preventDefault();
    setDropping(false);

    if (uploading) return;

    const textarea = event.currentTarget;
    const offset = offsetAtPoint(textarea, event.clientX, event.clientY);

    if (offset !== null) {
      textarea.setSelectionRange(offset, offset);
    }

    uploadFiles(Array.from(event.dataTransfer.files));
  }

  return (
    <div>
      <div className="mb-2 flex flex-wrap items-center gap-2">
      <ButtonGroup>
        <ToolButton label="Heading" hint="##" onClick={() => applyBlock("## ")}>
          <Heading2Icon className="size-4" />
        </ToolButton>
        <ToolButton
          label="Smaller heading"
          hint="###"
          onClick={() => applyBlock("### ")}
        >
          <Heading3Icon className="size-4" />
        </ToolButton>

        <ButtonGroupSeparator />

        <ToolButton label="Bulleted list" hint="-" onClick={() => applyBlock("- ")}>
          <ListIcon className="size-4" />
        </ToolButton>
        <ToolButton label="Quotation" hint="&gt;" onClick={() => applyBlock("> ")}>
          <QuoteIcon className="size-4" />
        </ToolButton>
        <ToolButton
          label="Model answer"
          hint="!"
          onClick={() => applyBlock("! ")}
        >
          <KeyRoundIcon className="size-4" />
        </ToolButton>

        <ButtonGroupSeparator />

        <ToolButton
          label="Image"
          hint="![ ]( )"
          onClick={() => applyUrlBlock("![](", ")")}
        >
          <ImageIcon className="size-4" />
        </ToolButton>
        <ToolButton
          label="Video or embed"
          hint="@"
          onClick={() => applyUrlBlock("@ ", "")}
        >
          <VideoIcon className="size-4" />
        </ToolButton>

        {nodeId !== undefined && (
          <ToolButton
            label={uploading ? "Attaching…" : "Attach a document or image"}
            hint="PDF, Word, image"
            onClick={() => fileRef.current?.click()}
          >
            {uploading ? (
              <Loader2Icon className="size-4 animate-spin" />
            ) : (
              <PaperclipIcon className="size-4" />
            )}
          </ToolButton>
        )}

        <ButtonGroupSeparator />

        <ToolButton label="Bold" hint="**" onClick={() => applyInline("**")}>
          <BoldIcon className="size-4" />
        </ToolButton>
        <ToolButton label="Italic" hint="*" onClick={() => applyInline("*")}>
          <ItalicIcon className="size-4" />
        </ToolButton>
        <ToolButton label="Link" hint="[ ]( )" onClick={applyLink}>
          <LinkIcon className="size-4" />
        </ToolButton>
      </ButtonGroup>
      {modeSwitch}
      </div>

      <div className="relative">
        <textarea
          ref={ref}
          id={id}
          name={name}
          rows={rows}
          defaultValue={seed}
          spellCheck
          onInput={(event) => onText(event.currentTarget.value)}
          aria-describedby={nodeId !== undefined ? `${id}-drop-hint` : undefined}
          onDragOver={nodeId !== undefined ? onDragOver : undefined}
          onDragLeave={nodeId !== undefined ? onDragLeave : undefined}
          onDrop={nodeId !== undefined ? onDrop : undefined}
          onPaste={nodeId !== undefined ? onPaste : undefined}
          className={cn(
            "w-full rounded-lg border border-input bg-transparent px-3 py-2 font-mono text-sm leading-relaxed outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50",
            dropping && "border-zinc-900 bg-zinc-50 ring-3 ring-zinc-900/10"
          )}
        />

        {dropping && (
          // Says what a drop will do before the author lets go.
          <div
            aria-hidden="true"
            className="pointer-events-none absolute inset-x-0 bottom-3 flex justify-center"
          >
            <span className="rounded-md bg-zinc-900 px-2.5 py-1 text-xs font-medium text-white shadow">
              Drop to attach here
            </span>
          </div>
        )}
      </div>

      {nodeId !== undefined && (
        <input
          ref={fileRef}
          type="file"
          className="hidden"
          accept={ACCEPTED_EXTENSIONS.map((extension) => `.${extension}`).join(",")}
          multiple
          onChange={onFileChosen}
          disabled={uploading}
        />
      )}
    </div>
  );
}
