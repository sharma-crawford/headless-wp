import { redirect } from "next/navigation";

import { renderAccessError } from "@/components/access-error";
import PageHeading from "@/components/page-heading";
import PageShell from "@/components/page-shell";
import SignupSwitch from "@/components/plans/signup-switch";
import { isAuthenticated } from "@/lib/auth";
import { WordPressApiError, getMe, getSignupOpen } from "@/lib/wordpress";

export const dynamic = "force-dynamic";

/** Settings (P30): who may create an account. */
export default async function SettingsPage() {
  if (!(await isAuthenticated())) {
    redirect("/login");
  }

  try {
    if (!(await getMe()).is_admin) {
      return renderAccessError(new WordPressApiError("Administrators only.", 403), {
        title: "Settings are an administrator's",
        detail: "Who may create an account is decided by an administrator.",
      });
    }
  } catch (error) {
    return renderAccessError(error);
  }

  return (
    <PageShell code="P30" manage="/manage/settings">
      <PageHeading eyebrow="Manage" title="Settings" intro="Choices that apply to the whole Armory." />
      <SignupSwitch open={await getSignupOpen()} />
    </PageShell>
  );
}
