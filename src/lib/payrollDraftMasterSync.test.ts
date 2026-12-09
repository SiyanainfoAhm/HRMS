/**
 * Release 1: Run Payroll drafts follow the current Payroll Master.
 * Run: node node_modules/tsx/dist/cli.mjs src/lib/payrollDraftMasterSync.test.ts
 *
 * Covers the calculation side of the acceptance cases:
 *  (a) Basic raised in master -> reopened draft has new Basic/DA/HRA/CPF/net; electricity, mess, credit society kept; banner.
 *  (b) Quarter rent and Water changed in master -> reflected, with banner.
 *  (c) Basic overridden in the draft -> saved, highlighted, DA/HRA/CPF recalculated from it (no reason in Release 1).
 *  (e) Override removed -> back to the master value.
 *  (k) A draft saved by the code before this release: master values from the current master, run inputs intact.
 */
import { resolveRunPayrollRow, draftMasterChangeForRow, type RunPayrollRowLike } from "./resolveRunPayrollRow";
import {
  baselineFromRow,
  clearMasterOverride,
  DRAFT_MODEL_VERSION,
  overrideHintsForRow,
  setMasterOverride,
  type MasterValues,
} from "./payrollDraftMasterSync";
import { applyGovernmentSheetMonetaryEdit, clearDayDependentOverridesFromGovRecalc } from "./runPayrollSheetEdit";
import { calculateElectricityBill } from "./electricityTariffCalculation";
import type { GovRecalcPayload } from "./govRunPayrollCompute";

function assert(cond: unknown, msg: string): asserts cond {
  if (!cond) throw new Error(msg);
}
function assertEq(a: unknown, b: unknown, msg: string) {
  if (a !== b) throw new Error(`${msg}: expected ${JSON.stringify(b)}, got ${JSON.stringify(a)}`);
}

const TARIFF = {
  id: "tariff-test",
  effectiveFrom: "2026-10-01",
  sthirAakar: 130,
  vahanAakarPerUnit: 0,
  fuelCharge: 100.7,
  dutyPercentage: 16,
  slabs: [{ fromUnit: 0, toUnit: 100, ratePerUnit: 4.77625, sortOrder: 1 }],
};
const CONFIG = { electricityTariff: TARIFF };
const CTX = { denom: 31, runYear: 2026, runMonth: 12, payrollConfig: CONFIG, alreadyRun: false, draftDirty: false };

/** The row GET payroll/run returns for one employee from the Payroll Master (current values). */
function apiRow(uid: string, m: { basic?: number; water?: number; rent?: number; mess?: number; quarter?: boolean } = {}): RunPayrollRowLike {
  const quarter = m.quarter ?? false;
  return {
    employeeUserId: uid,
    employeeName: `Employee ${uid}`,
    employeeCode: uid.toUpperCase(),
    payrollMode: "government",
    payDays: 31,
    grossPay: 0,
    netPay: 0,
    deductions: 0,
    governmentMonthly: null,
    hasQuarter: quarter,
    quarterId: quarter ? "q-1" : null,
    quarterRent: quarter ? m.rent ?? 0 : 0,
    govRecalc: {
      grossBasic: m.basic ?? 50000,
      daPercent: 55,
      hraPercent: 30,
      medicalFixed: 3000,
      payLevel: 6,
      hasQuarter: quarter,
      quarterId: quarter ? "q-1" : null,
      quarterRent: quarter ? m.rent ?? 0 : 0,
      electricityApplicable: true,
      electricityMode: "manual_fixed",
      electricityUnitsConsumed: 0,
      nightHours: 0,
      deductionDefaults: {
        incomeTax: 1000, pt: 200, lic: 0, cpf: 0, daCpf: 0, vpf: 0, pfLoan: 0, postOffice: 0, creditSociety: 500,
        electricity: 0, water: m.water ?? 100, mess: m.mess ?? 300, loanRecovery: 0, welfare: 0, hpl: 0, eol: 0,
        vehCharge: 0, other: 0, quarterRent: quarter ? m.rent ?? 0 : 0,
      },
      cpfConfig: {
        cpfPercentage: 12,
        cpfBasisFieldKeys: ["gross_basic", "da", "hra", "medical", "transport"],
        cpfCalculationMode: "percentage",
        cpfFixedAmount: 0,
      },
    } as GovRecalcPayload,
  };
}

