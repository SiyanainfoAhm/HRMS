/**
 * Run: npx --yes tsx src/lib/retirementAndLogin.test.ts
 *
 * - A December draft saved before the employee was deactivated (leaving 15 Dec) has its pay days cut to the
 *   leaving date; once saved, pay days typed afterwards are kept.
 * - Login ID: email, admin@cirt, or employee code.
 * - Deactivate dialog: earned leave 0..300, decimals allowed; values typed over the calculation.
 */
import { capDraftPayDaysAtLeavingDate, type RunPayrollRowLike } from "./resolveRunPayrollRow";
import { isEmployeeCodeLogin, validateLoginEmail } from "./loginValidators";
import { benefitEditError, benefitOverrides, earnedLeaveError } from "./retirementBenefit";

function assertEq(a: unknown, b: unknown, msg: string) {
  if (JSON.stringify(a) !== JSON.stringify(b)) throw new Error(`${msg}: expected ${JSON.stringify(b)}, got ${JSON.stringify(a)}`);
}

const fresh = (raw: number, leaving: string | null): RunPayrollRowLike =>
  ({ employeeUserId: "u", rawPayDays: raw, payDays: raw, dateOfLeaving: leaving }) as RunPayrollRowLike;
const draft = (raw: number, pay: number, unpaid: number): RunPayrollRowLike =>
  ({ employeeUserId: "u", rawPayDays: raw, payDays: pay, unpaidLeaveDays: unpaid }) as RunPayrollRowLike;

// Saved with 31 days, now leaving on the 15th.
{
  const row = draft(31, 31, 0);
  capDraftPayDaysAtLeavingDate(row, fresh(15, "2026-12-15"));
  assertEq([row.rawPayDays, row.payDays, row.unpaidLeaveDays], [15, 15, 16], "cut to the leaving date");
}
// Saved with 2 days of leave (29 of 31): the leave stays deducted.
{
  const row = draft(31, 29, 2);
  capDraftPayDaysAtLeavingDate(row, fresh(15, "2026-12-15"));
  assertEq([row.rawPayDays, row.payDays, row.unpaidLeaveDays], [15, 13, 18], "leave days stay deducted");
}
// Already saved after the deactivation, with pay days typed by the user: kept.
{
  const row = draft(15, 12, 19);
  capDraftPayDaysAtLeavingDate(row, fresh(15, "2026-12-15"));
  assertEq([row.rawPayDays, row.payDays], [15, 12], "typed pay days kept once the draft matches");
}
// No leaving date: nothing changes (run day changes are not this rule's business).
{
  const row = draft(31, 31, 0);
  capDraftPayDaysAtLeavingDate(row, fresh(20, null));
  assertEq([row.rawPayDays, row.payDays], [31, 31], "no leaving date -> untouched");
}

// Login ID
assertEq(validateLoginEmail("065"), null, "employee code");
assertEq(validateLoginEmail(" EMP-JTWVW6VP "), null, "code with letters and dash");
assertEq(validateLoginEmail("name@cirtpune.org"), null, "email");
assertEq(validateLoginEmail("admin@cirt"), null, "admin alias");
assertEq(validateLoginEmail("bad@"), "Enter a valid email (e.g. name@company.com)", "broken email");
assertEq(validateLoginEmail("-065"), "Enter a valid email or employee code", "code must start with a letter or digit");
assertEq(validateLoginEmail("  "), "Enter your email or employee code", "empty");
assertEq([isEmployeeCodeLogin("065"), isEmployeeCodeLogin("a@b.c")], [true, false], "code vs email");

// Earned leave input
assertEq(earnedLeaveError(""), "", "blank = 0 days");
assertEq(earnedLeaveError("250.5"), "", "half days allowed");
assertEq(earnedLeaveError("300"), "", "300 allowed");
assertEq(earnedLeaveError("301"), "At most 300 days of earned leave can be encashed.", "more than 300");
assertEq(earnedLeaveError("-1"), "Enter the earned leave days at credit (0 or more).", "negative");
assertEq(earnedLeaveError("abc"), "Enter the earned leave days at credit (0 or more).", "not a number");

// Values typed over the calculation in the deactivate dialog
assertEq(benefitOverrides({}), {}, "nothing typed");
assertEq(benefitOverrides({ gratuity_years: "34", last_basic: "", leave_encashment_amount: "12345.67" }), { gratuity_years: 34, leave_encashment_amount: 12345.67 }, "blank = calculated");
assertEq(benefitOverrides({ service_months: "12" }), null, "invalid blocks the confirm");
assertEq(benefitEditError("service_months", "12"), "Service months: at most 11.", "months 0..11");
assertEq(benefitEditError("service_days", "31"), "Service days: at most 30.", "days 0..30");
assertEq(benefitEditError("gratuity_years", "34.5"), "Years for gratuity: whole numbers only.", "whole years");
assertEq(benefitEditError("gratuity_amount", "-5"), "Gratuity: enter 0 or more.", "no negatives");
assertEq(benefitEditError("gratuity_amount", "2600000"), "", "above the ceiling is allowed (flagged by the server)");

console.log("retirementAndLogin.test.ts passed");
