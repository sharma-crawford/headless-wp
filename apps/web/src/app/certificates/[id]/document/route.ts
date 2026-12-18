import { getCertificate, WordPressApiError, WordPressAuthError } from "@/lib/wordpress";

/**
 * The certificate as a document, to open and print to PDF.
 *
 * Whether there is one to give is the plugin's decision, not this route's: a
 * participant is handed it only when the programme is finished and the
 * organisation's accreditation is complete, and staff may review drafts. This
 * only passes the answer along, and refuses honestly otherwise.
 */
export async function GET(request: Request, { params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  const user = new URL(request.url).searchParams.get("user");

  try {
    const result = await getCertificate(Number(id), user ? Number(user) : undefined);

    if (!result.html) {
      return new Response("There is no certificate to show yet.", { status: 404 });
    }

    return new Response(result.html, {
      headers: {
        "Content-Type": "text/html; charset=utf-8",
        "Cache-Control": "no-store",
        // A generated document: it needs no scripts, and nothing may frame it.
        "Content-Security-Policy": "default-src 'none'; style-src 'unsafe-inline'; img-src data: https:; frame-ancestors 'none'",
      },
    });
  } catch (error) {
    if (error instanceof WordPressAuthError) {
      return new Response("You must be signed in to view a certificate.", { status: 401 });
    }

    const status = error instanceof WordPressApiError ? error.status : 500;

    return new Response("This certificate could not be shown.", { status: [401, 403, 404].includes(status) ? status : 500 });
  }
}