const gmOf = (row: RunPayrollRowLike) => row.governmentMonthly as Record<string, number> & { deductions: Record<string, number> };

/** What Save Draft stores for one employee (the screen sends the whole row on a first save) + the baseline. */
function savedDraft(row: RunPayrollRowLike) {
  return {
    employeeUserId: row.employeeUserId,
    rowPayload: JSON.parse(JSON.stringify(row)) as Record<string, unknown>,
    masterBaseline: baselineFromRow(row.masterCurrent as MasterValues, row.governmentMonthly),
  };
}

/** The screen's edits (mirrors updateEditableRow): typed sheet amounts, then electricity units -> full recalculation. */
function typeRunInputs(row: RunPayrollRowLike): RunPayrollRowLike {
  let r = applyGovernmentSheetMonetaryEdit(row as never, "govDeduction_mess", 650) as RunPayrollRowLike;
  r = applyGovernmentSheetMonetaryEdit(r as never, "govDeduction_creditSociety", 11750) as RunPayrollRowLike;
  const gr = { ...r.govRecalc!, electricityUnitsConsumed: 80, electricityMode: "unit_based" as const, electricityManualOverride: false };
  return resolveRunPayrollRow({ ...r, governmentMonthly: null, govRecalc: gr }, CTX);
}

function testA_basicRaisedInMasterFlowsIntoDraftAndKeepsRunInputs() {
  const before = resolveRunPayrollRow(apiRow("a1"), CTX);
  const edited = typeRunInputs(before);
  const bill = calculateElectricityBill({ units: 80, tariff: TARIFF, applicable: true, mode: "unit_based" }).total;
  assertEq(gmOf(edited).deductions.electricity, bill, "units bill before save");
  const draft = savedDraft(edited);

  // Master user raises Basic 50,000 -> 55,000 after the draft was saved.
  const reopened = resolveRunPayrollRow(apiRow("a1", { basic: 55000 }), { ...CTX, draftStored: draft });
  const fresh55 = resolveRunPayrollRow(apiRow("a1", { basic: 55000 }), CTX);
  const gm = gmOf(reopened);
  assertEq(gm.basicPaid, 55000, "(a) Basic updated");
  assertEq(gm.daPaid, gmOf(fresh55).daPaid, "(a) DA follows the new Basic");
  assertEq(gm.hraPaid, gmOf(fresh55).hraPaid, "(a) HRA follows the new Basic");
  assertEq(gm.deductions.cpf, gmOf(fresh55).deductions.cpf, "(a) CPF follows the new Basic");
  assert(gm.deductions.cpf > gmOf(edited).deductions.cpf, "(a) CPF went up");
  assertEq(gm.deductions.electricity, bill, "(a) electricity unchanged");
  assertEq(gm.deductions.mess, 650, "(a) mess unchanged");
  assertEq(gm.deductions.creditSociety, 11750, "(a) credit society unchanged");
  const sumDed = Object.values(gm.deductions).reduce((s, n) => s + (Number(n) || 0), 0);
  assertEq(gm.totalDeductions, sumDed, "(a) total deductions = sum of lines");
  assertEq(gm.netSalary, gm.totalEarnings - gm.totalDeductions, "(a) net = earnings - deductions");
  assertEq(reopened.netPay, gm.netSalary, "(a) row net pay agrees");

  const change = draftMasterChangeForRow(draft, reopened);
  assert(change, "(a) banner entry");
  assertEq(change.fields.map((f) => `${f.label}:${f.from}->${f.to}`).join(","), "Basic:50000->55000", "(a) banner lists Basic old -> new");
  assertEq(change.cpf.from, gmOf(edited).deductions.cpf, "(a) banner CPF old");
  assertEq(change.cpf.to, gm.deductions.cpf, "(a) banner CPF new");
  assertEq(change.netPay.to, gm.netSalary, "(a) banner net new");

  // After the next save the baseline is the new master: no banner.
  const resaved = { ...savedDraft(reopened), rowPayload: draft.rowPayload };
  assertEq(draftMasterChangeForRow(resaved, resolveRunPayrollRow(apiRow("a1", { basic: 55000 }), { ...CTX, draftStored: resaved })), null, "(a) no banner after re-save");
}

