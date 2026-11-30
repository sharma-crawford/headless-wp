import { describe, expect, it } from "vitest";

import { parseBody, parseInline, roundTrips, serializeBody } from "./body-syntax";

/** Text in the canonical shape the server hands out. */
const CANONICAL: Record<string, string> = {
  empty: "",
  paragraph: "Just a sentence.",
  paragraphs: "One.\n\nTwo.",
  headings: "## Big\n\n### Smaller\n\nText.",
  list: "- one\n- two\n- three",
  twoLists: "- a\n\n- b",
  quote: "> To be or not.",
  answer: "! The model answer, in a sentence.",
  image: "![A diagram](https://example.com/a.png)",
  imageNoAlt: "![](https://example.com/a.png)",
  embed: "@ https://youtu.be/abc",
  tokens: "[[block:2:9f1c0ab3]]\n\n[[media:41]]\n\n[[widget:corporate-veil-tabs]]",
  bold: "A **bold** word.",
  italic: "An *italic* word.",
  link: "See [the rule](https://example.com/rule).",
  boldItalic: "***both***",
  linkInBold: "**read [this](https://example.com) now**",
  boldInLink: "[**this**](https://example.com)",
  mailto: "Write to [us](mailto:a@b.co).",
  entities: "Fish & chips < 5 > 3 \"quoted\"",
  mixed:
    "## Detention review\n\nCheck the **custody** deadline.\n\n- First point\n- Second *point*\n\n> A quote.\n\n! The answer.\n\n[[media:3]]\n\nAfter.",
};

describe("round trip", () => {
  for (const [name, text] of Object.entries(CANONICAL)) {
    it(`keeps ${name} exactly`, () => {
      expect(serializeBody(parseBody(text))).toBe(text);
      expect(roundTrips(text)).toBe(true);
    });
  }

  it("is stable when applied twice", () => {
    for (const text of Object.values(CANONICAL)) {
      const once = serializeBody(parseBody(text));
      expect(serializeBody(parseBody(once))).toBe(once);
    }
  });
});

describe("what the server reads differently from the editor", () => {
  it("reports plain lines run together as not round-tripping", () => {
    // The server joins these into one paragraph; the editor would rewrite them.
    expect(roundTrips("line one\nline two")).toBe(false);
  });

  it("reports stray blank lines as not round-tripping", () => {
    expect(roundTrips("One.\n\n\n\nTwo.")).toBe(false);
  });

  it("treats Windows line endings as the same text", () => {
    expect(roundTrips("One.\r\n\r\nTwo.")).toBe(true);
  });
});

describe("parsing", () => {
  it("reads a heading level", () => {
    const [h2, h3] = parseBody("## A\n\n### B").content ?? [];
    expect(h2.attrs?.level).toBe(2);
    expect(h3.attrs?.level).toBe(3);
  });

  it("keeps a heading directly above a list as separate blocks", () => {
    const types = parseBody("## Head\n- a\n- b").content?.map((n) => n.type);
    expect(types).toEqual(["heading", "bulletList"]);
  });

  it("does not take an image for a model answer", () => {
    expect(parseBody("![a](https://x.y/z.png)").content?.[0].type).toBe("image");
    expect(parseBody("! answer").content?.[0].type).toBe("modelAnswer");
  });

  it("applies bold and italic together as the server does", () => {
    const [node] = parseInline("***x***");
    expect(node.marks?.map((mark) => mark.type).sort()).toEqual(["bold", "italic"]);
  });

  it("leaves a link with an unsupported scheme as plain text", () => {
    const nodes = parseInline("[x](javascript:alert(1))");
    expect(nodes.every((node) => !node.marks)).toBe(true);
  });
});

describe("serializing what the editor can produce", () => {
  it("drops the empty paragraph kept at the end for typing", () => {
    const doc = parseBody("Hello.");
    doc.content?.push({ type: "paragraph" });
    expect(serializeBody(doc)).toBe("Hello.");
  });
});
