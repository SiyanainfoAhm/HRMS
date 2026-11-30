/**
 * Run: npx --yes tsx src/lib/arrearChain.test.ts
 *
 * The arrears chain: DA and TR Arrears are the inputs; Gross Arrears = DA + TR, CPF Arr = ROUND(12% x Gross) for a
 * CPF member (else 0) and Net Arrears = Gross - CPF Arr are derived and read-only. Gross (earnings) holds DA and TR arrears once, Total Deductions holds
 * CPF Arr once, Net Pay = Gross - Total Deductions, so Net Arrears is a memo. PHP mirror:
 * backend/tests/Unit/ArrearChainTest.php (same fixture).
 */
import { readFileSync } from "node:fs";
import { applyGovernmentSheetMonetaryEdit, type GovernmentSheetRow } from "./runPayrollSheetEdit";
import { runGovernmentPayrollCompute, type GovRecalcPayload } from "./govRunPayrollCompute";
import { applyAutoArrearsToGovernmentMonthly, arrearChain, cpfOnArrears, isCpfMember, totalArrearsPaid } from "./payrollArrearCalc";
import { mirroredArrearValue, resolveUnpaidArrears } from "./payrollRunArrearMirror";
import { deserializePayrollDraftEmployee, sumResolvedPayrollTotals } from "./deserializePayrollDraftEmployee";
import { governmentPayslipDeductionPairs, governmentPayslipEarningPairs } from "./governmentPayslipLayout";
import { buildPayrollExcelRow } from "./payrollExcelExport";
import { sumMoney } from "./money";

function assertEq(a: unknown, b: unknown, msg: string) {
  if (a !== b) throw new Error(`${msg}: expected ${JSON.stringify(b)}, got ${JSON.stringify(a)}`);
}

// 1. The shared fixture, zero tolerance.
const fixture = JSON.parse(readFileSync(new URL("../../backend/tests/fixtures/arrear_chain_cases.json", import.meta.url), "utf8")) as {
  cases: Array<{ da: number; tr: number; cpf: number; grossArrear: number; netArrear: number }>;
};
for (const c of fixture.cases) {
  const r = arrearChain(c.da, c.tr, c.cpf);
  assertEq(r.grossArrear, c.grossArrear, `gross for ${c.da}+${c.tr}`);
  assertEq(r.netArrear, c.netArrear, `net for ${c.da}+${c.tr}-${c.cpf}`);
}
assertEq(totalArrearsPaid(1000, 200, 99999), 1200, "total arrears = DA + TR whatever gross says");

// 1b. CPF on arrears, shared fixture (PHP: PayrollTotals::cpfOnArrears), zero tolerance.
const cpfFixture = JSON.parse(readFileSync(new URL("../../backend/tests/fixtures/cpf_arrear_cases.json", import.meta.url), "utf8")) as {
  cases: Array<{ name: string; da: number; tr: number; member: boolean; cpfArrear: number; netArrear: number }>;
};
for (const c of cpfFixture.cases) {
  const cpf = cpfOnArrears(c.da, c.tr, c.member);
  assertEq(cpf, c.cpfArrear, `CPF Arr for ${c.name}`);
  assertEq(arrearChain(c.da, c.tr, cpf).netArrear, c.netArrear, `Net Arrears for ${c.name}`);
}
assertEq(isCpfMember({ deductions: { cpf: 21044 } }), true, "regular CPF > 0: member");
assertEq(isCpfMember({ deductions: { cpf: 0 } }), false, "no regular CPF: not a member");
assertEq(isCpfMember({ cpf: 5 }), true, "a deductions bag is accepted too");