function testB_quarterRentAndWaterChangedInMaster() {
  const before = resolveRunPayrollRow(apiRow("b1", { quarter: true, rent: 500, water: 100 }), CTX);
  const draft = savedDraft(typeRunInputs(before));
  const reopened = resolveRunPayrollRow(apiRow("b1", { quarter: true, rent: 640, water: 175 }), { ...CTX, draftStored: draft });
  const gm = gmOf(reopened);
  assertEq(gm.deductions.quarterRent, 640, "(b) quarter rent from master");
  assertEq(gm.deductions.water, 175, "(b) water from master");
  assertEq(gm.hraPaid, 0, "(b) quarter holder has no HRA");
  assertEq(gm.deductions.mess, 650, "(b) mess kept");
  const change = draftMasterChangeForRow(draft, reopened);
  assert(change, "(b) banner entry");
  assertEq(change.fields.map((f) => `${f.label}:${f.from}->${f.to}`).join(","), "Water:100->175,Quarter Rent:500->640", "(b) banner fields");
  assertEq(change.totalDeductions.to - change.totalDeductions.from, 75 + 140, "(b) deductions up by exactly the two changes");
}

/** Mirror of the page's Basic edit: this month's Basic rate, recalculated. */
function overrideBasic(row: RunPayrollRowLike, basic: number): RunPayrollRowLike {
  const gr = setMasterOverride({ ...row.govRecalc!, grossBasic: basic }, "grossBasic", basic);
  return resolveRunPayrollRow({ ...row, governmentMonthly: null, govRecalc: gr }, CTX);
}

function testC_basicOverrideRecalculatesDaHraCpfAndIsHighlighted() {
  const before = resolveRunPayrollRow(apiRow("c1"), CTX);
  const overridden = overrideBasic(before, 60000);
  const draft = savedDraft(overridden);
  const reopened = resolveRunPayrollRow(apiRow("c1"), { ...CTX, draftStored: draft });
  const as60 = resolveRunPayrollRow(apiRow("c1", { basic: 60000 }), CTX);
  const gm = gmOf(reopened);
  assertEq(gm.basicPaid, 60000, "(c) Basic override saved and reloaded");
  assertEq(gm.daPaid, gmOf(as60).daPaid, "(c) DA recalculated from the override");
  assertEq(gm.hraPaid, gmOf(as60).hraPaid, "(c) HRA recalculated from the override");
  assertEq(gm.deductions.cpf, gmOf(as60).deductions.cpf, "(c) CPF recalculated from the override");
  assertEq(gm.netSalary, gmOf(as60).netSalary, "(c) net as if Basic were 60,000");
  const hints = overrideHintsForRow(reopened);
  assert(hints.basicPaid, "(c) Basic is highlighted");
  assertEq(hints.basicPaid!.master, 50000, "(c) highlight shows the master value");
  assertEq(Object.keys(hints).join(","), "basicPaid", "(c) nothing else highlighted");
  assertEq(draftMasterChangeForRow(draft, reopened), null, "(c) an override is not a master change");

  // A later master change of the same field keeps the one-month override (needs-review is Release 2).
  const masterMoved = resolveRunPayrollRow(apiRow("c1", { basic: 52000 }), { ...CTX, draftStored: draft });
  assertEq(gmOf(masterMoved).basicPaid, 60000, "(c) override kept after master change");
  assertEq(overrideHintsForRow(masterMoved).basicPaid!.master, 52000, "(c) highlight shows the new master value");

  // A leave change keeps the Basic rate override (it is a rate, not a paid amount).
  const leaveGr = clearDayDependentOverridesFromGovRecalc(reopened.govRecalc!);
  assertEq(leaveGr.masterOverrides?.grossBasic, 60000, "(c) leave change keeps the Basic override");

  // DA typed: kept as this month's DA and CPF follows it.
  const daTyped = applyGovernmentSheetMonetaryEdit(before as never, "govEarning_daPaid", 30000) as RunPayrollRowLike;
  const daRow = resolveRunPayrollRow({ ...daTyped, governmentMonthly: null, govRecalc: setMasterOverride(daTyped.govRecalc!, "daPaid", 30000) }, CTX);
  const daReopened = resolveRunPayrollRow(apiRow("c1", { basic: 51000 }), { ...CTX, draftStored: savedDraft(daRow) });
  assertEq(gmOf(daReopened).daPaid, 30000, "(c) typed DA kept");
  assertEq(gmOf(daReopened).basicPaid, 51000, "(c) Basic still follows master");
  const expectedCpf = Math.round(0.12 * (51000 + 30000 + gmOf(daReopened).hraPaid + gmOf(daReopened).medicalPaid + gmOf(daReopened).transportPaid));
  assertEq(gmOf(daReopened).deductions.cpf, expectedCpf, "(c) CPF from the typed DA");
}

