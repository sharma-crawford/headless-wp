import { mergeAttributes, Node, textblockTypeInputRule } from "@tiptap/core";
import Blockquote from "@tiptap/extension-blockquote";
import Link from "@tiptap/extension-link";
import { ListItem } from "@tiptap/extension-list";
import StarterKit from "@tiptap/starter-kit";

/**
 * The editor's schema: exactly what the authored syntax can spell, and no more.
 *
 * Everything the server's grammar has no word for is switched off, so the
 * editor cannot produce something that would not survive being saved —
 * numbered lists, code, underline, nested lists, a quote of several
 * paragraphs. Pasted content that uses them is flattened to what is left.
 * body-syntax.ts is the other half: it turns this schema to text and back.
 */

const chip =
  "my-3 flex items-center gap-2 rounded-lg border border-dashed border-zinc-300 bg-zinc-50 px-3 py-2 text-sm text-zinc-600";

/** A line the server owns: a preserved block, an uploaded file, a widget. */
export function describeToken(raw: string, label?: string | null): string {
  if (label) return label;

  const media = /^\[\[media:(\d+)\]\]$/.exec(raw);
  if (media) return `Attached file (#${media[1]})`;

  const widget = /^\[\[widget:([a-z0-9-]+)\]\]$/.exec(raw);
  if (widget) return `Interactive piece: ${widget[1]}`;

  return "Content written in WordPress";
}

/**
 * Model answer: the `! ` line, shown as a labelled block.
 *
 * A node of its own rather than a variant of quote, because the server stores
 * it as a different thing (the [pcle_model_answer] shortcode) and readers see
 * it differently.
 */
export const ModelAnswer = Node.create({
  name: "modelAnswer",
  group: "block",
  content: "inline*",
  defining: true,

  parseHTML() {
    return [{ tag: "div[data-model-answer]" }];
  },

  renderHTML({ HTMLAttributes }) {
    return [
      "div",
      mergeAttributes(HTMLAttributes, {
        "data-model-answer": "",
        class:
          "my-3 rounded-lg border-l-4 border-emerald-600 bg-emerald-50 px-4 py-2 before:mb-1 before:block before:text-xs before:font-semibold before:uppercase before:tracking-wide before:text-emerald-800 before:content-['Model_answer']",
      }),
      0,
    ];
  },

  addInputRules() {
    return [textblockTypeInputRule({ find: /^!\s$/, type: this.type })];
  },

  addKeyboardShortcuts() {
    return {
      // Backspace at the very start turns it back into a paragraph, as it
      // does for a heading, rather than merging into the block above.
      Backspace: ({ editor }) => {
        const { empty, $from } = editor.state.selection;
        if (!empty || $from.parent.type.name !== this.name || $from.parentOffset !== 0) {
          return false;
        }
        return editor.commands.setNode("paragraph");
      },
    };
  },
});

/** `![alt](url)`. Shown as the picture; changed by replacing it. */
export const BodyImage = Node.create({
  name: "image",
  group: "block",
  atom: true,
  draggable: true,

  addAttributes() {
    return {
      src: { default: "" },
      alt: { default: "" },
    };
  },

  parseHTML() {
    return [
      {
        tag: "figure[data-image]",
        getAttrs: (element) => {
          const img = (element as HTMLElement).querySelector("img");
          return { src: img?.getAttribute("src") ?? "", alt: img?.getAttribute("alt") ?? "" };
        },
      },
    ];
  },

  renderHTML({ node }) {
    return [
      "figure",
      { "data-image": "", class: "my-3" },
      [
        "img",
        {
          src: node.attrs.src,
          alt: node.attrs.alt,
          class: "max-h-72 max-w-full rounded-lg border border-zinc-200",
        },
      ],
    ];
  },
});

/** `@ url`: a video or other embed. Shown as a labelled line. */
export const Embed = Node.create({
  name: "embed",
  group: "block",
  atom: true,
  draggable: true,

  addAttributes() {
    return { url: { default: "" } };
  },

  parseHTML() {
    return [
      {
        tag: "div[data-embed]",
        getAttrs: (element) => ({ url: (element as HTMLElement).getAttribute("data-embed") ?? "" }),
      },
    ];
  },

  renderHTML({ node }) {
    return [
      "div",
      { "data-embed": node.attrs.url, class: chip },
      ["span", { class: "font-medium text-zinc-800" }, "Video or embed"],
      ["span", { class: "truncate font-mono text-xs" }, node.attrs.url],
    ];
  },
});

/**
 * `[[block:…]]`, `[[media:N]]`, `[[widget:key]]`.
 *
 * The raw text is the node. It is shown as a chip saying what it stands for
 * and written back verbatim, because the server resolves it against stored
 * content that never travels through the client.
 */
export const Token = Node.create({
  name: "token",
  group: "block",
  atom: true,
  draggable: true,

  addAttributes() {
    return {
      raw: { default: "" },
      // What the chip says. Not part of the text: it is looked up, or kept
      // from the upload that made it.
      label: { default: null },
    };
  },

  parseHTML() {
    return [
      {
        tag: "div[data-token]",
        getAttrs: (element) => ({ raw: (element as HTMLElement).getAttribute("data-token") ?? "" }),
      },
    ];
  },

  renderHTML({ node }) {
    return [
      "div",
      { "data-token": node.attrs.raw, class: chip },
      ["span", { class: "font-medium text-zinc-800" }, describeToken(node.attrs.raw, node.attrs.label)],
      ["code", { class: "font-mono text-xs text-zinc-500" }, node.attrs.raw],
    ];
  },
});

/**
 * A quote is one paragraph, and in the middle of it Enter leaves the quote:
 * the syntax has no way to spell a second paragraph inside one.
 */
const SingleQuote = Blockquote.extend({
  content: "paragraph",

  addKeyboardShortcuts() {
    return {
      Enter: ({ editor }) => {
        const { empty, $from } = editor.state.selection;
        if (!empty || $from.depth < 2 || $from.node($from.depth - 1).type.name !== this.name) {
          return false;
        }

        const after = $from.after($from.depth - 1);
        return editor
          .chain()
          .insertContentAt(after, { type: "paragraph" })
          .setTextSelection(after + 1)
          .run();
      },
    };
  },
});

/** A list item is one line: the syntax has no nesting. */
const FlatListItem = ListItem.extend({ content: "paragraph" });

/**
 * A link the server will accept. `outer` remembers that the author wrote the
 * emphasis inside the label (`[**x**](u)`), so it is written back that way.
 */
const BodyLink = Link.extend({
  addAttributes() {
    return {
      ...this.parent?.(),
      outer: { default: false, rendered: false },
    };
  },
}).configure({
  openOnClick: false,
  autolink: false,
  defaultProtocol: "https",
  protocols: ["mailto"],
  HTMLAttributes: { class: "text-blue-700 underline", rel: null, target: null },
});

export const bodyExtensions = [
  StarterKit.configure({
    heading: { levels: [2, 3] },
    blockquote: false,
    listItem: false,
    link: false,
    code: false,
    codeBlock: false,
    strike: false,
    underline: false,
    horizontalRule: false,
    orderedList: false,
    hardBreak: false,
  }),
  SingleQuote,
  FlatListItem,
  BodyLink,
  ModelAnswer,
  BodyImage,
  Embed,
  Token,
];