// 2. A row, computed like the Run Payroll screen does.
const ded = {
  incomeTax: 0, pt: 200, lic: 0, cpf: 0, daCpf: 0, vpf: 0, pfLoan: 0, postOffice: 0, creditSociety: 0,
  electricity: 0, water: 0, mess: 0, loanRecovery: 0, welfare: 0, hpl: 0, eol: 0,
  vehCharge: 0, other: 0, quarterRent: 0,
};
const gr: GovRecalcPayload = {
  grossBasic: 34590, daPercent: 53, hraPercent: 30, medicalFixed: 3000, payLevel: 10, deductionDefaults: ded,
  cpfConfig: { cpfPercentage: 12, cpfBasisFieldKeys: ["gross_basic"], cpfCalculationMode: "percentage", cpfFixedAmount: 0 },
};
const comp = runGovernmentPayrollCompute(gr, { daysInMonth: 30, payDays: 30, runYear: 2026, runMonth: 9, payrollConfig: null, governmentMonthly: null })
  .comp as unknown as Record<string, number>;
const fresh = (): GovernmentSheetRow => ({
  employeeUserId: "emp-a", payDays: 30, grossPay: comp.totalEarnings, deductions: comp.totalDeductions, netPay: comp.netSalary,
  takeHome: comp.netSalary, governmentMonthly: { ...comp } as never, govRecalc: gr,
  daArrear: 0, transportArrear: 0, grossArrear: 0, cpfArrear: 0, netArrear: 0,
});
const base = fresh();
const gmOf = (r: GovernmentSheetRow) => r.governmentMonthly as unknown as Record<string, number>;
assertEq(isCpfMember(base.governmentMonthly), true, "the test employee pays regular CPF");
const cpfOf = (da: number, tr: number) => Math.round((da + tr) * 0.12);

type Snapshot = { gross: number; net: number; ded: number; earn: number };
const state = (r: GovernmentSheetRow): Snapshot & ReturnType<typeof resolveUnpaidArrears> => {
  const g = gmOf(r);
  return { ...resolveUnpaidArrears(r as never), earn: g.totalEarnings, ded: g.totalDeductions, gross: r.grossPay, net: r.netPay };
};
function checkRow(r: GovernmentSheetRow, da: number, tr: number, cpf: number, label: string, deductionsBase = base.deductions) {
  const s = state(r);
  assertEq(s.daArrear, da, `${label}: DA arrear`);
  assertEq(s.trArrear, tr, `${label}: TR arrear`);
  assertEq(s.cpfArrear, cpf, `${label}: CPF arrear`);
  assertEq(s.grossArrear, da + tr, `${label}: Gross Arrears = DA + TR`);
  assertEq(s.netArrear, da + tr - cpf, `${label}: Net Arrears = Gross - CPF Arr`);
  assertEq(r.grossArrear, da + tr, `${label}: stored row gross arrears`);
  assertEq(r.netArrear, da + tr - cpf, `${label}: stored row net arrears`);
  assertEq(gmOf(r).grossArrear, da + tr, `${label}: monthly gross arrears`);
  assertEq(gmOf(r).netArrear, da + tr - cpf, `${label}: monthly net arrears`);
  // Earnings mirrors (read-only) follow the same single source.
  assertEq(mirroredArrearValue(r as never, "grossArrear"), da + tr, `${label}: Earnings mirror gross`);
  assertEq(mirroredArrearValue(r as never, "netArrear"), da + tr - cpf, `${label}: Earnings mirror net`);
  assertEq(mirroredArrearValue(r as never, "cpfArrear"), cpf, `${label}: Deductions mirror CPF Arr`);
  // Totals: DA and TR once in Gross, CPF Arr once in Total Deductions, Net Pay = Gross - Total Deductions.
  assertEq(s.earn, base.grossPay + da + tr, `${label}: Gross holds DA + TR arrears once`);
  assertEq(s.ded, deductionsBase + cpf, `${label}: Total Deductions holds CPF Arr once`);
  assertEq(r.netPay, s.earn - s.ded, `${label}: Net Pay = Gross - Total Deductions`);
  assertEq(r.netPay, base.grossPay - deductionsBase + (da + tr) - cpf, `${label}: Net Pay moved by Gross Arrears - CPF Arr (net arrears is a memo)`);
  assertEq(r.grossPay, s.earn, `${label}: row gross is Gross`);
  assertEq(r.deductions, s.ded, `${label}: row deductions`);
}

