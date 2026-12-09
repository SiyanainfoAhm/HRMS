/**
 * Run: node node_modules/tsx/dist/cli.mjs src/lib/authCookieOptions.test.ts
 * The session cookies' Secure flag follows COOKIE_SECURE when set, otherwise NODE_ENV=production.
 * (A Secure cookie set over plain http://192.168.10.5:8081 is dropped by the browser: login loops.)
 */
import { getCookieOptions } from "./auth";

function assertEq(a: unknown, b: unknown, msg: string) {
  if (a !== b) throw new Error(`${msg}: expected ${String(b)}, got ${String(a)}`);
}
const env = process.env as Record<string, string | undefined>;
const saved = { NODE_ENV: env.NODE_ENV, COOKIE_SECURE: env.COOKIE_SECURE };

function secure(nodeEnv: string, cookieSecure?: string): boolean {
  env.NODE_ENV = nodeEnv;
  if (cookieSecure === undefined) delete env.COOKIE_SECURE; else env.COOKIE_SECURE = cookieSecure;
  return getCookieOptions().secure;
}

try {
  assertEq(secure("production"), true, "production, COOKIE_SECURE unset -> Secure (unchanged default)");
  assertEq(secure("development"), false, "development, unset -> not Secure");
  assertEq(secure("production", "false"), false, "production + COOKIE_SECURE=false -> not Secure (plain-HTTP site)");
  assertEq(secure("production", " FALSE "), false, "COOKIE_SECURE is trimmed and case-insensitive");
  assertEq(secure("production", "true"), true, "production + COOKIE_SECURE=true -> Secure");
  assertEq(secure("development", "true"), true, "development + COOKIE_SECURE=true -> Secure");
  assertEq(secure("production", ""), true, "empty COOKIE_SECURE counts as unset");
  const o = getCookieOptions();
  assertEq(o.httpOnly, true, "still httpOnly");
  assertEq(o.sameSite, "lax", "still SameSite=lax");
  assertEq(o.path, "/", "still path=/");
  console.log("authCookieOptions.test.ts passed");
} finally {
  for (const [k, v] of Object.entries(saved)) { if (v === undefined) delete env[k]; else env[k] = v; }
}
