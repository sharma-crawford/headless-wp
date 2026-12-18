import Link from "next/link";
import { redirect } from "next/navigation";

import { Button } from "@pcle/ui/components/button";
import { Input } from "@pcle/ui/components/input";

import { renderAccessError } from "@/components/access-error";
import PageHeading from "@/components/page-heading";
import PageShell from "@/components/page-shell";
import { isAuthenticated } from "@/lib/auth";
import { decodeEntities } from "@/lib/html";
import type { SearchResponse, SearchResult } from "@/lib/types";
import { WordPressApiError, searchContent } from "@/lib/wordpress";

export const dynamic = "force-dynamic";

const KIND: Record<SearchResult["type"], { label: string; href: (id: number) => string }> = {
  program: { label: "Programme", href: (id) => `/programs/${id}` },
  unit: { label: "Unit", href: (id) => `/units/${id}` },
  module: { label: "Module", href: (id) => `/modules/${id}` },
};

const WHERE: Record<SearchResult["in"], string> = {
  title: "in the title",
  text: "in the text",
  transcript: "in the transcript",
};

/** Marks the match in a snippet. Splits on the query, so nothing is injected as markup. */
function Highlight({ text, query }: { text: string; query: string }) {
  if (!query) return <>{text}</>;
  const escaped = query.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
  const parts = text.split(new RegExp(`(${escaped})`, "i"));

  return (
    <>
      {parts.map((part, index) =>
        part.toLowerCase() === query.toLowerCase() ? (
          <mark key={index} className="rounded bg-amber-100 px-0.5 text-zinc-900">
            {part}
          </mark>
        ) : (
          part
        )
      )}
    </>
  );
}

/**
 * Search (P31): words in the programmes, units and modules you can open,
 * including a video's transcript. Only what the reader could open is searched;
 * the plugin decides that, not this page.
 */
export default async function SearchPage({
  searchParams,
}: {
  searchParams: Promise<Record<string, string | string[] | undefined>>;
}) {
  if (!(await isAuthenticated())) {
    redirect("/login");
  }

  const params = await searchParams;
  const query = typeof params.q === "string" ? params.q.trim() : "";
  let response: SearchResponse | null = null;
  let tooShort = false;

  if (query) {
    try {
      response = await searchContent(query);
    } catch (error) {
      if (error instanceof WordPressApiError && error.code === "pcle_search_short") {
        tooShort = true;
      } else {
        return renderAccessError(error);
      }
    }
  }

  return (
    <PageShell code="P31">
      <PageHeading eyebrow="Library" title="Search" intro="Find a word or phrase in the courses and webinars you can open." />

      <form action="/search" method="get" role="search" className="mt-6 flex max-w-xl gap-2">
        <label htmlFor="search-q" className="sr-only">
          Search
        </label>
        <Input id="search-q" name="q" defaultValue={query} placeholder="Search, for example “notice of appeal”" className="h-11" maxLength={80} autoFocus />
        <Button type="submit" className="h-11">
          Search
        </Button>
      </form>

      {tooShort && (
        <p role="alert" className="mt-6 text-sm text-red-700">
          Search for at least two characters.
        </p>
      )}

      {response && (
        <section className="mt-8" aria-live="polite">
          <h2 className="text-sm font-medium text-zinc-600">
            {response.results.length === 0
              ? `Nothing found for “${response.query}”`
              : `${response.results.length}${response.results.length >= response.limit ? "+" : ""} ${response.results.length === 1 ? "result" : "results"} for “${response.query}”`}
          </h2>

          {response.results.length === 0 ? (
            <p className="mt-3 max-w-xl text-zinc-700">
              Only courses you are enrolled in, or that your plan opens, are searched. Try fewer or different words, or{" "}
              <Link href="/castle#list" className="font-medium text-brand-700 hover:underline">
                browse the Library
              </Link>
              .
            </p>
          ) : (
            <ol className="mt-4 space-y-4">
              {response.results.map((result) => (
                <li key={`${result.type}-${result.id}`} className="rounded-xl border border-zinc-200 bg-white p-5">
                  <p className="text-xs text-zinc-500">
                    {KIND[result.type].label} · {WHERE[result.in]}
                    {result.program && <> · {decodeEntities(result.program.title)}</>}
                    {result.unit && <> › {decodeEntities(result.unit.title)}</>}
                  </p>
                  <Link href={KIND[result.type].href(result.id)} className="mt-1 block text-lg font-semibold text-zinc-950 hover:text-brand-800 hover:underline">
                    <Highlight text={result.title} query={response.query} />
                  </Link>
                  {result.snippet && (
                    <p className="mt-1 text-[0.95rem] text-zinc-700">
                      <Highlight text={result.snippet} query={response.query} />
                    </p>
                  )}
                </li>
              ))}
            </ol>
          )}
        </section>
      )}
    </PageShell>
  );
}
