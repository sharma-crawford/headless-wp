/**
 * The authored body syntax, as a document the rich editor can hold.
 *
 * The server's grammar is documented in authoring-content.php
 * (pcle_authoring_line_type and friends) and is deliberately small. This file
 * is its twin on the client: `parseBody` reads that text into a ProseMirror
 * document (as plain JSON, so it needs no editor to test) and `serializeBody`
 * writes the same text back.
 *
 * Nothing here changes what is stored. The editor is a different way to type
 * the same text, which is why the contract that matters is the round trip:
 * for the text the server hands out, `serializeBody(parseBody(text))` must
 * equal `text`. The editor checks that on load and falls back to the plain
 * textarea when it does not, so an unusual body is never rewritten by a
 * parser that did not understand it.
 *
 * Keep the regular expressions below identical to the PHP ones. If the server
 * grammar grows, this is the file that has to grow with it.
 */

export type DocMark = { type: string; attrs?: Record<string, unknown> };

export type DocNode = {
  type: string;
  attrs?: Record<string, unknown>;
  content?: DocNode[];
  marks?: DocMark[];
  text?: string;
};

/** [[block:N:hash]], [[media:N]] and [[widget:key]]: lines the server owns. */
const TOKEN_PATTERN =
  /^\[\[(?:block:\d+:[0-9a-f]{8}|media:\d+|widget:[a-z0-9][a-z0-9-]{0,39})\]\]$/;

const IMAGE_PATTERN = /^!\[([^\]]*)\]\(([^)\s]+)\)$/;
const EMBED_PATTERN = /^@ \S+$/;

type LineType =
  | "blank"
  | "token"
  | "image"
  | "embed"
  | "heading"
  | "list"
  | "quote"
  | "answer"
  | "paragraph";

/** Mirrors pcle_authoring_line_type(), including its order of tests. */
function lineType(line: string): LineType {
  const trimmed = line.trim();

  if (trimmed === "") return "blank";
  if (TOKEN_PATTERN.test(trimmed)) return "token";
  if (IMAGE_PATTERN.test(trimmed)) return "image";
  if (EMBED_PATTERN.test(trimmed)) return "embed";
  if (line.startsWith("## ") || line.startsWith("### ")) return "heading";
  if (line.startsWith("- ")) return "list";
  if (line.startsWith("> ")) return "quote";
  if (line.startsWith("! ")) return "answer";

  return "paragraph";
}

/* ------------------------------------------------------------------ inline */

/*
 * The server renders inline syntax in three passes over one string — links,
 * then bold, then italic — each building tags from what the last left behind.
 * Doing the same here, with private-use characters standing in for the tags,
 * means a case like `***x***` (italic around bold, because the bold pass runs
 * first) reads the way it renders, rather than the way a tidier parser would
 * have read it.
 */
const LINK_OPEN = "";
const LINK_ID_END = "";
const LINK_CLOSE = "";
const BOLD_OPEN = "";
const BOLD_CLOSE = "";
const ITALIC_OPEN = "";
const ITALIC_CLOSE = "";

