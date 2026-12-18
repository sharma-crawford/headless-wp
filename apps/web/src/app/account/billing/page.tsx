import Link from "next/link";
import { redirect } from "next/navigation";

import { Button } from "@pcle/ui/components/button";

import { cancelBillingAction } from "@/app/actions/billing";
import { renderAccessError } from "@/components/access-error";
import ActionForm from "@/components/builder/action-form";
import PageHeading from "@/components/page-heading";
import PageShell from "@/components/page-shell";
import { isAuthenticated } from "@/lib/auth";
import type { Billing } from "@/lib/types";
import { confirmSubscription, getBilling } from "@/lib/wordpress";

export const dynamic = "force-dynamic";

function day(value: string): string {
  if (!value) return "";
  return new Date(`${value}T12:00:00`).toLocaleDateString("en-US", { year: "numeric", month: "long", day: "numeric" });
}

/**
 * Billing (P29): your subscription, and where PayPal sends you back to after
 * you approve one. Coming back reads the result from PayPal; it does not trust
 * the address.
 */
export default async function BillingPage({
  searchParams,
}: {
  searchParams: Promise<Record<string, string | string[] | undefined>>;
}) {
  if (!(await isAuthenticated())) {
    redirect("/login");
  }

  const params = await searchParams;
  const returned = typeof params.subscription_id === "string" ? params.subscription_id : "";
  let billing: Billing;
  let confirmError = false;
  let pending = false;

  try {
    if (returned) {
      const result = await confirmSubscription(returned);
      billing = result.billing;
      pending = !result.active;
    } else {
      billing = await getBilling();
    }
  } catch (error) {
    if (!returned) {
      return renderAccessError(error);
    }

    confirmError = true;
    try {
      billing = await getBilling();
    } catch (inner) {
      return renderAccessError(inner);
    }
  }

  return (
    <PageShell code="P29">
      <PageHeading eyebrow="Account" title="Billing" intro="Your subscription and what it opens." />

      {confirmError && (
        <p role="alert" className="mt-6 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900">
          We could not confirm that subscription with PayPal. If you approved it, wait a minute and reload this page. You are not charged twice.
        </p>
      )}
      {pending && (
        <p role="status" className="mt-6 rounded-lg bg-zinc-100 px-4 py-3 text-sm text-zinc-700">
          PayPal is still finishing your subscription. Reload this page in a minute.
        </p>
      )}

      <section className="mt-8 rounded-xl border border-zinc-200 bg-white p-6">
        {billing.subscribed && billing.plan ? (
          <>
            <h2 className="text-xl font-semibold text-zinc-950">{billing.plan.name}</h2>
            <p className="mt-1 text-zinc-700">
              {billing.status === "ACTIVE" && billing.renews && <>Active. Next payment {day(billing.paid_through)}.</>}
              {billing.status === "CANCELLED" && <>Cancelled. Your access continues until {day(billing.access_until)}.</>}
              {billing.status === "SUSPENDED" && <>Paused by PayPal after a payment problem.</>}
              {billing.status === "EXPIRED" && <>Ended.</>}
            </p>

            {billing.payment_failed && billing.status !== "CANCELLED" && (
              <p role="alert" className="mt-4 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900">
                PayPal could not take your last payment. Update your payment method in PayPal.
                {billing.access_until && <> Your access continues until {day(billing.access_until)}.</>}
              </p>
            )}
            {billing.in_grace && !billing.payment_failed && billing.status !== "CANCELLED" && (
              <p className="mt-4 text-sm text-amber-900">
                Your payment is overdue. Access continues until {day(billing.access_until)}.
              </p>
            )}

            {billing.can_cancel && (
              <ActionForm action={cancelBillingAction} className="mt-6">
                <Button type="submit" variant="outline">
                  Cancel subscription
                </Button>
                <p className="mt-2 text-xs text-zinc-500">
                  You keep access to the end of what you have paid for. For a refund, contact us.
                </p>
              </ActionForm>
            )}
          </>
        ) : (
          <>
            <h2 className="text-xl font-semibold text-zinc-950">No subscription</h2>
            <p className="mt-1 text-zinc-700">
              {billing.plan
                ? <>You hold {billing.plan.name}, set by an administrator. It is not billed here.</>
                : <>You are not subscribed to a plan.</>}
            </p>
            <p className="mt-4 text-sm">
              <Link href="/pricing" className="font-medium text-brand-700 hover:underline">
                See plans and pricing
              </Link>
            </p>
          </>
        )}
      </section>
    </PageShell>
  );
}
