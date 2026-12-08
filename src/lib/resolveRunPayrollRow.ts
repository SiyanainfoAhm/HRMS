/**
 * Resolve a Run Payroll API row into the editable government/private shape.
 * Ensures governmentMonthly is computed when the API returns zero stubs.
 */
import { roundMoney, sumMoney } from "./money";
import { applyAutoArrearsToGovernmentMonthly } from "@/lib/payrollArrearCalc";
import {
  runGovernmentPayrollCompute,
  type GovRecalcPayload,
} from "@/lib/govRunPayrollCompute";
import {
  deserializePayrollDraftEmployee,
  keysToCamelDeep,
  normalizeDraftEmployeeApiRow,
  type DraftEmployeeApiRow,
} from "@/lib/deserializePayrollDraftEmployee";
import {
  recalculateGovernmentSheetTotals,
  SHEET_DEDUCTION_KEYS,
  SHEET_EARNING_KEYS,
  applyFrozenSheetOverridesToComputed,
} from "@/lib/runPayrollSheetEdit";
import type { PayrollFieldDefinition } from "@/lib/payrollFieldTypes";
import { hasOwn } from "@/lib/effectivePayrollValue";
import type { ElectricityTariffConfig } from "@/lib/electricityTariffCalculation";
import { calculateNightAllowanceAmount } from "@/lib/nightAllowanceCalculation";
import { freshPayrollLeaveDefaults, payrollPeriodKey } from "@/lib/payrollPeriodIsolation";
import {
  DRAFT_MODEL_VERSION,
  draftBaseline,
  ignoredOldTypedValues,
  masterChangeForRow,
  masterValuesFrom,
  rebaseDraftGovRecalc,
  type MasterChange,
  type MasterValues,
} from "@/lib/payrollDraftMasterSync";

export type RunPayrollRowLike = Record<string, unknown> & {
  employeeUserId: string;
  payrollMode?: string;
  payDays?: number;
  rawPayDays?: number;
  /** Deactivation (leaving) date from Payroll Master, "YYYY-MM-DD"; pay days stop on this day. */
  dateOfLeaving?: string | null;
  grossPay?: number;
  netPay?: number;
  deductions?: number;
  governmentMonthly?: unknown;
  govRecalc?: GovRecalcPayload | null;
};

export type ResolveRunPayrollRowContext = {
  denom: number;
  runYear: number;
  runMonth: number;
  payrollConfig: unknown;
  alreadyRun: boolean;
  draftDirty: boolean;
  /** Keep local sheet edits (audit mode) instead of reloading API values. */
  preserveEdits?: boolean;
  cached?: RunPayrollRowLike | null;
  cachedPeriodKey?: string | null;
  draftStored?: DraftEmployeeApiRow | Record<string, unknown> | null;
};

function arrearSnapshotFromRow(row: RunPayrollRowLike) {
  return {
    daArrear: row.daArrear as number | undefined,
    transportArrear: row.transportArrear as number | undefined,
    cpfArrear: row.cpfArrear as number | undefined,
    grossArrear: row.grossArrear as number | undefined,
    netArrear: row.netArrear as number | undefined,
  };
}

