/**
 * Run Payroll drafts always follow the CURRENT Payroll Master (Release 1 of the draft redesign).
 *
 * A saved draft keeps only what the run-payroll user entered for the month:
 *   - run inputs: leave lines / HPL / EOL days, pay days, electricity units, night hours, remarks, arrears,
 *     Advance / PR Bonus / Reimbursement, custom field amounts, and typed variable deductions
 *     (Mess, Credit society, LIC, VPF, PF loan, Post office, Welfare, Bank recovery, Vehicle, Other, Electricity);
 *   - one-month overrides of master-owned values (`govRecalc.masterOverrides`), typed on purpose.
 * Everything the master owns (Basic, DA %, HRA %, Medical, Transport, CPF, PT, Income tax, Water, Quarter rent)
 * comes from the current master on every open, and the row is recalculated with the normal calculation.
 *
 * Drafts saved before this release have no `masterOverrides`: their stored master-owned values (including any
 * typed CPF / PT / Income tax / Water / Quarter rent) are ignored and the current master is used, while their
 * run inputs are used as stored.
 */
import { roundMoney } from "./money";
import type { GovRecalcPayload } from "./govRunPayrollCompute";
import { keysToCamelDeep, type DraftEmployeeApiRow } from "./deserializePayrollDraftEmployee";

/** Version marker written on rows built by this code (absent on drafts saved before the release). */
export const DRAFT_MODEL_VERSION = 2;

/** Earning lines owned by the Payroll Master. Basic is overridden through its monthly rate (`grossBasic`). */
export const MASTER_OWNED_EARNING_KEYS = ["basicPaid", "daPaid", "hraPaid", "medicalPaid", "transportPaid"] as const;
/** Deduction lines owned by the Payroll Master (DA CPF is the derived CPF Arr mirror). */
export const MASTER_OWNED_DEDUCTION_KEYS = ["cpf", "daCpf", "pt", "incomeTax", "water", "quarterRent"] as const;

/** Variable deductions that are run inputs: a value stored in an old draft is used as-is. */
export const RUN_INPUT_DEDUCTION_KEYS = [
  "lic", "vpf", "pfLoan", "postOffice", "creditSociety", "mess", "loanRecovery", "welfare", "vehCharge", "other",
] as const;

export const MASTER_OVERRIDE_KEYS = [
  "grossBasic", "daPaid", "hraPaid", "medicalPaid", "transportPaid", "cpf", "pt", "incomeTax", "water", "quarterRent",
] as const;
export type MasterOverrideKey = (typeof MASTER_OVERRIDE_KEYS)[number];
export type MasterOverrides = Partial<Record<MasterOverrideKey, number>>;

/** Overrides that depend on pay days / leave: cleared with the other day-dependent amounts. Basic (a rate) stays. */
export const DAY_DEPENDENT_MASTER_OVERRIDE_KEYS: readonly MasterOverrideKey[] = ["daPaid", "hraPaid", "medicalPaid", "transportPaid", "cpf"];

export const MASTER_OVERRIDE_LABELS: Record<MasterOverrideKey, string> = {
  grossBasic: "Basic",
  daPaid: "DA",
  hraPaid: "HRA",
  medicalPaid: "Medical",
  transportPaid: "Transport",
  cpf: "CPF",
  pt: "PT",
  incomeTax: "Income Tax",
  water: "Water",
  quarterRent: "Quarter Rent",
};

/** Sheet field token (`govEarning_basicPaid`, `govDeduction_water`, ...) to the master override key, or null. */
export function masterOverrideKeyForField(field: string): MasterOverrideKey | null {
  if (field.startsWith("govEarning_")) {
    const key = field.slice("govEarning_".length);
    if (key === "basicPaid") return "grossBasic";
    return (MASTER_OVERRIDE_KEYS as readonly string[]).includes(key) ? (key as MasterOverrideKey) : null;
  }
  if (field.startsWith("govDeduction_")) {
    const key = field.slice("govDeduction_".length);
    if (key === "daCpf") return null;
    return (MASTER_OVERRIDE_KEYS as readonly string[]).includes(key) ? (key as MasterOverrideKey) : null;
  }
  return null;
}

