"use server";

import { redirect } from "next/navigation";

import {
  login,
  logout,
  requestPasswordReset,
  requestSignup,
  resetPassword,
  verifySignup,
  WordPressApiError,
  WordPressAuthError,
  WordPressLockedError,
} from "@/lib/wordpress";

type LoginActionState = {
  error?: string;
};

async function loginAction(
  _prevState: LoginActionState,
  formData: FormData
): Promise<LoginActionState> {
  const username = formData.get("username");
  const password = formData.get("password");

  if (typeof username !== "string" || typeof password !== "string") {
    return { error: "Username and password are required." };
  }

  try {
    await login(username, password);
  } catch (error) {
    if (error instanceof WordPressLockedError) {
      return { error: error.message };
    }

    if (error instanceof WordPressAuthError) {
      return { error: "Invalid username or password." };
    }

    return { error: "Unable to log in right now. Please try again later." };
  }

  /*
   * The menu, not My Training. Signing in says nothing about what someone
   * came to do: an instructor arriving at a participant's programme list had
   * to leave it again, and the menu is the one screen that knows which paths
   * this reader actually has.
   */
  redirect("/");
}

async function logoutAction(): Promise<void> {
  await logout();
  redirect("/login");
}

type ForgotActionState = { sent?: boolean; error?: string };

/**
 * "Forgot your password?": asks for an emailed link. Says the same thing
 * whether or not the address has an account, because that is what WordPress
 * does and what keeps this from being a way to find out who does.
 */
async function forgotPasswordAction(
  _prevState: ForgotActionState,
  formData: FormData
): Promise<ForgotActionState> {
  const email = String(formData.get("email") ?? "").trim();

  if (!email) {
    return { error: "Enter the email address you signed up with." };
  }

  try {
    await requestPasswordReset(email);
  } catch {
    return { error: "We could not send that right now. Please try again later." };
  }

  return { sent: true };
}

type ResetActionState = { error?: string };

/** Sets the password from the emailed link, then sends the person to sign in. */
async function resetPasswordAction(
  _prevState: ResetActionState,
  formData: FormData
): Promise<ResetActionState> {
  const login = String(formData.get("login") ?? "");
  const key = String(formData.get("key") ?? "");
  const password = String(formData.get("password") ?? "");

  if (password !== String(formData.get("confirm") ?? "")) {
    return { error: "The two passwords are not the same." };
  }

  try {
    await resetPassword(login, key, password);
  } catch (error) {
    if (error instanceof WordPressApiError && error.code === "pcle_reset_link_invalid") {
      return { error: "This link has expired or was already used. Ask for a new one." };
    }

    if (error instanceof WordPressApiError && (error.code === "pcle_password_short" || error.code === "pcle_password_guessable")) {
      return { error: error.message };
    }

    return { error: "The password could not be set. Please try again." };
  }

  // Outside the try: redirect() works by throwing.
  redirect("/login?changed=password");
}

type SignupActionState = { sent?: boolean; error?: string };

/**
 * "Create an account": asks for a confirmation link. Says the same whether or
 * not the address already has an account; the plugin tells that person by email.
 */
async function signupAction(
  _prevState: SignupActionState,
  formData: FormData
): Promise<SignupActionState> {
  const email = String(formData.get("email") ?? "").trim();

  if (!email) {
    return { error: "Enter your email address." };
  }

  try {
    await requestSignup({
      email,
      name: String(formData.get("name") ?? "").trim(),
      plan: String(formData.get("plan") ?? ""),
      website: String(formData.get("website") ?? ""),
    });
  } catch (error) {
    if (error instanceof WordPressApiError) {
      if (error.code === "pcle_signup_closed") {
        return { error: "Sign-up is not open. Ask your programme administrator for an invitation." };
      }
      if (error.code === "pcle_signup_email_invalid") {
        return { error: "That does not look like an email address." };
      }
      if (error.code === "pcle_signup_throttled") {
        return { error: "Too many sign-up attempts from here. Try again in an hour." };
      }
    }

    return { error: "We could not send that right now. Please try again later." };
  }

  return { sent: true };
}

type VerifyActionState = { error?: string; exists?: boolean };

/**
 * The button on the emailed link's page: makes the account, then sends the
 * person to choose a password. A button and not the page load, because mail
 * scanners open links and would spend the key before the person did.
 */
async function verifyEmailAction(
  _prevState: VerifyActionState,
  formData: FormData
): Promise<VerifyActionState> {
  let result: { login: string; key: string };

  try {
    result = await verifySignup(String(formData.get("key") ?? ""));
  } catch (error) {
    if (error instanceof WordPressApiError) {
      if (error.code === "pcle_signup_exists") {
        return { exists: true, error: "This address already has an account." };
      }
      if (error.code === "pcle_signup_link_invalid") {
        return { error: "This link has expired or was already used. Start again to get a new one." };
      }
      if (error.code === "pcle_signup_closed") {
        return { error: "Sign-up is not open. Ask your programme administrator for an invitation." };
      }
    }

    return { error: "We could not confirm that right now. Please try again." };
  }

  redirect(`/reset-password?login=${encodeURIComponent(result.login)}&key=${encodeURIComponent(result.key)}`);
}

export { loginAction, logoutAction, forgotPasswordAction, resetPasswordAction, signupAction, verifyEmailAction };
