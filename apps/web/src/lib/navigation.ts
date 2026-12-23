import { getMe, WORDPRESS_SITE_URL } from "@/lib/wordpress";

/** One place a reader may go, described once for everywhere that offers it. */
type Path = {
  href: string;
  /** What the header calls it. */
  label: string;
  /** What the menu says it is for. */
  description: string;
  /** Leaves the app — WordPress, in practice. */
  external?: boolean;
  /** Offered for teaching or administering, not to every participant. */
  staff?: boolean;
  /** Which heading it sits under in the Manage sidebar. */
  group?: "People" | "Content" | "Reports" | "Business";
};

/**
 * The paths a reader has, in the order they are offered.
 *
 * One list, because there were two: the header wrote its own and the front
 * door wrote another, and they had already drifted — the header never
 * mentioned Administration, so an administrator was offered it on one screen
 * and not on the next. Two hand-maintained lists of the same thing do not
 * stay in step; this removes the second one rather than correcting it.
 *
 * Fails closed. A stale or expired token means the participant's path only,
 * not a broken page and not a staff path offered by accident. Every route is
 * guarded server-side regardless — this only decides what to advertise.
 */
async function pathsFor(): Promise<Path[]> {
  let author = false;
  let admin = false;

  try {
    const me = await getMe();
    author = me.can_author;
    admin = me.is_admin;
  } catch {
    author = false;
    admin = false;
  }

  const paths: Path[] = [
    {
      href: "/my-training",
      label: "My Training",
      description:
        "The programmes you are enrolled in, how far through them you are, and your live sessions.",
    },
    {
      href: "/castle#list",
      label: "Library",
      description: "Every course and webinar, free and paid, by topic and format.",
    },
  ];

  paths.splice(2, 0, {
    href: "/search",
    label: "Search",
    description: "Find a word or phrase in the courses and webinars you can open.",
  });

  paths.push({ href: "/castle", label: "Castle", description: "The entrance: the Library, the Council Chamber and the Training Hall." });

  if (author) {
    paths.push(
      {
        href: "/manage/builder",
        staff: true,
        group: "Content",
        label: "Build",
        description:
          "Write and organise programmes, units, modules and quizzes.",
      },
      {
        href: "/manage/reports",
        staff: true,
        group: "Reports",
        label: "Reports",
        description:
          "Who is enrolled, what they have completed, and what is outstanding.",
      },
      {
        href: "/manage/people",
        staff: true,
        group: "People",
        label: "People",
        description:
          "Who has an account and what they may do. Changing a role takes an administrator.",
      },
      {
        href: "/manage/colours",
        staff: true,
        group: "Content",
        label: "Colours",
        description:
          "Colour programmes, and choose the colours every badge is drawn in. The badges are an administrator's.",
      }
    );
  }

  // Money and the public door are business decisions: administrators only.
  if (admin) {
    paths.push(
      {
        href: "/manage/reports/subscribers",
        staff: true,
        group: "Reports",
        label: "Subscribers",
        description: "Who is paying, month by month.",
      },
      {
        href: "/manage/billing",
        staff: true,
        group: "Business",
        label: "Billing",
        description: "Plans and prices, the PayPal connection and the grace period.",
      },
      {
        href: "/manage/settings",
        staff: true,
        group: "Business",
        label: "Settings",
        description: "Whether people can create their own account.",
      }
    );
  }

  /*
   * Administration stays in WordPress: enrolment of whole cohorts, accounts
   * and site settings live there and are not worth a second implementation.
   * Offered only when the public WordPress URL is known, because the address
   * this server uses for the API is not always one a browser can reach.
   */
  if (admin && WORDPRESS_SITE_URL) {
    paths.push({
      href: `${WORDPRESS_SITE_URL}/wp-admin/`,
      label: "Administration",
      description: "Accounts, enrolment and site settings, in WordPress.",
      external: true,
      staff: true,
    });
  }

  return paths;
}

/**
 * What the Armory header's account menu shows: the reader's name, and their own
 * paths (My Training, Account) followed by the staff ones. The Castle's own doors
 * are left out: the header's Castle link covers them. Null when it cannot be worked
 * out, and the header then shows a plain link.
 */
async function armoryAccount(): Promise<{ name: string; items: Path[] } | null> {
  try {
    const [me, paths] = await Promise.all([getMe(), pathsFor()]);
    const own = paths.filter((path) => !path.staff && !path.href.startsWith("/castle"));
    // The staff pages have their own sidebar, so the menu offers one way in.
    const staff: Path[] = paths.some((path) => path.staff)
      ? [{ href: "/manage", label: "Manage", description: "People, content, reports and billing.", staff: true }]
      : [];
    const account: Path = { href: "/account", label: "Account", description: "Your username and password, and your colours." };
    return { name: me.display_name || "Account", items: [...own, account, ...staff] };
  } catch {
    return null;
  }
}

export { pathsFor, armoryAccount };
export type { Path };
