/**
 * A title as a pattern that matches only itself. Programme titles carry
 * punctuation — "Contracts (test)" — and the parentheses in a bare
 * `new RegExp(title)` are a group, so the pattern matched "Contracts test"
 * and never the title it was built from.
 */
export function literal(text: string): RegExp {
  return new RegExp(text.replace(/[.*+?^${}()|[\]\\]/g, "\\$&"));
}