// Change DA, then TR, each separately, on the live screen logic: CPF Arr follows 12% of DA + TR.
let row = applyGovernmentSheetMonetaryEdit(fresh(), "daArrear", 1923);
checkRow(row, 1923, 0, cpfOf(1923, 0), "DA only");
row = applyGovernmentSheetMonetaryEdit(row, "transportArrear", 100);
checkRow(row, 1923, 100, cpfOf(1923, 100), "then TR");
row = applyGovernmentSheetMonetaryEdit(row, "daArrear", 2000);
checkRow(row, 2000, 100, 252, "DA changed again: gross, CPF Arr and net all move");
// Punjabi on the DA arrears statement: DA 7749 + TR 324 = 8073 -> CPF 969 (not 930 = 12% of DA only), Net 7104.
const punjabi = applyGovernmentSheetMonetaryEdit(applyGovernmentSheetMonetaryEdit(fresh(), "daArrear", 7749), "transportArrear", 324);
checkRow(punjabi, 7749, 324, 969, "Punjabi");
assertEq(punjabi.netArrear, 7104, "Punjabi net arrears");
// Typing Gross, CPF or Net Arrears is not possible (ignored).
assertEq(applyGovernmentSheetMonetaryEdit(row, "grossArrear", 7), row, "gross arrears is read-only");
assertEq(applyGovernmentSheetMonetaryEdit(row, "cpfArrear", 243), row, "CPF Arr is read-only");
assertEq(applyGovernmentSheetMonetaryEdit(row, "netArrear", 7), row, "net arrears is read-only");
// Not a CPF member (regular CPF 0): CPF Arr is 0, net arrears = gross.
const regularCpf = (gmOf(row).deductions as unknown as Record<string, number>).cpf;
const noCpf = applyGovernmentSheetMonetaryEdit(row, "govDeduction_cpf", 0);
checkRow(noCpf, 2000, 100, 0, "regular CPF removed: no CPF Arr", base.deductions - regularCpf);
checkRow(applyGovernmentSheetMonetaryEdit(noCpf, "daArrear", 16443), 16443, 100, 0, "GPF subscriber", base.deductions - regularCpf);
// Zero and large values; paise are rounded to the rupee.
checkRow(applyGovernmentSheetMonetaryEdit(fresh(), "daArrear", 0), 0, 0, 0, "all zero");
checkRow(applyGovernmentSheetMonetaryEdit(applyGovernmentSheetMonetaryEdit(fresh(), "daArrear", 100000000), "transportArrear", 50000000), 100000000, 50000000, 18000000, "large values");
checkRow(applyGovernmentSheetMonetaryEdit(fresh(), "daArrear", 1000.5), 1001, 0, 120, "paise rounded");

// 3. Recompute through the compute engine (Generate payroll path) gives the same figures.
const gen = applyAutoArrearsToGovernmentMonthly(comp, { daArrear: 2000, transportArrear: 100, cpfArrear: 243, grossArrear: 99999, netArrear: 99999 });
assertEq(gen.grossArrear, 2100, "generate: a passed-in gross is ignored");
assertEq(gen.cpfArrear, 252, "generate: a passed-in CPF Arr is ignored, 12% of gross");
assertEq(gen.netArrear, 1848, "generate: net arrears = gross - CPF Arr");
assertEq(gen.totalEarnings, comp.totalEarnings + 2100, "generate: gross holds arrears once");
assertEq(gen.totalDeductions, comp.totalDeductions + 252, "generate: deductions hold CPF Arr once");
assertEq(gen.netSalary, comp.netSalary + 2100 - 252, "generate: net pay");
const genNoCpf = applyAutoArrearsToGovernmentMonthly({ ...comp, deductions: { ...(comp.deductions as unknown as object), cpf: 0 } }, { daArrear: 2000, transportArrear: 100 });
assertEq(genNoCpf.cpfArrear, 0, "generate: no regular CPF -> no CPF Arr");
const again = applyAutoArrearsToGovernmentMonthly(gen, { daArrear: 2000, transportArrear: 100, cpfArrear: 243 });
assertEq(again.totalEarnings, gen.totalEarnings, "idempotent: arrears are never counted twice");
assertEq(again.netSalary, gen.netSalary, "idempotent net");

