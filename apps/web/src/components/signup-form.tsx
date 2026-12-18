"use client";

import Link from "next/link";
import { useActionState } from "react";

import { Button } from "@pcle/ui/components/button";
import { Input } from "@pcle/ui/components/input";
import { Label } from "@pcle/ui/components/label";

import { signupAction } from "@/app/actions/auth";

/** Asks for a name and an email, and sends a link to confirm the address. */
export default function SignupForm({ plan }: { plan?: string }) {
  const [state, formAction, pending] = useActionState(signupAction, {});

  if (state.sent) {
    return (
      <div className="w-full max-w-sm">
        <h1 className="text-3xl font-semibold text-zinc-950">Check your email</h1>
        <p role="status" className="mt-3 text-zinc-700">
          We have sent a link to confirm your address. Open it to choose your password. The link works once, for 24 hours.
        </p>
        <p className="mt-6 text-sm">
          <Link href="/login" className="text-zinc-700 hover:text-zinc-950 hover:underline">
            Back to sign in
          </Link>
        </p>
      </div>
    );
  }

  return (
    <form action={formAction} className="w-full max-w-sm">
      <h1 className="text-3xl font-semibold text-zinc-950">Create your account</h1>
      <p className="mt-2 text-zinc-600">We will email you a link to confirm your address, then you choose a password.</p>

      <input type="hidden" name="plan" value={plan ?? ""} />

      <div className="mt-8 space-y-5">
        <div className="space-y-1.5">
          <Label htmlFor="signup-name">Your name</Label>
          <Input id="signup-name" name="name" autoComplete="name" className="h-11" maxLength={80} />
        </div>
        <div className="space-y-1.5">
          <Label htmlFor="signup-email">Email address</Label>
          <Input id="signup-email" name="email" type="email" autoComplete="email" className="h-11" required />
        </div>

        {/* A box no person sees. A bot that fills every field fills this one. */}
        <div aria-hidden="true" className="absolute -left-[9999px] h-0 w-0 overflow-hidden">
          <label htmlFor="signup-website">Leave this empty</label>
          <input id="signup-website" name="website" tabIndex={-1} autoComplete="off" />
        </div>

        {state.error && (
          <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
            {state.error}
          </p>
        )}

        <Button type="submit" disabled={pending} className="h-11 w-full text-base">
          {pending ? "Sending..." : "Send me the link"}
        </Button>
      </div>

      <p className="mt-6 text-center text-sm">
        <Link href="/login" className="text-zinc-500 hover:text-zinc-900 hover:underline">
          Already have an account? Sign in
        </Link>
      </p>
    </form>
  );
}