function computeGovernmentRow(
  r: RunPayrollRowLike,
  denom: number,
  runYear: number,
  runMonth: number,
  payrollConfig: unknown,
): RunPayrollRowLike {
  const base: RunPayrollRowLike = {
    ...r,
    grossMonthly:
      r.grossMonthly ??
      roundMoney((Number(r.grossPay || 0) * denom) / (Number(r.payDays || r.rawPayDays || 1) || 1)),
    grossPay: Number(r.grossPay ?? 0),
    netPay: Number(r.netPay ?? 0),
    pfEmployee: Number(r.pfEmployee ?? 0),
    pfEmployer: Number(r.pfEmployer ?? 0),
    esicEmployee: Number(r.esicEmployee ?? 0),
    esicEmployer: Number(r.esicEmployer ?? 0),
    profTax: Number(r.profTax ?? 0),
    deductions: Number(r.deductions ?? 0),
    takeHome: Number(r.takeHome ?? 0),
    ctc: Number(r.ctc ?? 0),
    incentive: r.incentive ?? 0,
    prBonus: r.prBonus ?? 0,
    reimbursement: r.reimbursement ?? 0,
    tds: r.tds ?? 0,
    ctcBase: r.ctcBase ?? r.ctc,
    payrollMode: r.payrollMode,
    governmentMonthly: r.governmentMonthly ?? null,
    govRecalc: r.govRecalc,
    bankAccountNumber: r.bankAccountNumber ?? null,
    bankName: r.bankName ?? null,
  };

  if (r.payrollMode === "government" && r.govRecalc) {
    const refDefaults = freshPayrollLeaveDefaults(runYear, runMonth);
    const gm0 = r.governmentMonthly as Record<string, unknown> | null | undefined;
    base.govRecalc = {
      ...r.govRecalc,
      hplDays: r.govRecalc.hplDays ?? Number(gm0?.hplDays ?? 0),
      eolDays: r.govRecalc.eolDays ?? Number(gm0?.eolDays ?? 0),
      leaveRemarks:
        r.govRecalc.leaveRemarks ??
        (typeof gm0?.leaveRemarks === "string" ? gm0.leaveRemarks : null) ??
        (typeof gm0?.leave_remarks === "string" ? gm0.leave_remarks : "") ??
        "",
      eolReferenceMonth: r.govRecalc.eolReferenceMonth ?? Number(gm0?.eolReferenceMonth ?? refDefaults.eolReferenceMonth),
      eolReferenceYear: r.govRecalc.eolReferenceYear ?? Number(gm0?.eolReferenceYear ?? refDefaults.eolReferenceYear),
      hplReferenceMonth: r.govRecalc.hplReferenceMonth ?? Number(gm0?.hplReferenceMonth ?? refDefaults.hplReferenceMonth),
      hplReferenceYear: r.govRecalc.hplReferenceYear ?? Number(gm0?.hplReferenceYear ?? refDefaults.hplReferenceYear),
      electricityUnitsConsumed:
        r.govRecalc.electricityUnitsConsumed ?? Number(gm0?.electricityUnitsConsumed ?? 0),
      nightHours: r.govRecalc.nightHours ?? Number(gm0?.nightHours ?? 0),
      nightAllowanceRate: r.govRecalc.nightAllowanceRate ?? Number(gm0?.nightAllowanceRate ?? 0),
      nightAllowanceRateBasis:
        r.govRecalc.nightAllowanceRateBasis ?? (gm0?.nightAllowanceRateBasis === "duty" ? "duty" : undefined),
      nightAllowanceSlabNo: r.govRecalc.nightAllowanceSlabNo ?? null,
      nightAllowanceWarning:
        r.govRecalc.nightAllowanceWarning ??
        (typeof gm0?.nightAllowanceWarning === "string" ? gm0.nightAllowanceWarning : undefined),
    };
  }

  if (r.payrollMode === "government" && base.govRecalc && !hasUsableGovernmentMonthly(base.governmentMonthly)) {
    const gr = base.govRecalc as GovRecalcPayload;
    const dim = Math.max(1, Math.floor(Number(denom) || 30));
    const payDays = Number(r.payDays ?? dim);
    const { comp, capped, unpaidDays } = runGovernmentPayrollCompute(gr, {
      daysInMonth: dim,
      payDays,
      payrollConfig: payrollConfig as never,
      runYear,
      runMonth,
      governmentMonthly: (base.governmentMonthly as Record<string, unknown> | null) ?? null,
    });
    const withArrear = applyAutoArrearsToGovernmentMonthly(comp, arrearSnapshotFromRow(r));
    const fieldDefs = (payrollConfig as { fields?: PayrollFieldDefinition[] } | null | undefined)?.fields;
    const frozenSheet = applyFrozenSheetOverridesToComputed(
      gr,
      withArrear as unknown as Record<string, unknown>,
      fieldDefs,
    );
    // Incentive / PR bonus / reimbursement are payable lines: they belong inside
    // Gross and Net exactly as on the Run Payroll screen, not added on afterwards.
    const frozen = recalculateGovernmentSheetTotals(
      {
        ...frozenSheet,
        incentive: Number(r.incentive) || 0,
        prBonus: Number(r.prBonus) || 0,
        reimbursement: Number(r.reimbursement) || 0,
      },
      fieldDefs,
    );
    base.governmentMonthly = frozen;
    // The derived arrear lines (CPF Arr depends on CPF membership) are read from the row first: keep them equal.
    base.grossArrear = Number(frozen.grossArrear ?? withArrear.grossArrear) || 0;
    base.cpfArrear = Number(frozen.cpfArrear ?? withArrear.cpfArrear) || 0;
    base.netArrear = Number(frozen.netArrear ?? withArrear.netArrear) || 0;
    base.grossMonthly = gr.grossBasic;
    base.grossPay = Number(frozen.totalEarnings) || 0;
    base.deductions = Number(frozen.totalDeductions) || 0;
    base.netPay = Number(frozen.netSalary) || 0;
    base.payDays = capped;
    base.unpaidLeaveDays = unpaidDays;
    base.arrearLineIds = Array.isArray(r.arrearLineIds)
      ? r.arrearLineIds
      : Array.isArray(r.arrearLines)
        ? (r.arrearLines as Array<{ id?: string }>).map((line) => line?.id).filter(Boolean)
        : [];
    base.arrearLines = Array.isArray(r.arrearLines) ? r.arrearLines : [];
    const ded = (frozen.deductions ?? withArrear.deductions) as {
      incomeTax: number;
      pt: number;
      cpf: number;
      daCpf: number;
      vpf: number;
    };
    base.tds = ded.incomeTax;
    base.profTax = ded.pt;
    base.pfEmployee = sumMoney(ded.cpf, ded.daCpf, ded.vpf);
    base.takeHome = Number(frozen.netSalary) || 0;
  }

  return base;
}

