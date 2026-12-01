"use client";

import { useEffect, useMemo, useRef, useState } from "react";
import { EditorContent, useEditor, useEditorState } from "@tiptap/react";
import type { Editor } from "@tiptap/react";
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

import { Button } from "@pcle/ui/components/button";
import {
  ButtonGroup,
  ButtonGroupSeparator,
} from "@pcle/ui/components/button-group";
import { cn } from "@pcle/ui/lib/utils";

import { parseBody, serializeBody, type DocNode } from "@/lib/body-syntax";

import { bodyExtensions } from "./body-nodes";
import { ToolButton, type EditorProps } from "./body-editor-parts";
import { ACCEPTED_EXTENSIONS, carriesFiles, pastedFiles } from "./body-upload";

/**
 * The body field as a visual editor.
 *
 * Writes exactly the text the plain editor does — body-syntax.ts is the two
 * way translation — into a hidden field the form posts. Nothing about what is
 * sent, or what the server does with it, is different.
 */

/** What the address bar is being asked for. */
type Asking = { kind: "link" | "image" | "embed"; value: string; alt: string };

/**
 * An address the syntax can carry, or why not.
 *
 * `![alt](url)` and `@ url` end at whitespace, and a link at the first ")",
 * so an address containing either cannot be written. Links are limited to
 * what the server will make into a link; leaving the scheme off means https.
 */
function checkAddress(
  kind: Asking["kind"],
  raw: string
): { url: string } | { error: string } {
  let url = raw.trim();

  if (url === "") {
    return { error: "Enter an address." };
  }

  if (/[\s)]/.test(url)) {
    return { error: "The address cannot contain spaces or a closing bracket." };
  }

  if (!/^(https?:|mailto:)/i.test(url)) {
    if (/^[a-z][a-z0-9+.-]*:/i.test(url)) {
      return {
        error:
          kind === "link"
            ? "Links must start with https:// or mailto:."
            : "The address must start with https://.",
      };
    }
    url = `https://${url}`;
  }

  if (kind !== "link" && /^mailto:/i.test(url)) {
    return { error: "The address must start with https://." };
  }

  return { url };
}

/** Puts a block after the one the cursor is in, or in place of an empty paragraph. */
function insertBlock(editor: Editor, node: DocNode) {
  const { $from } = editor.state.selection;
  const emptyParagraph =
    $from.parent.type.name === "paragraph" && $from.parent.content.size === 0;

  const from = emptyParagraph ? $from.before($from.depth) : $from.after(1);
  const to = emptyParagraph ? $from.after($from.depth) : from;

  editor.chain().focus().insertContentAt({ from, to }, node).run();
}

