"use server";

import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";

import { WordPressApiError, cancelSubscription, startSubscription } from "@/lib/wordpress";

type BillingActionState = { error?: string };

function describe(error: unknown): string {
  if (error instanceof WordPressApiError) {
    if (error.status === 401) {
      return "Your session expired. Sign in again and retry.";
    }
    if (error.code === "pcle_already_subscribed" || error.code === "pcle_plan_not_purchasable" || error.code === "pcle_paypal_unconfigured") {
      return error.detail ?? error.message;
    }
  }

  return "We could not reach PayPal. Nothing was charged. Please try again.";
}

/**
 * "Subscribe": asks the plugin to start a subscription, then sends the person to
 * PayPal to approve it. Nothing is charged until they do, there.
 */
async function subscribeAction(formData: FormData): Promise<void> {
  let approveUrl: string;

  try {
    approveUrl = await startSubscription(String(formData.get("plan") ?? ""));
  } catch (error) {
    redirect(`/pricing?billing_error=${encodeURIComponent(describe(error))}`);
  }

  // Outside the try: redirect() works by throwing.
  redirect(approveUrl);
}

/** Cancels at PayPal. Access runs to the end of what was paid for. */
async function cancelBillingAction(): Promise<BillingActionState> {
  try {
    await cancelSubscription();
  } catch (error) {
    return { error: describe(error) };
  }

  revalidatePath("/account/billing");
  return {};
}

export { subscribeAction, cancelBillingAction };
export type { BillingActionState };