/** The schemes the server will link; anything else it leaves as the label. */
const LINK_SCHEMES = /^(https?:|mailto:|\/|#)/i;

export function parseInline(text: string): DocNode[] {
  if (text === "") return [];

  const urls: string[] = [];

  let marked = text.replace(
    /\[([^\]]+)\]\(([^)\s]+)\)/g,
    (whole, label: string, url: string) => {
      if (!LINK_SCHEMES.test(url)) return whole;
      urls.push(url);
      return `${LINK_OPEN}${urls.length - 1}${LINK_ID_END}${label}${LINK_CLOSE}`;
    }
  );

  marked = marked.replace(/\*\*([^*]+)\*\*/g, `${BOLD_OPEN}$1${BOLD_CLOSE}`);
  marked = marked.replace(
    /(?<!\*)\*([^*]+)\*(?!\*)/g,
    `${ITALIC_OPEN}$1${ITALIC_CLOSE}`
  );

  const nodes: DocNode[] = [];

  let buffer = "";
  let bold = false;
  let italic = false;
  let link: { href: string; outer: boolean } | null = null;
  // Whether an emphasis mark was opened while the link was already open.
  let emphasisInsideLink = false;

  function flush() {
    if (buffer === "") return;

    const marks: DocMark[] = [];
    if (italic) marks.push({ type: "italic" });
    if (bold) marks.push({ type: "bold" });
    if (link) {
      marks.push({
        type: "link",
        attrs: { href: link.href, outer: emphasisInsideLink },
      });
    }

    const node: DocNode = { type: "text", text: buffer };
    if (marks.length > 0) node.marks = marks;
    nodes.push(node);
    buffer = "";
  }

  for (let i = 0; i < marked.length; i++) {
    const char = marked[i];

    switch (char) {
      case LINK_OPEN: {
        flush();
        const end = marked.indexOf(LINK_ID_END, i);
        link = { href: urls[Number(marked.slice(i + 1, end))], outer: false };
        emphasisInsideLink = false;
        i = end;
        break;
      }
      case LINK_CLOSE:
        flush();
        link = null;
        emphasisInsideLink = false;
        break;
      case BOLD_OPEN:
        flush();
        bold = true;
        if (link) emphasisInsideLink = true;
        break;
      case BOLD_CLOSE:
        flush();
        bold = false;
        break;
      case ITALIC_OPEN:
        flush();
        italic = true;
        if (link) emphasisInsideLink = true;
        break;
      case ITALIC_CLOSE:
        flush();
        italic = false;
        break;
      default:
        buffer += char;
    }
  }

  flush();

  return nodes;
}

type Mark = { kind: "italic" | "bold" | "link"; href?: string };

/**
 * A text node's marks, outermost first.
 *
 * Italic wraps bold, as the server's passes leave them. A link normally sits
 * inside both (`**[x](u)**`); one whose label held the emphasis
 * (`[**x**](u)`) is flagged `outer` when parsed and goes first, so that either
 * way of writing it comes back as written.
 */
function markSequence(node: DocNode): Mark[] {
  const marks = node.marks ?? [];
  const has = (type: string) => marks.some((mark) => mark.type === type);
  const linkMark = marks.find((mark) => mark.type === "link");

  const sequence: Mark[] = [];
  const link: Mark | null = linkMark
    ? { kind: "link", href: String(linkMark.attrs?.href ?? "") }
    : null;

  if (link && linkMark?.attrs?.outer) sequence.push(link);
  if (has("italic")) sequence.push({ kind: "italic" });
  if (has("bold")) sequence.push({ kind: "bold" });
  if (link && !linkMark?.attrs?.outer) sequence.push(link);

  return sequence;
}

function sameMark(a: Mark, b: Mark) {
  return a.kind === b.kind && a.href === b.href;
}

/** Writes runs of text nodes back out, opening each mark once per run. */
export function serializeInline(nodes: DocNode[] | undefined): string {
  const items = (nodes ?? [])
    .filter((node) => node.type === "text" && node.text)
    .map((node) => ({ text: node.text ?? "", marks: markSequence(node) }));

  function write(run: typeof items): string {
    let out = "";
    let index = 0;

    while (index < run.length) {
      const first = run[index].marks[0];

      if (!first) {
        out += run[index].text;
        index++;
        continue;
      }

      let end = index;
      while (
        end < run.length &&
        run[end].marks[0] &&
        sameMark(run[end].marks[0], first)
      ) {
        end++;
      }

      const inner = write(
        run.slice(index, end).map((item) => ({
          text: item.text,
          marks: item.marks.slice(1),
        }))
      );

      out +=
        first.kind === "link"
          ? `[${inner}](${first.href})`
          : first.kind === "bold"
            ? `**${inner}**`
            : `*${inner}*`;

      index = end;
    }

    return out;
  }

  return write(items);
}

/* ------------------------------------------------------------------ blocks */

function paragraphOf(text: string): DocNode {
  const content = parseInline(text);
  return content.length > 0
    ? { type: "paragraph", content }
    : { type: "paragraph" };
}

