import Link from "next/link";
import { redirect } from "next/navigation";

import ArmoryNav from "@/components/armory/armory-nav";
import { PageCode } from "@/components/screen-code";
import SignupForm from "@/components/signup-form";
import { isAuthenticated } from "@/lib/auth";
import { getSignupOpen } from "@/lib/wordpress";

export const dynamic = "force-dynamic";

/**
 * Create an account (P27): public, and only while an administrator has
 * sign-up open. Closed, it says so and points to the way in that always works.
 */
export default async function SignupPage({
  searchParams,
}: {
  searchParams: Promise<Record<string, string | string[] | undefined>>;
}) {
  if (await isAuthenticated()) {
    redirect("/");
  }

  const params = await searchParams;
  const plan = typeof params.plan === "string" ? params.plan : "";
  const open = await getSignupOpen();

  return (
    <div className="flex flex-1 flex-col bg-white">
      <ArmoryNav />
      <main className="flex flex-1 items-center justify-center px-4 py-16 sm:px-6">
        {open ? (
          <SignupForm plan={plan} />
        ) : (
          <div className="w-full max-w-sm">
            <h1 className="text-3xl font-semibold text-zinc-950">Sign-up is not open</h1>
            <p className="mt-3 text-zinc-700">
              Accounts are made by invitation for now. If you were invited, use the link in your invitation email, or ask your programme administrator.
            </p>
            <p className="mt-6 text-sm">
              <Link href="/login" className="text-zinc-700 underline">
                Sign in
              </Link>
            </p>
          </div>
        )}
      </main>
      <PageCode code="P27" />
    </div>
  );
}