export default function RichBodyEditor({
  id,
  name,
  seed,
  nodeId,
  preserved,
  rows,
  dropping,
  setDropping,
  uploading,
  uploadFiles,
  setUploadError,
  registerInsert,
  onText,
  modeSwitch,
  onUnsupported,
}: EditorProps) {
  const fileRef = useRef<HTMLInputElement>(null);
  const editorRef = useRef<Editor | null>(null);
  const [asking, setAsking] = useState<Asking | null>(null);
  const [askError, setAskError] = useState<string | null>(null);
  // What the form posts. Held in state rather than written to the field: a
  // hidden input's value is its attribute, and React puts the attribute back
  // to its default on the next render.
  const [text, setText] = useState(() => serializeBody(parseBody(seed)));

  /*
   * The document the editor starts with, read once: the editor is not
   * controlled, so what the author types is not fed back into it.
   */
  const initial = useMemo(() => {
    const doc = parseBody(seed);
    const labels = new Map(preserved.map((region) => [region.token, region.label]));

    for (const node of doc.content ?? []) {
      if (node.type === "token") {
        node.attrs = {
          ...node.attrs,
          label: labels.get(String(node.attrs?.raw)) ?? null,
        };
      }
    }

    return doc;
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const editor = useEditor({
    extensions: bodyExtensions,
    content: initial,
    immediatelyRender: false,
    editorProps: {
      attributes: {
        id,
        role: "textbox",
        "aria-multiline": "true",
        "aria-label": "Body",
        ...(nodeId !== undefined ? { "aria-describedby": `${id}-drop-hint` } : {}),
        spellcheck: "true",
        class: cn(
          "w-full rounded-lg border border-input bg-transparent px-4 py-3 text-base leading-relaxed outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50",
          "[&>:first-child]:mt-0",
          "[&_h2]:mt-5 [&_h2]:mb-2 [&_h2]:text-xl [&_h2]:font-semibold",
          "[&_h3]:mt-4 [&_h3]:mb-2 [&_h3]:text-lg [&_h3]:font-semibold",
          "[&_p]:my-2 [&_ul]:my-2 [&_ul]:list-disc [&_ul]:pl-6",
          "[&_blockquote]:my-3 [&_blockquote]:border-l-4 [&_blockquote]:border-zinc-300 [&_blockquote]:pl-4 [&_blockquote]:italic [&_blockquote]:text-zinc-700",
          "[&_.ProseMirror-selectednode]:outline-2 [&_.ProseMirror-selectednode]:outline-zinc-900"
        ),
        // Roughly the height the textarea had for the same number of rows.
        style: `min-height: ${Math.round(rows * 1.6)}rem`,
      },
      handlePaste: (_view, event) => {
        if (nodeId === undefined || !event.clipboardData) return false;

        const files = pastedFiles(event.clipboardData);
        if (files.length === 0) return false;

        event.preventDefault();
        if (uploading) {
          setUploadError("Still attaching the last file — paste again in a moment.");
        } else {
          uploadFiles(files);
        }
        return true;
      },
      handleDOMEvents: {
        dragover: (_view, event) => {
          if (nodeId === undefined || !carriesFiles(event.dataTransfer)) return false;

          event.preventDefault();
          if (event.dataTransfer) {
            event.dataTransfer.dropEffect = uploading ? "none" : "copy";
          }
          setDropping(true);
          return true;
        },
        dragleave: () => {
          setDropping(false);
          return false;
        },
        drop: (view, event) => {
          if (nodeId === undefined || !carriesFiles(event.dataTransfer)) return false;

          event.preventDefault();
          setDropping(false);
          if (uploading) return true;

          // The marker lands where the pointer let go.
          const at = view.posAtCoords({ left: event.clientX, top: event.clientY });
          if (at) {
            editorRef.current?.commands.setTextSelection(at.pos);
          }

          uploadFiles(Array.from(event.dataTransfer?.files ?? []));
          return true;
        },
      },
    },
    onCreate: ({ editor: created }) => {
      /*
       * The last line of defence. The parser has been checked against the text
       * already, but the editor's schema has the final say on what it holds; if
       * what it holds does not write back to the same text, nothing has been
       * changed yet and the author is handed the plain editor instead.
       */
      const written = serializeBody(created.getJSON() as DocNode);

      if (written !== serializeBody(initial)) {
        onUnsupported?.(
          "This body is shown as plain text, because the visual editor would change it."
        );
      }
    },
    onUpdate: ({ editor: current }) => {
      const written = serializeBody(current.getJSON() as DocNode);
      setText(written);
      onText(written);
    },
  });

  useEffect(() => {
    editorRef.current = editor;
  }, [editor]);

  /** The wrapper puts upload markers in through this, as blocks of their own. */
  useEffect(() => {
    registerInsert((token, filename) => {
      const current = editorRef.current;
      if (!current) return;

      insertBlock(current, {
        type: "token",
        attrs: { raw: token, label: filename },
      });
    });
  });

  /** Which formatting applies where the cursor is, to light the buttons. */
  const active = useEditorState({
    editor,
    selector: ({ editor: current }) => ({
      bold: current?.isActive("bold") ?? false,
      italic: current?.isActive("italic") ?? false,
      h2: current?.isActive("heading", { level: 2 }) ?? false,
      h3: current?.isActive("heading", { level: 3 }) ?? false,
      list: current?.isActive("bulletList") ?? false,
      quote: current?.isActive("blockquote") ?? false,
      answer: current?.isActive("modelAnswer") ?? false,
      link: current?.isActive("link") ?? false,
    }),
  });

  function ask(kind: Asking["kind"]) {
    if (!editor) return;

    setAskError(null);
    setAsking({
      kind,
      value: kind === "link" ? String(editor.getAttributes("link").href ?? "") : "",
      alt: "",
    });
  }

  function apply() {
    if (!editor || !asking) return;

    // An emptied address on a link removes it.
    if (asking.kind === "link" && asking.value.trim() === "") {
      editor.chain().focus().extendMarkRange("link").unsetLink().run();
      setAsking(null);
      return;
    }

    const checked = checkAddress(asking.kind, asking.value);
    if ("error" in checked) {
      setAskError(checked.error);
      return;
    }

    if (asking.kind === "link") {
      if (editor.state.selection.empty && !editor.isActive("link")) {
        editor
          .chain()
          .focus()
          .insertContent({
            type: "text",
            text: checked.url,
            marks: [{ type: "link", attrs: { href: checked.url } }],
          })
          .run();
      } else {
        editor.chain().focus().extendMarkRange("link").setLink({ href: checked.url }).run();
      }
    } else if (asking.kind === "image") {
      // "]" would end the description early, and the syntax cannot spell it.
      insertBlock(editor, {
        type: "image",
        attrs: { src: checked.url, alt: asking.alt.replace(/[\]\n]/g, " ").trim() },
      });
    } else {
      insertBlock(editor, { type: "embed", attrs: { url: checked.url } });
    }

    setAsking(null);
  }

  const noun =
    asking?.kind === "link"
      ? "Link address"
      : asking?.kind === "image"
        ? "Image address"
        : "Video address";

  return (
    <div>
      <div className="mb-2 flex flex-wrap items-center gap-2">
        <ButtonGroup>
          <ToolButton
            label="Heading"
            hint="##"
            active={active?.h2}
            onClick={() => editor?.chain().focus().toggleHeading({ level: 2 }).run()}
          >
            <Heading2Icon className="size-4" />
          </ToolButton>
          <ToolButton
            label="Smaller heading"
            hint="###"
            active={active?.h3}
            onClick={() => editor?.chain().focus().toggleHeading({ level: 3 }).run()}
          >
            <Heading3Icon className="size-4" />
          </ToolButton>

          <ButtonGroupSeparator />

          <ToolButton
            label="Bulleted list"
            hint="-"
            active={active?.list}
            onClick={() => editor?.chain().focus().toggleBulletList().run()}
          >
            <ListIcon className="size-4" />
          </ToolButton>
          <ToolButton
            label="Quotation"
            hint=">"
            active={active?.quote}
            onClick={() => editor?.chain().focus().toggleBlockquote().run()}
          >
            <QuoteIcon className="size-4" />
          </ToolButton>
          <ToolButton
            label="Model answer"
            hint="!"
            active={active?.answer}
            onClick={() =>
              editor?.chain().focus().toggleNode("modelAnswer", "paragraph").run()
            }
          >
            <KeyRoundIcon className="size-4" />
          </ToolButton>

          <ButtonGroupSeparator />

          <ToolButton label="Image" hint="![ ]( )" onClick={() => ask("image")}>
            <ImageIcon className="size-4" />
          </ToolButton>
          <ToolButton label="Video or embed" hint="@" onClick={() => ask("embed")}>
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

          <ToolButton
            label="Bold"
            hint="**"
            active={active?.bold}
            onClick={() => editor?.chain().focus().toggleBold().run()}
          >
            <BoldIcon className="size-4" />
          </ToolButton>
          <ToolButton
            label="Italic"
            hint="*"
            active={active?.italic}
            onClick={() => editor?.chain().focus().toggleItalic().run()}
          >
            <ItalicIcon className="size-4" />
          </ToolButton>
          <ToolButton
            label="Link"
            hint="[ ]( )"
            active={active?.link}
            onClick={() => ask("link")}
          >
            <LinkIcon className="size-4" />
          </ToolButton>
        </ButtonGroup>
        {modeSwitch}
      </div>

      {asking && (
        // Not a <form>: this sits inside the page's own form, and Enter here
        // must apply the address, not save the page.
        <div className="mb-2 rounded-lg border border-zinc-200 bg-zinc-50 p-3">
          <div className="flex flex-wrap items-center gap-2">
            <label
              className="text-sm font-medium text-zinc-700"
              htmlFor={`${id}-address`}
            >
              {noun}
            </label>
            <input
              id={`${id}-address`}
              type="text"
              inputMode="url"
              autoFocus
              value={asking.value}
              placeholder="https://"
              onChange={(event) => setAsking({ ...asking, value: event.target.value })}
              onKeyDown={(event) => {
                if (event.key === "Enter") {
                  event.preventDefault();
                  apply();
                } else if (event.key === "Escape") {
                  setAsking(null);
                  editor?.commands.focus();
                }
              }}
              className="min-w-0 flex-1 rounded-md border border-input bg-white px-2 py-1 text-sm"
            />
            {asking.kind === "image" && (
              <input
                type="text"
                aria-label="Describe the image"
                value={asking.alt}
                placeholder="Describe the image"
                onChange={(event) => setAsking({ ...asking, alt: event.target.value })}
                onKeyDown={(event) => {
                  if (event.key === "Enter") {
                    event.preventDefault();
                    apply();
                  }
                }}
                className="min-w-0 flex-1 rounded-md border border-input bg-white px-2 py-1 text-sm"
              />
            )}
            <Button type="button" size="sm" onClick={apply}>
              {asking.kind === "link" ? "Apply" : "Insert"}
            </Button>
            <Button
              type="button"
              size="sm"
              variant="ghost"
              onClick={() => setAsking(null)}
            >
              Cancel
            </Button>
          </div>
          {askError && (
            <p className="mt-2 text-sm text-red-700" role="alert">
              {askError}
            </p>
          )}
          {asking.kind === "link" && active?.link && (
            <p className="mt-2 text-xs text-zinc-500">
              Clear the address and apply to remove the link.
            </p>
          )}
        </div>
      )}

      <div className="relative">
        <EditorContent
          editor={editor}
          className={cn(dropping && "[&>div]:border-zinc-900 [&>div]:bg-zinc-50")}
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

      <input type="hidden" name={name} value={text} readOnly />

      {nodeId !== undefined && (
        <input
          ref={fileRef}
          type="file"
          className="hidden"
          accept={ACCEPTED_EXTENSIONS.map((extension) => `.${extension}`).join(",")}
          multiple
          onChange={(event) => {
            const files = Array.from(event.target.files ?? []);
            event.target.value = "";
            uploadFiles(files);
          }}
          disabled={uploading}
        />
      )}
    </div>
  );
}