function testE_removeOverrideReturnsToMaster() {
  const before = resolveRunPayrollRow(apiRow("e1"), CTX);
  const overridden = overrideBasic(before, 60000);
  const reopened = resolveRunPayrollRow(apiRow("e1", { basic: 53000 }), { ...CTX, draftStored: savedDraft(overridden) });
  const cleared = clearMasterOverride(reopened.govRecalc!, "grossBasic", reopened.masterCurrent as MasterValues);
  const afterClear = resolveRunPayrollRow({ ...reopened, governmentMonthly: null, govRecalc: cleared }, CTX);
  const reloaded = resolveRunPayrollRow(apiRow("e1", { basic: 53000 }), { ...CTX, draftStored: savedDraft(afterClear) });
  const master = resolveRunPayrollRow(apiRow("e1", { basic: 53000 }), CTX);
  assertEq(gmOf(afterClear).basicPaid, 53000, "(e) Basic back to the master value");
  assertEq(gmOf(reloaded).netSalary, gmOf(master).netSalary, "(e) whole row equals the master calculation");
  assertEq(Object.keys(overrideHintsForRow(reloaded)).length, 0, "(e) no highlight");

  // Water override removed the same way.
  const waterTyped = applyGovernmentSheetMonetaryEdit(before as never, "govDeduction_water", 999) as RunPayrollRowLike;
  const waterRow = { ...waterTyped, govRecalc: setMasterOverride(waterTyped.govRecalc!, "water", 999) };
  const waterReopened = resolveRunPayrollRow(apiRow("e1", { water: 120 }), { ...CTX, draftStored: savedDraft(waterRow) });
  assertEq(gmOf(waterReopened).deductions.water, 999, "(e) water override kept on reopen");
  const waterCleared = clearMasterOverride(waterReopened.govRecalc!, "water", waterReopened.masterCurrent as MasterValues);
  const waterAfter = resolveRunPayrollRow({ ...waterReopened, governmentMonthly: null, govRecalc: waterCleared }, CTX);
  assertEq(gmOf(waterAfter).deductions.water, 120, "(e) water back to the master value");
}

