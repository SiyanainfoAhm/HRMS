import { validateEmailField } from "@/lib/employeeValidators";

/** An employee code as login ID: no "@", starts with a letter or digit; letters, digits, - _ . / and spaces. */
const EMPLOYEE_CODE_LOGIN = /^[\p{L}\p{N}][\p{L}\p{N}\-_./ ]{0,63}$/u;

export function isEmployeeCodeLogin(value: string): boolean {
  const v = value.trim();
  return !v.includes("@") && EMPLOYEE_CODE_LOGIN.test(v);
}

/** Live login ID validation (while typing): an email, the admin@cirt alias, or an employee code. */
export function validateLoginEmail(value: string): string | null {
  const v = value.trim();
  if (!v) return "Enter your email or employee code";
  if (v.toLowerCase() === "admin@cirt") return null;
  if (!v.includes("@")) return isEmployeeCodeLogin(v) ? null : "Enter a valid email or employee code";
  return validateEmailField(value);
}

/** Login accepts any stored password; complexity is enforced when admins set passwords. */
export function validateLoginPassword(value: string): string | null {
  if (!value) return "Password is required";
  if (value.length > 255) return "Password is too long";
  return null;
}
