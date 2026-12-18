"use client";

import Link from "next/link";
import { useActionState } from "react";

import { Button } from "@pcle/ui/components/button";

import { verifyEmailAction } from "@/app/actions/auth";

/** One button: confirms the address and makes the account. */
export default function VerifyEmailForm({ keyValue }: { keyValue: string }) {
  const [state, formAction, pending] = useActionState(verifyEmailAction, {});

  return (
    <form action={formAction} className="w-full max-w-sm">
      <h1 className="text-3xl font-semibold text-zinc-950">Confirm your email</h1>
      <p className="mt-2 text-zinc-600">One click, and your account is made. You choose your password next.</p>

      <input type="hidden" name="key" value={keyValue} />

      {state.error && (
        <p role="alert" className="mt-6 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
          {state.error}{" "}
          {state.exists ? (
            <Link href="/forgot-password" className="underline">
              Forgot your password?
            </Link>
          ) : (
            <Link href="/signup" className="underline">
              Start again
            </Link>
          )}
        </p>
      )}

      <Button type="submit" disabled={pending} className="mt-8 h-11 w-full text-base">
        {pending ? "Confirming..." : "Confirm my email"}
      </Button>
    </form>
  );
}