/** Mirrors pcle_authoring_text_to_blocks(), producing editor nodes. */
export function parseBody(input: string): DocNode {
  const text = input.replace(/\r\n?/g, "\n");
  const lines = text.trim() === "" ? [] : text.trim().split("\n");

  const content: DocNode[] = [];
  let run: string[] = [];
  let runType: LineType | null = null;

  function flush() {
    if (run.length === 0 || runType === null) return;

    if (runType === "list") {
      content.push({
        type: "bulletList",
        content: run.map((line) => ({
          type: "listItem",
          content: [paragraphOf(line.slice(2).trim())],
        })),
      });
    } else if (runType === "quote") {
      content.push({
        type: "blockquote",
        content: [paragraphOf(run.map((line) => line.slice(2).trim()).join(" "))],
      });
    } else if (runType === "answer") {
      const inline = parseInline(
        run.map((line) => line.slice(2).trim()).join(" ")
      );
      content.push(
        inline.length > 0
          ? { type: "modelAnswer", content: inline }
          : { type: "modelAnswer" }
      );
    } else {
      content.push(paragraphOf(run.map((line) => line.trim()).join(" ")));
    }

    run = [];
    runType = null;
  }

  for (const line of lines) {
    const type = lineType(line);

    if (type === "blank") {
      flush();
      continue;
    }

    const single =
      type === "heading" ||
      type === "image" ||
      type === "embed" ||
      type === "token";

    if (single || type !== runType) flush();

    if (type === "heading") {
      const level = line.startsWith("### ") ? 3 : 2;
      const inline = parseInline(line.slice(level === 3 ? 4 : 3).trim());
      content.push({
        type: "heading",
        attrs: { level },
        ...(inline.length > 0 ? { content: inline } : {}),
      });
      continue;
    }

    if (type === "image") {
      const match = IMAGE_PATTERN.exec(line.trim());
      content.push({
        type: "image",
        attrs: { alt: match?.[1] ?? "", src: match?.[2] ?? "" },
      });
      continue;
    }

    if (type === "embed") {
      content.push({ type: "embed", attrs: { url: line.trim().slice(2) } });
      continue;
    }

    if (type === "token") {
      content.push({ type: "token", attrs: { raw: line.trim() } });
      continue;
    }

    runType = type;
    run.push(line);
  }

  flush();

  return { type: "doc", content };
}

/** The first paragraph's inline content, for the blocks that hold one. */
function inlineOf(node: DocNode): string {
  const holder =
    node.content?.length === 1 && node.content[0].type === "paragraph"
      ? node.content[0]
      : node;

  return serializeInline(holder.content);
}

/** Writes an editor document as authored text. */
export function serializeBody(doc: DocNode): string {
  const parts: string[] = [];

  for (const node of doc.content ?? []) {
    switch (node.type) {
      case "paragraph": {
        const text = serializeInline(node.content);
        // The editor keeps an empty paragraph at the end to type into; it is
        // not content, and writing it out would leave stray blank blocks.
        if (text !== "") parts.push(text);
        break;
      }
      case "heading":
        parts.push(
          `${node.attrs?.level === 3 ? "### " : "## "}${serializeInline(node.content)}`
        );
        break;
      case "bulletList":
        parts.push(
          (node.content ?? []).map((item) => `- ${inlineOf(item)}`).join("\n")
        );
        break;
      case "blockquote":
        parts.push(`> ${inlineOf(node)}`);
        break;
      case "modelAnswer":
        parts.push(`! ${serializeInline(node.content)}`);
        break;
      case "image":
        parts.push(`![${node.attrs?.alt ?? ""}](${node.attrs?.src ?? ""})`);
        break;
      case "embed":
        parts.push(`@ ${node.attrs?.url ?? ""}`);
        break;
      case "token":
        parts.push(String(node.attrs?.raw ?? ""));
        break;
    }
  }

  return parts.join("\n\n");
}

/**
 * Whether the rich editor can hold this text without changing it.
 *
 * The text the server produces from stored content is already in this
 * canonical shape, so for it this is true. Hand-typed text in a looser shape
 * (a run of plain lines, extra blank lines) is read the same by the server but
 * would be rewritten here; that is reported as false so the plain editor is
 * used instead.
 */
export function roundTrips(text: string): boolean {
  return serializeBody(parseBody(text)) === text.replace(/\r\n?/g, "\n").trim();
}