/** The sheet line a master override shows on (Basic is typed on the Basic paid line). */
export function sheetKeyForMasterOverride(key: MasterOverrideKey): string {
  return key === "grossBasic" ? "basicPaid" : key;
}

export const CLEAR_MASTER_OVERRIDE_PREFIX = "clearMasterOverride_";

function asRecord(v: unknown): Record<string, unknown> | null {
  return v !== null && typeof v === "object" && !Array.isArray(v) ? (v as Record<string, unknown>) : null;
}

function num(v: unknown): number | undefined {
  if (v === undefined || v === null || v === "") return undefined;
  const n = Number(v);
  return Number.isFinite(n) ? n : undefined;
}

export function readMasterOverrides(gr: unknown): MasterOverrides {
  const raw = asRecord(asRecord(gr)?.masterOverrides);
  const out: MasterOverrides = {};
  if (!raw) return out;
  for (const key of MASTER_OVERRIDE_KEYS) {
    const n = num(raw[key]);
    if (n !== undefined) out[key] = Math.max(0, roundMoney(n));
  }
  return out;
}

export function withoutKeys<T extends Record<string, unknown>>(bag: T | null | undefined, keys: readonly string[]): Partial<T> {
  const out: Record<string, unknown> = { ...(bag ?? {}) };
  for (const k of keys) delete out[k];
  return out as Partial<T>;
}

/** Master-owned values of one employee as the master gives them now (before any override). */
export type MasterValues = {
  grossBasic: number;
  daPercent: number;
  hraPercent: number;
  medicalFixed: number;
  transport: number;
  pt: number;
  incomeTax: number;
  water: number;
  quarterRent: number;
};

/** Master values plus the recalculated results the change banner compares (stored as the draft's baseline). */
export type MasterBaseline = MasterValues & {
  cpf: number;
  totalDeductions: number;
  netPay: number;
};

export const MASTER_VALUE_LABELS: Record<keyof MasterValues, string> = {
  grossBasic: "Basic",
  daPercent: "DA %",
  hraPercent: "HRA %",
  medicalFixed: "Medical",
  transport: "Transport",
  pt: "PT",
  incomeTax: "Income Tax",
  water: "Water",
  quarterRent: "Quarter Rent",
};

const MASTER_VALUE_KEYS = Object.keys(MASTER_VALUE_LABELS) as Array<keyof MasterValues>;

/**
 * Master values from a calculated row: `gr` is the fresh (master) govRecalc, `gm` its calculation.
 * Transport is the full-month amount (master seed when present, else the slab calculation).
 */
export function masterValuesFrom(gr: unknown, gm: unknown, hasQuarter?: boolean): MasterValues {
  const g = asRecord(gr) ?? {};
  const m = asRecord(gm) ?? {};
  const dd = asRecord(g.deductionDefaults) ?? {};
  const seededTransport = num(asRecord(g.earningPaidOverrides)?.transportPaid);
  const quarter = hasQuarter ?? Boolean(g.hasQuarter ?? m.hasQuarter);
  return {
    grossBasic: roundMoney(num(g.grossBasic) ?? 0),
    daPercent: num(g.daPercent) ?? 0,
    hraPercent: num(g.hraPercent) ?? 0,
    medicalFixed: roundMoney(num(g.medicalFixed) ?? 0),
    transport: roundMoney(seededTransport ?? num(m.transportActual) ?? num(m.transportPaid) ?? 0),
    pt: roundMoney(num(dd.pt) ?? 0),
    incomeTax: roundMoney(num(dd.incomeTax) ?? 0),
    water: roundMoney(num(dd.water) ?? 0),
    quarterRent: quarter ? roundMoney(num(g.quarterRent) ?? num(dd.quarterRent) ?? 0) : 0,
  };
}