/** True when governmentMonthly looks like a real computed snapshot (not empty/missing). */
export function hasUsableGovernmentMonthly(gm: unknown): boolean {
  if (!gm || typeof gm !== "object") return false;
  const rec = gm as Record<string, unknown>;
  if ("totalEarnings" in rec || "total_earnings" in rec) {
    return Number.isFinite(Number(rec.totalEarnings ?? rec.total_earnings));
  }
  if ("basicPaid" in rec || "basic_paid" in rec) {
    return Number.isFinite(Number(rec.basicPaid ?? rec.basic_paid));
  }
  return false;
}

/** A saved units input must be recalculated, not treated as a frozen bill. */
function draftContainsElectricityUnits(draft: DraftEmployeeApiRow): boolean {
  const payload = (draft.rowPayload ?? draft.row_payload) as Record<string, unknown> | null | undefined;
  if (!payload || typeof payload !== "object") return false;
  const gr = (payload.govRecalc ?? payload.gov_recalc) as Record<string, unknown> | null | undefined;
  const gm = (payload.governmentMonthly ?? payload.government_monthly) as Record<string, unknown> | null | undefined;
  return Boolean(
    (gr && (
      Object.prototype.hasOwnProperty.call(gr, "electricityUnitsConsumed") ||
      Object.prototype.hasOwnProperty.call(gr, "electricity_units_consumed")
    )) ||
      (gm && (
        Object.prototype.hasOwnProperty.call(gm, "electricityUnitsConsumed") ||
        Object.prototype.hasOwnProperty.call(gm, "electricity_units_consumed")
      )),
  );
}

function savedDraftElectricityMode(draft: DraftEmployeeApiRow): "unit_based" | "manual_fixed" | undefined {
  const rawPayload = (draft.rowPayload ?? draft.row_payload) as Record<string, unknown> | null | undefined;
  if (!rawPayload || typeof rawPayload !== "object") return undefined;
  const payload = keysToCamelDeep(rawPayload) as Record<string, unknown>;
  const gm = (payload.governmentMonthly ?? payload.government_monthly ?? {}) as Record<string, unknown>;
  const gr = (payload.govRecalc ?? payload.gov_recalc ?? {}) as Record<string, unknown>;
  const bill = (gm.electricityBill ?? gm.electricity_bill ?? gr.electricityBill ?? gr.electricity_bill ?? {}) as Record<string, unknown>;
  // The saved monthly bill owns its calculation mode; Master mode only seeds a
  // new draft and must not turn a unit-based month into a fixed deduction.
  const mode = bill.mode ?? gm.electricityMode ?? gr.electricityMode;
  return mode === "unit_based" || mode === "manual_fixed" ? mode : undefined;
}

