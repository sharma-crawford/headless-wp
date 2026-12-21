import { Button } from "@pcle/ui/components/button";
import { Input } from "@pcle/ui/components/input";

import { setGraceAction } from "@/app/actions/plans";
import ActionForm from "@/components/builder/action-form";
import BillingTest from "@/components/plans/billing-test";
import type { BillingSettings } from "@/lib/types";

/**
 * Payments, for an administrator: whether PayPal is connected, the address to
 * give PayPal for webhooks, and the grace period. Credentials are not here:
 * they live in the server's configuration, and only whether they are present
 * is shown.
 */
export default function BillingSettingsCard({ settings }: { settings: BillingSettings }) {
  return (
    <section className="mt-8 rounded-xl border border-zinc-200 bg-white p-6">
      <h2 className="text-lg font-semibold text-zinc-950">Payments (PayPal)</h2>

      <ul className="mt-3 space-y-1 text-sm text-zinc-700">
        <li>
          Connection:{" "}
          <strong className={settings.configured ? "text-emerald-700" : "text-amber-700"}>
            {settings.configured ? `connected (${settings.mode})` : "not connected"}
          </strong>
        </li>
        <li>
          Renewals and cancellations (webhook):{" "}
          <strong className={settings.webhook_ready ? "text-emerald-700" : "text-amber-700"}>
            {settings.webhook_ready ? "ready" : "not set up"}
          </strong>
        </li>
      </ul>
      {(!settings.configured || !settings.webhook_ready) && (
        <p className="mt-2 text-sm text-zinc-600">
          Credentials are set in the server configuration, not here; see docs/payments.md. Webhook address to give PayPal:{" "}
          <code className="rounded bg-zinc-100 px-1 py-0.5 text-xs">{settings.webhook_url}</code>
        </p>
      )}

      {settings.configured && <BillingTest />}

      <ActionForm action={setGraceAction} className="mt-5 flex flex-wrap items-end gap-3">
        <span className="block">
          <label htmlFor="grace-days" className="block text-xs font-medium text-zinc-600">
            Grace period, in days
          </label>
          <Input
            id="grace-days"
            name="grace_days"
            type="number"
            min="0"
            max={settings.grace_max}
            defaultValue={settings.grace_days}
            className="mt-1 w-28"
            required
          />
        </span>
        <Button type="submit">Save</Button>
      </ActionForm>
      <p className="mt-2 text-sm text-zinc-600">
        If a renewal payment fails, the subscriber keeps access this many days past the date it was due
        (0 to {settings.grace_max}; {settings.grace_default} unless changed). A subscriber who cancels
        keeps access to the end of what they paid for, with no grace. A new setting applies from each
        person&apos;s next payment.
      </p>
    </section>
  );
}