export function baselineFromRow(masterValues: MasterValues, gm: unknown): MasterBaseline {
  const m = asRecord(gm) ?? {};
  return {
    ...masterValues,
    cpf: roundMoney(num(asRecord(m.deductions)?.cpf) ?? 0),
    totalDeductions: roundMoney(num(m.totalDeductions) ?? 0),
    netPay: roundMoney(num(m.netSalary) ?? 0),
  };
}

function parseBaseline(raw: unknown): MasterBaseline | null {
  const r = asRecord(keysToCamelDeep(raw));
  if (!r) return null;
  const out: Record<string, number> = {};
  for (const key of [...MASTER_VALUE_KEYS, "cpf", "totalDeductions", "netPay"]) {
    const n = num(r[key]);
    if (n === undefined) return null;
    out[key] = n;
  }
  return out as MasterBaseline;
}

/**
 * The master values a draft row was last saved against: the stored baseline (drafts saved after this release),
 * else what the old draft row itself holds.
 */
export function draftBaseline(draft: DraftEmployeeApiRow): MasterBaseline | null {
  const d = draft as Record<string, unknown>;
  const stored = parseBaseline(d.masterBaseline ?? d.master_baseline);
  if (stored) return stored;
  const payload = asRecord(keysToCamelDeep(draft.rowPayload ?? draft.row_payload));
  if (!payload) return null;
  const gr = asRecord(payload.govRecalc);
  const gm = asRecord(payload.governmentMonthly);
  if (!gr || !gm) return null;
  const values = masterValuesFrom(gr, gm, Boolean(gm.hasQuarter ?? gr.hasQuarter ?? payload.hasQuarter));
  return {
    ...values,
    cpf: roundMoney(num(asRecord(gm.deductions)?.cpf) ?? 0),
    totalDeductions: roundMoney(num(gm.totalDeductions) ?? num(draft.totalDeductions) ?? 0),
    netPay: roundMoney(num(gm.netSalary) ?? num(draft.netPay) ?? 0),
  };
}

export type MasterChange = {
  employeeUserId: string;
  employeeName: string;
  employeeCode: string | null;
  fields: Array<{ key: keyof MasterValues; label: string; from: number; to: number }>;
  cpf: { from: number; to: number };
  totalDeductions: { from: number; to: number };
  netPay: { from: number; to: number };
  /** Master-owned amounts typed in a draft saved before this release; no longer used (current master instead). */
  ignoredTyped: Array<{ label: string; typed: number; now: number }>;
};

const IGNORED_EARNING_LABELS: Record<string, string> = { basicPaid: "Basic", daPaid: "DA", hraPaid: "HRA", medicalPaid: "Medical" };
const IGNORED_DEDUCTION_LABELS: Record<string, string> = { cpf: "CPF", pt: "PT", incomeTax: "Income Tax", water: "Water", quarterRent: "Quarter Rent" };

/**
 * A draft saved before this release may hold master-owned amounts the user typed (Basic, DA, HRA, Medical, CPF,
 * PT, Income Tax, Water, Quarter Rent). They are not used any more; list the ones that differ from what is shown now.
 */
