/**
 * Error messages of the post-payroll Excel downloads.
 * Run: npx tsx src/lib/postPayrollDownload.test.ts
 */
import { downloadPostPayrollReport } from "./postPayrollDownload";

function assertEq(a: unknown, b: unknown, msg: string) {
  if (a !== b) throw new Error(`${msg}: expected ${JSON.stringify(b)}, got ${JSON.stringify(a)}`);
}

const respond = (status: number, body: string, contentType: string) =>
  (async () => new Response(body, { status, headers: { "Content-Type": contentType } })) as unknown as typeof fetch;

async function errorOf(p: Promise<unknown>): Promise<string> {
  try {
    await p;
  } catch (e) {
    return (e as Error).message;
  }
  throw new Error("expected the download to fail");
}

async function main() {
  // The server's own message is shown (JSON error from the API).
  const serverMsg = "No employee was deactivated in November 2026, so there is no gratuity / leave encashment to download.";
  assertEq(
    await errorOf(downloadPostPayrollReport("retirement-benefits", "2026-11", null, respond(404, JSON.stringify({ message: serverMsg }), "application/json"))),
    serverMsg,
    "server message",
  );

  // Even if the error comes back as an HTML page, a month without leavers never says "Could not create the file".
  assertEq(
    await errorOf(downloadPostPayrollReport("retirement-benefits", "2026-11", null, respond(404, "<html>Not Found</html>", "text/html"))),
    "No employee was deactivated in November 2026, so there is no gratuity / leave encashment to download.",
    "fallback for a 404 without a readable message",
  );

  // Other reports keep the generic fallback.
  assertEq(
    await errorOf(downloadPostPayrollReport("cpf", "2026-11", null, respond(500, "<html>Error</html>", "text/html"))),
    "Could not create the file.",
    "generic fallback",
  );

  console.log("postPayrollDownload.test.ts passed");
}

main().catch((e) => {
  console.error(e);
  process.exit(1);
});
