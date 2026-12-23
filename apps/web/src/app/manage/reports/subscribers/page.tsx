import Link from "next/link";
import { redirect } from "next/navigation";

import { Button } from "@pcle/ui/components/button";

import { renderAccessError } from "@/components/access-error";
import PageHeading from "@/components/page-heading";
import PageShell from "@/components/page-shell";
import { isAuthenticated } from "@/lib/auth";
import type { SubscriberReport } from "@/lib/types";
import { WordPressApiError, getMe, getSubscriberReport } from "@/lib/wordpress";

export const dynamic = "force-dynamic";

function monthLabel(month: string): string {
  return new Date(`${month}-01T12:00:00`).toLocaleDateString("en-US", { year: "numeric", month: "long" });
}

function dayLabel(day: string): string {
  return new Date(`${day}T12:00:00`).toLocaleDateString("en-US", { year: "numeric", month: "long", day: "numeric" });
}

/**
 * Subscribers (P30): how many people held a plan at the end of each month.
 *
 * Held means a plan whose end date had not passed that day, so a person who
 * stopped paying is counted until their grace period runs out. History begins
 * the day it started being recorded; earlier months are not guessed at.
 */
export default async function SubscribersReportPage() {
  if (!(await isAuthenticated())) {
    redirect("/login");
  }

  let report: SubscriberReport;

  try {
    if (!(await getMe()).is_admin) {
      return renderAccessError(new WordPressApiError("Administrators only.", 403), {
        title: "This report is an administrator's",
        detail: "Subscriber numbers are shown to administrators.",
      });
    }

    report = await getSubscriberReport();
  } catch (error) {
    return renderAccessError(error);
  }

  // Newest first: the number people came for is at the top.
  const months = [...report.months].reverse();
  const planName = (id: string) => report.plans.find((plan) => plan.id === id)?.name ?? id;
  const planIds = Array.from(new Set(report.months.flatMap((m) => Object.keys(m.by_plan))));

  return (
    <PageShell code="P30" manage="/manage/reports/subscribers" wide>
      <PageHeading
        eyebrow="Administration"
        title="Subscribers"
        intro="People holding a plan at the end of each month. A plan counts until its end date passes."
        actions={
          <Button variant="outline" nativeButton={false} render={<a href="/manage/reports/subscribers/csv" download />}>
            Download CSV
          </Button>
        }
      />

      {months.length === 0 ? (
        <p className="mt-8 rounded-xl border border-dashed border-zinc-300 bg-white px-6 py-10 text-center text-zinc-600">
          Nobody has held a plan yet. Numbers appear here once someone does.
        </p>
      ) : (
        <>
          <p className="mt-4 text-sm text-zinc-600">
            Recorded since <strong>{dayLabel(report.since)}</strong>. Earlier months are not known.
          </p>

          <div className="mt-6 overflow-x-auto rounded-xl border border-zinc-200 bg-white">
            <table className="w-full text-left text-sm">
              <caption className="sr-only">Active subscribers by month</caption>
              <thead className="border-b border-zinc-200 bg-zinc-50 text-xs text-zinc-600 uppercase">
                <tr>
                  <th scope="col" className="px-4 py-3">Month</th>
                  <th scope="col" className="px-4 py-3 text-right">Active</th>
                  <th scope="col" className="px-4 py-3 text-right">Paying via PayPal</th>
                  <th scope="col" className="px-4 py-3 text-right">Granted by hand</th>
                  <th scope="col" className="px-4 py-3 text-right">Started</th>
                  <th scope="col" className="px-4 py-3 text-right">Ended</th>
                  {planIds.map((id) => (
                    <th key={id} scope="col" className="px-4 py-3 text-right">{planName(id)}</th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-zinc-100">
                {months.map((m) => (
                  <tr key={m.month}>
                    <th scope="row" className="px-4 py-3 font-medium text-zinc-900">
                      {monthLabel(m.month)}
                      {m.partial && <span className="ml-2 text-xs font-normal text-zinc-500">so far</span>}
                    </th>
                    <td className="px-4 py-3 text-right font-semibold text-zinc-950">{m.active}</td>
                    <td className="px-4 py-3 text-right">{m.paid}</td>
                    <td className="px-4 py-3 text-right">{m.manual}</td>
                    <td className="px-4 py-3 text-right">{m.started}</td>
                    <td className="px-4 py-3 text-right">{m.ended}</td>
                    {planIds.map((id) => (
                      <td key={id} className="px-4 py-3 text-right">{m.by_plan[id] ?? 0}</td>
                    ))}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          <p className="mt-4 max-w-2xl text-sm text-zinc-500">
            <strong>Started</strong> is active at this month&apos;s end and was not at the last one;{" "}
            <strong>Ended</strong> is the reverse. Someone who lapses and later returns is counted in both.
          </p>
        </>
      )}

      <p className="mt-6 text-sm">
        <Link href="/manage/billing" className="text-zinc-700 underline">
          Back to Plans
        </Link>
      </p>
    </PageShell>
  );
}