export function ignoredOldTypedValues(draft: DraftEmployeeApiRow, recalculatedGm: unknown): MasterChange["ignoredTyped"] {
  const payload = asRecord(keysToCamelDeep(draft.rowPayload ?? draft.row_payload));
  const gr = asRecord(payload?.govRecalc);
  if (!payload || !gr || Number(gr.draftModel) >= DRAFT_MODEL_VERSION) return [];
  const savedDed = asRecord(asRecord(payload.governmentMonthly)?.deductions) ?? {};
  const nowGm = asRecord(recalculatedGm) ?? {};
  const nowDed = asRecord(nowGm.deductions) ?? {};
  const out: MasterChange["ignoredTyped"] = [];
  const earning = asRecord(gr.earningPaidOverrides) ?? {};
  for (const [key, label] of Object.entries(IGNORED_EARNING_LABELS)) {
    const typed = num(earning[key]);
    const now = num(nowGm[key]) ?? 0;
    if (typed !== undefined && Math.abs(typed - now) > 0.004) out.push({ label, typed, now });
  }
  const deduction = asRecord(gr.deductionPaidOverrides) ?? {};
  for (const [key, label] of Object.entries(IGNORED_DEDUCTION_LABELS)) {
    let typed = num(deduction[key]);
    if (typed === undefined && key === "cpf" && gr.cpfManualOverride === true) typed = num(savedDed.cpf);
    if (typed === undefined && key === "quarterRent" && gr.quarterRentManualOverride === true) typed = num(savedDed.quarterRent);
    const now = num(nowDed[key]) ?? 0;
    if (typed !== undefined && Math.abs(typed - now) > 0.004) out.push({ label, typed, now });
  }
  return out;
}

/** Banner entry when the master changed since the draft was saved (or an old typed value is no longer used). */
export function masterChangeForRow(
  baseline: MasterBaseline | null,
  current: MasterValues,
  recalculatedGm: unknown,
  who: { employeeUserId: string; employeeName?: unknown; employeeCode?: unknown },
  ignoredTyped: MasterChange["ignoredTyped"] = [],
): MasterChange | null {
  if (!baseline) return null;
  // An old draft row can hold its typed amount where the master value would be (Quarter Rent): report that once,
  // as "no longer used", not also as a master change.
  const fields = MASTER_VALUE_KEYS
    .filter((key) => Math.abs((baseline[key] ?? 0) - (current[key] ?? 0)) > 0.004)
    .map((key) => ({ key, label: MASTER_VALUE_LABELS[key], from: baseline[key], to: current[key] }))
    .filter((f) => !ignoredTyped.some((t) => t.label === f.label && Math.abs(t.typed - f.from) < 0.005));
  if (fields.length === 0 && ignoredTyped.length === 0) return null;
  const now = baselineFromRow(current, recalculatedGm);
  return {
    employeeUserId: who.employeeUserId,
    employeeName: String(who.employeeName ?? "") || who.employeeUserId,
    employeeCode: who.employeeCode == null ? null : String(who.employeeCode),
    ignoredTyped,
    fields,
    cpf: { from: baseline.cpf, to: now.cpf },
    totalDeductions: { from: baseline.totalDeductions, to: now.totalDeductions },
    netPay: { from: baseline.netPay, to: now.netPay },
  };
}

/** Govrecalc keys that are run inputs: always taken from the saved draft when present. */
const RUN_INPUT_GOVRECALC_KEYS = [
  "hplDays", "eolDays", "leaveLines", "leaveRemarks",
  "eolReferenceMonth", "eolReferenceYear", "hplReferenceMonth", "hplReferenceYear",
  "eolReferenceSalary", "hplReferenceSalary", "eolReferenceDaysInMonth", "hplReferenceDaysInMonth",
  "eolReferenceWarning", "hplReferenceWarning",
  "hplDeductionManualOverride", "eolDeductionManualOverride",
  "electricityUnitsConsumed", "electricityManualOverride",
  "nightHours", "nightAllowanceRate", "nightAllowanceRateBasis", "nightAllowanceSlabNo", "nightAllowanceWarning",
  "nightAllowanceManualOverride",
  "customEarnings", "customDeductions",
] as const;

/**
 * Build the govRecalc for a saved draft row: current master + the draft's run inputs + its explicit overrides.
 * `savedDeductions` is the old draft's sheet (used only for drafts without a typed-deduction map).
 */
