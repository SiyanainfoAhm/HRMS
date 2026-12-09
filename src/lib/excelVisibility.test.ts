/**
 * Run with: npx --yes tsx src/lib/excelVisibility.test.ts
 *
 * Settings > Payroll Fields > "Show in Excel exports" (Preview Excel / Extract) and a working "Include in total deductions":
 *  - everything ticked (the default) leaves both sheets exactly as they were;
 *  - an unticked field leaves the sheet; what it counted in Gross / Total Deductions moves into "Other Earnings" / "Other Deductions"
 *    (only when non-zero), so every row still adds up and Gross / Total Deductions / Net do not change;
 *  - a zero field simply disappears;
 *  - a Deductions field follows its "Include in total deductions" tick, a numeric Statutory field is always deducted;
 *  - saved payroll amounts are never touched.
 */
import * as XLSX from "xlsx-js-style";
import { aggregatePayrollSummary, buildEmployeeDetailSheet, type PayrollRunExportRow } from "./payrollRunWorkbook";
import { PAYROLL_EXCEL_GROUPS, OTHER_DEDUCTIONS_HEADER, OTHER_EARNINGS_HEADER, countedFieldKeys, hiddenExcelFieldKeys } from "./payrollExcelExport";
import { RUN_PAYROLL_DEDUCTION_LINES, RUN_PAYROLL_EARNING_LINES } from "./runPayrollFields";
import { sumCustomBagForTotal, type PayrollFieldDefinition } from "./payrollFieldTypes";

function assertEq(a: unknown, b: unknown, msg: string) {
  if (JSON.stringify(a) !== JSON.stringify(b)) throw new Error(`${msg}: expected ${JSON.stringify(b)}, got ${JSON.stringify(a)}`);
}

const earnKeys = RUN_PAYROLL_EARNING_LINES.filter((l) => !l.memo).map((l) => l.key);
const dedKeys = RUN_PAYROLL_DEDUCTION_LINES.map((l) => l.key);
/** Every line carries a distinct amount (a missing or doubled column shows up); `zero` lines are 0. */
function employee(i: number, zero: readonly string[] = []): PayrollRunExportRow {
  const gm: Record<string, unknown> = { payLevel: 10 };
  let gross = 0;
  earnKeys.forEach((k, j) => {
    if (k === "grossArrear") return;
    const v = zero.includes(k) ? 0 : (i + 1) * 100 + j;
    gm[k] = v;
    gross += v;
  });
  gm.grossArrear = (gm.daArrearsPaid as number) + (gm.transportArrearsPaid as number);
  const deductions: Record<string, number> = {};
  let ded = 0;
  dedKeys.forEach((k, j) => { deductions[k] = k === "daCpf" ? 0 : zero.includes(k) ? 0 : (i + 1) * 10 + j; ded += deductions[k]; });
  gm.deductions = deductions;
  gm.cpfArrear = 5 * (i + 1);
  ded += gm.cpfArrear as number;
  gm.totalEarnings = gross;
  gm.totalDeductions = ded;
  gm.netSalary = gross - ded;
  return {
    employeeUserId: `emp-${i}`, employeeName: `Employee ${i}`, payrollMode: "government", payDays: 30,
    grossPay: gross, deductions: ded, netPay: gross - ded, governmentMonthly: gm,
  } as unknown as PayrollRunExportRow;
}
const rows = [0, 1, 2].map((i) => employee(i));
const opts = { month: 10, year: 2026, status: "Draft" as const };
const field = (fieldKey: string, fieldGroup: string, o: Record<string, unknown> = {}) => ({
  fieldKey, fieldGroup, fieldType: "number", isActive: true, showInRunPayroll: true, showInExcelExports: true,
  includeInTotalEarnings: fieldGroup === "earnings", includeInTotalDeductions: fieldGroup !== "earnings", ...o,
});
const grid = (sheet: XLSX.WorkSheet) => XLSX.utils.sheet_to_json<unknown[]>(sheet, { header: 1 }) as unknown[][];
function read(sheet: XLSX.WorkSheet) {
  const g = grid(sheet);
  const hi = g.findIndex((r) => r.includes("GrossTotal"));
  const head = g[hi] as string[];
  const cell = (h: string, r: number) => Number(g[hi + 1 + r][head.indexOf(h)]);
  const dataRows = rows.length;
  const totalsRow = g[hi + 1 + dataRows];
  return { g, hi, head, cell, totalsRow };
}

