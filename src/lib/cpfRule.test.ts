/**
 * Run: npx --yes tsx src/lib/cpfRule.test.ts
 * CIRT CPF rule (DA arrears statement 60% -> 63%, 01.07.2026 - 30.09.2026): the regular CPF line is 12% of the configured
 * basis as paid (Basic + DA + HRA + Transport + Medical), normal rounding, and NEVER includes arrears; the CPF on DA and TR
 * arrears is the CPF Arr line = ROUND(12% x (DA + TR arrears)). (Until Nov 2026 TR arrears were added to the regular CPF basis,
 * rounded up, while CPF Arr covered DA only.) PHP mirror: PayrollDraftService::rederiveCpfFromPaidLines (DraftCpfRuleTest).
 */
import { percentOfCeil, percentOf } from "./money";
import { runGovernmentPayrollCompute, type GovRecalcPayload } from "./govRunPayrollCompute";
import { applyAutoArrearsToGovernmentMonthly } from "./payrollArrearCalc";

function eq(a: unknown, b: unknown, msg: string) {
  if (a !== b) throw new Error(`${msg}: expected ${JSON.stringify(b)}, got ${JSON.stringify(a)}`);
}

// Ceiling helper (still used elsewhere), exact on paise.
eq(percentOfCeil(75698, 12), 9084, "12% of 75,698 = 9,083.76 -> 9,084");
eq(percentOfCeil(75000, 12), 9000, "an exact amount is not bumped");
eq(percentOf(75001, 12), 9000, "normal rounding stays nearest");

const ded = {
  incomeTax: 0, pt: 200, lic: 0, cpf: 0, daCpf: 0, vpf: 0, pfLoan: 0, postOffice: 0, creditSociety: 0,
  electricity: 0, water: 0, mess: 0, loanRecovery: 0, welfare: 0, hpl: 0, eol: 0, vehCharge: 0, other: 0, quarterRent: 0,
};
const gr = (extra: Partial<GovRecalcPayload> = {}): GovRecalcPayload => ({
  grossBasic: 41000, daPercent: 63, hraPercent: 30, medicalFixed: 3000, payLevel: 10, deductionDefaults: ded, hasQuarter: true,
  cpfConfig: { cpfPercentage: 12, cpfBasisFieldKeys: ["gross_basic", "da", "hra", "medical", "transport"], cpfCalculationMode: "percentage", cpfFixedAmount: 0 },
  ...extra,
});
const run = (g: GovRecalcPayload, gm: Record<string, unknown> | null = null) =>
  runGovernmentPayrollCompute(g, { daysInMonth: 31, payDays: 31, runYear: 2026, runMonth: 10, payrollConfig: null, governmentMonthly: gm })
    .comp as unknown as Record<string, number> & { deductions: Record<string, number> };

// Quarter holder (HRA 0): Basic 41,000 + DA 25,830 + Transport + Medical 3,000.
const noArrears = run(gr());
const paid = noArrears.basicPaid + noArrears.daPaid + noArrears.hraPaid + noArrears.transportPaid + noArrears.medicalPaid;
eq(noArrears.hraPaid, 0, "a quarter holder is paid no HRA");
eq(noArrears.deductions.cpf, percentOf(paid, 12), "the configured basis, normal rounding");

// A row that holds TR (and DA) arrears: the regular CPF is unchanged, the arrears' CPF is CPF Arr.
const recomputed = run(gr(), { transportArrearsPaid: 324, daArrearsPaid: 7749 });
eq(recomputed.deductions.cpf, noArrears.deductions.cpf, "arrears are not in the regular CPF basis");
const withArrears = applyAutoArrearsToGovernmentMonthly(recomputed, { daArrear: 7749, transportArrear: 324 });
eq(withArrears.cpfArrear, 969, "CPF Arr = ROUND(12% x (7,749 + 324)) = 969");
eq((withArrears.deductions as unknown as Record<string, number>).cpf, noArrears.deductions.cpf, "regular CPF still without arrears");

// Even if the company lists arrears in its CPF basis they stay out of the regular line (else charged twice).
const listed = run(
  gr({ cpfConfig: { cpfPercentage: 12, cpfBasisFieldKeys: ["gross_basic", "da", "hra", "medical", "transport", "transport_arrears", "da_arrears"], cpfCalculationMode: "percentage", cpfFixedAmount: 0 } }),
  { transportArrearsPaid: 324, daArrearsPaid: 7749 },
);
eq(listed.deductions.cpf, noArrears.deductions.cpf, "arrear keys in the basis are ignored");

// A fixed-amount CPF and a typed CPF are untouched by the rule.
eq(run(gr({ cpfConfig: { cpfPercentage: 12, cpfBasisFieldKeys: ["gross_basic"], cpfCalculationMode: "fixed_amount", cpfFixedAmount: 5000 } })).deductions.cpf, 5000, "fixed amount unchanged");
eq(run(gr({ cpfManualOverride: true, deductionDefaults: { ...ded, cpf: 777 } })).deductions.cpf, 777, "typed CPF unchanged");

console.log("cpfRule.test.ts: all tests passed");