function overlayAuthoritativeQuarterContext(
  saved: RunPayrollRowLike,
  calculated: RunPayrollRowLike,
  payrollConfig: unknown,
): RunPayrollRowLike {
  const hasQuarter = Boolean(calculated.hasQuarter ?? calculated.govRecalc?.hasQuarter);
  const calculatedGm = (calculated.governmentMonthly ?? {}) as Record<string, unknown>;
  const savedGm = (saved.governmentMonthly ?? {}) as Record<string, unknown>;
  const calculatedDeductions = (calculatedGm.deductions ?? {}) as Record<string, unknown>;
  const savedDeductions = (savedGm.deductions ?? {}) as Record<string, unknown>;
  const quarterRent = hasQuarter ? Number(calculatedDeductions.quarterRent ?? calculated.govRecalc?.quarterRent ?? 0) : 0;
  const gm = {
    ...savedGm,
    hraActual: hasQuarter ? 0 : Number(calculatedGm.hraActual ?? 0),
    hraPaid: hasQuarter ? 0 : Number(calculatedGm.hraPaid ?? 0),
    hasQuarter,
    quarterId: hasQuarter ? calculated.quarterId ?? calculatedGm.quarterId ?? calculated.govRecalc?.quarterId ?? null : null,
    quarterName: hasQuarter ? calculated.quarterName ?? calculatedGm.quarterName ?? calculated.govRecalc?.quarterName ?? null : null,
    quarterType: hasQuarter ? calculated.quarterType ?? calculatedGm.quarterType ?? calculated.govRecalc?.quarterType ?? null : null,
    quarterTypeId: hasQuarter ? calculated.quarterTypeId ?? calculatedGm.quarterTypeId ?? null : null,
    quarterRent,
    quarter_rent: quarterRent,
    deductions: { ...savedDeductions, quarterRent },
  };
  const sourceGr: GovRecalcPayload = saved.govRecalc ?? calculated.govRecalc!;
  const { hraPaid: _staleHraOverride, ...earningsOverrides } = sourceGr.earningPaidOverrides ?? {};
  const { quarterRent: _staleRentOverride, ...deductionOverrides } = sourceGr.deductionPaidOverrides ?? {};
  const gr: GovRecalcPayload = {
    ...sourceGr,
    hasQuarter,
    quarterId: hasQuarter ? (calculated.quarterId as string | null | undefined) : null,
    quarterName: hasQuarter ? (calculated.quarterName as string | null | undefined) : null,
    quarterType: hasQuarter ? (calculated.quarterType as string | null | undefined) : null,
    quarterTypeId: hasQuarter ? (calculated.quarterTypeId as string | null | undefined) : null,
    quarterRent,
    quarterRentManualOverride: false,
    earningPaidOverrides: earningsOverrides,
    deductionPaidOverrides: deductionOverrides,
    deductionDefaults: { ...sourceGr.deductionDefaults, quarterRent },
  };
  const fields = (payrollConfig as { fields?: PayrollFieldDefinition[] } | null | undefined)?.fields;
  const totals = recalculateGovernmentSheetTotals(gm, fields);
  const grossPay = Number(totals.totalEarnings ?? 0);
  const deductions = Number(totals.totalDeductions ?? 0);
  const netPay = Number(totals.netSalary ?? 0);
  return {
    ...saved,
    hasQuarter,
    quarterAssigned: hasQuarter,
    quarterId: hasQuarter ? calculated.quarterId ?? calculatedGm.quarterId ?? calculated.govRecalc?.quarterId ?? null : null,
    quarterName: hasQuarter ? calculated.quarterName ?? calculatedGm.quarterName ?? calculated.govRecalc?.quarterName ?? null : null,
    quarterType: hasQuarter ? calculated.quarterType ?? calculatedGm.quarterType ?? calculated.govRecalc?.quarterType ?? null : null,
    quarterTypeId: hasQuarter ? calculated.quarterTypeId ?? calculatedGm.quarterTypeId ?? null : null,
    quarterRent,
    govRecalc: gr,
    governmentMonthly: totals,
    grossPay,
    deductions,
    netPay,
    // Net already contains the named side-panel payments (sheet totals).
    takeHome: netPay,
  };
}

/**
 * Canonical resolve priority:
 * 1. Unsaved edit cache when dirty
 * 2. Saved draft row_payload overlay
 * 3. Calculated row with governmentMonthly computed when missing
 */