// 1. Default: all ticked == no field list at all (the sheet is byte-for-byte the same grid).
const baseline = read(buildEmployeeDetailSheet(rows, opts));
const allTicked = read(buildEmployeeDetailSheet(rows, { ...opts, payrollFields: [field("uniform_allowance", "earnings"), field("welfare", "deductions")] }));
assertEq(allTicked.g, baseline.g, "everything ticked: Employee Detail is identical to the sheet without settings");
assertEq(baseline.head.includes(OTHER_EARNINGS_HEADER) || baseline.head.includes(OTHER_DEDUCTIONS_HEADER), false, "no Other columns by default");

// 2. A non-zero earning unticked: column gone, amount in Other Earnings, row totals unchanged and still adding up.
const noUniform = read(buildEmployeeDetailSheet(rows, { ...opts, payrollFields: [field("uniform_allowance", "earnings", { showInExcelExports: false })] }));
assertEq(noUniform.head.includes("Uniform"), false, "Uniform column is gone");
assertEq(noUniform.head.indexOf(OTHER_EARNINGS_HEADER), noUniform.head.indexOf("GrossTotal") - 1, "Other Earnings sits right before GrossTotal");
for (let r = 0; r < rows.length; r++) {
  assertEq(noUniform.cell("GrossTotal", r), baseline.cell("GrossTotal", r), `row ${r}: Gross unchanged`);
  assertEq(noUniform.cell("TotalDeductions", r), baseline.cell("TotalDeductions", r), `row ${r}: Total Deductions unchanged`);
  assertEq(noUniform.cell("NetSalary", r), baseline.cell("NetSalary", r), `row ${r}: Net unchanged`);
  assertEq(noUniform.cell(OTHER_EARNINGS_HEADER, r), baseline.cell("Uniform", r), `row ${r}: Other Earnings = the Uniform amount`);
  const sum = (group: string, head: string[], cell: (h: string, r: number) => number) =>
    head.reduce((s, h) => s + (PAYROLL_EXCEL_GROUPS[h] === group && !["Incentive", "PRBonus", "Reimbursement"].includes(h) ? cell(h, r) || 0 : 0), 0);
  assertEq(sum("earning", noUniform.head, noUniform.cell) - noUniform.cell("Gross Arrears", r), noUniform.cell("GrossTotal", r), `row ${r}: exported earnings still add up to Gross`);
}
assertEq(noUniform.head.filter((h) => h !== OTHER_EARNINGS_HEADER), baseline.head.filter((h) => h !== "Uniform"), "only the Uniform column left, nothing else moved");

// 3. A zero earning unticked: just disappears (no Other column).
const zeroRows = [0, 1, 2].map((i) => employee(i, ["uniformAllowancePaid"]));
const zeroBase = read(buildEmployeeDetailSheet(zeroRows, opts));
const zeroHidden = read(buildEmployeeDetailSheet(zeroRows, { ...opts, payrollFields: [field("uniform_allowance", "earnings", { showInExcelExports: false })] }));
assertEq(zeroHidden.head, zeroBase.head.filter((h) => h !== "Uniform"), "a zero field's column simply disappears, no Other Earnings column");
assertEq(zeroHidden.g.slice(zeroHidden.hi + 1).map((r) => Number(r[zeroHidden.head.indexOf("GrossTotal")])), zeroBase.g.slice(zeroBase.hi + 1).map((r) => Number(r[zeroBase.head.indexOf("GrossTotal")])), "Gross column identical");

// 4. A deduction unticked (Welfare) -> Other Deductions; CPF Arr / DA CPF hide together and fold once.
const noWelfare = read(buildEmployeeDetailSheet(rows, { ...opts, payrollFields: [field("welfare", "deductions", { showInExcelExports: false })] }));
assertEq(noWelfare.head.includes("Welfare"), false, "Welfare column is gone");
for (let r = 0; r < rows.length; r++) {
  assertEq(noWelfare.cell(OTHER_DEDUCTIONS_HEADER, r), baseline.cell("Welfare", r), `row ${r}: Other Deductions = the Welfare amount`);
  assertEq(noWelfare.cell("TotalDeductions", r), baseline.cell("TotalDeductions", r), `row ${r}: Total Deductions unchanged`);
}
const noCpfArr = read(buildEmployeeDetailSheet(rows, { ...opts, payrollFields: [field("cpf_arrears", "deductions", { showInExcelExports: false })] }));
assertEq(noCpfArr.head.includes("CPF Arr") || noCpfArr.head.includes("DA CPF"), false, "CPF Arr and DA CPF leave together");
for (let r = 0; r < rows.length; r++) {
  const memo = noCpfArr.head.reduce((s, h) => s + (PAYROLL_EXCEL_GROUPS[h] === "deduction" ? noCpfArr.cell(h, r) || 0 : 0), 0);
  assertEq(memo, noCpfArr.cell("TotalDeductions", r), `row ${r}: deductions (incl. Other Deductions) still add up to Total Deductions`);
  assertEq(noCpfArr.cell(OTHER_DEDUCTIONS_HEADER, r), 5 * (r + 1), `row ${r}: the CPF Arr amount is folded once`);
}

