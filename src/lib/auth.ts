import { createHmac, timingSafeEqual } from "crypto";
import type { AppRole } from "@/lib/roles";
import { normalizeRole } from "@/lib/roles";

const COOKIE_NAME = "hrms_session";
const DEFAULT_DEV_SECRET = "hrms-dev-session-secret-only";

function getSecret(): string {
  const configured = process.env.AUTH_SECRET?.trim();
  if (configured) return configured;
  if (process.env.NODE_ENV === "production") {
    throw new Error("AUTH_SECRET must be configured before serving authenticated requests.");
  }
  return DEFAULT_DEV_SECRET;
}

export type SessionUser = {
  id: string;
  email: string;
  name: string | null;
  role: AppRole;
  /** Incremented on password change; must match cirt_users.auth_session_version. */
  sv?: number;
};

export function signPayload(payload: string): string {
  return createHmac("sha256", getSecret()).update(payload).digest("hex");
}

export function createSessionCookie(user: SessionUser): string {
  const payload = Buffer.from(JSON.stringify(user), "utf-8").toString("base64url");
  const signature = signPayload(payload);
  return `${payload}.${signature}`;
}

export function getSessionFromCookie(cookieValue: string | undefined): SessionUser | null {
  if (!cookieValue || !cookieValue.includes(".")) return null;
  const [payload, signature] = cookieValue.split(".");
  if (!payload || !signature) return null;
  try {
    const expectedSig = signPayload(payload);
    if (expectedSig.length !== signature.length || !timingSafeEqual(Buffer.from(expectedSig, "utf-8"), Buffer.from(signature, "utf-8"))) {
      return null;
    }
    const decoded = JSON.parse(Buffer.from(payload, "base64url").toString("utf-8")) as SessionUser;
    if (decoded?.id && decoded?.email && decoded?.role) {
      return { ...decoded, role: normalizeRole(decoded.role) };
    }
  } catch {
    return null;
  }
  return null;
}

export function getCookieOptions() {
  const isProd = process.env.NODE_ENV === "production";
  const configured = Number(process.env.SESSION_MAX_AGE_SECONDS);
  const maxAge = Number.isFinite(configured) && configured > 0 ? configured : 60 * 60 * 8;
  return {
    httpOnly: true,
    // COOKIE_SECURE=false lets a plain-HTTP site (e.g. http://192.168.10.5:8081) keep its cookies; unset follows NODE_ENV.
    secure: process.env.COOKIE_SECURE ? process.env.COOKIE_SECURE.trim().toLowerCase() === "true" : isProd,
    sameSite: "lax" as const,
    path: "/",
    maxAge,
    expires: new Date(Date.now() + maxAge * 1000),
  };
}

const TOKEN_COOKIE_NAME = "hrms_api_token";

export { COOKIE_NAME, TOKEN_COOKIE_NAME };