export function rebaseDraftGovRecalc(
  fresh: GovRecalcPayload,
  draftGr: Record<string, unknown>,
  opts: {
    savedDeductions?: Record<string, unknown> | null;
    electricityMode?: "unit_based" | "manual_fixed";
    hasQuarter: boolean;
  },
): GovRecalcPayload {
  const gr: Record<string, unknown> = { ...fresh };
  for (const key of RUN_INPUT_GOVRECALC_KEYS) {
    if (draftGr[key] !== undefined && draftGr[key] !== null) gr[key] = draftGr[key];
  }
  if (opts.electricityMode) gr.electricityMode = opts.electricityMode;

  const isNewModel = Number(draftGr.draftModel) >= DRAFT_MODEL_VERSION;
  const overrides = readMasterOverrides(draftGr);

  // Earnings: master seeds (Transport, Education, Encashment) first, then the draft's typed non-master lines.
  const earning: Record<string, number> = {
    ...((withoutKeys(asRecord(fresh.earningPaidOverrides) ?? {}, []) as Record<string, number>)),
  };
  for (const [k, v] of Object.entries(withoutKeys(asRecord(draftGr.earningPaidOverrides) ?? {}, MASTER_OWNED_EARNING_KEYS))) {
    const n = num(v);
    if (n !== undefined) earning[k] = n;
  }
  if (gr.nightAllowanceManualOverride !== true) delete earning.nightAllowancePaid;

  // Deductions: only what the run-payroll user typed (never a stored master-owned value).
  const deduction: Record<string, number> = {};
  const draftDed = withoutKeys(asRecord(draftGr.deductionPaidOverrides) ?? {}, MASTER_OWNED_DEDUCTION_KEYS);
  const hasTypedMap = Object.keys(asRecord(draftGr.deductionPaidOverrides) ?? {}).length > 0;
  for (const [k, v] of Object.entries(draftDed)) {
    const n = num(v);
    if (n !== undefined) deduction[k] = n;
  }
  if (!hasTypedMap && !isNewModel && opts.savedDeductions) {
    // An old draft row without the typed-deduction map: its variable deductions are used exactly as stored.
    for (const k of RUN_INPUT_DEDUCTION_KEYS) {
      const n = num(opts.savedDeductions[k]);
      if (n !== undefined) deduction[k] = n;
    }
    if (draftGr.electricityManualOverride === true) {
      const n = num(opts.savedDeductions.electricity);
      if (n !== undefined) deduction.electricity = n;
    }
    if (draftGr.hplDeductionManualOverride === true) {
      const n = num(opts.savedDeductions.hpl);
      if (n !== undefined) deduction.hpl = n;
    }
    if (draftGr.eolDeductionManualOverride === true) {
      const n = num(opts.savedDeductions.eol);
      if (n !== undefined) deduction.eol = n;
    }
  }
  if (gr.electricityManualOverride !== true) delete deduction.electricity;
  if (gr.hplDeductionManualOverride !== true) delete deduction.hpl;
  if (gr.eolDeductionManualOverride !== true) delete deduction.eol;

  // One-month overrides of master-owned values.
  gr.cpfManualOverride = false;
  gr.quarterRentManualOverride = false;
  if (overrides.grossBasic !== undefined) gr.grossBasic = overrides.grossBasic;
  for (const key of ["daPaid", "medicalPaid", "transportPaid"] as const) {
    if (overrides[key] !== undefined) earning[key] = overrides[key]!;
  }
  if (overrides.hraPaid !== undefined && !opts.hasQuarter) earning.hraPaid = overrides.hraPaid;
  for (const key of ["pt", "incomeTax", "water"] as const) {
    if (overrides[key] !== undefined) deduction[key] = overrides[key]!;
  }
  if (overrides.cpf !== undefined) {
    deduction.cpf = overrides.cpf;
    gr.cpfManualOverride = true;
  }
  // A typed rent stands only while the same quarter is still assigned (the server clears the flag otherwise).
  if (overrides.quarterRent !== undefined && opts.hasQuarter && draftGr.quarterRentManualOverride === true) {
    deduction.quarterRent = overrides.quarterRent;
    gr.quarterRentManualOverride = true;
    gr.quarterRent = overrides.quarterRent;
  }

  gr.earningPaidOverrides = Object.keys(earning).length ? earning : undefined;
  gr.deductionPaidOverrides = Object.keys(deduction).length ? deduction : undefined;
  // deductionDefaults carry the manual amounts the calculation reads for flagged lines.
  const defaults = { ...(fresh.deductionDefaults ?? {}) } as Record<string, number>;
  for (const key of ["cpf", "hpl", "eol", "electricity", "quarterRent"] as const) {
    if (deduction[key] !== undefined) defaults[key] = deduction[key];
  }
  gr.deductionDefaults = defaults;
  gr.masterOverrides = Object.keys(overrides).length ? overrides : undefined;
  gr.draftModel = DRAFT_MODEL_VERSION;
  return gr as GovRecalcPayload;
}

