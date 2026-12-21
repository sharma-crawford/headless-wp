"use client";

import { useActionState } from "react";

import { Button } from "@pcle/ui/components/button";

import { testBillingAction } from "@/app/actions/plans";

/**
 * "Test connection": the status line above only says the settings exist. This
 * asks PayPal, and shows each answer in plain words, so a wrong key or a plan
 * from another PayPal account is named instead of guessed at.
 */
export default function BillingTest() {
  const [state, run, pending] = useActionState(async () => testBillingAction(), {});

  return (
    <form action={run} className="mt-5 border-t border-zinc-200 pt-5">
      <Button type="submit" variant="outline" disabled={pending}>
        {pending ? "Asking PayPal…" : "Test connection"}
      </Button>
      <span className="ml-3 text-sm text-zinc-600">Asks PayPal whether the keys, plans and webhook work.</span>

      {state.error && (
        <p role="alert" className="mt-3 text-sm text-red-700">
          {state.error}
        </p>
      )}

      {state.checks && (
        <ul className="mt-3 space-y-1.5 text-sm" aria-live="polite">
          {state.checks.map((check) => (
            <li key={`${check.label}-${check.detail}`} className={check.ok ? "text-emerald-800" : "text-red-700"}>
              <strong>{check.ok ? "✓" : "✗"} {check.label}:</strong> {check.detail}
            </li>
          ))}
        </ul>
      )}
    </form>
  );
}