// 4. Save / reload: the reloaded draft shows the same chain and totals; header chips are exact sums.
const edited = applyGovernmentSheetMonetaryEdit(applyGovernmentSheetMonetaryEdit(fresh(), "daArrear", 2000), "transportArrear", 100);
const reloaded = deserializePayrollDraftEmployee(
  { employeeUserId: "u", rowPayload: JSON.parse(JSON.stringify(edited)) } as never,
  { employeeUserId: "u", payrollMode: "government" } as never,
) as unknown as GovernmentSheetRow;
const rg = reloaded.governmentMonthly as unknown as Record<string, number>;
assertEq(rg.grossArrear, 2100, "reload: gross arrears");
assertEq(rg.cpfArrear, 252, "reload: CPF Arr");
assertEq(rg.netArrear, 1848, "reload: net arrears");
assertEq(rg.totalEarnings, edited.grossPay, "reload: gross");
assertEq(rg.netSalary, edited.netPay, "reload: net pay");
const totals = sumResolvedPayrollTotals([{ governmentMonthly: rg, daArrear: 2000, transportArrear: 100, grossArrear: 2100 }] as Array<Record<string, unknown>>);
assertEq(totals.arrears, 2100, "header chip: total arrears = gross arrears");

// 5. Payslip and Excel (saved-row shapes) show the same chain and add up.
const slip: Record<string, number> = {
  basic_paid: rg.basicPaid, da_paid: rg.daPaid, transport_paid: rg.transportPaid, hra_paid: rg.hraPaid, medical_paid: rg.medicalPaid,
  da_arrears_paid: 2000, transport_arrears_paid: 100, gross_arrear: 2100, cpf_arrear: 252, net_arrear: 1848,
  cpf_amount: rg.deductions ? (rg.deductions as unknown as Record<string, number>).cpf : 0,
  pt_amount: 200, total_earnings: rg.totalEarnings, total_deductions: rg.totalDeductions, net_salary: rg.netSalary,
};
const earningPairs = governmentPayslipEarningPairs(slip);
const deductionPairs = governmentPayslipDeductionPairs(slip);
const pair = (pairs: [string, number][], label: string) => pairs.find(([l]) => l === label)?.[1];
assertEq(pair(earningPairs, "DA Arrears"), 2000, "payslip DA arrears");
assertEq(pair(earningPairs, "TR Arrears"), 100, "payslip TR arrears");
assertEq(pair(earningPairs, "Gross Arrears"), 0, "payslip: Gross Arrears is not printed again on top of its two lines");
assertEq(pair(deductionPairs, "DA CPF"), 252, "payslip DA CPF = CPF Arr");
assertEq(deductionPairs.some(([l]) => l === "CPF Arr"), false, "CPF Arr is not printed a second time");
assertEq(sumMoney(...earningPairs.map(([, v]) => v)), rg.totalEarnings, "payslip earning lines add up to Gross");
assertEq(rg.totalEarnings - rg.totalDeductions, rg.netSalary, "payslip: gross - deductions = net pay");
const excel = buildPayrollExcelRow({ payroll_mode: "government", employee_user_id: "u" }, "Emp", { kind: "row", row: slip as never });
assertEq(excel["DA Arrears"], 2000, "excel DA arrears");
assertEq(excel["TR Arrears"], 100, "excel TR arrears");
assertEq(excel["Gross Arrears"], 2100, "excel gross arrears");
assertEq(excel["Net Arrears"] ?? excel["NetArrears"], 1848, "excel net arrears");

console.log("arrearChain.test.ts passed");