function resolveRunPayrollRowInner(
  r: RunPayrollRowLike,
  ctx: ResolveRunPayrollRowContext,
): RunPayrollRowLike {
  const uid = String(r.employeeUserId ?? "");
  const selectedPeriodKey = payrollPeriodKey(ctx.runYear, ctx.runMonth);
  const cachedForSelectedPeriod = ctx.cached && ctx.cachedPeriodKey === selectedPeriodKey ? ctx.cached : null;
  // A dirty flag is period-wide. It must not make every cached employee row
  // authoritative when only one row was edited; callers explicitly identify
  // the row whose in-memory edit must win.
  const preserveEdits = Boolean(ctx.preserveEdits);
  if (preserveEdits && cachedForSelectedPeriod && String(cachedForSelectedPeriod.employeeUserId) === uid) {
    return cachedForSelectedPeriod;
  }

  const draftEmp = !ctx.alreadyRun ? normalizeDraftEmployeeApiRow(ctx.draftStored, uid) : null;
  if (draftEmp && r.payrollMode === "government" && r.govRecalc) {
    // Drafts always follow the current Payroll Master: master values from `r`, run inputs and explicit
    // one-month overrides from the draft, then the normal full calculation.
    return computeGovernmentRow(rebaseDraftRowOnMaster(draftEmp, r, ctx), ctx.denom, ctx.runYear, ctx.runMonth, ctx.payrollConfig);
  }
  if (draftEmp) {
    let overlaid = deserializePayrollDraftEmployee(draftEmp, r as Record<string, unknown>) as RunPayrollRowLike;
    if (
      overlaid.payrollMode === "government" &&
      Number(overlaid.quarterContextVersion) !== 1 &&
      ("hasQuarter" in r || r.govRecalc?.hasQuarter !== undefined)
    ) {
      const calculatedQuarterRow = computeGovernmentRow(
        { ...r, governmentMonthly: null },
        ctx.denom,
        ctx.runYear,
        ctx.runMonth,
        ctx.payrollConfig,
      );
      overlaid = overlayAuthoritativeQuarterContext(overlaid, calculatedQuarterRow, ctx.payrollConfig);
    }
    // Electricity units are an input, while the deduction is a derived value.
    // A draft can contain an older browser-calculated bill, so recompute rows
    // that explicitly saved units with the tariff returned for this preview.
    if (
      overlaid.payrollMode === "government" &&
      overlaid.govRecalc &&
      draftContainsElectricityUnits(draftEmp)
    ) {
      const configuredTariff = (ctx.payrollConfig as { electricityTariff?: ElectricityTariffConfig | null } | null)?.electricityTariff;
      const masterRecalc = r.govRecalc;
      const savedMonthly = (overlaid.governmentMonthly ?? {}) as Record<string, unknown>;
      const savedElectricityDeductions = (savedMonthly.deductions ?? {}) as Record<string, unknown>;
      const savedElectricityAmount = Number(
        savedElectricityDeductions.electricity ?? savedMonthly.electricityTotal ?? savedMonthly.electricity_total ?? 0,
      );
      const savedUnits = Number(
        overlaid.govRecalc.electricityUnitsConsumed ?? savedMonthly.electricityUnitsConsumed ?? 0,
      );
      const inferUnitBased = savedUnits > 0
        && savedElectricityAmount === 0
        && overlaid.govRecalc.electricityManualOverride !== true
        && (masterRecalc?.electricityApplicable ?? overlaid.govRecalc.electricityApplicable) !== false;
      const savedMode = savedDraftElectricityMode(draftEmp);
      const freshRow = {
        ...overlaid,
        // Rebuild the derived monthly snapshot from current master/config and
        // saved monthly inputs; the draft's cached totals may predate its tariff.
        governmentMonthly: null,
        govRecalc: {
          ...overlaid.govRecalc,
          // Monthly drafts own consumption, while tariff and applicability are
          // rehydrated from the current period/master response.
          electricityTariff: configuredTariff ?? masterRecalc?.electricityTariff ?? null,
          electricityApplicable: masterRecalc?.electricityApplicable ?? overlaid.govRecalc.electricityApplicable,
          electricityMode: inferUnitBased ? "unit_based" : savedMode ?? overlaid.govRecalc.electricityMode ?? masterRecalc?.electricityMode,
        },
      };
      return computeGovernmentRow(freshRow, ctx.denom, ctx.runYear, ctx.runMonth, ctx.payrollConfig);
    }
    if (
      overlaid.payrollMode === "government" &&
      !hasUsableGovernmentMonthly(overlaid.governmentMonthly) &&
      overlaid.govRecalc
    ) {
      return computeGovernmentRow(overlaid, ctx.denom, ctx.runYear, ctx.runMonth, ctx.payrollConfig);
    }
    return overlaid;
  }

  if (preserveEdits && !ctx.alreadyRun && cachedForSelectedPeriod && String(cachedForSelectedPeriod.employeeUserId) === uid) {
    return cachedForSelectedPeriod;
  }

  return computeGovernmentRow(r, ctx.denom, ctx.runYear, ctx.runMonth, ctx.payrollConfig);
}

