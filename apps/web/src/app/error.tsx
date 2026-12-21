"use client";

import Link from "next/link";
import { useEffect } from "react";

import { Button } from "@pcle/ui/components/button";

/**
 * When a page fails to load (almost always: the server could not get an answer
 * from WordPress just then). Said in plain words, with the way on, instead of
 * the framework's bare error page. "Try again" asks the server for the page
 * again, which is what clears a momentary failure.
 */
export default function ErrorPage({
  error,
  unstable_retry,
}: {
  error: Error & { digest?: string };
  unstable_retry: () => void;
}) {
  useEffect(() => {
    // The server has already logged the cause; this keeps the reference.
    console.error(error.digest ? `Page error ${error.digest}` : "Page error");
  }, [error]);

  return (
    <main className="mx-auto mt-16 max-w-lg rounded-2xl border border-zinc-200 bg-white p-8 text-center">
      <h1 className="text-2xl font-semibold text-zinc-950">This page did not load</h1>

      <p className="mt-3 text-zinc-600">
        Something went wrong on our side, and nothing you did caused it. Trying again usually works.
      </p>

      <div className="mt-6 flex flex-wrap justify-center gap-3">
        <Button onClick={() => unstable_retry()}>Try again</Button>
        <Button variant="outline" nativeButton={false} render={<Link href="/" />}>
          Go to the start
        </Button>
      </div>

      {error.digest && <p className="mt-6 text-xs text-zinc-400">Reference {error.digest}</p>}
    </main>
  );
}
