import Link from "next/link";
import { redirect } from "next/navigation";

import { Card, CardContent } from "@pcle/ui/components/card";

import PageShell from "@/components/page-shell";
import { isAuthenticated } from "@/lib/auth";
import { decodeEntities } from "@/lib/html";
import { pathsFor, type Path } from "@/lib/navigation";
import { wordpressFetch } from "@/lib/wordpress";

import CastlePage from "./castle/page";

/*
 * Never prerendered. What this page shows depends on who is asking — the
 * signed-in reader's role decides which paths are offered — and the site name
 * and tagline come from WordPress at request time. Static generation would
 * both bake in a signed-out page for everyone and make the build depend on
 * WordPress being reachable, because the fetch above runs before the cookie
 * read that would otherwise mark this route dynamic.
 */
export const dynamic = "force-dynamic";

type WordPressSite = {
  name: string;
  description: string;
};

/**
 * The site's own name and tagline, or the app's if WordPress cannot say.
 *
 * Never throws. This is the only page an anonymous visitor can reach that
 * asks WordPress anything, so an unreachable backend — or an unset
 * WORDPRESS_API_URL — used to turn the front door into a 500 while every
 * other route carried on. The name and the tagline are decoration; the door's
 * job is to offer a way in, and it can do that with neither.
 *
 * The failure is not hidden: it is logged, and a monitor that watches for a
 * heading rather than a status code still sees the difference.
 */
async function getWordPressSite(): Promise<WordPressSite> {
  try {
    return (await wordpressFetch("/")) as WordPressSite;
  } catch (error) {
    console.error("The front door could not read the site from WordPress.", error);

    return {
      name: "The Armory",
      description: "",
    };
  }
}

/** One way in, with a word about where it leads. */
function PathCard({ path }: { path: Path }) {
  const card = (
    <Card className="h-full p-6 text-left transition group-hover:-translate-y-0.5 group-hover:shadow-[0_8px_24px_-8px_rgb(15_23_42/0.18)] group-hover:ring-foreground/20">
      <CardContent className="p-0">
        <h3 className="text-lg font-semibold text-zinc-950 group-hover:text-brand-800">
          {path.label}
          <span aria-hidden="true" className="ml-1 text-brand-600">
            {path.external ? "↗" : "→"}
          </span>
        </h3>
        <p className="mt-1.5 text-[0.95rem] leading-relaxed text-zinc-600">
          {path.description}
        </p>
      </CardContent>
    </Card>
  );

  const className = "group block h-full";

  return path.external ? (
    <a href={path.href} className={className}>
      {card}
    </a>
  ) : (
    <Link href={path.href} className={className}>
      {card}
    </Link>
  );
}

/**
 * The front door.
 *
 * Signed out, it is the Castle: the one entrance every reader starts from, in
 * the same header and frame as the rest of the site. Signed in, what someone
 * needs depends on who they are, and the server already knows: whether they
 * teach decides which paths are offered.
 */
export default async function Home() {
  const signedIn = await isAuthenticated();
  if (!signedIn) return <CastlePage />;

  const paths = await pathsFor();

  /*
   * A participant's menu is not a choice worth stopping for.
   *
   * Signing in lands here, which is right for anyone with a choice to make
   * and a toll gate for everyone else: a participant's paths are their
   * training and the webinars, and showing them two cards to click is
   * asking them to confirm the obvious. They go straight to My Training,
   * which is the first path and links onward; the header offers the rest.
   *
   * Only for a path inside the app. Bouncing someone out to wp-admin before
   * they have seen a single screen of this one would be a different and
   * much ruder decision.
   */
  if (paths.length > 0 && !paths.some((path) => path.staff) && !paths[0].external) {
    redirect(paths[0].href);
  }

  const site = await getWordPressSite();

  return (
    <PageShell code="P1" wide>
      <p className="text-xs font-semibold tracking-[0.14em] text-brand-700 uppercase">
        Continuing Legal Education
      </p>
      <h1 className="mt-2 text-4xl sm:text-5xl">{decodeEntities(site.name)}</h1>
      {site.description !== "" && (
        <p className="mt-3 max-w-2xl text-lg text-zinc-600">{decodeEntities(site.description)}</p>
      )}

      <h2 className="mt-10 text-2xl">Where to next?</h2>
      <div className="mt-6 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
        {paths.map((path) => (
          <PathCard key={path.href} path={path} />
        ))}
      </div>
    </PageShell>
  );
}