function testK_oldDraftFromCurrentCode() {
  // A draft row exactly as the code before this release saved it: the whole row with master values in govRecalc,
  // typed deductions in deductionPaidOverrides (master-owned ones included), no masterOverrides / baseline.
  const before = resolveRunPayrollRow(apiRow("k1", { quarter: true, rent: 500 }), CTX);
  let old = typeRunInputs(before);
  old = applyGovernmentSheetMonetaryEdit(old as never, "govDeduction_cpf", 0) as RunPayrollRowLike;
  old = applyGovernmentSheetMonetaryEdit(old as never, "govDeduction_water", 999) as RunPayrollRowLike;
  old = applyGovernmentSheetMonetaryEdit(old as never, "govDeduction_quarterRent", 10) as RunPayrollRowLike;
  old = applyGovernmentSheetMonetaryEdit(old as never, "govEarning_basicPaid", 1) as RunPayrollRowLike;
  const leaveLines = [{ type: "EOL" as const, month: 12, year: 2026, days: 2 }];
  const payload = JSON.parse(JSON.stringify(old)) as Record<string, unknown> & { govRecalc: Record<string, unknown> };
  delete payload.masterCurrent;
  delete payload.govRecalc.draftModel;
  delete payload.govRecalc.masterOverrides;
  payload.govRecalc.leaveLines = leaveLines;
  payload.govRecalc.eolDays = 2;
  payload.quarterContextVersion = 1;
  const oldDraft = { employeeUserId: "k1", rowPayload: payload };

  const reopened = resolveRunPayrollRow(apiRow("k1", { basic: 56000, quarter: true, rent: 500, water: 130 }), { ...CTX, draftStored: oldDraft });
  const gm = gmOf(reopened);
  const bill = calculateElectricityBill({ units: 80, tariff: TARIFF, applicable: true, mode: "unit_based" }).total;
  assert(gm.basicPaid < 56000 && gm.basicPaid > 50000, "(k) Basic from current master (56,000 less the 2 EOL days)");
  assertEq(gm.deductions.water, 130, "(k) stored typed Water ignored: current master");
  assertEq(gm.deductions.quarterRent, 500, "(k) stored typed Quarter Rent ignored: current master");
  assert(gm.deductions.cpf > 0, "(k) stored typed CPF 0 ignored: CPF recalculated");
  assertEq(gm.deductions.mess, 650, "(k) run input Mess as stored");
  assertEq(gm.deductions.creditSociety, 11750, "(k) run input Credit Society as stored");
  assertEq(gm.deductions.electricity, bill, "(k) electricity units as stored");
  assertEq((reopened.govRecalc as { leaveLines?: unknown[] }).leaveLines?.length, 1, "(k) leave lines as stored");
  assertEq(gm.eolDays, 2, "(k) EOL days as stored");
  assertEq(Object.keys(overrideHintsForRow(reopened)).length, 0, "(k) nothing shown as an override");
  assertEq((reopened.govRecalc as { draftModel?: number }).draftModel, DRAFT_MODEL_VERSION, "(k) row is on the new model once loaded");
  const change = draftMasterChangeForRow(oldDraft, reopened);
  assert(change, "(k) banner from the old row's own values");
  assert(change.fields.some((f) => f.label === "Basic" && f.from === 50000 && f.to === 56000), "(k) banner Basic 50,000 -> 56,000");
  assertEq(
    change.ignoredTyped.map((t) => `${t.label}:${t.typed}`).sort().join(","),
    "Basic:1,CPF:0,Quarter Rent:10,Water:999",
    "(k) banner lists the old draft's typed master values that are no longer used",
  );
  assertEq(change.ignoredTyped.find((t) => t.label === "Water")!.now, 130, "(k) ... with the value used now");
  // A new-model draft never reports ignored values (its overrides are used).
  assertEq(draftMasterChangeForRow(savedDraft(overrideBasic(before, 60000)), resolveRunPayrollRow(apiRow("k1", { quarter: true, rent: 500 }), { ...CTX, draftStored: savedDraft(overrideBasic(before, 60000)) })), null, "(k) new-model override is not 'ignored'");

  // An old row with no typed-deduction map keeps its stored variable deductions as they are.
  const legacy = JSON.parse(JSON.stringify(payload)) as typeof payload;
  delete legacy.govRecalc.deductionPaidOverrides;
  (legacy.governmentMonthly as { deductions: Record<string, number> }).deductions.mess = 777;
  const legacyRow = resolveRunPayrollRow(apiRow("k1", { basic: 56000, quarter: true, rent: 500, mess: 300 }), { ...CTX, draftStored: { employeeUserId: "k1", rowPayload: legacy } });
  assertEq(gmOf(legacyRow).deductions.mess, 777, "(k) legacy row: stored Mess used as-is");
}

function testNewRowWithoutTypedDeductionsFollowsMaster() {
  // On the new model an untyped Mess is the master default: a master change flows in.
  const before = resolveRunPayrollRow(apiRow("n1", { mess: 300 }), CTX);
  const reopened = resolveRunPayrollRow(apiRow("n1", { mess: 450 }), { ...CTX, draftStored: savedDraft(before) });
  assertEq(gmOf(reopened).deductions.mess, 450, "untyped Mess follows master");
}

function testPayDaysDraftInputKept() {
  const before = resolveRunPayrollRow(apiRow("p1"), CTX);
  const draft = savedDraft({ ...before, payDays: 20 });
  const reopened = resolveRunPayrollRow(apiRow("p1", { basic: 62000 }), { ...CTX, draftStored: draft });
  assertEq(reopened.payDays, 20, "pay days (run input) kept");
  assertEq(gmOf(reopened).basicPaid, Math.round((62000 * 20) / 31), "Basic pro-rated on the new master value");
}

const tests = [
  testA_basicRaisedInMasterFlowsIntoDraftAndKeepsRunInputs,
  testB_quarterRentAndWaterChangedInMaster,
  testC_basicOverrideRecalculatesDaHraCpfAndIsHighlighted,
  testE_removeOverrideReturnsToMaster,
  testK_oldDraftFromCurrentCode,
  testNewRowWithoutTypedDeductionsFollowsMaster,
  testPayDaysDraftInputKept,
];

let failed = 0;
for (const t of tests) {
  try {
    t();
    console.log(`ok - ${t.name}`);
  } catch (e) {
    failed += 1;
    console.error(`FAIL - ${t.name}:`, e);
  }
}
if (failed) process.exit(1);
console.log(`\n${tests.length} passed`);
