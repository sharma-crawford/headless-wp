import Link from "next/link";
import { redirect } from "next/navigation";

import { renderAccessError } from "@/components/access-error";
import PageHeading from "@/components/page-heading";
import PageShell from "@/components/page-shell";
import { isAuthenticated } from "@/lib/auth";
import { decodeEntities } from "@/lib/html";
import type { CertificateResult } from "@/lib/types";
import { getCertificate, getProgram } from "@/lib/wordpress";

export const dynamic = "force-dynamic";

/**
 * Certificate (P32): your certificate for a programme, when there is one.
 *
 * Says plainly why not when there is not: the programme is unfinished, or
 * certificates are not issued yet. A participant is never shown a draft.
 */
export default async function CertificatePage({
  params,
  searchParams,
}: {
  params: Promise<{ id: string }>;
  searchParams: Promise<Record<string, string | string[] | undefined>>;
}) {
  if (!(await isAuthenticated())) {
    redirect("/login");
  }

  const { id } = await params;
  const query = await searchParams;
  const userId = typeof query.user === "string" ? Number(query.user) : undefined;
  const programId = Number(id);
  let result: CertificateResult;
  let title = "";

  try {
    result = await getCertificate(programId, userId);
    title = decodeEntities((await getProgram(programId)).title);
  } catch (error) {
    return renderAccessError(error);
  }

  const documentHref = `/certificates/${programId}/document${userId ? `?user=${userId}` : ""}`;

  return (
    <PageShell code="P32">
      <PageHeading eyebrow="Certificate" title={title} />

      <section className="mt-8 max-w-xl rounded-xl border border-zinc-200 bg-white p-6">
        {result.status === "available" && (
          <>
            <p className="text-zinc-800">Your certificate of completion is ready. Open it, then print it to PDF to keep a copy.</p>
            <p className="mt-4">
              <a href={documentHref} target="_blank" rel="noopener" className="inline-flex h-11 items-center rounded-lg bg-brand-600 px-5 font-semibold text-white hover:bg-brand-700">
                Open certificate
              </a>
            </p>
          </>
        )}

        {result.status === "draft" && (
          <>
            <p role="status" className="rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800">
              <strong>Draft, for review only.</strong> Participants cannot get this yet. It is not a valid certificate.
            </p>
            {result.blockers && result.blockers.length > 0 && (
              <ul className="mt-4 list-disc space-y-1 pl-5 text-sm text-zinc-700">
                {result.blockers.map((blocker) => (
                  <li key={blocker}>{blocker}</li>
                ))}
              </ul>
            )}
            <p className="mt-4">
              <a href={documentHref} target="_blank" rel="noopener" className="font-medium text-brand-700 underline">
                Open the draft
              </a>
            </p>
          </>
        )}

        {result.status === "not_finished" && (
          <p className="text-zinc-800">
            You get a certificate when you have completed every module.{" "}
            <Link href={`/programs/${programId}`} className="font-medium text-brand-700 hover:underline">
              Back to the course
            </Link>
          </p>
        )}

        {result.status === "not_issuable" && (
          <p className="text-zinc-800">
            You have completed this programme. Certificates are not being issued yet; we will let you know when they are.{" "}
            <Link href={`/programs/${programId}`} className="font-medium text-brand-700 hover:underline">
              Back to the course
            </Link>
          </p>
        )}
      </section>
    </PageShell>
  );
}
