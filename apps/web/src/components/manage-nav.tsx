import Link from "next/link";

import { cn } from "@pcle/ui/lib/utils";

import { pathsFor } from "@/lib/navigation";

const GROUPS = ["People", "Content", "Reports", "Business"] as const;

/**
 * The sidebar of the Manage area. It renders the staff paths from pathsFor(),
 * so a reader is offered here exactly what the front door offers them.
 */
export default async function ManageNav({ current }: { current: string }) {
  const paths = (await pathsFor()).filter((path) => path.staff);
  const external = paths.filter((path) => path.external);

  return (
    <nav aria-label="Manage" className="flex flex-wrap gap-x-8 gap-y-4 text-sm lg:flex-col lg:gap-6">
      {GROUPS.map((group) => {
        const items = paths.filter((path) => path.group === group);
        if (items.length === 0) return null;
        return (
          <div key={group}>
            <p className="text-xs font-semibold tracking-[0.14em] text-zinc-500 uppercase">{group}</p>
            <ul className="mt-1.5 space-y-0.5">
              {items.map((path) => (
                <li key={path.href}>
                  <Link
                    href={path.href}
                    aria-current={path.href === current ? "page" : undefined}
                    className={cn(
                      "-mx-2 block rounded-md px-2 py-1",
                      path.href === current ? "bg-brand-50 font-semibold text-brand-800" : "text-zinc-700 hover:bg-zinc-100"
                    )}
                  >
                    {path.label}
                  </Link>
                </li>
              ))}
            </ul>
          </div>
        );
      })}
      {external.map((path) => (
        <a key={path.href} href={path.href} className="self-end text-zinc-500 hover:underline lg:self-auto">
          {path.label} ↗
        </a>
      ))}
    </nav>
  );
}
