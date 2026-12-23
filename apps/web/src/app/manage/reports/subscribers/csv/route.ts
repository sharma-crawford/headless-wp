import { getSubscriberReportCsv, WordPressApiError, WordPressAuthError } from "@/lib/wordpress";

/** Quotes one CSV field. Values arrive already neutralised against spreadsheet formulas by the plugin. */
function field(value: string): string {
  return /[",\n\r]/.test(value) ? `"${value.replace(/"/g, '""')}"` : value;
}

/** The subscriber report as a file. Who may export is WordPress's decision; this reports its answer. */
export async function GET() {
  try {
    const { filename, rows } = await getSubscriberReportCsv();
    const body = rows.map((row) => row.map(field).join(",")).join("\r\n");

    return new Response(body, {
      headers: {
        "Content-Type": "text/csv; charset=utf-8",
        "Content-Disposition": `attachment; filename="${filename}"`,
        "Cache-Control": "no-store",
      },
    });
  } catch (error) {
    if (error instanceof WordPressAuthError) {
      return new Response("You must be signed in to export this report.", { status: 401 });
    }

    const status = error instanceof WordPressApiError ? error.status : 500;

    return new Response("This report could not be exported.", {
      status: [401, 403, 404].includes(status) ? status : 500,
    });
  }
}
