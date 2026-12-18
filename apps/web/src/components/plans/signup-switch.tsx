import { Button } from "@pcle/ui/components/button";

import { setSignupOpenAction } from "@/app/actions/plans";
import ActionForm from "@/components/builder/action-form";

/** Opens or closes public sign-up. Closed until an administrator decides otherwise. */
export default function SignupSwitch({ open }: { open: boolean }) {
  return (
    <section className="mt-8 rounded-xl border border-zinc-200 bg-white p-6">
      <h2 className="text-lg font-semibold text-zinc-950">Public sign-up</h2>
      <p className="mt-1 text-sm text-zinc-600">
        {open
          ? "Open: anyone can create an account at /signup by confirming their email. A new account is a plain student, enrolled in nothing."
          : "Closed: accounts are made only by invitation. Open it when you are ready for the public to create their own."}
      </p>
      <ActionForm action={setSignupOpenAction} className="mt-4">
        <input type="hidden" name="open" value={open ? "0" : "1"} />
        <Button type="submit" variant={open ? "outline" : "default"}>
          {open ? "Close sign-up" : "Open sign-up"}
        </Button>
      </ActionForm>
    </section>
  );
}