/** Detect zero-stub API government rows that must not be persisted as drafts. */
export function isZeroStubPayrollRow(row: RunPayrollRowLike): boolean {
  if (row.payrollMode !== "government") return false;
  if (hasUsableGovernmentMonthly(row.governmentMonthly)) return false;
  const gross = Number(row.grossPay ?? 0);
  const net = Number(row.netPay ?? 0);
  const ded = Number(row.deductions ?? 0);
  return gross === 0 && net === 0 && ded === 0 && Boolean(row.govRecalc);
}

/**
 * Open (not generated) months are always duty-based: a draft saved before the per-duty
 * rate (no basis, or 'hour' with the table rate such as 28.85 applied per hour) is moved to
 * basis 'duty' with the rate re-resolved from the active slab for the employee's pay level
 * and period (the fresh API row carries it). A row already on 'duty' whose rate is exactly
 * 8x the slab rate (saved while the slabs were 8x too high) is corrected the same way.
 * The basis alone decides this, never a rate threshold. Typed hours and a typed NDA amount are kept; only a
 * computed (non-override) amount can change, and gross/net move by exactly that delta.
 * Generated/finalized months are never passed through here (ctx.alreadyRun).
 */
export function ensureOpenRowNightAllowanceDuty(result: RunPayrollRowLike, fresh: RunPayrollRowLike): RunPayrollRowLike {
  if (result.payrollMode !== "government" || !result.govRecalc) return result;
  const gr = result.govRecalc;
  const freshGr = fresh.govRecalc;
  const freshRate = Number(freshGr?.nightAllowanceRate) || 0;
  if (freshGr?.nightAllowanceRateBasis !== "duty" || freshRate <= 0) return result; // no slab: keep stored values
  const stale8x = gr.nightAllowanceRateBasis === "duty" && Math.abs((Number(gr.nightAllowanceRate) || 0) - 8 * freshRate) < 0.005;
  if (gr.nightAllowanceRateBasis === "duty" && !stale8x) return result;

  const gm = (result.governmentMonthly ?? {}) as Record<string, unknown>;
  const hours = Math.max(0, Number(gr.nightHours ?? gm.nightHours ?? 0) || 0);
  const manual = Boolean(gr.nightAllowanceManualOverride ?? gm.nightAllowanceManualOverride);
  const nextGr = {
    ...gr,
    nightAllowanceRate: freshRate,
    nightAllowanceRateBasis: "duty" as const,
    nightAllowanceSlabNo: freshGr.nightAllowanceSlabNo ?? null,
    nightAllowanceWarning: freshGr.nightAllowanceWarning ?? undefined,
  };
  const nextGm: Record<string, unknown> = {
    ...gm,
    nightAllowanceRate: freshRate,
    nightAllowanceRateBasis: "duty",
    nightAllowanceSlabNo: freshGr.nightAllowanceSlabNo ?? null,
  };
  let out: RunPayrollRowLike = { ...result, govRecalc: nextGr, governmentMonthly: nextGm };

  const oldAmount = Number(gm.nightAllowancePaid ?? 0) || 0;
  const eligible = gm.nightAllowanceEligible !== false;
  const newAmount = manual || !eligible ? oldAmount : calculateNightAllowanceAmount(hours, freshRate, "duty");
  const delta = newAmount - oldAmount;
  if (hours > 0 && Math.abs(delta) > 0.0001) {
    const totalEarnings = (Number(gm.totalEarnings) || 0) + delta;
    const netSalary = (Number(gm.netSalary) || 0) + delta;
    Object.assign(nextGm, {
      nightAllowancePaid: newAmount,
      nightAllowanceAmount: newAmount,
      nightAllowanceActual: newAmount,
      totalEarnings,
      netSalary,
    });
    out = {
      ...out,
      grossPay: (Number(out.grossPay) || 0) + delta,
      netPay: (Number(out.netPay) || 0) + delta,
      takeHome: (Number(out.takeHome) || 0) + delta,
    };
  }
  return out;
}

/** Row-level values a saved draft keeps (run inputs); everything else comes from the current calculated row. */
const DRAFT_ROW_INPUT_KEYS = [
  "payDays", "rawPayDays", "unpaidLeaveDays", "incentive", "prBonus", "reimbursement",
  "daArrear", "transportArrear", "arrearLineIds", "arrearLines",
] as const;