// 5. Monthly Summary (Extract).
const baseSummary = aggregatePayrollSummary(rows);
assertEq(aggregatePayrollSummary(rows, { hiddenKeys: new Set() }), baseSummary, "summary: nothing hidden == unchanged");
const hid = aggregatePayrollSummary(rows, { hiddenKeys: new Set(["uniform_allowance", "welfare", "da_arrears"]) });
assertEq(Object.keys(hid.earnings).includes("Uniform"), false, "summary: Uniform row gone");
assertEq(Object.keys(hid.deductions).includes("Welfare"), false, "summary: Welfare row gone");
assertEq(hid.arrears, {}, "summary: DA Arrears row gone");
const sumOf = (m: Record<string, number>) => Object.values(m).reduce((x, y) => x + y, 0);
assertEq(sumOf(hid.earnings) + sumOf(hid.arrears), hid.totalEarnings, "summary: earnings rows (incl. Other Earnings) add up to Gross");
assertEq(sumOf(hid.deductions), hid.totalDeductions, "summary: deduction rows (incl. Other Deductions) add up to Total Deductions");
assertEq([hid.totalEarnings, hid.totalDeductions, hid.netPayable], [baseSummary.totalEarnings, baseSummary.totalDeductions, baseSummary.netPayable], "summary: totals unchanged");
const zeroSummary = aggregatePayrollSummary(zeroRows, { hiddenKeys: new Set(["uniform_allowance"]) });
assertEq(Object.keys(zeroSummary.earnings), Object.keys(aggregatePayrollSummary(zeroRows).earnings).filter((l) => l !== "Uniform"), "summary: a zero field just disappears (no Other Earnings row)");
// a custom earning: hidden and counted -> Other Earnings; hidden and not counted -> dropped
const customRow = (counted: boolean) => ({ ...employee(0), governmentMonthly: { ...(employee(0).governmentMonthly as object), customEarnings: { bonus_x: 700 } } }) as PayrollRunExportRow;
const withCustom = aggregatePayrollSummary([customRow(true)], { hiddenKeys: new Set(["bonus_x"]), countedCustomKeys: new Set(["bonus_x"]) });
assertEq(withCustom.earnings[OTHER_EARNINGS_HEADER], 700, "summary: a counted custom earning moves into Other Earnings");
const notCounted = aggregatePayrollSummary([customRow(false)], { hiddenKeys: new Set(["bonus_x"]), countedCustomKeys: new Set() });
assertEq(OTHER_EARNINGS_HEADER in notCounted.earnings, false, "summary: a custom earning outside the totals is dropped, not folded");

// 6. Helpers.
assertEq([...hiddenExcelFieldKeys([{ fieldKey: "a", showInExcelExports: false }, { field_key: "b", show_in_excel_exports: false }, { fieldKey: "c" }, { fieldKey: "d", showInExcelExports: true }])].sort(), ["a", "b"], "hiddenExcelFieldKeys: only explicit false; absent counts as ticked");
assertEq([...countedFieldKeys([field("x", "earnings"), field("y", "earnings", { includeInTotalEarnings: false }), field("z", "deductions"), field("w", "deductions", { includeInTotalDeductions: false })])].sort(), ["x", "z"], "countedFieldKeys follows the include tick");

// 7. "Include in total deductions": a Deductions field follows its tick, a numeric Statutory field is always deducted.
const def = (fieldKey: string, fieldGroup: string, includeInTotalDeductions: boolean) => ({ id: fieldKey, fieldLabel: fieldKey, fieldKey, fieldGroup, fieldType: "number", calculationType: "manual_entry", isRequired: false, showInPayrollMaster: true, showInRunPayroll: true, showInSalarySlip: true, includeInTotalEarnings: false, includeInTotalDeductions, isSystem: false, isActive: true, displayOrder: 1 }) as PayrollFieldDefinition;
const defs = [def("hor", "deductions", true), def("club", "deductions", false), def("gpf", "statutory", false)];
assertEq(sumCustomBagForTotal({ hor: 100, club: 50, gpf: 30 }, defs, "deductions"), 130, "ticked Deductions field counts, unticked does not, numeric Statutory always counts");
assertEq(sumCustomBagForTotal({ hor: 100, club: 50 }, [def("hor", "deductions", true), def("club", "deductions", true)], "deductions"), 150, "both ticked: both count");

console.log("excelVisibility.test.ts passed");