/** Which sheet lines carry a one-month override (for highlighting), with the master value they replace. */
export function overrideHintsForRow(row: { govRecalc?: unknown; masterCurrent?: unknown }): Partial<Record<string, { key: MasterOverrideKey; master: number | null }>> {
  const overrides = readMasterOverrides(row.govRecalc);
  const current = asRecord(row.masterCurrent) as MasterValues | null;
  const out: Partial<Record<string, { key: MasterOverrideKey; master: number | null }>> = {};
  for (const key of Object.keys(overrides) as MasterOverrideKey[]) {
    const master =
      key === "grossBasic" ? current?.grossBasic
      : key === "transportPaid" ? current?.transport
      : key === "pt" || key === "incomeTax" || key === "water" || key === "quarterRent" ? current?.[key]
      : undefined;
    out[sheetKeyForMasterOverride(key)] = { key, master: master ?? null };
  }
  return out;
}

/** Remove one master override from a govRecalc (back to the master value), including its sheet freeze. */
export function clearMasterOverride(gr: GovRecalcPayload, key: MasterOverrideKey, masterCurrent: MasterValues | null): GovRecalcPayload {
  const overrides = { ...readMasterOverrides(gr) };
  delete overrides[key];
  const next: Record<string, unknown> = { ...gr, masterOverrides: Object.keys(overrides).length ? overrides : undefined };
  const sheetKey = sheetKeyForMasterOverride(key);
  const earning = withoutKeys(asRecord(gr.earningPaidOverrides) ?? {}, [sheetKey]);
  const deduction = withoutKeys(asRecord(gr.deductionPaidOverrides) ?? {}, [sheetKey]);
  next.earningPaidOverrides = Object.keys(earning).length ? earning : undefined;
  next.deductionPaidOverrides = Object.keys(deduction).length ? deduction : undefined;
  if (key === "grossBasic" && masterCurrent) next.grossBasic = masterCurrent.grossBasic;
  if (key === "cpf") next.cpfManualOverride = false;
  if (key === "quarterRent") {
    next.quarterRentManualOverride = false;
    if (masterCurrent) next.quarterRent = masterCurrent.quarterRent;
  }
  const defaults = { ...(gr.deductionDefaults ?? {}) } as Record<string, number>;
  if (masterCurrent && (key === "pt" || key === "incomeTax" || key === "water" || key === "quarterRent")) {
    defaults[key] = masterCurrent[key];
  }
  next.deductionDefaults = defaults;
  return next as GovRecalcPayload;
}

/** Record a typed master-owned value as a one-month override. */
export function setMasterOverride(gr: GovRecalcPayload, key: MasterOverrideKey, value: number): GovRecalcPayload {
  return {
    ...gr,
    masterOverrides: { ...readMasterOverrides(gr), [key]: Math.max(0, roundMoney(value)) },
  } as GovRecalcPayload;
}