/**
 * A saved draft row rebuilt on the current master: the fresh API row `r` (current Payroll Master, quarter,
 * tariff) with the draft's run inputs and explicit overrides, `governmentMonthly: null` so it is recalculated.
 */
export function rebaseDraftRowOnMaster(
  draftEmp: DraftEmployeeApiRow,
  r: RunPayrollRowLike,
  ctx: Pick<ResolveRunPayrollRowContext, "payrollConfig">,
): RunPayrollRowLike {
  const overlaid = deserializePayrollDraftEmployee(draftEmp, r as Record<string, unknown>) as RunPayrollRowLike;
  const payload = keysToCamelDeep(draftEmp.rowPayload ?? draftEmp.row_payload ?? {}) as Record<string, unknown>;
  const draftGr = ((payload.govRecalc ?? {}) as Record<string, unknown>) ?? {};
  const savedGm = ((payload.governmentMonthly ?? {}) as Record<string, unknown>) ?? {};
  const savedDeductions = (savedGm.deductions ?? null) as Record<string, unknown> | null;
  let masterRecalc = r.govRecalc!;
  let freshRow: RunPayrollRowLike = r;
  let hasQuarter = Boolean(r.hasQuarter ?? masterRecalc.hasQuarter);

  // Quarter context: the server re-reads the live quarter assignment on every draft load and save
  // (quarterContextVersion 1). When that disagrees with this preview response (fetched earlier), the
  // server-synced assignment wins, as before; otherwise the preview's current context is used.
  if (Number(payload.quarterContextVersion) === 1) {
    const syncedHas = Boolean(payload.hasQuarter ?? savedGm.hasQuarter ?? draftGr.hasQuarter);
    const syncedId = (payload.quarterId ?? savedGm.quarterId ?? draftGr.quarterId ?? null) as string | null;
    const freshId = (r.quarterId ?? masterRecalc.quarterId ?? null) as string | null;
    if (syncedHas !== hasQuarter || (syncedHas && syncedId != null && freshId != null && String(syncedId) !== String(freshId))) {
      const rent = syncedHas
        ? Number(draftGr.quarterRent ?? savedGm.quarterRent ?? (savedDeductions?.quarterRent as number | undefined) ?? 0) || 0
        : 0;
      const pick = (k: string) => (syncedHas ? (payload[k] ?? savedGm[k] ?? draftGr[k] ?? null) : null);
      hasQuarter = syncedHas;
      masterRecalc = {
        ...masterRecalc,
        hasQuarter: syncedHas,
        quarterId: pick("quarterId") as string | null,
        quarterName: pick("quarterName") as string | null,
        quarterType: pick("quarterType") as string | null,
        quarterTypeId: pick("quarterTypeId") as string | null,
        quarterRent: rent,
        deductionDefaults: { ...masterRecalc.deductionDefaults, quarterRent: rent },
      };
      freshRow = {
        ...r,
        hasQuarter: syncedHas,
        quarterAssigned: syncedHas,
        quarterId: pick("quarterId"),
        quarterName: pick("quarterName"),
        quarterType: pick("quarterType"),
        quarterTypeId: pick("quarterTypeId"),
        quarterRent: rent,
        govRecalc: masterRecalc,
      };
    }
  }

  // Electricity mode: the saved monthly bill owns it (same rule as before); tariff/applicability are current.
  const savedUnits = Number(draftGr.electricityUnitsConsumed ?? savedGm.electricityUnitsConsumed ?? 0) || 0;
  const savedElectricity = Number(savedDeductions?.electricity ?? savedGm.electricityTotal ?? 0) || 0;
  const inferUnitBased = savedUnits > 0 && savedElectricity === 0
    && draftGr.electricityManualOverride !== true && masterRecalc.electricityApplicable !== false;
  const savedMode = savedDraftElectricityMode(draftEmp);
  const electricityMode = inferUnitBased
    ? "unit_based"
    : savedMode ?? (draftGr.electricityMode === "unit_based" || draftGr.electricityMode === "manual_fixed"
      ? draftGr.electricityMode
      : undefined);

  const govRecalc = rebaseDraftGovRecalc(masterRecalc, draftGr, { savedDeductions, electricityMode, hasQuarter });
  const configuredTariff = (ctx.payrollConfig as { electricityTariff?: ElectricityTariffConfig | null } | null)?.electricityTariff;
  govRecalc.electricityTariff = configuredTariff ?? masterRecalc.electricityTariff ?? null;
  if (draftGr.leaveRemarks === undefined && typeof overlaid.govRecalc?.leaveRemarks === "string") {
    govRecalc.leaveRemarks = overlaid.govRecalc.leaveRemarks;
  }

  const row: RunPayrollRowLike = { ...freshRow, governmentMonthly: null, govRecalc };
  for (const key of DRAFT_ROW_INPUT_KEYS) {
    const v = (overlaid as Record<string, unknown>)[key];
    if (v !== undefined && v !== null) (row as Record<string, unknown>)[key] = v;
  }
  capDraftPayDaysAtLeavingDate(row, r);
  row.grossMonthly = govRecalc.grossBasic;
  return row;
}

