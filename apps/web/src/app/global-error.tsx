"use client";

/**
 * The last resort, for a failure in the page frame itself (it replaces the
 * whole page, so it brings its own html and body and cannot use the app's
 * components). Plain, readable, with a way to try again.
 */
export default function GlobalError({ unstable_retry }: { error: Error & { digest?: string }; unstable_retry: () => void }) {
  return (
    <html lang="en">
      <body style={{ margin: 0, fontFamily: "system-ui, sans-serif", background: "#f7fafc", color: "#0f172a" }}>
        <main style={{ maxWidth: "32rem", margin: "6rem auto", padding: "2rem", background: "#fff", border: "1px solid #e4e4e7", borderRadius: "1rem", textAlign: "center" }}>
          <h1 style={{ fontSize: "1.5rem", margin: 0 }}>This page did not load</h1>
          <p style={{ color: "#52525b", marginTop: "0.75rem" }}>
            Something went wrong on our side, and nothing you did caused it. Trying again usually works.
          </p>
          <button
            type="button"
            onClick={() => unstable_retry()}
            style={{ marginTop: "1.5rem", padding: "0.6rem 1.25rem", fontSize: "1rem", borderRadius: "0.5rem", border: 0, background: "#1e4e79", color: "#fff", cursor: "pointer" }}
          >
            Try again
          </button>
        </main>
      </body>
    </html>
  );
}
