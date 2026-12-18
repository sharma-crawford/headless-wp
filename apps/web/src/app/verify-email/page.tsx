import Link from "next/link";

import ArmoryNav from "@/components/armory/armory-nav";
import { PageCode } from "@/components/screen-code";
import VerifyEmailForm from "@/components/verify-email-form";

export const dynamic = "force-dynamic";

/**
 * Confirm your email (P28): where the sign-up link lands. It does nothing on
 * load; the account is made when the person presses the button.
 */
export default async function VerifyEmailPage({
  searchParams,
}: {
  searchParams: Promise<Record<string, string | string[] | undefined>>;
}) {
  const params = await searchParams;
  const key = typeof params.key === "string" ? params.key : "";

  return (
    <div className="flex flex-1 flex-col bg-white">
      <ArmoryNav />
      <main className="flex flex-1 items-center justify-center px-4 py-16 sm:px-6">
        {key ? (
          <VerifyEmailForm keyValue={key} />
        ) : (
          <div className="w-full max-w-sm">
            <h1 className="text-3xl font-semibold text-zinc-950">This link is not complete</h1>
            <p className="mt-3 text-zinc-700">Open the link from your email again, or start over.</p>
            <p className="mt-6 text-sm">
              <Link href="/signup" className="text-zinc-700 underline">
                Create an account
              </Link>
            </p>
          </div>
        )}
      </main>
      <PageCode code="P28" />
    </div>
  );
}