/**
 * An employee deactivated in Payroll Master after this month's draft was saved: the draft still holds the full
 * month's pay days, but the server now counts days only up to the deactivation date. When the server's calendar
 * days (rawPayDays) are fewer than the draft's, the draft's pay days are cut by the difference (leave days already
 * typed stay deducted). Once saved, rawPayDays match, so pay days typed afterwards are kept as entered.
 */
export function capDraftPayDaysAtLeavingDate(row: RunPayrollRowLike, fresh: RunPayrollRowLike): void {
  if (!fresh.dateOfLeaving) return;
  const freshRaw = Number(fresh.rawPayDays);
  const draftRaw = Number(row.rawPayDays ?? row.payDays);
  if (!Number.isFinite(freshRaw) || !Number.isFinite(draftRaw) || freshRaw >= draftRaw) return;
  const cut = draftRaw - freshRaw;
  const pay = Math.max(0, Math.min(freshRaw, Number(row.payDays ?? draftRaw) - cut));
  const unpaid = Number(row.unpaidLeaveDays);
  row.rawPayDays = freshRaw;
  row.payDays = pay;
  if (Number.isFinite(unpaid)) row.unpaidLeaveDays = unpaid + cut;
}

/** Banner entry for one saved draft row whose master values changed since the draft was saved (null otherwise). */
export function draftMasterChangeForRow(
  draftStored: DraftEmployeeApiRow | Record<string, unknown> | null | undefined,
  resolved: RunPayrollRowLike,
): MasterChange | null {
  const draftEmp = normalizeDraftEmployeeApiRow(draftStored, String(resolved.employeeUserId ?? ""));
  if (!draftEmp || !resolved.masterCurrent) return null;
  return masterChangeForRow(draftBaseline(draftEmp), resolved.masterCurrent as MasterValues, resolved.governmentMonthly, {
    employeeUserId: String(resolved.employeeUserId),
    employeeName: resolved.employeeName ?? resolved.employeeEmail,
    employeeCode: resolved.employeeCode,
  }, ignoredOldTypedValues(draftEmp, resolved.governmentMonthly));
}

export function resolveRunPayrollRow(r: RunPayrollRowLike, ctx: ResolveRunPayrollRowContext): RunPayrollRowLike {
  const result = resolveRunPayrollRowInner(r, ctx);
  if (ctx.alreadyRun) return result;
  const out = ensureOpenRowNightAllowanceDuty(result, r);
  if (out.payrollMode === "government" && r.govRecalc && !out.masterCurrent) {
    // The current master values (before any one-month override), for override hints and the draft baseline.
    const masterGm = out.govRecalc?.masterOverrides ? computeGovernmentRow({ ...r, governmentMonthly: null }, ctx.denom, ctx.runYear, ctx.runMonth, ctx.payrollConfig).governmentMonthly : out.governmentMonthly;
    // Quarter context as resolved for this row (a server-synced draft assignment can differ from an older preview).
    const rentTyped = out.govRecalc?.masterOverrides?.quarterRent !== undefined && out.govRecalc?.quarterRentManualOverride === true;
    const masterGr = { ...r.govRecalc, quarterRent: rentTyped ? r.govRecalc.quarterRent : out.govRecalc?.quarterRent ?? r.govRecalc.quarterRent };
    return {
      ...out,
      // Every open-month row is on the master-following model, so its first save is stored as such.
      govRecalc: out.govRecalc ? { ...out.govRecalc, draftModel: DRAFT_MODEL_VERSION } : out.govRecalc,
      masterCurrent: masterValuesFrom(masterGr, masterGm, Boolean(out.hasQuarter ?? out.govRecalc?.hasQuarter ?? r.hasQuarter ?? r.govRecalc.hasQuarter)),
    };
  }
  return out;
}
