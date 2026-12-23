import { redirect } from "next/navigation";

import { Card, CardContent } from "@pcle/ui/components/card";

import { renderAccessError } from "@/components/access-error";
import PageHeading from "@/components/page-heading";
import PageShell from "@/components/page-shell";
import PersonPlan from "@/components/plans/person-plan";
import RoleChooser from "@/components/role-chooser";
import { isAuthenticated } from "@/lib/auth";
import type { People, Plan } from "@/lib/types";
import { getMe, getPeople, getPlans } from "@/lib/wordpress";

export const dynamic = "force-dynamic";

/**
 * Who has an account, and what they may do.
 *
 * Staff can read this because the question it answers — does this person
 * already have an account? — comes up while enrolling a cohort, and the
 * answer used to require opening wp-admin. Changing a role is an
 * administrator's, which the rows say plainly rather than by offering a
 * control that would be refused.
 */
export default async function PeoplePage() {
  if (!(await isAuthenticated())) {
    redirect("/login");
  }

  let directory: People;
  let isAdmin = false;
  let plans: Plan[] = [];

  try {
    directory = await getPeople();
    isAdmin = (await getMe()).is_admin;
    // Plans are an administrator's; only they get the column.
    plans = isAdmin ? (await getPlans()).plans : [];
  } catch (error) {
    return renderAccessError(error, {
      title: "You do not have access to this list",
      detail:
        "Accounts are visible to instructors and administrators. If you think that should include you, contact your programme administrator.",
    });
  }

  return (
    <PageShell code="P8" manage="/manage/people" wide>
      <PageHeading
        eyebrow="Administration"
        title="People"
        intro="Everyone with an account on the platform. Accounts are created while enrolling a cohort, on a programme's report."
      />

      <Card className="mt-8 p-0">
        <CardContent className="overflow-x-auto p-0">
          {/* On a phone each person is a stacked block, labelled, instead of a table that scrolls sideways. */}
          <table className="w-full text-left max-md:block md:min-w-[56rem]">
            <thead className="bg-zinc-50 max-md:hidden">
              <tr className="text-xs font-semibold uppercase tracking-wide text-zinc-500">
                <th className="py-3 pr-4 pl-6">Person</th>
                <th className="py-3 pr-4">Role</th>
                <th className="py-3 pr-4">Change</th>
                {isAdmin && <th className="py-3 pr-6">Plan</th>}
              </tr>
            </thead>

            <tbody className="max-md:block">
              {directory.people.map((person) => (
                <tr
                  key={person.id}
                  className="border-t border-zinc-100 align-top max-md:block max-md:px-4 max-md:py-3"
                >
                  <td className="py-3 pr-4 pl-6 max-md:block max-md:px-0 max-md:py-1.5">
                    <div className="font-medium text-zinc-900">
                      {person.name}
                    </div>
                    <div className="text-xs text-zinc-500">{person.email}</div>
                  </td>

                  <td data-label="Role" className="py-3 pr-4 text-sm text-zinc-600 max-md:block max-md:px-0 max-md:py-1.5 max-md:before:mb-1 max-md:before:block max-md:before:text-[11px] max-md:before:font-semibold max-md:before:tracking-wide max-md:before:text-zinc-500 max-md:before:uppercase max-md:before:content-[attr(data-label)]">
                    {person.role_label}
                  </td>

                  <td data-label="Change" className="py-3 pr-4 max-md:block max-md:px-0 max-md:py-1.5 max-md:before:mb-1 max-md:before:block max-md:before:text-[11px] max-md:before:font-semibold max-md:before:tracking-wide max-md:before:text-zinc-500 max-md:before:uppercase max-md:before:content-[attr(data-label)]">
                    {person.editable ? (
                      <RoleChooser person={person} roles={directory.roles} />
                    ) : (
                      /*
                       * Why, rather than an absence. An administrator looking
                       * at their own row and finding no control would wonder
                       * whether the screen was broken.
                       */
                      <span className="text-xs text-zinc-400">
                        {person.role === "administrator"
                          ? "Administrators are managed in WordPress"
                          : "Only an administrator may change a role"}
                      </span>
                    )}
                  </td>

                  {isAdmin && (
                    <td data-label="Plan" className="py-3 max-md:block max-md:px-0 max-md:py-1.5 max-md:before:mb-1 max-md:before:block max-md:before:text-[11px] max-md:before:font-semibold max-md:before:tracking-wide max-md:before:text-zinc-500 max-md:before:uppercase max-md:before:content-[attr(data-label)]">
                      {person.role === "pcle_student" ? (
                        <PersonPlan person={person} plans={plans} />
                      ) : (
                        <span className="text-xs text-zinc-400">Staff see everything</span>
                      )}
                    </td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        </CardContent>
      </Card>

      <p className="mt-6 text-sm text-zinc-500">
        Accounts are never deleted from here: progress, attendance and quiz
        attempts hang off them, and a credit claim may depend on those records.
      </p>
    </PageShell>
  );
}
