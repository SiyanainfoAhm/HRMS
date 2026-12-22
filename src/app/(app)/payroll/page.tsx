"use client";

import { formatMoney } from "@/lib/money";
import { proportion, roundMoney, sumMoney } from "@/lib/money";
import { useSearchParams, useRouter } from "next/navigation";
import Link from "next/link";
import { useAuth } from "@/contexts/AuthContext";
import { FormEvent, useCallback, useEffect, useState, useRef, useMemo, Suspense } from "react";
import { useToast } from "@/components/ToastProvider";
import { dispatchHrmsChange, onHrmsChange } from "@/lib/hrmsChangeBus";
import { AppPageError } from "@/components/ui/AppPageError";
import { AppPageLoader } from "@/components/ui/AppPageLoader";
import { DatePickerField } from "@/components/ui/DatePickerField";
import { EmptyState } from "@/components/ui/EmptyState";
import { PageHeader } from "@/components/ui/PageHeader";
import { SelectField } from "@/components/ui/SelectField";
import { Button } from "@/components/ui/Button";
import { computePayrollFromGross, defaultSalaryBreakup } from "@/lib/payrollCalc";
import {
  computeGovernmentMonthlyPayroll,
  deriveTransportSlabFromLevel,
  GOVERNMENT_DEFAULT_CPF_RATE_ON_TOTAL_EARNINGS,
  type GovernmentDeductionDefaults,
  type GovernmentMonthlyComputed,
} from "@/lib/governmentPayroll";
import {
  DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS,
  normalizeTransportAllowanceSettings,
  type TransportAllowanceSettings,
} from "@/lib/transportAllowanceSettings";
import {
  masterAmountOr,
  masterRecordToDeductionDefaults,
  resolveMasterMedicalFixed,
} from "@/lib/masterRunPayrollMapping";
import {
  runGovernmentPayrollCompute,
  defaultGovRecalcReferencePeriod,
  type GovRecalcPayload,
} from "@/lib/govRunPayrollCompute";
import { govOptionalFromComputedMonthly } from "@/lib/govRunPayrollOptionalEarnings";
import { fetchReferenceSalary, referenceSalaryToEolHpl } from "@/lib/payrollReferenceSalary";
import {
  isSamePayrollReferencePeriod,
  referenceSalaryFromGovRecalc,
} from "@/lib/hplEolDeductions";
import { applyResolvedLeaveBasis, daysInMonthOf, leaveLineError, leaveLinesMismatch, type LeaveLine } from "@/lib/leaveDeductions";
import {
  applyGovernmentPayrollRowCompute,
  arrearSnapshotFromRow,
  ensureReferenceSalariesForRecompute,
  governmentRowFromCompute,
  type GovMonthlyWithArrear,
} from "@/lib/govRunRowCompute";
import { customRunFieldsForPreview, type PayrollConfig, type PayrollFieldDefinition } from "@/lib/payrollFieldTypes";
import { applyAutoArrearsToGovernmentMonthly, arrearChain, totalArrearsPaid } from "@/lib/payrollArrearCalc";
import {
  GovernmentRunPreviewTable,
  type GovernmentPreviewMonthly,
  type GovernmentRunPreviewRow,
} from "@/components/payroll/GovernmentRunPreviewTable";
import { PayrollPreviewToolbar } from "@/components/payroll/PayrollPreviewToolbar";
import { EmployeePayrollExportButton, type EmployeePayrollExportHandle } from "@/components/payroll/EmployeePayrollExportButton";
import { DownloadsMenu } from "@/components/payroll/DownloadsMenu";
import { PostPayrollReportsMenu } from "@/components/payroll/PostPayrollReportsMenu";
import { monthKey } from "@/lib/downloadsMenuModel";
import { PrivateRunPreviewCards } from "@/components/payroll/PrivateRunPreviewCards";
import { v as govPreviewV } from "@/components/payroll/payrollRunPreviewShared";
import { downloadPayrollRunWorkbook, type PayrollWorkbookStatus } from "@/lib/payrollRunWorkbook";
import {
  payrollDetailWorkbookFilename,
  payrollExtractWorkbookFilename,
} from "@/lib/payrollDownloadFilenames";
import {
  mapRowToBankLetterEmployee,
  validateBankLetterEmployees,
  type BankLetterEmployeeInput,
} from "@/lib/payrollBankLetter";
import {
  buildBankLetterExcelBlob,
  buildBankLetterPdfBlob,
  payrollBankLetterFilenameForFormat,
  triggerBlobDownload,
  type BankLetterExportFormat,
} from "@/lib/payrollBankLetterExport";
import {
  sumResolvedPayrollTotals,
  type DraftEmployeeApiRow,
} from "@/lib/deserializePayrollDraftEmployee";
import {
  draftMasterChangeForRow,
  isZeroStubPayrollRow,
  resolveRunPayrollRow,
  type RunPayrollRowLike,
} from "@/lib/resolveRunPayrollRow";
import { payrollPeriodKey, payrollRowCacheKey } from "@/lib/payrollPeriodIsolation";
import {
  clearSavedPayrollDraftMasks,
  ensureDraftSavedBeforeGenerate,
  hasUnsavedDraftEdits,
  markPayrollDraftFieldEdited,
  rowsForPayrollDraftSave,
  snapshotPayrollDraftMasks,
} from "@/lib/payrollDraftPatch";
import {
  chooseLatestDraftForGenerate,
  describeExternalChanges,
  draftStoredMapFromEmployees,
  saveDraftWithConflictRetry,
  storedRowsByEmployee,
  type DraftEmployeeApi,
  type LatestDraft,
} from "@/lib/payrollDraftConflict";
import {
  applyGovernmentSheetMonetaryEdit,
  applyDeductionPaidOverridesToGm,
  applyFrozenSheetOverridesToComputed,
  clearDayDependentOverridesFromGovRecalc,
  clearNightAllowanceOverride,
  isGovernmentSheetMonetaryField,
  recalculateGovernmentSheetTotals,
  SHEET_DEDUCTION_KEYS,
  SHEET_EARNING_KEYS,
} from "@/lib/runPayrollSheetEdit";
import { hasOwn } from "@/lib/effectivePayrollValue";
import {
  baselineFromRow,
  CLEAR_MASTER_OVERRIDE_PREFIX,
  clearMasterOverride,
  MASTER_OVERRIDE_KEYS,
  masterOverrideKeyForField,
  setMasterOverride,
  withoutKeys,
  type MasterChange,
  type MasterOverrideKey,
  type MasterValues,
} from "@/lib/payrollDraftMasterSync";
import { DraftMasterChangeBanner } from "@/components/payroll/DraftMasterChangeBanner";
import { isAdminRole } from "@/lib/roles";
import { usePayrollEditLease } from "@/lib/usePayrollEditLease";
import {
  canShowAuditGeneratedAction,
  diffPayrollAuditSnapshots,
  formatAuditChangeLine,
  isGeneratedPayrollMonth,
  rowHasGeneratedPayrollId,
  snapshotGeneratedPayrollRow,
  type PayrollAuditChangedField,
  type PayrollAuditSnapshot,
} from "@/lib/payrollGeneratedAudit";
import { Download, FileText } from "lucide-react";
import { GovernmentPayslipPrint } from "@/components/payslip/GovernmentPayslipPrint";
import { AdminPayrollRemarksNote } from "@/components/payroll/AdminPayrollRemarksNote";
import type { GovernmentMonthlySlip } from "@/lib/governmentPayslipLayout";
import type { GovernmentLeavePayslipDisplay } from "@/lib/leaveBalancesCompute";
import { resolvePayslipDepartment, resolvePayslipDesignation } from "@/lib/payslipUserFields";
import {
  normalizeDigits,
  normalizeIfscInput,
  validateBankDetails,
} from "@/lib/employeeValidators";
import { Modal } from "@/components/ui/Modal";
import { PaginationControls } from "@/components/ui/PaginationControls";
import { useDebouncedValue } from "@/hooks/useDebouncedValue";
import { useRefocusSearch } from "@/hooks/useRefocusSearch";
import {
  buildPaginatedQuery,
  DEFAULT_PAGE_SIZE,
  emptyPaginationMeta,
  SEARCH_DEBOUNCE_MS,
  type PaginationMeta,
} from "@/lib/pagination";

type MasterGridRow = {
  employeeUserId: string;
  employeeName: string | null;
  employeeEmail: string;
  revision?: string;
  /** `private`: monthly gross salary. `government`: gross basic (pay level). */
  payrollMode: "private" | "government";
  governmentPayLevel: number | null;
  gross: number;
  ctc: number;
  pfEmp: number;
  pfEmpr: number;
  esicEmp: number;
  esicEmpr: number;
  pt: number;
  tds: number;
  /** Government income tax monthly default (mirrors `tds` in grid edits). */
  incomeTaxDefault: number;
  advanceBonus: number;
  takeHome: number;
  effectiveStartDate: string;
  pfEligible: boolean;
  esicEligible: boolean;
  basic: number;
  hra: number;
  medical: number;
  trans: number;
  lta: number;
  personal: number;
  /** Government structure (ignored when private). */
  daPercent: number;
  hraPercent: number;
  medicalFixed: number;
  cpfDefault: number;
  daCpfDefault: number;
  /** Monthly rupee defaults (government); mirrored on pay slip deduction side. */
  licDefault: number;
  messDefault: number;
  welfareDefault: number;
  vpfDefault: number;
  pfLoanDefault: number;
  postOfficeDefault: number;
  creditSocietyDefault: number;
  electricityDefault: number;
  waterDefault: number;
  loanRecoveryDefault: number;
  vehChargeDefault: number;
  otherDeductionDefault: number;
  hasQuarter: boolean;
  quarterRent: number;
  govTotalEarnings: number;
  govTransportPaid: number;
  govTransportSlabGroup: string;
  govEffectiveCpf: number;
  govNetSalary: number;
};

const PAYROLL_REVISION_CONFLICT = "Payroll was updated in another tab or session. Reload the latest values before saving.";
function offerPayrollConflictReload(hasUnsavedEdits = false): void {
  // Reloading throws away whatever is only on screen, so with unsaved edits do not offer it.
  if (hasUnsavedEdits) return;
  if (window.confirm(`${PAYROLL_REVISION_CONFLICT}\n\nOK: Reload latest values (discard unsaved edits).\nCancel: Review Changes (keep this screen and its unsaved edits).`)) {
    window.location.reload();
  }
}

/** Deduction/earning keys for Run Payroll sheet are defined in runPayrollSheetEdit.ts */

const MASTER_GOVT_DEDUCTION_DEFAULT_COLUMNS: { field: keyof MasterGridRow; label: string }[] = [
  { field: "licDefault", label: "LIC" },
  { field: "messDefault", label: "Mess" },
  { field: "welfareDefault", label: "Welf." },
  { field: "vpfDefault", label: "VPF" },
  { field: "postOfficeDefault", label: "P.O." },
  { field: "creditSocietyDefault", label: "Cr. soc." },
  { field: "electricityDefault", label: "Elec." },
  { field: "waterDefault", label: "Water" },
  { field: "loanRecoveryDefault", label: "Bank Rec." },
  { field: "otherDeductionDefault", label: "Oth." },
];

/**
 * Load, for every leave line that is not in the run month, that month's gross Basic, DA % (after revisions)
 * and calendar days. Lines of the run month use the run's own values and need no lookup.
 */
async function hydrateLeaveLines(
  employeeUserId: string,
  gr: GovRecalcPayload,
  runYear: number,
  runMonth: number,
): Promise<GovRecalcPayload> {
  const lines = gr.leaveLines ?? [];
  const cache = new Map<string, Promise<Awaited<ReturnType<typeof fetchReferenceSalary>> | null>>();
  const next = await Promise.all(
    lines.map(async (line) => {
      if (line.month === runMonth && line.year === runYear) return line;
      if (line.grossBasic != null && line.daPercent != null) return line;
      const key = `${line.year}-${line.month}`;
      if (!cache.has(key)) cache.set(key, fetchReferenceSalary(employeeUserId, line.year, line.month).catch(() => null));
      const ref = await cache.get(key)!;
      if (!ref) return { ...line, warning: "Could not load this month's Basic and DA rate; the run month's values are used." };
      return {
        ...line,
        grossBasic: ref.grossBasic,
        ...(ref.daPercent != null ? { daPercent: ref.daPercent } : {}),
        daysInMonth: ref.daysInMonth,
        warning: ref.warning,
      };
    }),
  );
  return { ...gr, leaveLines: next };
}

async function hydrateEolReferenceSalary(
  employeeUserId: string,
  gr: GovRecalcPayload,
  runYear: number,
  runMonth: number,
): Promise<GovRecalcPayload> {
  const refMonth = gr.eolReferenceMonth ?? runMonth;
  const refYear = gr.eolReferenceYear ?? runYear;
  try {
    const ref = await fetchReferenceSalary(employeeUserId, refYear, refMonth);
    return {
      ...gr,
      eolReferenceMonth: refMonth,
      eolReferenceYear: refYear,
      eolReferenceSalary: referenceSalaryToEolHpl(ref),
      eolReferenceDaysInMonth: ref.daysInMonth,
      eolReferenceWarning: ref.warning,
    };
  } catch {
    return gr;
  }
}

async function hydrateHplReferenceSalary(
  employeeUserId: string,
  gr: GovRecalcPayload,
  runYear: number,
  runMonth: number,
): Promise<GovRecalcPayload> {
  const refMonth = gr.hplReferenceMonth ?? runMonth;
  const refYear = gr.hplReferenceYear ?? runYear;
  try {
    const ref = await fetchReferenceSalary(employeeUserId, refYear, refMonth);
    return {
      ...gr,
      hplReferenceMonth: refMonth,
      hplReferenceYear: refYear,
      hplReferenceSalary: referenceSalaryToEolHpl(ref),
      hplReferenceDaysInMonth: ref.daysInMonth,
      hplReferenceWarning: ref.warning,
    };
  } catch {
    return gr;
  }
}

function govDeductionDefaultsFromMasterRow(row: MasterGridRow): GovernmentDeductionDefaults {
  return masterRecordToDeductionDefaults({
    incomeTaxDefault: row.incomeTaxDefault,
    tds: row.tds,
    pt: row.pt,
    licDefault: row.licDefault,
    cpfDefault: row.cpfDefault,
    daCpfDefault: row.daCpfDefault,
    vpfDefault: row.vpfDefault,
    pfLoanDefault: row.pfLoanDefault,
    postOfficeDefault: row.postOfficeDefault,
    creditSocietyDefault: row.creditSocietyDefault,
    electricityDefault: row.electricityDefault,
    waterDefault: row.waterDefault,
    messDefault: row.messDefault,
    loanRecoveryDefault: row.loanRecoveryDefault,
    welfareDefault: row.welfareDefault,
    vehChargeDefault: row.vehChargeDefault,
    otherDeductionDefault: row.otherDeductionDefault,
    quarterRent: row.quarterRent ?? 0,
  });
}

function computeGovernmentMasterDerived(
  row: MasterGridRow,
  transportSettings: TransportAllowanceSettings = DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS,
): Partial<MasterGridRow> {
  if (row.payrollMode !== "government" || row.governmentPayLevel == null) {
    return {
      govTotalEarnings: 0,
      govTransportPaid: 0,
      govTransportSlabGroup: "",
      govEffectiveCpf: 0,
      govNetSalary: 0,
    };
  }
  try {
    const comp = computeGovernmentMonthlyPayroll({
      grossBasic: row.gross,
      daPercent: row.daPercent,
      hraPercent: row.hraPercent,
      medicalFixed: row.medicalFixed,
      payLevel: row.governmentPayLevel,
      daysInMonth: 30,
      unpaidDays: 0,
      hasQuarter: row.hasQuarter,
      quarterRent: row.quarterRent,
      deductionDefaults: govDeductionDefaultsFromMasterRow(row),
      transportSettings,
    });
    const takeHome = Math.max(0, comp.netSalary + row.advanceBonus);
    const cpfLikeRunPayroll =
      comp.deductions.cpf + comp.deductions.daCpf + comp.deductions.vpf;
    return {
      ctc: row.gross,
      takeHome,
      govTotalEarnings: comp.totalEarnings,
      govTransportPaid: comp.transportPaid,
      govTransportSlabGroup: comp.transportSlab.transportSlabGroup,
      /** Matches Run Payroll “CPF” column (core CPF + DA CPF + VPF + PF loan defaults). */
      govEffectiveCpf: cpfLikeRunPayroll,
      govNetSalary: comp.netSalary,
      pfEmp: 0,
      pfEmpr: 0,
      esicEmp: 0,
      esicEmpr: 0,
      basic: comp.basicPaid,
      hra: comp.hraPaid,
      medical: comp.medicalPaid,
      trans: comp.transportPaid,
    };
  } catch {
    return {
      ctc: row.gross,
      takeHome: Math.max(0, row.advanceBonus),
      govTotalEarnings: 0,
      govTransportPaid: 0,
      govTransportSlabGroup: "",
      govEffectiveCpf: 0,
      govNetSalary: 0,
      pfEmp: 0,
      pfEmpr: 0,
      esicEmp: 0,
      esicEmpr: 0,
    };
  }
}

function breakupIfMatchesGross(row: Pick<MasterGridRow, "basic" | "hra" | "medical" | "trans" | "lta" | "personal" | "gross">) {
  const s = row.basic + row.hra + row.medical + row.trans + row.lta + row.personal;
  return Math.abs(s - row.gross) < 2
    ? { basic: row.basic, hra: row.hra, medical: row.medical, trans: row.trans, lta: row.lta, personal: row.personal }
    : undefined;
}

/** True if the six components match `defaultSalaryBreakup(gross)` within rounding tolerance. */
function isDefaultSalaryBreakupForGross(
  gross: number,
  basic: number,
  hra: number,
  medical: number,
  trans: number,
  lta: number,
  personal: number
): boolean {
  if (gross <= 0) return false;
  const d = defaultSalaryBreakup(gross);
  const tol = 2;
  return (
    Math.abs(basic - d.basic) <= tol &&
    Math.abs(hra - d.hra) <= tol &&
    Math.abs(medical - d.medical) <= tol &&
    Math.abs(trans - d.trans) <= tol &&
    Math.abs(lta - d.lta) <= tol &&
    Math.abs(personal - d.personal) <= tol
  );
}

function computeRowStatutory(
  row: Pick<
    MasterGridRow,
    | "gross"
    | "pt"
    | "tds"
    | "advanceBonus"
    | "pfEligible"
    | "esicEligible"
    | "basic"
    | "hra"
    | "medical"
    | "trans"
    | "lta"
    | "personal"
  >
) {
  const br = breakupIfMatchesGross(row);
  const calc = computePayrollFromGross(row.gross, row.pfEligible, row.esicEligible, row.pt, br);
  const takeHome = Math.max(0, calc.takeHome - row.tds + row.advanceBonus);
  return {
    ctc: calc.ctc,
    pfEmp: calc.pfEmp,
    pfEmpr: calc.pfEmpr,
    esicEmp: calc.esicEmp,
    esicEmpr: calc.esicEmpr,
    takeHome,
    basic: calc.basic,
    hra: calc.hra,
    medical: calc.medical,
    trans: calc.trans,
    lta: calc.lta,
    personal: calc.personal,
  };
}

function emptyGovFields(): Pick<
  MasterGridRow,
  | "daPercent"
  | "hraPercent"
  | "medicalFixed"
  | "cpfDefault"
  | "daCpfDefault"
  | "licDefault"
  | "messDefault"
  | "welfareDefault"
  | "vpfDefault"
  | "pfLoanDefault"
  | "postOfficeDefault"
  | "creditSocietyDefault"
  | "electricityDefault"
  | "waterDefault"
  | "loanRecoveryDefault"
  | "vehChargeDefault"
  | "otherDeductionDefault"
  | "hasQuarter"
  | "quarterRent"
  | "govTotalEarnings"
  | "govTransportPaid"
  | "govTransportSlabGroup"
  | "govEffectiveCpf"
  | "govNetSalary"
> {
  return {
    daPercent: 0,
    hraPercent: 0,
    medicalFixed: 0,
    cpfDefault: 0,
    daCpfDefault: 0,
    licDefault: 0,
    messDefault: 0,
    welfareDefault: 0,
    vpfDefault: 0,
    pfLoanDefault: 0,
    postOfficeDefault: 0,
    creditSocietyDefault: 0,
    electricityDefault: 0,
    waterDefault: 0,
    loanRecoveryDefault: 0,
    vehChargeDefault: 0,
    otherDeductionDefault: 0,
    hasQuarter: false,
    quarterRent: 0,
    govTotalEarnings: 0,
    govTransportPaid: 0,
    govTransportSlabGroup: "",
    govEffectiveCpf: 0,
    govNetSalary: 0,
  };
}

/** Salary slip picker: employees plus anyone on payroll master (e.g. superadmin with pay structure). */
function buildPayslipEmployeeOptions(
  rawEmployees: any[],
  payrollMasters: any[],
): { id: string; name: string | null; email: string }[] {
  const masterUserIds = new Set(
    payrollMasters
      .map((m) => String(m.employeeUserId ?? m.employee_user_id ?? m.userId ?? m.user_id ?? ""))
      .filter(Boolean),
  );
  const byId = new Map<string, { id: string; name: string | null; email: string }>();

  for (const e of rawEmployees) {
    const status = String(e.employmentStatus ?? "preboarding");
    if (status === "preboarding") continue;
    const role = String(e.role ?? "").toLowerCase();
    const id = String(e.userId ?? e.user_id ?? e.id);
    if (!id) continue;
    if (role === "employee" || masterUserIds.has(id)) {
      byId.set(id, { id, name: e.name ?? null, email: e.email ?? "" });
    }
  }

  for (const m of payrollMasters) {
    const id = String(m.employeeUserId ?? m.employee_user_id ?? m.userId ?? m.user_id ?? "");
    if (!id || byId.has(id)) continue;
    byId.set(id, {
      id,
      name: m.name ?? m.employeeName ?? null,
      email: m.email ?? m.employeeEmail ?? "",
    });
  }

  return Array.from(byId.values()).sort((a, b) =>
    (a.name ?? a.email ?? "").localeCompare(b.name ?? b.email ?? "", undefined, { sensitivity: "base" }),
  );
}

function buildMasterGridRow(
  apiRow: any,
  companyPt: number,
  transportSettings: TransportAllowanceSettings = DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS,
): MasterGridRow | null {
  const m = apiRow.master;
  if (!m) return null;
  const payrollMode = m.payrollMode === "government" ? "government" : "private";
  const governmentPayLevel =
    apiRow.governmentPayLevel != null && Number.isFinite(Number(apiRow.governmentPayLevel))
      ? Number(apiRow.governmentPayLevel)
      : null;

  if (payrollMode === "government") {
    const grossBasic = masterAmountOr(0, m.grossBasic, m.grossSalary, m.grossBasicPay, m.gross_basic_pay);
    const pt = masterAmountOr(companyPt, m.pt, m.ptDefault, m.professionalTax, m.pt_default);
    const tds = masterAmountOr(0, m.tds, m.incomeTax, m.incomeTaxDefault, m.income_tax);
    const incomeTaxDefault = masterAmountOr(0, m.incomeTaxDefault, m.incomeTax, m.income_tax_default, m.tds);
    const advanceBonus = masterAmountOr(0, m.advanceBonus, m.advance, m.advance_bonus);
    const daPercent = masterAmountOr(53, m.daPercent, m.da_percent);
    const hraPercent = masterAmountOr(30, m.hraPercent, m.hra_percent);
    const medicalFixed = resolveMasterMedicalFixed(m as Record<string, unknown>);
    const cpfDefault = masterAmountOr(0, m.cpfDefault, m.cpf_default);
    const daCpfDefault = masterAmountOr(0, m.daCpfDefault, m.daCpf, m.da_cpf_default, m.da_cpf);
    const licDefault = masterAmountOr(0, m.licDefault, m.lic, m.lic_default);
    const messDefault = masterAmountOr(0, m.messDefault, m.mess, m.mess_default);
    const welfareDefault = masterAmountOr(0, m.welfareDefault, m.welfare, m.welfare_default);
    const vpfDefault = masterAmountOr(0, m.vpfDefault, m.vpf, m.vpf_default);
    const pfLoanDefault = masterAmountOr(0, m.pfLoanDefault, m.pfLoan, m.pf_loan_default, m.pf_loan);
    const postOfficeDefault = masterAmountOr(
      0,
      m.postOfficeDefault,
      m.postOffice,
      m.post_office_default,
      m.post_office,
    );
    const creditSocietyDefault = masterAmountOr(
      0,
      m.creditSocietyDefault,
      m.creditSociety,
      m.credit_society_default,
      m.credit_society,
    );
    const electricityDefault = masterAmountOr(
      0,
      m.electricityDefault,
      m.electricity,
      m.electricity_default,
    );
    const waterDefault = masterAmountOr(0, m.waterDefault, m.water, m.water_default);
    const loanRecoveryDefault = masterAmountOr(
      0,
      m.loanRecoveryDefault,
      m.loanRecovery,
      m.loan_recovery_default,
      m.loan_recovery,
    );
    const vehChargeDefault = masterAmountOr(
      0,
      m.vehChargeDefault,
      m.vehicleCharge,
      m.veh_charge_default,
      m.vehicle_charge,
    );
    const otherDeductionDefault = masterAmountOr(
      0,
      m.otherDeductionDefault,
      m.otherDeduction,
      m.other_deduction_default,
      m.other_deduction,
    );
    const hasQuarter = Boolean(m.hasQuarter);
    const quarterRent = hasQuarter
      ? masterAmountOr(0, m.quarterRent, m.quarter_rent)
      : 0;
    const base: MasterGridRow = {
      employeeUserId: apiRow.employeeUserId,
      employeeName: apiRow.employeeName,
      employeeEmail: apiRow.employeeEmail,
      revision: typeof m.revision === "string" ? m.revision : undefined,
      payrollMode: "government",
      governmentPayLevel,
      gross: grossBasic,
      pt,
      tds,
      incomeTaxDefault,
      advanceBonus,
      effectiveStartDate: m.effectiveStartDate ? String(m.effectiveStartDate).slice(0, 10) : "",
      pfEligible: !!m.pfEligible,
      esicEligible: !!m.esicEligible,
      daPercent,
      hraPercent,
      medicalFixed,
      cpfDefault,
      daCpfDefault,
      licDefault,
      messDefault,
      welfareDefault,
      vpfDefault,
      pfLoanDefault,
      postOfficeDefault,
      creditSocietyDefault,
      electricityDefault,
      waterDefault,
      loanRecoveryDefault,
      vehChargeDefault,
      otherDeductionDefault,
      hasQuarter,
      quarterRent,
      lta: 0,
      personal: 0,
      basic: 0,
      hra: 0,
      medical: 0,
      trans: 0,
      ctc: 0,
      pfEmp: 0,
      pfEmpr: 0,
      esicEmp: 0,
      esicEmpr: 0,
      takeHome: 0,
      govTotalEarnings: 0,
      govTransportPaid: 0,
      govTransportSlabGroup: "",
      govEffectiveCpf: 0,
      govNetSalary: 0,
    };
    return { ...base, ...computeGovernmentMasterDerived(base, transportSettings) };
  }

  const gross = Number(m.grossSalary) || 0;
  const pt = m.pt != null && Number(m.pt) >= 0 ? Number(m.pt) : companyPt;
  const tds = Number(m.tds) || 0;
  const advanceBonus = Number(m.advanceBonus) || 0;
  let basic = Number(m.basic) || 0;
  let hra = Number(m.hra) || 0;
  let medical = Number(m.medical) || 0;
  let trans = Number(m.trans) || 0;
  let lta = Number(m.lta) || 0;
  let personal = Number(m.personal) || 0;
  if (basic + hra + medical + trans + lta + personal === 0 && gross > 0) {
    const d = defaultSalaryBreakup(gross);
    basic = d.basic;
    hra = d.hra;
    medical = d.medical;
    trans = d.trans;
    lta = d.lta;
    personal = d.personal;
  }
  const base: MasterGridRow = {
    employeeUserId: apiRow.employeeUserId,
    employeeName: apiRow.employeeName,
    employeeEmail: apiRow.employeeEmail,
      revision: typeof m.revision === "string" ? m.revision : undefined,
    payrollMode: "private",
    governmentPayLevel: null,
    gross,
    pt,
    tds,
    incomeTaxDefault: tds,
    advanceBonus,
    effectiveStartDate: m.effectiveStartDate ? String(m.effectiveStartDate).slice(0, 10) : "",
    pfEligible: !!m.pfEligible,
    esicEligible: !!m.esicEligible,
    basic,
    hra,
    medical,
    trans,
    lta,
    personal,
    ctc: 0,
    pfEmp: 0,
    pfEmpr: 0,
    esicEmp: 0,
    esicEmpr: 0,
    takeHome: 0,
    ...emptyGovFields(),
  };
  const stat = computeRowStatutory(base);
  return { ...base, ...stat };
}

function PayrollPageContent() {
  const { role } = useAuth();
  const { showToast } = useToast();
  const params = useSearchParams();
  const router = useRouter();
  const tab = params.get("tab") || "run";

  useEffect(() => {
    if (params.get("tab") === "master") {
      router.replace("/payroll/master");
    }
  }, [params, router]);

  const canManage = isAdminRole(role);

  useEffect(() => {
    if (!canManage) {
      router.replace("/employee/dashboard");
    }
  }, [canManage, router]);

  const [masters, setMasters] = useState<any[]>([]);
  const [mastersLoading, setMastersLoading] = useState(true);
  const [companyPt, setCompanyPt] = useState(200);
  const [companyTransportSettings, setCompanyTransportSettings] = useState<TransportAllowanceSettings>(
    DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS,
  );
  const [masterGrid, setMasterGrid] = useState<MasterGridRow[]>([]);
  const [masterRowSaving, setMasterRowSaving] = useState<string | null>(null);
  const [masterFocusId, setMasterFocusId] = useState<string | null>(null);
  const [editMasterOpen, setEditMasterOpen] = useState<any>(null);
  const [editGross, setEditGross] = useState("");
  const [editBasic, setEditBasic] = useState("");
  const [editHra, setEditHra] = useState("");
  const [editMedical, setEditMedical] = useState("");
  const [editTrans, setEditTrans] = useState("");
  const [editLta, setEditLta] = useState("");
  const [editPersonal, setEditPersonal] = useState("");
  const [editPfEligible, setEditPfEligible] = useState(false);
  const [editEsicEligible, setEditEsicEligible] = useState(false);
  const [editEffectiveDate, setEditEffectiveDate] = useState("");
  const [editReason, setEditReason] = useState("");
  const [editPt, setEditPt] = useState("");
  const [editTds, setEditTds] = useState("");
  const [editAdvanceBonus, setEditAdvanceBonus] = useState("");
  const [editSaving, setEditSaving] = useState(false);
  const [editMasterTab, setEditMasterTab] = useState<"structure" | "bank">("structure");
  const [editBankName, setEditBankName] = useState("");
  const [editBankAccountHolderName, setEditBankAccountHolderName] = useState("");
  const [editBankAccountNumber, setEditBankAccountNumber] = useState("");
  const [editBankIfsc, setEditBankIfsc] = useState("");
  const [editBankError, setEditBankError] = useState<string | null>(null);
  const [editPayrollMode, setEditPayrollMode] = useState<"private" | "government">("private");
  const [editGrossBasic, setEditGrossBasic] = useState("");
  const [editDaPercent, setEditDaPercent] = useState("53");
  const [editHraPercent, setEditHraPercent] = useState("30");
  const [editMedicalFixed, setEditMedicalFixed] = useState("3000");
  const [editGovPtDefault, setEditGovPtDefault] = useState("200");
  const [editCpfDefault, setEditCpfDefault] = useState("0");
  const [editDaCpfDefault, setEditDaCpfDefault] = useState("0");
  const [editGovLevel, setEditGovLevel] = useState<number | null>(null);

  const [runMonth, setRunMonth] = useState(() => String(new Date().getMonth() + 1).padStart(2, "0"));
  const [runYear, setRunYear] = useState(() => String(new Date().getFullYear()));
  const activePeriodKeyRef = useRef(payrollPeriodKey(runYear, runMonth));
  const payrollLease = usePayrollEditLease(runYear, runMonth, canManage);
  const [leaseRefreshNonce, setLeaseRefreshNonce] = useState(0);
  const [running, setRunning] = useState(false);
  const [runError, setRunError] = useState<string | null>(null);
  const [previewSearch, setPreviewSearch] = useState("");
  /** Employees whose leave-line month lookup is running (Add leave line and Save Draft wait for it). */
  const leaveLookupsRef = useRef(new Map<string, symbol>());
  const [leaveLookupBusy, setLeaveLookupBusy] = useState(false);
  /** The leave lines the open card renders, by employee (absent = card closed): checked against the save request. */
  const shownLeaveLinesRef = useRef(new Map<string, LeaveLine[]>());
  const onLeaveShown = useCallback((employeeUserId: string, lines: LeaveLine[] | null) => {
    if (lines) shownLeaveLinesRef.current.set(employeeUserId, lines);
    else shownLeaveLinesRef.current.delete(employeeUserId);
  }, []);
  const debouncedPreviewSearch = useDebouncedValue(previewSearch, SEARCH_DEBOUNCE_MS);
  const [previewPage, setPreviewPage] = useState(1);
  const [previewPerPage, setPreviewPerPage] = useState(DEFAULT_PAGE_SIZE);
  const [previewMeta, setPreviewMeta] = useState<PaginationMeta>(emptyPaginationMeta());
  const runRowEditsRef = useRef<Map<string, Record<string, unknown>>>(new Map());
  const editedRunRowKeysRef = useRef<Set<string>>(new Set());
  const changedDraftFieldsRef = useRef<Map<string, Set<string>>>(new Map());
  const auditDirectFieldsRef = useRef<Map<string, Set<string>>>(new Map());
  /** Row as calculated from Payroll Master before its first edit while no draft exists yet: the audit comparison point of the first save. */
  const draftBaselineRowsRef = useRef<Map<string, unknown>>(new Map());
  /** Canonical full-period payroll rows keyed by employee_user_id (not page/filter). */
  const resolvedPayrollByUserIdRef = useRef<Map<string, RunPayrollRowLike>>(new Map());
  const draftPayloadByUserRef = useRef<Map<string, Record<string, unknown>>>(new Map());
  const [draftMeta, setDraftMeta] = useState<{
    id: string;
    version: number;
    updatedAt: string | null;
    employeeCount: number;
  } | null>(null);
  const [draftLoadedPeriodKey, setDraftLoadedPeriodKey] = useState("");
  /** Employees whose Payroll Master changed since the open draft was saved (information only; values already updated). */
  const [draftMasterChanges, setDraftMasterChanges] = useState<MasterChange[]>([]);
  const [draftLoadError, setDraftLoadError] = useState<string | null>(null);
  const [draftDirty, setDraftDirty] = useState(false);
  const draftDirtyRef = useRef(false);
  /** Bumps when draft payloads load so editable rows re-hydrate after preview. */
  const [draftRevision, setDraftRevision] = useState(0);
  /** Bumps when the canonical full collection is rebuilt (for header totals). */
  const [resolvedRevision, setResolvedRevision] = useState(0);
  const [draftSaving, setDraftSaving] = useState(false);
  const [bankLetterLoading, setBankLetterLoading] = useState(false);
  const employeeExportRef = useRef<EmployeePayrollExportHandle>(null);
  const [auditMode, setAuditMode] = useState(false);
  const [auditDirty, setAuditDirty] = useState(false);
  /** Mirrors auditDirty for resolve effect (must not be an effect dep — see draftDirtyRef). */
  const auditDirtyRef = useRef(false);
  const [auditSaving, setAuditSaving] = useState(false);
  const [auditReasonOpen, setAuditReasonOpen] = useState(false);
  const [auditReason, setAuditReason] = useState("");
  const [auditHistoryOpen, setAuditHistoryOpen] = useState(false);
  const [auditHistoryLoading, setAuditHistoryLoading] = useState(false);
  const [auditHistory, setAuditHistory] = useState<
    Array<{
      id: string;
      changedBy?: string;
      changedByName?: string | null;
      changeReason?: string;
      changedFields?: PayrollAuditChangedField[];
      createdAt?: string | null;
    }>
  >([]);
  const originalAuditByUserRef = useRef<Map<string, PayrollAuditSnapshot>>(new Map());
  const [previewDivisionFilter, setPreviewDivisionFilter] = useState("");
  const [previewDepartmentFilter, setPreviewDepartmentFilter] = useState("");
  const [previewDesignationFilter, setPreviewDesignationFilter] = useState("");
  const [runDivisions, setRunDivisions] = useState<Array<{ id: string; name: string }>>([]);
  const [runDepartments, setRunDepartments] = useState<Array<{ id: string; name: string; divisionId: string | null }>>([]);
  const [runDesignations, setRunDesignations] = useState<Array<{ id: string; title: string }>>([]);
  const [runOrgFiltersLoading, setRunOrgFiltersLoading] = useState(false);

  const previewDivisionName = useMemo(
    () => runDivisions.find((d) => d.id === previewDivisionFilter)?.name ?? "",
    [runDivisions, previewDivisionFilter],
  );
  const previewDepartmentName = useMemo(
    () => runDepartments.find((d) => d.id === previewDepartmentFilter)?.name ?? "",
    [runDepartments, previewDepartmentFilter],
  );
  const previewDesignationName = useMemo(
    () => runDesignations.find((d) => d.id === previewDesignationFilter)?.title ?? "",
    [runDesignations, previewDesignationFilter],
  );

  useEffect(() => {
    if (tab !== "run" || !canManage) return;
    let cancelled = false;
    setRunOrgFiltersLoading(true);
    (async () => {
      try {
        const [divRes, depRes, desRes] = await Promise.all([
          fetch("/api/settings/divisions"),
          fetch("/api/settings/departments"),
          fetch("/api/settings/designations"),
        ]);
        if (cancelled) return;
        const divData = await divRes.json();
        const depData = await depRes.json();
        const desData = await desRes.json();
        if (divRes.ok) {
          setRunDivisions(
            (divData.divisions ?? [])
              .filter((d: { is_active?: boolean }) => d.is_active !== false)
              .map((d: { id: string; name: string }) => ({ id: d.id, name: d.name })),
          );
        }
        if (depRes.ok) {
          setRunDepartments(
            (depData.departments ?? [])
              .filter((d: { is_active?: boolean }) => d.is_active !== false)
              .map((d: { id: string; name: string; division_id?: string | null }) => ({
                id: d.id,
                name: d.name,
                divisionId: d.division_id ?? null,
              })),
          );
        }
        if (desRes.ok) {
          setRunDesignations(
            (desData.designations ?? [])
              .filter((d: { is_active?: boolean }) => d.is_active !== false)
              .map((d: { id: string; title: string }) => ({ id: d.id, title: d.title })),
          );
        }
      } catch {
        /* optional */
      } finally {
        if (!cancelled) setRunOrgFiltersLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [tab, canManage]);

  const [preview, setPreview] = useState<{
    year: number;
    month: number;
    periodName: string;
    periodStart: string;
    periodEnd: string;
    daysInMonth: number;
    workingDaysInFullMonth?: number;
    workingDaysThroughRunDay?: number;
    effectiveRunDay: number;
    alreadyRun: boolean;
    existingPeriodId: string | null;
    revision?: number;
    isLocked?: boolean;
    payrollComplete?: boolean;
    missingPayslipCount?: number;
    prePayrollValidation?: {
      canCalculate: boolean;
      blockingErrorCount: number;
      warningCount: number;
      blockingErrors: { employee: string; code: string; message: string }[];
      warnings: { employee: string; code: string; message: string }[];
    };
    arrearWarnings?: string[];
    arrearPeriods?: {
      from?: string | null;
      to?: string | null;
      status?: string;
      monthCount?: number;
      periodLabel?: string | null;
    }[];
    meta?: PaginationMeta;
    rows: {
      employeeUserId: string;
      employeeName: string | null;
      employeeEmail: string;
      payDays: number;
      rawPayDays?: number;
      attendanceQualifyingDays?: number;
      payDaysSuppressedMinAttendance?: boolean;
      unpaidLeaveDays: number;
      grossPay: number;
      pfEmployee: number;
      pfEmployer: number;
      esicEmployee: number;
      esicEmployer: number;
      profTax: number;
      profTaxMonthly?: number;
      deductions: number;
      netPay: number;
      takeHome: number;
      ctc: number;
      grossMonthly?: number;
      incentive?: number;
      prBonus?: number;
      reimbursement?: number;
      tds?: number;
      payrollMode?: string;
      governmentMonthly?: unknown;
      govRecalc?: GovRecalcPayload;
      monthlyPayrollId?: string;
      payslipId?: string;
      error?: string;
      payslipPending?: boolean;
    }[];
  } | null>(null);
  const [previewLoading, setPreviewLoading] = useState(tab === "run");
  const [payrollConfig, setPayrollConfig] = useState<PayrollConfig | null>(null);
  const [pastPeriods, setPastPeriods] = useState<{ id: string; periodName: string; periodStart: string; periodEnd: string; excelFilePath: string | null }[]>([]);
  const [pastPeriodsLoading, setPastPeriodsLoading] = useState(false);
  const [editableRows, setEditableRows] = useState<
    {
      employeeUserId: string;
      employeeName: string | null;
      employeeEmail: string;
      department?: string | null;
      division?: string | null;
      departmentId?: string | null;
      divisionId?: string | null;
      payDays: number;
      rawPayDays?: number;
      attendanceQualifyingDays?: number;
      payDaysSuppressedMinAttendance?: boolean;
      unpaidLeaveDays: number;
      grossMonthly?: number;
      grossPay: number;
      pfEmployee: number;
      pfEmployer: number;
      esicEmployee: number;
      esicEmployer: number;
      profTax: number;
      profTaxMonthly?: number;
      deductions: number;
      netPay: number;
      incentive: number;
      prBonus: number;
      reimbursement: number;
      tds: number;
      takeHome: number;
      ctc: number;
      ctcBase?: number;
      payrollMode?: string;
      governmentMonthly?: unknown;
      govRecalc?: GovRecalcPayload;
      monthlyPayrollId?: string;
      payslipId?: string;
      payslipPending?: boolean;
      arrearLineIds?: string[];
      arrearLines?: Array<{ id?: string }>;
      daArrear?: number;
      transportArrear?: number;
      grossArrear?: number;
      cpfArrear?: number;
      netArrear?: number;
    }[]
  >([]);

  const runPayrollCustomEarningFields = useMemo(
    (): PayrollFieldDefinition[] =>
      customRunFieldsForPreview(payrollConfig?.fields ?? [], editableRows, "earnings"),
    [payrollConfig?.fields, editableRows],
  );

  const runPayrollCustomDeductionFields = useMemo(
    (): PayrollFieldDefinition[] =>
      customRunFieldsForPreview(payrollConfig?.fields ?? [], editableRows, "deductions"),
    [payrollConfig?.fields, editableRows],
  );

  const previewHasGovernment = useMemo(
    () => !!(preview?.rows?.length && preview.rows.some((r: any) => r.payrollMode === "government")),
    [preview?.rows],
  );

  const previewAllGovernment = useMemo(() => {
    const rows = preview?.rows;
    if (!rows?.length) return false;
    return rows.every((r: any) => r.payrollMode === "government" && !r.error);
  }, [preview?.rows]);

  const filteredEditableRows = useMemo(() => editableRows, [editableRows]);

  const runDivisionFilterOptions = useMemo(
    () => [
      { value: "", label: "All divisions" },
      ...runDivisions
        .slice()
        .sort((a, b) => a.name.localeCompare(b.name))
        .map((d) => ({ value: d.id, label: d.name })),
    ],
    [runDivisions],
  );

  const runDepartmentFilterOptions = useMemo(() => {
    const deps = previewDivisionFilter
      ? runDepartments.filter((d) => d.divisionId === previewDivisionFilter)
      : runDepartments;
    return [
      { value: "", label: previewDivisionFilter ? "All in division" : "All departments" },
      ...deps
        .slice()
        .sort((a, b) => a.name.localeCompare(b.name))
        .map((d) => ({ value: d.id, label: d.name })),
    ];
  }, [runDepartments, previewDivisionFilter]);

  const runDesignationFilterOptions = useMemo(
    () => [
      { value: "", label: "All designations" },
      ...runDesignations
        .slice()
        .sort((a, b) => a.title.localeCompare(b.title))
        .map((d) => ({ value: d.id, label: d.title })),
    ],
    [runDesignations],
  );

  const hasActiveRunFilters = Boolean(
    previewDivisionFilter ||
      previewDepartmentFilter ||
      previewDesignationFilter ||
      debouncedPreviewSearch.trim(),
  );

  const previewTotals = useMemo(() => {
    const currentPeriodPrefix = `${payrollPeriodKey(runYear, runMonth)}:`;
    const allResolved = Array.from(resolvedPayrollByUserIdRef.current.entries())
      .filter(([key]) => key.startsWith(currentPeriodPrefix))
      .map(([, row]) => row);
    const source =
      allResolved.length > 0
        ? allResolved
        : (filteredEditableRows as unknown as Array<Record<string, unknown>>);
    const totals = sumResolvedPayrollTotals(source as Array<Record<string, unknown>>);
    return {
      employees: previewMeta.total || totals.employees,
      gross: totals.gross,
      deductions: totals.deductions,
      net: totals.net,
    };
    // resolvedRevision forces recompute when the canonical map is refreshed.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [filteredEditableRows, previewMeta.total, resolvedRevision, runYear, runMonth]);

  // Salary slips tab (admin/HR view employee payslips)
  const [employees, setEmployees] = useState<{ id: string; name: string | null; email: string }[]>([]);
  const [employeesLoading, setEmployeesLoading] = useState(tab === "slips");
  const [selectedEmployeeId, setSelectedEmployeeId] = useState("");
  const [slipsData, setSlipsData] = useState<{
    company: { name: string; address: string; logoUrl: string | null } | null;
    user: {
      name: string;
      employeeCode: string;
      designation: string;
      department?: string;
      departmentName?: string;
      dateOfJoining: string;
      aadhaar: string;
      pan: string;
      uanNumber: string;
      pfNumber: string;
      cpfNumber?: string;
      esicNumber: string;
    } | null;
    payslips: {
      id: string;
      periodMonth: string;
      periodStart: string;
      periodFormatted: string;
      generatedAt: string;
      payDays: number;
      unpaidLeaves: number;
      netPay: number;
      grossPay: number;
      basic: number;
      hra: number;
      allowances: number;
      medical: number;
      trans: number;
      lta: number;
      personal: number;
      deductions: number;
      pfEmployee: number;
      esicEmployee: number;
      professionalTax: number;
      incentive: number;
      prBonus: number;
      reimbursement: number;
      tds: number;
      bankName?: string;
      bankAccountNumber?: string;
      payrollMode?: string;
      governmentMonthly?: Record<string, number> | null;
      leaveRemarks?: string | null;
      leavePayslip?: GovernmentLeavePayslipDisplay | null;
    }[];
  } | null>(null);
  const [slipsLoading, setSlipsLoading] = useState(false);
  const [slipsError, setSlipsError] = useState<string | null>(null);
  const [slipMonth, setSlipMonth] = useState(() => String(new Date().getMonth() + 1).padStart(2, "0"));
  const [slipYear, setSlipYear] = useState(() => String(new Date().getFullYear()));
  const [pdfDownloading, setPdfDownloading] = useState(false);
  const payslipRef = useRef<HTMLDivElement>(null);
  const slipPeriodKey = `${slipYear}-${slipMonth}`;
  const hasSlipForPeriod = Boolean(
    selectedEmployeeId && slipsData?.payslips.some((p) => p.periodMonth === slipPeriodKey),
  );

  useEffect(() => {
    if (!previewDepartmentFilter) return;
    const allowed = new Set(runDepartmentFilterOptions.map((o) => o.value));
    if (!allowed.has(previewDepartmentFilter)) {
      setPreviewDepartmentFilter("");
    }
  }, [previewDepartmentFilter, runDepartmentFilterOptions]);

  useEffect(() => {
    if (draftLoadedPeriodKey !== payrollPeriodKey(runYear, runMonth)) return;
    const denom = preview?.daysInMonth ?? preview?.workingDaysInFullMonth;
    const previewMatchesSelectedPeriod = Number(preview?.year) === Number(runYear) && Number(preview?.month) === Number(runMonth);
    if (previewMatchesSelectedPeriod && preview?.rows?.length && denom) {
      const runY = parseInt(runYear, 10);
      const runM = parseInt(runMonth, 10);
      const alreadyRun = Boolean(preview.alreadyRun);
      const periodKey = payrollPeriodKey(runY, runM);
      // Use ref — putting auditDirty in deps re-runs this effect on first Days edit and
      // restores stale rows before runRowEditsRef is synced (Days snap back / look locked).
      const preserveEdits = auditMode && auditDirtyRef.current;
      setEditableRows(
        preview.rows.map((r: any) => {
          const uid = String(r.employeeUserId ?? "");
          const cacheKey = payrollRowCacheKey(periodKey, uid);
          const cached =
            (runRowEditsRef.current.get(cacheKey) as RunPayrollRowLike | undefined) ??
            resolvedPayrollByUserIdRef.current.get(cacheKey);
          const resolved = resolveRunPayrollRow(r as RunPayrollRowLike, {
            denom,
            runYear: runY,
            runMonth: runM,
            payrollConfig,
            alreadyRun,
            draftDirty: draftDirtyRef.current,
            preserveEdits: preserveEdits || editedRunRowKeysRef.current.has(cacheKey),
            cached: cached ?? null,
            cachedPeriodKey: periodKey,
            draftStored: draftPayloadByUserRef.current.get(cacheKey) ?? null,
          });
          resolvedPayrollByUserIdRef.current.set(cacheKey, resolved);
          if (!alreadyRun || auditMode) {
            runRowEditsRef.current.set(cacheKey, resolved);
          }
          return resolved as typeof r;
        }),
      );
      setResolvedRevision((n) => n + 1);
    } else {
      setEditableRows([]);
    }
  }, [
    preview?.rows,
    preview?.year,
    preview?.month,
    preview?.daysInMonth,
    preview?.workingDaysInFullMonth,
    preview?.alreadyRun,
    payrollConfig,
    runYear,
    runMonth,
    draftRevision,
    auditMode,
    draftLoadedPeriodKey,
  ]);

  // Config loads after the first preview response on some visits. Re-total a
  // new run with the field inclusion flags so visible custom
  // earnings/deductions and Gross / Deductions / Net never disagree. Saved
  // drafts and generated payroll are snapshots and must retain stored totals.
  useEffect(() => {
    if (!payrollConfig?.fields?.length || preview?.alreadyRun || draftMeta) return;
    setEditableRows((rows) =>
      rows.map((row) => {
        if (row.payrollMode !== "government" || !row.governmentMonthly || typeof row.governmentMonthly !== "object") {
          return row;
        }
        const gm = recalculateGovernmentSheetTotals(
          row.governmentMonthly as Record<string, unknown>,
          payrollConfig.fields,
        );
        const deductions = Number(gm.totalDeductions ?? 0);
        const grossPay = Number(gm.totalEarnings ?? 0);
        const netPay = Number(gm.netSalary ?? 0);
        const next = { ...row, governmentMonthly: gm, grossPay, deductions, netPay };
        const uid = String(next.employeeUserId ?? "");
        const cacheKey = payrollRowCacheKey(payrollPeriodKey(runYear, runMonth), uid);
        if (uid) {
          resolvedPayrollByUserIdRef.current.set(cacheKey, next as RunPayrollRowLike);
          runRowEditsRef.current.set(cacheKey, next as RunPayrollRowLike);
        }
        return next;
      }),
    );
    setResolvedRevision((n) => n + 1);
  }, [payrollConfig, preview?.alreadyRun, draftMeta, runYear, runMonth]);

  useEffect(() => {
    for (const row of editableRows) {
      const uid = String(row.employeeUserId ?? "");
      if (!uid) continue;
      const cacheKey = payrollRowCacheKey(payrollPeriodKey(runYear, runMonth), uid);
      runRowEditsRef.current.set(cacheKey, row);
      resolvedPayrollByUserIdRef.current.set(cacheKey, row as RunPayrollRowLike);
    }
  }, [editableRows, runYear, runMonth]);

  useEffect(() => {
    if (tab !== "slips" || !canManage) return;
    let cancelled = false;
    (async () => {
      setEmployeesLoading(true);
      try {
        const res = await fetch("/api/employees");
        const data = await res.json();
        if (!cancelled && res.ok) {
          const raw = data.employees ?? [];
          const list = buildPayslipEmployeeOptions(raw, masters);
          setEmployees(list);
          setSelectedEmployeeId((prev) => (prev && list.some((e) => e.id === prev) ? prev : ""));
        }
      } finally {
        if (!cancelled) setEmployeesLoading(false);
      }
    })();
    return () => { cancelled = true; };
  }, [tab, canManage, masters]);

  useEffect(() => {
    if (tab !== "slips" || !selectedEmployeeId) {
      setSlipsData(null);
      return;
    }
    let cancelled = false;
    (async () => {
      setSlipsLoading(true);
      setSlipsError(null);
      try {
        const qs = new URLSearchParams({
          user_id: selectedEmployeeId,
          employeeUserId: selectedEmployeeId,
        });
        const res = await fetch(`/api/payslips/employee?${qs.toString()}`);
        const data = await res.json();
        if (!res.ok) throw new Error(data?.error || "Failed to load payslips");
        if (!cancelled) {
          setSlipsData({
            company: data.company,
            user: data.user,
            payslips: data.payslips || [],
          });
          const slips = data.payslips || [];
          const first = slips[0];
          const now = new Date();
          if (first?.periodMonth) {
            const [y, m] = first.periodMonth.split("-");
            setSlipYear(y || String(now.getFullYear()));
            setSlipMonth(m || String(now.getMonth() + 1).padStart(2, "0"));
          } else {
            setSlipYear(String(now.getFullYear()));
            setSlipMonth(String(now.getMonth() + 1).padStart(2, "0"));
          }
        }
      } catch (e: any) {
        if (!cancelled) setSlipsError(e?.message || "Failed to load payslips");
      } finally {
        if (!cancelled) setSlipsLoading(false);
      }
    })();
    return () => { cancelled = true; };
  }, [tab, selectedEmployeeId]);

  async function handleSlipDownloadPdf() {
    if (!selectedEmployeeId || !slipsData) return;
    if (!slipsData.payslips.some((p) => p.periodMonth === slipPeriodKey)) return;
    const el = payslipRef.current;
    if (!el) return;
    setPdfDownloading(true);
    try {
      const html2canvas = (await import("html2canvas")).default;
      const { jsPDF } = await import("jspdf");
      const canvas = await html2canvas(el, {
        scale: 2,
        useCORS: true,
        logging: false,
        backgroundColor: "#ffffff",
      });
      const imgData = canvas.toDataURL("image/png");
      const pdf = new jsPDF({ orientation: "portrait", unit: "mm", format: "a4" });
      const pdfWidth = pdf.internal.pageSize.getWidth();
      const imgWidth = canvas.width;
      const imgHeight = canvas.height;
      const ratio = Math.min(pdfWidth / imgWidth, (pdf.internal.pageSize.getHeight() / imgHeight)) * 0.95;
      pdf.addImage(imgData, "PNG", (pdfWidth - imgWidth * ratio) / 2, 5, imgWidth * ratio, imgHeight * ratio);
      const namePart = (slipsData?.user?.name || "Employee").replace(/[^a-zA-Z0-9]/g, "-").replace(/-+/g, "-") || "Employee";
      const fileName = `Salary-Slip-${namePart}-${slipMonth}-${slipYear}.pdf`;
      pdf.save(fileName);
    } catch (err) {
      console.error("PDF download failed:", err);
      window.print();
    } finally {
      setPdfDownloading(false);
    }
  }

  function updateEditableRow(
    employeeUserId: string,
    field: string,
    value: number | string
  ) {
    const editPeriodKey = payrollPeriodKey(runYear, runMonth);
    if (preview?.alreadyRun && auditMode) {
      const fields = auditDirectFieldsRef.current.get(employeeUserId) ?? new Set<string>();
      fields.add(field);
      auditDirectFieldsRef.current.set(employeeUserId, fields);
    }
    if (!preview?.alreadyRun) {
      draftDirtyRef.current = true;
      setDraftDirty(true);
      editedRunRowKeysRef.current.add(payrollRowCacheKey(editPeriodKey, employeeUserId));
      const rowKey = payrollRowCacheKey(editPeriodKey, employeeUserId);
      markPayrollDraftFieldEdited(changedDraftFieldsRef.current, rowKey, field);
    } else if (auditMode) {
      auditDirtyRef.current = true;
      setAuditDirty(true);
      setResolvedRevision((n) => n + 1);
    }
    const payDenom = preview?.daysInMonth ?? preview?.workingDaysInFullMonth ?? 30;
    const payDaysMax = preview?.effectiveRunDay ?? preview?.workingDaysThroughRunDay ?? preview?.daysInMonth ?? 31;
    setEditableRows((prev) =>
      prev.map((row) => {
        if (row.employeeUserId !== employeeUserId) return row;
        const commitEdit = (next: typeof row) => {
          const cacheKey = payrollRowCacheKey(payrollPeriodKey(runYear, runMonth), employeeUserId);
          if (!draftMeta && !draftBaselineRowsRef.current.has(cacheKey)) draftBaselineRowsRef.current.set(cacheKey, JSON.parse(JSON.stringify(row)));
          runRowEditsRef.current.set(cacheKey, next);
          resolvedPayrollByUserIdRef.current.set(cacheKey, next as RunPayrollRowLike);
          return next;
        };

        if (row.payrollMode === "government" && row.govRecalc) {
          const dim = Math.max(1, Math.floor(Number(payDenom) || 30));
          const gr0 = row.govRecalc;
          const runY = parseInt(runYear, 10);
          const runM = parseInt(runMonth, 10);
          const computeOpts = {
            daysInMonth: dim,
            runYear: runY,
            runMonth: runM,
            payrollConfig,
            transportSettings: companyTransportSettings,
          };

          if (field === "leaveRemarks") {
            const text = String(value ?? "").slice(0, 2000);
            const gm =
              row.governmentMonthly && typeof row.governmentMonthly === "object"
                ? { ...(row.governmentMonthly as Record<string, unknown>), leaveRemarks: text }
                : row.governmentMonthly;
            return commitEdit({
              ...row,
              govRecalc: { ...gr0, leaveRemarks: text },
              governmentMonthly: gm,
            });
          }

          const numValue = typeof value === "number" ? value : Number(value) || 0;

          // In an open month, master-owned values (Basic, DA, HRA, Medical, Transport, CPF, PT, Income Tax,
          // Water, Quarter Rent) typed here are one-month overrides; they take the recalculation path below.
          const draftMasterOverrideKey = !preview?.alreadyRun ? masterOverrideKeyForField(field) : null;
          const isClearMasterOverride = !preview?.alreadyRun && field.startsWith(CLEAR_MASTER_OVERRIDE_PREFIX);

          // Monetary sheet edits: patch the field and totals only — never full recompute.
          if (isGovernmentSheetMonetaryField(field) && !draftMasterOverrideKey) {
            const fieldDefs =
              (payrollConfig?.fields as PayrollFieldDefinition[] | undefined) ?? undefined;
            return commitEdit(
              applyGovernmentSheetMonetaryEdit(row, field, value, {
                payrollFieldDefs: fieldDefs,
              }) as typeof row,
            );
          }

          const recompute = (
            gr: GovRecalcPayload,
            payDaysVal: number,
            arrear?: ReturnType<typeof arrearSnapshotFromRow>,
            incentiveBase: typeof row = row,
            opts?: { clearMonetaryOverrides?: boolean },
          ) => {
            // Older generated-row responses only contained leave metadata. Do
            // not let a stale browser response throw from the calculator; a
            // refreshed response now includes the complete saved context.
            if (!Number.isFinite(Number(gr.payLevel)) || Number(gr.payLevel) < 1) {
              showToast("error", "This saved payroll row is missing its pay level. Refresh the payroll page and try again.");
              return commitEdit(row);
            }
            // Calculation drivers: wipe monthly monetary overrides, then full calc.
            const grForCalc = opts?.clearMonetaryOverrides
              ? clearDayDependentOverridesFromGovRecalc(gr)
              : gr;
            const grReady = ensureReferenceSalariesForRecompute(grForCalc, runY, runM);
            const currentArrear = arrear ?? arrearSnapshotFromRow(incentiveBase);
            const { comp, capped, unpaidDays } = applyGovernmentPayrollRowCompute(row, grReady, payDaysVal, {
              ...computeOpts,
              arrearOverride: currentArrear,
            });
            return commitEdit(
              governmentRowFromCompute(
                row,
                grReady,
                comp,
                capped,
                unpaidDays,
                incentiveBase,
                currentArrear,
                payrollConfig?.fields,
              ) as typeof row,
            );
          };

          if (isClearMasterOverride) {
            // "Use master": drop the one-month override and recalculate from the current master value.
            const key = field.slice(CLEAR_MASTER_OVERRIDE_PREFIX.length) as MasterOverrideKey;
            if (!(MASTER_OVERRIDE_KEYS as readonly string[]).includes(key)) return row;
            const grNext = clearMasterOverride(gr0, key, ((row as { masterCurrent?: MasterValues }).masterCurrent) ?? null);
            return recompute(grNext, row.payDays, undefined, row, { clearMonetaryOverrides: false });
          }

          if (draftMasterOverrideKey === "grossBasic") {
            // A typed Basic is this month's Basic: DA, HRA and CPF are recalculated from it (pay days / leave still apply).
            const basic = Math.max(0, roundMoney(numValue));
            const grNext = setMasterOverride(
              {
                ...gr0,
                grossBasic: basic,
                earningPaidOverrides: withoutKeys(gr0.earningPaidOverrides, ["basicPaid"]) as GovRecalcPayload["earningPaidOverrides"],
              },
              "grossBasic",
              basic,
            );
            return recompute(grNext, row.payDays, undefined, row, { clearMonetaryOverrides: false });
          }

          if (draftMasterOverrideKey) {
            // Other master-owned lines: the typed amount replaces the line for this month only; the row is
            // recalculated so CPF follows a typed DA / HRA / Medical / Transport.
            const fieldDefs = (payrollConfig?.fields as PayrollFieldDefinition[] | undefined) ?? undefined;
            const edited = applyGovernmentSheetMonetaryEdit(row, field, value, { payrollFieldDefs: fieldDefs }) as typeof row;
            if (!edited.govRecalc) return commitEdit(edited);
            const grNext = setMasterOverride(edited.govRecalc, draftMasterOverrideKey, numValue);
            if (field.startsWith("govEarning_")) {
              return recompute(grNext, row.payDays, undefined, edited, { clearMonetaryOverrides: false });
            }
            return commitEdit({ ...edited, govRecalc: grNext });
          }

          if (field === "eolReferenceMonth" || field === "eolReferenceYear") {
            const refMonth =
              field === "eolReferenceMonth"
                ? Math.max(1, Math.min(12, Math.round(Number(value) || 1)))
                : gr0.eolReferenceMonth ?? runM;
            const refYear =
              field === "eolReferenceYear"
                ? Math.max(2000, Math.round(Number(value) || runY))
                : gr0.eolReferenceYear ?? runY;
            const grNext: GovRecalcPayload = {
              ...gr0,
              eolReferenceMonth: refMonth,
              eolReferenceYear: refYear,
              eolDeductionManualOverride: false,
              eolReferenceSalary: undefined,
              eolReferenceWarning: undefined,
            };
            if (isSamePayrollReferencePeriod(refMonth, refYear, runM, runY)) {
              return recompute(grNext, row.payDays, undefined, row, { clearMonetaryOverrides: true });
            }
            void hydrateEolReferenceSalary(employeeUserId, clearDayDependentOverridesFromGovRecalc(grNext), runY, runM).then((grHydrated) => {
              if (activePeriodKeyRef.current !== editPeriodKey) return;
              setEditableRows((prev) =>
                prev.map((r) => {
                  if (r.employeeUserId !== employeeUserId || !r.govRecalc) return r;
                  const next = recompute(grHydrated, r.payDays, undefined, r, { clearMonetaryOverrides: true });
                  const cacheKey = payrollRowCacheKey(payrollPeriodKey(runYear, runMonth), employeeUserId);
                  runRowEditsRef.current.set(cacheKey, next);
                  resolvedPayrollByUserIdRef.current.set(cacheKey, next as RunPayrollRowLike);
                  return next;
                }),
              );
            });
            return commitEdit(row);
          }

          if (field === "hplReferenceMonth" || field === "hplReferenceYear") {
            const refMonth =
              field === "hplReferenceMonth"
                ? Math.max(1, Math.min(12, Math.round(Number(value) || 1)))
                : gr0.hplReferenceMonth ?? runM;
            const refYear =
              field === "hplReferenceYear"
                ? Math.max(2000, Math.round(Number(value) || runY))
                : gr0.hplReferenceYear ?? runY;
            const grNext: GovRecalcPayload = {
              ...gr0,
              hplReferenceMonth: refMonth,
              hplReferenceYear: refYear,
              hplDeductionManualOverride: false,
              hplReferenceSalary: undefined,
              hplReferenceWarning: undefined,
            };
            if (isSamePayrollReferencePeriod(refMonth, refYear, runM, runY)) {
              return recompute(grNext, row.payDays, undefined, row, { clearMonetaryOverrides: true });
            }
            void hydrateHplReferenceSalary(employeeUserId, clearDayDependentOverridesFromGovRecalc(grNext), runY, runM).then((grHydrated) => {
              if (activePeriodKeyRef.current !== editPeriodKey) return;
              setEditableRows((prev) =>
                prev.map((r) => {
                  if (r.employeeUserId !== employeeUserId || !r.govRecalc) return r;
                  const next = recompute(grHydrated, r.payDays, undefined, r, { clearMonetaryOverrides: true });
                  const cacheKey = payrollRowCacheKey(payrollPeriodKey(runYear, runMonth), employeeUserId);
                  runRowEditsRef.current.set(cacheKey, next);
                  resolvedPayrollByUserIdRef.current.set(cacheKey, next as RunPayrollRowLike);
                  return next;
                }),
              );
            });
            return commitEdit(row);
          }

          if (field === "electricityUnitsConsumed") {
            // Entering units switches this month to tariff/unit-based calc.
            // Clear only the Electricity freeze so Water/CPF/etc. sheet edits stay.
            const paid = { ...(gr0.deductionPaidOverrides ?? {}) };
            delete (paid as Partial<Record<string, number>>).electricity;
            const grNext: GovRecalcPayload = {
              ...gr0,
              electricityUnitsConsumed: Math.max(0, Number(value) || 0),
              electricityMode: "unit_based",
              electricityApplicable: gr0.electricityApplicable !== false,
              electricityManualOverride: false,
              deductionPaidOverrides: Object.keys(paid).length > 0 ? paid : undefined,
            };
            return recompute(grNext, row.payDays, undefined, row, { clearMonetaryOverrides: false });
          }

          if (field === "nightHours") {
            const grNext: GovRecalcPayload = {
              ...clearNightAllowanceOverride(gr0),
              nightHours: Math.max(0, Number(value) || 0),
            };
            return recompute(grNext, row.payDays, undefined, row, { clearMonetaryOverrides: false });
          }

          if (field === "nightAllowanceRate") {
            const grNext: GovRecalcPayload = {
              ...clearNightAllowanceOverride(gr0),
              nightAllowanceRate: Math.max(0, Number(value) || 0),
            };
            return recompute(grNext, row.payDays, undefined, row, { clearMonetaryOverrides: false });
          }

          if (field === "leaveLines") {
            // The whole list of HPL / EOL lines (JSON). Every line is calculated on its own month and summed.
            let parsed: unknown = [];
            try {
              parsed = JSON.parse(String(value));
            } catch {
              parsed = [];
            }
            const lines: LeaveLine[] = (Array.isArray(parsed) ? parsed : [])
              .map((raw): LeaveLine => {
                const l = (raw ?? {}) as Partial<LeaveLine>;
                const month = Math.max(1, Math.min(12, Math.round(Number(l.month) || runM)));
                const year = Math.max(2000, Math.round(Number(l.year) || runY));
                const lineDim = daysInMonthOf(year, month);
                return {
                  type: l.type === "EOL" ? "EOL" : "HPL",
                  month,
                  year,
                  days: Math.max(0, Math.min(99, Math.round(Number(l.days) || 0))),
                  ...(l.grossBasic != null ? { grossBasic: l.grossBasic } : {}),
                  ...(l.daPercent != null ? { daPercent: l.daPercent } : {}),
                  ...(l.daysInMonth != null ? { daysInMonth: l.daysInMonth } : {}),
                  ...(l.warning ? { warning: l.warning } : {}),
                };
              });
            const sumDays = (t: "HPL" | "EOL") =>
              lines.filter((l) => l.type === t).reduce((s, l) => s + Math.min(l.days, daysInMonthOf(l.year, l.month)), 0);
            const grNext: GovRecalcPayload = {
              ...gr0,
              leaveLines: lines,
              hplDays: sumDays("HPL"),
              eolDays: sumDays("EOL"),
              hplDeductionManualOverride: false,
              eolDeductionManualOverride: false,
            };
            const unresolved = lines.some(
              (l) => l.days > 0 && !(l.month === runM && l.year === runY) && (l.grossBasic == null || l.daPercent == null),
            );
            if (unresolved) {
              // The month lookup is asynchronous. Its result may only add the looked-up Basic / DA % / days to the lines
              // that are on the row WHEN IT FINISHES; it never replaces the list, so lines and days typed meanwhile survive.
              const token = Symbol("leave-lookup");
              leaveLookupsRef.current.set(employeeUserId, token);
              queueMicrotask(() => setLeaveLookupBusy(leaveLookupsRef.current.size > 0));
              void hydrateLeaveLines(employeeUserId, grNext, runY, runM)
                .then((grHydrated) => {
                  if (activePeriodKeyRef.current !== editPeriodKey) return;
                  setEditableRows((prev) =>
                    prev.map((r) => {
                      if (r.employeeUserId !== employeeUserId || !r.govRecalc) return r;
                      const grCurrent: GovRecalcPayload = {
                        ...r.govRecalc,
                        leaveLines: applyResolvedLeaveBasis(r.govRecalc.leaveLines ?? [], grHydrated.leaveLines ?? []),
                      };
                      const next = recompute(grCurrent, r.payDays, undefined, r, { clearMonetaryOverrides: true });
                      const cacheKey = payrollRowCacheKey(payrollPeriodKey(runYear, runMonth), employeeUserId);
                      runRowEditsRef.current.set(cacheKey, next);
                      resolvedPayrollByUserIdRef.current.set(cacheKey, next as RunPayrollRowLike);
                      return next;
                    }),
                  );
                })
                .finally(() => {
                  if (leaveLookupsRef.current.get(employeeUserId) === token) leaveLookupsRef.current.delete(employeeUserId);
                  setLeaveLookupBusy(leaveLookupsRef.current.size > 0);
                });
            }
            return recompute(grNext, row.payDays, undefined, row, { clearMonetaryOverrides: true });
          }

          if (field === "hplDays" || field === "eolDays") {
            const grNext: GovRecalcPayload = {
              ...gr0,
              [field]: Math.max(0, Math.min(dim, Math.round(Number(value) || 0))),
            };
            return recompute(grNext, row.payDays, undefined, row, { clearMonetaryOverrides: true });
          }

          const next = { ...row, [field]: numValue } as typeof row;
          const recalcGovTakeHome = () => {
            next.takeHome = sumMoney(
              Number(next.netPay) || 0,
              Number(next.incentive) || 0,
              Number(next.prBonus) || 0,
              Number(next.reimbursement) || 0,
            );
          };
          if (field === "payDays") {
            return recompute(gr0, numValue, undefined, next, { clearMonetaryOverrides: true });
          }
          if (field === "unpaidLeaveDays") {
            const unpaid = Math.max(0, Math.min(dim, Math.round(Number(numValue) || 0)));
            const capped = Math.max(0, dim - unpaid);
            return recompute(gr0, capped, undefined, next, { clearMonetaryOverrides: true });
          }
          if (["incentive", "prBonus", "reimbursement", "tds"].includes(field)) {
            recalcGovTakeHome();
            return commitEdit(next);
          }
          if (field === "takeHome") {
            next.takeHome = numValue;
            return commitEdit(next);
          }
          if (field === "ctc") {
            next.ctc = numValue;
            return commitEdit(next);
          }
          return commitEdit(next);
        }

        const numValue = typeof value === "number" ? value : Number(value) || 0;
        const next = { ...row, [field]: numValue } as typeof row;
        const recalcTakeHome = () => {
          next.takeHome = next.netPay - (next.tds ?? 0) + (next.incentive ?? 0) + (next.prBonus ?? 0) + (next.reimbursement ?? 0);
        };
        const recalcCtc = () => {
          const base = row.ctcBase ?? row.ctc;
          next.ctc = base + (next.incentive ?? 0) + (next.prBonus ?? 0);
        };
        if (field === "payDays") {
          const newPayDays = Math.max(0, Math.min(payDaysMax, numValue));
          const grossMonthly =
            row.grossMonthly ?? proportion(row.grossPay, payDenom, row.payDays || row.rawPayDays || 1);
          next.payDays = newPayDays;
          if (newPayDays > 0) next.payDaysSuppressedMinAttendance = false;
          next.grossPay = newPayDays === 0 ? 0 : proportion(grossMonthly, newPayDays, payDenom);
          if (newPayDays === 0) {
            next.profTax = 0;
          } else if (row.payDays === 0 && row.profTax === 0) {
            next.profTax = row.profTaxMonthly ?? companyPt;
          }
          const ratio = row.payDays > 0 && newPayDays > 0 ? newPayDays / row.payDays : newPayDays === 0 ? 0 : 1;
          next.pfEmployee = roundMoney(row.pfEmployee * ratio);
          next.pfEmployer = roundMoney(row.pfEmployer * ratio);
          next.esicEmployee = roundMoney(row.esicEmployee * ratio);
          next.esicEmployer = roundMoney(row.esicEmployer * ratio);
          next.deductions = next.pfEmployee + next.esicEmployee + next.profTax;
          next.netPay = next.grossPay - next.deductions;
          recalcTakeHome();
          recalcCtc();
        } else if (["grossPay", "pfEmployee", "esicEmployee", "profTax"].includes(field)) {
          next.deductions = next.pfEmployee + next.esicEmployee + next.profTax;
          next.netPay = next.grossPay - next.deductions;
          recalcTakeHome();
          recalcCtc();
        } else if (field === "deductions") {
          next.netPay = next.grossPay - numValue;
          recalcTakeHome();
          recalcCtc();
        } else if (["incentive", "prBonus", "reimbursement", "tds"].includes(field)) {
          recalcTakeHome();
          recalcCtc();
        } else if (field === "netPay") {
          recalcTakeHome();
          recalcCtc();
        } else if (field === "takeHome") {
          next.takeHome = numValue;
          recalcCtc();
        } else if (field === "ctc") {
          next.ctc = numValue;
        }
        return commitEdit(next);
      })
    );
  }

  useEffect(() => {
    if (!canManage) return;
    let cancelled = false;
    setMastersLoading(true);
    (async () => {
      try {
        const res = await fetch("/api/payroll/master?all=1");
        const data = await res.json();
        if (!res.ok) throw new Error(data?.error || "Failed to load masters");
        if (!cancelled) setMasters(data.masters || []);
      } catch {
        if (!cancelled) setMasters([]);
      } finally {
        if (!cancelled) setMastersLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [canManage]);

  useEffect(() => {
    if (!canManage) return;
    return onHrmsChange(
      (kind) => {
        if (kind !== "payroll_master" && kind !== "employee") return;

        if (kind === "employee" && tab === "slips") {
          setEmployeesLoading(true);
          (async () => {
            try {
              const res = await fetch("/api/employees");
              const data = await res.json();
              const raw = data.employees ?? [];
              const list = buildPayslipEmployeeOptions(raw, masters);
              setEmployees(list);
              setSelectedEmployeeId((prev) => (prev && list.some((e) => e.id === prev) ? prev : ""));
            } catch {
              setEmployees([]);
              setSelectedEmployeeId("");
            } finally {
              setEmployeesLoading(false);
            }
          })();
        }

        if (kind === "payroll_master" || kind === "employee") {
          setMastersLoading(true);
          (async () => {
            try {
              const res = await fetch("/api/payroll/master?all=1");
              const data = await res.json();
              if (!res.ok) throw new Error(data?.error || "Failed to load masters");
              setMasters(data.masters || []);
            } catch {
              setMasters([]);
            } finally {
              setMastersLoading(false);
            }
          })();
        }
      },
      { kinds: ["payroll_master", "employee"] },
    );
  }, [canManage, tab, masters]);

  useEffect(() => {
    if (!canManage) return;
    let cancelled = false;
    (async () => {
      try {
        const res = await fetch("/api/company/me");
        const data = await res.json();
        if (cancelled) return;
        const pt = data?.company?.professional_tax_monthly;
        setCompanyPt(pt != null && Number(pt) >= 0 ? Number(pt) : 200);
        setCompanyTransportSettings(normalizeTransportAllowanceSettings(data?.company));
      } catch {
        if (!cancelled) {
          setCompanyPt(200);
          setCompanyTransportSettings(DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS);
        }
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [canManage]);

  useEffect(() => {
    if (!masters.length) {
      setMasterGrid([]);
      return;
    }
    setMasterGrid(
      masters
        .map((row) => buildMasterGridRow(row, companyPt, companyTransportSettings))
        .filter((r): r is MasterGridRow => r != null)
    );
  }, [masters, companyPt, companyTransportSettings]);

  const daysInSelectedMonth = new Date(
    parseInt(runYear, 10),
    parseInt(runMonth, 10),
    0
  ).getDate();
  const runDay = String(daysInSelectedMonth);
  const selectedRunPeriodKey = payrollPeriodKey(runYear, runMonth);
  const draftHydrationLoading = canManage && tab === "run" && draftLoadedPeriodKey !== selectedRunPeriodKey;

  function switchRunPeriod(nextMonth: string, nextYear: string) {
    if (nextMonth === runMonth && nextYear === runYear) return;
    if (running || draftSaving || auditSaving) return;
    if (draftDirty && !window.confirm("You have unsaved changes. Switch month anyway?")) return;
    if (auditDirty && !window.confirm("You have unsaved audit edits. Switch month anyway?")) return;

    // Clear current-period UI/cache state in the selector event itself. This
    // prevents old preview rows from hydrating during the effects transition.
    activePeriodKeyRef.current = payrollPeriodKey(nextYear, nextMonth);
    runRowEditsRef.current.clear();
    editedRunRowKeysRef.current.clear();
    changedDraftFieldsRef.current.clear();
    resolvedPayrollByUserIdRef.current.clear();
    draftPayloadByUserRef.current.clear();
    auditDirectFieldsRef.current.clear();
    draftDirtyRef.current = false;
    auditDirtyRef.current = false;
    setPreview(null);
    setEditableRows([]);
    setPreviewMeta(emptyPaginationMeta(previewPerPage));
    setPreviewLoading(true);
    setDraftMeta(null);
    setDraftDirty(false);
    setDraftLoadedPeriodKey("");
    setDraftLoadError(null);
    setDraftRevision((revision) => revision + 1);
    setResolvedRevision((revision) => revision + 1);
    setPreviewPage(1);
    setRunError(null);
    exitAuditMode();
    setRunMonth(nextMonth);
    setRunYear(nextYear);
  }

  async function takeOverAndRefreshPayroll() {
    if (running || draftSaving || auditSaving) return;
    const hasUnsavedEdits = draftDirtyRef.current || auditDirtyRef.current || runRowEditsRef.current.size > 0;
    if (hasUnsavedEdits && !window.confirm("Taking over will reload the latest saved payroll values and discard unsaved edits in this tab. Continue?")) return;

    const didAcquire = await payrollLease.acquire(true);
    if (!didAcquire) return;

    runRowEditsRef.current.clear();
    editedRunRowKeysRef.current.clear();
    changedDraftFieldsRef.current.clear();
    resolvedPayrollByUserIdRef.current.clear();
    draftPayloadByUserRef.current.clear();
    auditDirectFieldsRef.current.clear();
    draftDirtyRef.current = false;
    auditDirtyRef.current = false;
    setDraftDirty(false);
    setAuditDirty(false);
    setDraftMeta(null);
    setDraftLoadedPeriodKey("");
    setDraftLoadError(null);
    setPreview(null);
    setPreviewLoading(true);
    exitAuditMode();
    setLeaseRefreshNonce((value) => value + 1);
  }

  useEffect(() => {
    activePeriodKeyRef.current = payrollPeriodKey(runYear, runMonth);
    runRowEditsRef.current.clear();
    editedRunRowKeysRef.current.clear();
    changedDraftFieldsRef.current.clear();
    resolvedPayrollByUserIdRef.current.clear();
    draftPayloadByUserRef.current.clear();
    setDraftMeta(null);
    setDraftDirty(false);
    setDraftRevision(0);
    setResolvedRevision((n) => n + 1);
  }, [runYear, runMonth]);

  useEffect(() => {
    if (!canManage || tab !== "run") return;
    let cancelled = false;
    const requestedPeriodKey = payrollPeriodKey(runYear, runMonth);
    (async () => {
      try {
        const res = await fetch(
          `/api/payroll/drafts?year=${encodeURIComponent(runYear)}&month=${encodeURIComponent(String(parseInt(runMonth, 10)))}`,
        );
        const data = await res.json();
        if (cancelled || activePeriodKeyRef.current !== requestedPeriodKey) return;
        if (!res.ok) {
          setDraftLoadError(data?.message || data?.error || "Could not verify saved payroll draft for this period.");
          return;
        }
        const map = draftStoredMapFromEmployees(requestedPeriodKey, (data.employees ?? []) as DraftEmployeeApi[]);
        draftPayloadByUserRef.current = map;
        // Drop calculated cache so draft payloads win on re-hydrate (keep unsaved edits).
        if (!draftDirtyRef.current) {
          runRowEditsRef.current.clear();
          resolvedPayrollByUserIdRef.current.clear();
        }
        if (data.exists && data.draft) {
          setDraftMeta({
            id: String(data.draft.id),
            version: Number(data.draft.version ?? 1),
            updatedAt: data.draft.updatedAt ?? null,
            employeeCount: Number(data.draft.employeeCount ?? map.size),
          });
          setDraftDirty(false);
        } else {
          setDraftMeta(null);
        }
        setDraftLoadError(null);
        setDraftLoadedPeriodKey(requestedPeriodKey);
        setDraftRevision((n) => n + 1);
      } catch {
        if (!cancelled) setDraftLoadError("Could not verify saved payroll draft for this period. Retry after reloading.");
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [canManage, tab, runYear, runMonth, leaseRefreshNonce]);

  useEffect(() => {
    draftDirtyRef.current = draftDirty;
  }, [draftDirty]);

  useEffect(() => {
    auditDirtyRef.current = auditDirty;
  }, [auditDirty]);

  useEffect(() => {
    if (!draftDirty) return;
    const onBeforeUnload = (e: BeforeUnloadEvent) => {
      e.preventDefault();
      e.returnValue = "";
    };
    window.addEventListener("beforeunload", onBeforeUnload);
    return () => window.removeEventListener("beforeunload", onBeforeUnload);
  }, [draftDirty]);

  useEffect(() => {
    if (!canManage || tab !== "run") return;
    let cancelled = false;
    setPreviewLoading(true);
    (async () => {
      try {
        const qs = buildPaginatedQuery({
          page: previewPage,
          perPage: previewPerPage,
          search: debouncedPreviewSearch,
          filters: {
            division: previewDivisionName || undefined,
            department: previewDepartmentName || undefined,
            designation: previewDesignationName || undefined,
          },
        });
        const res = await fetch(
          `/api/payroll/run?year=${runYear}&month=${runMonth}&runDay=${runDay}&${qs}`,
        );
        const data = await res.json();
        const selectedPeriod = payrollPeriodKey(runYear, runMonth);
        const responseMatchesPeriod = Number(data.preview?.year) === Number(runYear) && Number(data.preview?.month) === Number(runMonth);
        if (!cancelled && activePeriodKeyRef.current === selectedPeriod && res.ok && responseMatchesPeriod) {
          setPreview(data.preview ?? null);
          setPreviewMeta((data.preview?.meta as PaginationMeta) ?? emptyPaginationMeta(previewPerPage));
          setPayrollConfig(data.payrollConfig ?? data.preview?.payrollConfig ?? null);
        }
        else if (!cancelled && activePeriodKeyRef.current === selectedPeriod) {
          setPreview(null);
          setEditableRows([]);
          setPreviewMeta(emptyPaginationMeta(previewPerPage));
          setPayrollConfig(null);
        }
      } catch {
        if (!cancelled) setPreview(null);
      } finally {
        if (!cancelled) setPreviewLoading(false);
      }
    })();
    return () => { cancelled = true; };
  }, [
    canManage,
    tab,
    runYear,
    runMonth,
    runDay,
    daysInSelectedMonth,
    previewPage,
    previewPerPage,
    debouncedPreviewSearch,
    previewDivisionName,
    previewDepartmentName,
    previewDesignationName,
    leaseRefreshNonce,
  ]);

  useEffect(() => {
    if (!canManage || tab !== "run") return;
    let cancelled = false;
    setPastPeriodsLoading(true);
    (async () => {
      try {
        const res = await fetch("/api/payroll/periods");
        const data = await res.json();
        if (!cancelled && res.ok) setPastPeriods(data.periods ?? []);
        else if (!cancelled) setPastPeriods([]);
      } catch {
        if (!cancelled) setPastPeriods([]);
      } finally {
        if (!cancelled) setPastPeriodsLoading(false);
      }
    })();
    return () => { cancelled = true; };
  }, [canManage, tab]);

  /** Master edit dialog is global; close it when navigating to Run / Slips so it cannot look “stuck” after tab switches or refresh confusion. */
  useEffect(() => {
    if (tab !== "master" && editMasterOpen) setEditMasterOpen(null);
  }, [tab, editMasterOpen]);

  const editMasterPreview = useMemo(() => {
    if (!editMasterOpen) return null;
    if (editPayrollMode === "government" && editGovLevel != null) {
      const gb = parseFloat(editGrossBasic) || 0;
      const da = parseFloat(editDaPercent) || 0;
      const hra = parseFloat(editHraPercent) || 0;
      const med = parseFloat(editMedicalFixed) || 0;
      const pt = parseFloat(editGovPtDefault) || 0;
      const cpf = parseFloat(editCpfDefault) || 0;
      const daCpf = parseFloat(editDaCpfDefault) || 0;
      const tds = parseFloat(editTds) || 0;
      const adv = parseFloat(editAdvanceBonus) || 0;
      try {
        const comp = computeGovernmentMonthlyPayroll({
          grossBasic: gb,
          daPercent: da,
          hraPercent: hra,
          medicalFixed: med,
          payLevel: editGovLevel,
          daysInMonth: 30,
          unpaidDays: 0,
          transportSettings: companyTransportSettings,
          deductionDefaults: {
            incomeTax: tds,
            pt,
            lic: 0,
            cpf,
            daCpf,
            vpf: 0,
            pfLoan: 0,
            postOffice: 0,
            creditSociety: 0,
            electricity: 0,
            water: 0,
            mess: 0,
            loanRecovery: 0,
            welfare: 0,
            hpl: 0,
            eol: 0,
            vehCharge: 0,
            other: 0,
            quarterRent: 0,
          },
        });
        const slab = deriveTransportSlabFromLevel(editGovLevel, gb, companyTransportSettings);
        const statutoryCpf =
          comp.deductions.cpf + comp.deductions.daCpf + comp.deductions.vpf;
        return {
          takeHome: comp.netSalary + adv,
          netSalary: comp.netSalary,
          totalEarnings: comp.totalEarnings,
          transportSlab: slab.transportSlabGroup,
          transportBase: slab.transportBase,
          transportAmount: comp.transportPaid,
          effectiveCpfCore: comp.deductions.cpf,
          statutoryCpf,
          storedCpfDefault: cpf,
        };
      } catch {
        return null;
      }
    }
    const gross = parseFloat(editGross) || 0;
    const basic = parseFloat(editBasic) || 0;
    const hra = parseFloat(editHra) || 0;
    const medical = parseFloat(editMedical) || 0;
    const trans = parseFloat(editTrans) || 0;
    const lta = parseFloat(editLta) || 0;
    const personal = parseFloat(editPersonal) || 0;
    const componentsSum = basic + hra + medical + trans + lta + personal;
    const salaryBreakup =
      componentsSum > 0 ? { basic, hra, medical, trans, lta, personal } : undefined;
    const ptParsed = parseFloat(editPt);
    const ptMonthly = Number.isFinite(ptParsed) && ptParsed >= 0 ? ptParsed : companyPt;
    const tds = parseFloat(editTds) || 0;
    const advanceBonus = parseFloat(editAdvanceBonus) || 0;
    const calc = computePayrollFromGross(gross, editPfEligible, editEsicEligible, ptMonthly, salaryBreakup);
    const takeHome = Math.max(0, calc.takeHome - tds + advanceBonus);
    return { ...calc, takeHome, ptMonthly, tds, advanceBonus };
  }, [
    editMasterOpen,
    editPayrollMode,
    editGovLevel,
    editGrossBasic,
    editDaPercent,
    editHraPercent,
    editMedicalFixed,
    editGovPtDefault,
    editCpfDefault,
    editDaCpfDefault,
    editGross,
    editBasic,
    editHra,
    editMedical,
    editTrans,
    editLta,
    editPersonal,
    editPfEligible,
    editEsicEligible,
    editPt,
    editTds,
    editAdvanceBonus,
    companyPt,
    companyTransportSettings,
  ]);

  const masterHasGovernment = useMemo(
    () => masterGrid.some((r) => r.payrollMode === "government"),
    [masterGrid]
  );

  function patchMasterGridRow(employeeUserId: string, patch: Partial<MasterGridRow>) {
    setMasterGrid((prev) =>
      prev.map((r) => {
        if (r.employeeUserId !== employeeUserId) return r;
        const next = { ...r, ...patch };
        if (next.payrollMode === "government") {
          if (patch.tds !== undefined && patch.incomeTaxDefault === undefined) {
            next.incomeTaxDefault = next.tds;
          }
          if (patch.incomeTaxDefault !== undefined && patch.tds === undefined) {
            next.tds = next.incomeTaxDefault;
          }
          return { ...next, ...computeGovernmentMasterDerived(next, companyTransportSettings) };
        }
        const stat = computeRowStatutory(next);
        return { ...next, ...stat };
      })
    );
  }

  function undoMasterGridRow(employeeUserId: string) {
    const snap = masters.find((m) => m.employeeUserId === employeeUserId);
    if (!snap) return;
    const rebuilt = buildMasterGridRow(snap, companyPt, companyTransportSettings);
    if (!rebuilt) return;
    setMasterGrid((prev) => prev.map((r) => (r.employeeUserId === employeeUserId ? rebuilt : r)));
  }

  /** Opens the salary breakup modal from the current grid row (includes unsaved inline edits). */
  function openPayrollMasterEditDialog(gridRow: MasterGridRow, apiRow?: any) {
    const gross = gridRow.gross;
    const componentsSum =
      gridRow.basic + gridRow.hra + gridRow.medical + gridRow.trans + gridRow.lta + gridRow.personal;
    /** If stored components don’t add up to gross, use the standard split for gross (Basic 50%, HRA 20%, etc.). */
    const split =
      gross > 0 &&
      (componentsSum === 0 || Math.abs(componentsSum - gross) > 2)
        ? defaultSalaryBreakup(gross)
        : componentsSum > 0
          ? {
              basic: gridRow.basic,
              hra: gridRow.hra,
              medical: gridRow.medical,
              trans: gridRow.trans,
              lta: gridRow.lta,
              personal: gridRow.personal,
            }
          : defaultSalaryBreakup(gross);
    setEditMasterTab("structure");
    setEditBankName(String(apiRow?.bankName ?? ""));
    setEditBankAccountHolderName(
      String(apiRow?.bankAccountHolderName ?? apiRow?.employeeName ?? gridRow.employeeName ?? ""),
    );
    setEditBankAccountNumber(String(apiRow?.bankAccountNumber ?? ""));
    setEditBankIfsc(String(apiRow?.bankIfsc ?? ""));
    setEditBankError(null);
    setEditMasterOpen({
      employeeUserId: gridRow.employeeUserId,
      employeeName: gridRow.employeeName,
      employeeEmail: gridRow.employeeEmail,
      master: { grossSalary: gross },
    });
    setEditGross(String(gross || ""));
    setEditBasic(String(split.basic));
    setEditHra(String(split.hra));
    setEditMedical(String(split.medical));
    setEditTrans(String(split.trans));
    setEditLta(String(split.lta));
    setEditPersonal(String(split.personal));
    setEditPfEligible(gridRow.pfEligible);
    setEditEsicEligible(gridRow.esicEligible);
    setEditEffectiveDate(
      gridRow.effectiveStartDate
        ? String(gridRow.effectiveStartDate).slice(0, 10)
        : new Date().toISOString().slice(0, 10)
    );
    const mpt = gridRow.pt;
    setEditPt(mpt != null && Number(mpt) >= 0 ? String(mpt) : String(companyPt));
    setEditTds(String(gridRow.tds ?? 0));
    setEditAdvanceBonus(String(gridRow.advanceBonus ?? 0));
    setEditReason("UpdateOnly");

    const m = apiRow?.master;
    setEditPayrollMode(gridRow.payrollMode === "government" ? "government" : "private");
    setEditGovLevel(gridRow.governmentPayLevel);
    if (gridRow.payrollMode === "government") {
      setEditGrossBasic(String(gridRow.gross));
      setEditDaPercent(String(gridRow.daPercent));
      setEditHraPercent(String(gridRow.hraPercent));
      setEditMedicalFixed(String(gridRow.medicalFixed));
      setEditGovPtDefault(String(gridRow.pt));
      setEditCpfDefault(String(gridRow.cpfDefault));
      setEditDaCpfDefault(String(gridRow.daCpfDefault));
      setEditTds(String(gridRow.incomeTaxDefault ?? gridRow.tds ?? 0));
    } else {
      setEditGrossBasic(String(m?.grossBasic ?? gridRow.gross ?? ""));
      setEditDaPercent(String(m?.daPercent ?? 53));
      setEditHraPercent(String(m?.hraPercent ?? 30));
      setEditMedicalFixed(String(m?.medicalFixed ?? 3000));
      setEditGovPtDefault(String(m?.ptDefault ?? m?.pt ?? 200));
      setEditCpfDefault(String(m?.cpfDefault ?? 0));
      setEditDaCpfDefault(String(m?.daCpfDefault ?? 0));
    }
  }

  async function saveMasterGridRow(employeeUserId: string) {
    const row = masterGrid.find((r) => r.employeeUserId === employeeUserId);
    if (!row) return;
    if (!row.effectiveStartDate) {
      showToast("error", "Set applicable month / effective start date before saving.");
      return;
    }
    setMasterRowSaving(employeeUserId);
    try {
      if (row.payrollMode === "government") {
        if (row.governmentPayLevel == null) {
          showToast("error", "Set Government pay level on the employee profile before saving.");
          setMasterRowSaving(null);
          return;
        }
        const res = await fetch("/api/payroll/master", {
          method: "PATCH",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({
            employeeUserId,
            revision: row.revision,
            payrollMode: "government",
            grossBasic: row.gross,
            daPercent: row.daPercent,
            hraPercent: row.hraPercent,
            medicalFixed: row.medicalFixed,
            pfEligible: true,
            esicEligible: false,
            effectiveStartDate: row.effectiveStartDate,
            reasonForChange: "Payroll master grid",
            ptDefault: row.pt,
            cpfDefault: row.cpfDefault,
            daCpfDefault: row.daCpfDefault,
            incomeTaxDefault: row.incomeTaxDefault,
            tds: row.tds,
            advanceBonus: row.advanceBonus,
            licDefault: row.licDefault,
            messDefault: row.messDefault,
            welfareDefault: row.welfareDefault,
            vpfDefault: row.vpfDefault,
            pfLoanDefault: row.pfLoanDefault,
            postOfficeDefault: row.postOfficeDefault,
            creditSocietyDefault: row.creditSocietyDefault,
            electricityDefault: row.electricityDefault,
            waterDefault: row.waterDefault,
            loanRecoveryDefault: row.loanRecoveryDefault,
            vehChargeDefault: row.vehChargeDefault,
            otherDeductionDefault: row.otherDeductionDefault,
          }),
        });
        const data = await res.json();
        if (!res.ok) throw new Error(data?.error || "Failed to update");
        showToast("success", "Payroll master updated");
        dispatchHrmsChange("payroll_master");
        const refresh = await fetch("/api/payroll/master?all=1");
        const refreshData = await refresh.json();
        if (refresh.ok) setMasters(refreshData.masters || []);
        setMasterRowSaving(null);
        return;
      }
      const res = await fetch("/api/payroll/master", {
        method: "PATCH",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          employeeUserId,
          revision: row.revision,
          grossSalary: row.gross,
          basic: row.basic,
          hra: row.hra,
          medical: row.medical,
          trans: row.trans,
          lta: row.lta,
          personal: row.personal,
          pfEligible: row.pfEligible,
          esicEligible: row.esicEligible,
          effectiveStartDate: row.effectiveStartDate,
          reasonForChange: "Payroll master grid",
          pt: row.pt,
          tds: row.tds,
          advanceBonus: row.advanceBonus,
        }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data?.error || "Failed to update");
      showToast("success", "Payroll master updated");
      dispatchHrmsChange("payroll_master");
      const refresh = await fetch("/api/payroll/master?all=1");
      const refreshData = await refresh.json();
      if (refresh.ok) setMasters(refreshData.masters || []);
    } catch (e: any) {
      showToast("error", e?.message || "Failed to update");
    } finally {
      setMasterRowSaving(null);
    }
  }

  async function saveEditMasterBank() {
    if (!editMasterOpen) return;
    const bankErr = validateBankDetails({
      bankName: editBankName,
      bankAccountHolderName: editBankAccountHolderName,
      bankAccountNumber: normalizeDigits(editBankAccountNumber),
      bankIfsc: editBankIfsc,
      legalName: editMasterOpen.employeeName ?? "",
    });
    if (bankErr) {
      setEditBankError(bankErr);
      showToast("error", bankErr);
      return;
    }
    setEditSaving(true);
    setEditBankError(null);
    try {
      const res = await fetch("/api/payroll/master", {
        method: "PATCH",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          employeeUserId: editMasterOpen.employeeUserId,
          updateBankOnly: true,
          bankName: editBankName.trim(),
          bankAccountHolderName: editBankAccountHolderName.trim(),
          bankAccountNumber: normalizeDigits(editBankAccountNumber),
          bankIfsc: normalizeIfscInput(editBankIfsc),
        }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data?.error || "Failed to save bank details");
      showToast("success", "Bank details updated");
      dispatchHrmsChange("payroll_master");
      setEditMasterOpen(null);
      setEditMasterTab("structure");
      const refresh = await fetch("/api/payroll/master?all=1");
      const refreshData = await refresh.json();
      if (refresh.ok) setMasters(refreshData.masters || []);
    } catch (e: any) {
      showToast("error", e?.message || "Failed to save bank details");
    } finally {
      setEditSaving(false);
    }
  }

  async function handleSaveMaster(e: FormEvent) {
    e.preventDefault();
    if (!editMasterOpen) return;
    if (editMasterTab === "bank") {
      await saveEditMasterBank();
      return;
    }
    setEditSaving(true);
    try {
      const pt = parseFloat(editPt);
      const tds = parseFloat(editTds) || 0;
      const advanceBonus = parseFloat(editAdvanceBonus) || 0;
      if (editPayrollMode === "government") {
        if (editGovLevel == null) {
          showToast("error", "Set Government pay level on the employee profile before saving.");
          setEditSaving(false);
          return;
        }
        const gb = parseFloat(editGrossBasic) || 0;
        if (gb <= 0) {
          showToast("error", "Gross basic is required.");
          setEditSaving(false);
          return;
        }
        const res = await fetch("/api/payroll/master", {
          method: "PATCH",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({
            employeeUserId: editMasterOpen.employeeUserId,
            payrollMode: "government",
            grossBasic: gb,
            daPercent: parseFloat(editDaPercent) || 53,
            hraPercent: parseFloat(editHraPercent) || 30,
            medicalFixed: parseFloat(editMedicalFixed) || 3000,
            pfEligible: true,
            esicEligible: false,
            effectiveStartDate: editEffectiveDate,
            reasonForChange: editReason,
            tds,
            advanceBonus,
            ptDefault: parseFloat(editGovPtDefault) || 200,
            cpfDefault: parseFloat(editCpfDefault) || 0,
            daCpfDefault: parseFloat(editDaCpfDefault) || 0,
            incomeTaxDefault: tds,
          }),
        });
        const data = await res.json();
        if (!res.ok) throw new Error(data?.error || "Failed to update");
        showToast("success", "Payroll master updated");
      dispatchHrmsChange("payroll_master");
        setEditMasterOpen(null);
        const refresh = await fetch("/api/payroll/master?all=1");
        const refreshData = await refresh.json();
        if (refresh.ok) setMasters(refreshData.masters || []);
        setEditSaving(false);
        return;
      }
      const gross = parseFloat(editGross) || 0;
      const basic = parseFloat(editBasic) || 0;
      const hra = parseFloat(editHra) || 0;
      const medical = parseFloat(editMedical) || 0;
      const trans = parseFloat(editTrans) || 0;
      const lta = parseFloat(editLta) || 0;
      const personal = parseFloat(editPersonal) || 0;
      const res = await fetch("/api/payroll/master", {
        method: "PATCH",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          employeeUserId: editMasterOpen.employeeUserId,
          payrollMode: "private",
          grossSalary: gross,
          basic: basic || undefined,
          hra: hra || undefined,
          medical: medical || undefined,
          trans: trans || undefined,
          lta: lta || undefined,
          personal: personal || undefined,
          pfEligible: editPfEligible,
          esicEligible: editEsicEligible,
          effectiveStartDate: editEffectiveDate,
          reasonForChange: editReason,
          pt: Number.isFinite(pt) && pt >= 0 ? pt : undefined,
          tds,
          advanceBonus,
        }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data?.error || "Failed to update");
      showToast("success", "Payroll master updated");
      dispatchHrmsChange("payroll_master");
      setEditMasterOpen(null);
      const refresh = await fetch("/api/payroll/master?all=1");
      const refreshData = await refresh.json();
      if (refresh.ok) setMasters(refreshData.masters || []);
    } catch (e: any) {
      showToast("error", e?.message || "Failed to update");
    } finally {
      setEditSaving(false);
    }
  }

  function mergeRunRowWithEditsAndDraft(r: (typeof editableRows)[number]): (typeof editableRows)[number] {
    const uid = String(r.employeeUserId ?? "");
    const denom = preview?.daysInMonth ?? preview?.workingDaysInFullMonth ?? 30;
    const periodKey = payrollPeriodKey(runYear, runMonth);
    const cacheKey = payrollRowCacheKey(periodKey, uid);
    const cached =
      (runRowEditsRef.current.get(cacheKey) as RunPayrollRowLike | undefined) ??
      resolvedPayrollByUserIdRef.current.get(cacheKey);
    const resolved = resolveRunPayrollRow(r as RunPayrollRowLike, {
      denom,
      runYear: parseInt(runYear, 10),
      runMonth: parseInt(runMonth, 10),
      payrollConfig,
      alreadyRun: Boolean(preview?.alreadyRun),
      draftDirty: draftDirtyRef.current,
      preserveEdits: editedRunRowKeysRef.current.has(cacheKey),
      cached: cached ?? null,
      cachedPeriodKey: periodKey,
      draftStored: draftPayloadByUserRef.current.get(cacheKey) ?? null,
    });
    resolvedPayrollByUserIdRef.current.set(cacheKey, resolved);
    return resolved as (typeof editableRows)[number];
  }

  /** Full canonical payroll set for save/audit/prefetch (never page-limited). */
  async function collectAllRunRowsForExport(): Promise<typeof editableRows> {
    return collectRunRowsForExport({ applyUiFilters: false });
  }

  /** Same as grid filters (division / department / search) + all matching employees. */
  async function collectFilteredRunRowsForExport(): Promise<typeof editableRows> {
    return collectRunRowsForExport({ applyUiFilters: true });
  }

  async function collectRunRowsForExport(options?: {
    applyUiFilters?: boolean;
  }): Promise<typeof editableRows> {
    if (draftHydrationLoading || draftLoadError) {
      throw new Error(draftLoadError || "Waiting for this payroll period's saved draft to load.");
    }
    const applyUiFilters = Boolean(options?.applyUiFilters);
    const requestedPeriodKey = payrollPeriodKey(runYear, runMonth);
    const params = new URLSearchParams({
      year: runYear,
      month: runMonth,
      runDay,
      all: "1",
    });
    if (applyUiFilters) {
      const search = debouncedPreviewSearch.trim();
      if (search) params.set("search", search);
      if (previewDivisionName) params.set("division", previewDivisionName);
      if (previewDepartmentName) params.set("department", previewDepartmentName);
      if (previewDesignationName) params.set("designation", previewDesignationName);
    }
    const previewRes = await fetch(`/api/payroll/run?${params.toString()}`);
    const previewData = await previewRes.json();
    if (!previewRes.ok) {
      throw new Error(previewData?.error || "Failed to load payroll rows");
    }
    if (activePeriodKeyRef.current !== requestedPeriodKey) {
      throw new Error("Payroll period changed while its rows were loading. Retry the action in the selected period.");
    }
    if (Number(previewData.preview?.year) !== Number(runYear) || Number(previewData.preview?.month) !== Number(runMonth)) {
      throw new Error("The payroll server returned rows for a different period. Reload before continuing.");
    }
    const allRows = (previewData.preview?.rows ?? []) as typeof editableRows;
    const denom =
      previewData.preview?.daysInMonth ??
      previewData.preview?.workingDaysInFullMonth ??
      preview?.daysInMonth ??
      preview?.workingDaysInFullMonth ??
      30;
    const runY = parseInt(runYear, 10);
    const runM = parseInt(runMonth, 10);
    const alreadyRun = Boolean(previewData.preview?.alreadyRun ?? preview?.alreadyRun);
    const periodKey = payrollPeriodKey(runY, runM);
    const resolved = allRows.map((r) => {
      const uid = String(r.employeeUserId ?? "");
      const cacheKey = payrollRowCacheKey(periodKey, uid);
      const cached =
        (runRowEditsRef.current.get(cacheKey) as RunPayrollRowLike | undefined) ??
        resolvedPayrollByUserIdRef.current.get(cacheKey);
      const row = resolveRunPayrollRow(r as RunPayrollRowLike, {
        denom,
        runYear: runY,
        runMonth: runM,
        payrollConfig: previewData.payrollConfig ?? payrollConfig,
        alreadyRun,
        draftDirty: draftDirtyRef.current,
        preserveEdits: (auditMode && auditDirtyRef.current) || editedRunRowKeysRef.current.has(cacheKey),
        cached: cached ?? null,
        cachedPeriodKey: periodKey,
        draftStored: draftPayloadByUserRef.current.get(cacheKey) ?? null,
      });
      resolvedPayrollByUserIdRef.current.set(cacheKey, row);
      return row as (typeof editableRows)[number];
    });
    setResolvedRevision((n) => n + 1);
    const stubs = resolved.filter((r) => isZeroStubPayrollRow(r as RunPayrollRowLike));
    if (stubs.length > 0) {
      throw new Error(
        `Cannot continue: ${stubs.length} employee row(s) still lack computed payroll values. Reload and try again.`,
      );
    }
    return resolved;
  }

  // Prefetch full period into the canonical map so totals/save/export never depend on the current page.
  useEffect(() => {
    if (!canManage || tab !== "run") return;
    setDraftMasterChanges([]);
    if (preview?.alreadyRun && !auditMode) return;
    const expected = Number(previewMeta.total || 0);
    if (expected <= 0 && draftPayloadByUserRef.current.size === 0) return;
    let cancelled = false;
    (async () => {
      try {
        const allRows = await collectAllRunRowsForExport();
        if (cancelled) return;
        if (!preview?.alreadyRun) {
          // Change banner over the whole period (the grid may show only one page of employees).
          const periodKey = payrollPeriodKey(parseInt(runYear, 10), parseInt(runMonth, 10));
          const changes: MasterChange[] = [];
          for (const row of allRows) {
            const stored = draftPayloadByUserRef.current.get(payrollRowCacheKey(periodKey, String(row.employeeUserId)));
            const change = stored ? draftMasterChangeForRow(stored, row as RunPayrollRowLike) : null;
            if (change) changes.push(change);
          }
          setDraftMasterChanges(changes);
        }
      } catch {
        /* prefetch is best-effort; save/export still resolve on demand */
      }
    })();
    return () => {
      cancelled = true;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [
    canManage,
    tab,
    runYear,
    runMonth,
    runDay,
    draftRevision,
    preview?.alreadyRun,
    previewMeta.total,
    auditMode,
  ]);

  function workbookStatus(): PayrollWorkbookStatus {
    if (preview?.alreadyRun) return "Finalized";
    if (draftDirty) return "Unsaved Preview";
    if (draftMeta) return "Draft";
    return "Calculated Preview";
  }

  async function savePayrollDraft(): Promise<boolean> {
    if (draftHydrationLoading || draftLoadError) {
      showToast("error", draftLoadError || "Wait for the selected period's saved draft to load.");
      return false;
    }
    if (preview?.alreadyRun) {
      showToast("error", "Finalized payroll cannot be saved as a draft.");
      return false;
    }
    if (leaveLookupsRef.current.size > 0) {
      showToast("error", "A leave line is still being recalculated. Wait a moment, then press Save Draft again.");
      return false;
    }
    setDraftSaving(true);
    try {
      const rows = await collectAllRunRowsForExport();
      if (rows.length === 0) {
        throw new Error("No employees to save in draft.");
      }
      // A leave line with empty / 0 / too many days is not saved (the calculation would cap it, so what is saved
      // would differ from what was typed). Duplicate-line warnings do not block.
      const badLeave = rows
        .filter((r) => {
          const lines = (r as { govRecalc?: { leaveLines?: LeaveLine[] } }).govRecalc?.leaveLines;
          return Array.isArray(lines) && lines.some((l) => leaveLineError(l) != null);
        })
        .map((r) => String((r as { employeeName?: string | null; employeeEmail?: string }).employeeName || (r as { employeeEmail?: string }).employeeEmail || r.employeeUserId));
      if (badLeave.length > 0) {
        const names = badLeave.length > 3 ? `${badLeave.slice(0, 3).join(", ")} and ${badLeave.length - 3} more` : badLeave.join(", ");
        showToast("error", `Fix leave lines for ${names} before saving.`);
        return false;
      }
      // Safety check: the leave lines on screen must be exactly the leave lines in what is about to be saved.
      for (const r of rows) {
        const shown = shownLeaveLinesRef.current.get(String(r.employeeUserId));
        if (!shown) continue;
        const sentLines = (r as { govRecalc?: { leaveLines?: LeaveLine[] } }).govRecalc?.leaveLines;
        const diff = leaveLinesMismatch(shown, sentLines);
        if (diff) {
          const who = String((r as { employeeName?: string | null }).employeeName || r.employeeUserId);
          showToast("error", `Not saved: the leave lines on screen for ${who} differ from what would be saved (${diff}). Nothing was saved. Re-enter the leave lines for this employee and try again.`);
          return false;
        }
      }
      const periodKey = payrollPeriodKey(runYear, runMonth);
      const rowsToSave = rowsForPayrollDraftSave(
        rows as Array<(typeof rows)[number] & { employeeUserId: string }>,
        Boolean(draftMeta),
        changedDraftFieldsRef.current,
        (uid) => payrollRowCacheKey(periodKey, uid),
      );
      if (rowsToSave.length === 0) {
        throw new Error("No explicitly edited payroll fields are available to save. Reload the draft and retry.");
      }
      const employees = rowsToSave.map((r) => {
        const anyRow = r as Record<string, unknown>;
        const gm = (anyRow.governmentMonthly ?? null) as Record<string, unknown> | null;
        const totalEarnings =
          typeof gm?.totalEarnings === "number"
            ? gm.totalEarnings
            : typeof r.grossPay === "number"
              ? r.grossPay
              : null;
        const daArr = Number(anyRow.daArrear ?? gm?.daArrearsPaid ?? 0) || 0;
        const trArr = Number(anyRow.transportArrear ?? gm?.transportArrearsPaid ?? 0) || 0;
        const grossArr = Number(anyRow.grossArrear ?? gm?.grossArrear ?? 0) || 0;
        return {
          employeeUserId: r.employeeUserId,
          employeeCode: (anyRow.employeeCode as string | null | undefined) ?? null,
          payrollMasterId: (anyRow.payrollMasterId as string | null | undefined) ?? null,
          payDays: r.payDays,
          grossPay: r.grossPay,
          totalEarnings,
          totalDeductions: r.deductions,
          totalArrears: totalArrearsPaid(daArr, trArr, grossArr),
          netPay: r.netPay,
          remarks: r.govRecalc?.leaveRemarks ?? null,
          ...("changedFields" in r ? { changedFields: r.changedFields } : {}),
          // First save only: the row as calculated before the operator's first edit (the audit's "previous value"; never stored as a save).
          ...(!draftMeta && draftBaselineRowsRef.current.has(payrollRowCacheKey(periodKey, String(r.employeeUserId)))
            ? { baselineRow: { payDays: r.payDays, rowPayload: draftBaselineRowsRef.current.get(payrollRowCacheKey(periodKey, String(r.employeeUserId))) } }
            : {}),
          rowPayload: r,
        };
      });
      // Every employee's current master values (and the results they give) are stored with the draft, so a
      // later Payroll Master change can be shown when the draft is reopened.
      const masterBaselines: Record<string, ReturnType<typeof baselineFromRow>> = {};
      for (const r of rows) {
        const mc = (r as { masterCurrent?: MasterValues }).masterCurrent;
        if (mc && r.governmentMonthly) masterBaselines[String(r.employeeUserId)] = baselineFromRow(mc, r.governmentMonthly);
      }
      // Edits typed while this request is in flight must stay marked as unsaved.
      const sentMasks = snapshotPayrollDraftMasks(changedDraftFieldsRef.current);
      const periodKeyForSave = payrollPeriodKey(runYear, runMonth);
      const draftsUrl = `/api/payroll/drafts?year=${encodeURIComponent(runYear)}&month=${encodeURIComponent(String(parseInt(runMonth, 10)))}`;
      const fetchLatestDraft = async (): Promise<LatestDraft> => {
        const latestRes = await fetch(draftsUrl, { cache: "no-store" });
        const latest = await latestRes.json();
        if (!latestRes.ok) throw new Error(latest?.message || latest?.error || "Could not load the latest saved draft");
        const rowsByUid = storedRowsByEmployee(
          draftStoredMapFromEmployees(periodKeyForSave, (latest.employees ?? []) as DraftEmployeeApi[]),
        );
        return {
          draftId: latest.draft?.id ? String(latest.draft.id) : undefined,
          version: latest.draft?.version != null ? Number(latest.draft.version) : undefined,
          rows: rowsByUid,
        };
      };
      // On a 409 the same field-level patch is re-sent against the latest draft: the
      // user's typed fields win, every other field keeps what the other session saved.
      const outcome = await saveDraftWithConflictRetry({
        patches: employees.map((e) => ({
          employeeUserId: e.employeeUserId,
          changedFields: (e as { changedFields?: string[] }).changedFields,
          rowPayload: e.rowPayload as unknown as Record<string, unknown>,
        })),
        version: draftMeta?.version ?? undefined,
        base: storedRowsByEmployee(draftPayloadByUserRef.current),
        // A first save has no field masks to re-send, so it cannot be retried blindly.
        maxRetries: draftMeta ? 2 : 0,
        send: async (version) => {
          const res = await fetch("/api/payroll/drafts", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({
              year: parseInt(runYear, 10),
              month: parseInt(runMonth, 10),
              version: version ?? undefined,
              clientId: payrollLease.clientId,
              leaseToken: payrollLease.leaseToken,
              replaceAllEmployees: !draftMeta,
              employees,
              masterBaselines,
            }),
          });
          return { status: res.status, body: await res.json() };
        },
        fetchLatest: fetchLatestDraft,
      });
      if (!outcome.ok) {
        if (outcome.status === 409) {
          // Never reload over typed values: adopt the latest version so the next Save
          // applies the still-marked edits on top of it.
          try {
            const latest = await fetchLatestDraft();
            if (latest.draftId) {
              setDraftMeta((m) => ({ id: latest.draftId as string, version: latest.version ?? m?.version ?? 1, updatedAt: m?.updatedAt ?? null, employeeCount: m?.employeeCount ?? latest.rows.size }));
            }
          } catch {
            /* keep the current meta; the edits are untouched either way */
          }
          showToast("error", "Another session is saving this payroll draft at the same time. Your edits are still on screen and still marked unsaved; press Save Draft again.");
          return false;
        }
        const body = outcome.body as { error?: string; message?: string; errors?: { version?: string[] } };
        throw new Error(body?.error || body?.message || body?.errors?.version?.[0] || "Failed to save draft");
      }
      if (!draftMeta) draftBaselineRowsRef.current.clear();
      const data = outcome.body as {
        draft: { id: string; version?: number; updatedAt?: string | null; employeeCount?: number };
        employees?: DraftEmployeeApi[];
        savedEmployeeCount?: number;
        saved_employee_count?: number;
        saved?: number;
        distinctEmployeeCount?: number;
        distinct_employee_count?: number;
      };
      const expected = employees.length;
      const savedCount = Number(data.savedEmployeeCount ?? data.saved_employee_count ?? data.saved ?? expected);
      const distinctCount = Number(data.distinctEmployeeCount ?? data.distinct_employee_count ?? savedCount);
      if (savedCount !== expected || distinctCount !== expected) {
        throw new Error(
          `Draft save incomplete: expected ${expected} employees, saved ${savedCount} (distinct ${distinctCount}).`,
        );
      }
      const map = draftStoredMapFromEmployees(periodKeyForSave, (data.employees ?? []) as DraftEmployeeApi[]);
      const storedEmployeeCount = Number((data.draft as { employeeCount?: number })?.employeeCount ?? data.employees?.length ?? map.size);
      if (map.size !== storedEmployeeCount) {
        throw new Error(
          `Draft save incomplete: expected ${storedEmployeeCount} stored employee payloads, received ${map.size}.`,
        );
      }
      draftPayloadByUserRef.current = map;
      // Forget only what was saved exactly as sent; anything typed during the request stays unsaved.
      const stillDirtyRows = clearSavedPayrollDraftMasks(changedDraftFieldsRef.current, sentMasks);
      for (const key of [...editedRunRowKeysRef.current]) {
        if (!stillDirtyRows.has(key)) editedRunRowKeysRef.current.delete(key);
      }
      setDraftMeta({
        id: String(data.draft.id),
        version: Number(data.draft.version ?? 1),
        updatedAt: data.draft.updatedAt ?? null,
        employeeCount: Number(data.draft.employeeCount ?? map.size),
      });
      draftDirtyRef.current = stillDirtyRows.size > 0; // keep the ref in step so the Generate re-check is exact
      setDraftDirty(stillDirtyRows.size > 0);
      setDraftRevision((n) => n + 1);
      if (outcome.conflicts.length > 0) {
        const nameOf = (uid: string) =>
          String((rows.find((r) => (r as { employeeUserId?: string }).employeeUserId === uid) as { employeeName?: string } | undefined)?.employeeName ?? uid);
        const list = outcome.conflicts.slice(0, 4).map((c) => `${nameOf(c.employeeUserId)} / ${c.field}`).join(", ");
        showToast("success", `Draft saved with your values. Another session had also changed: ${list}${outcome.conflicts.length > 4 ? ` and ${outcome.conflicts.length - 4} more` : ""}.`);
      } else if (outcome.changedElsewhere.length > 0) {
        showToast("success", `Draft saved (${expected} employees). Merged changes another session saved for ${outcome.changedElsewhere.length} employee(s).`);
      } else {
        showToast("success", `Draft saved (${expected} employees).`);
      }
      return true;
    } catch (err: unknown) {
      const msg = err instanceof Error ? err.message : "Failed to save draft";
      showToast("error", msg);
      return false;
    } finally {
      setDraftSaving(false);
    }
  }

  async function resetPayrollDraft() {
    if (preview?.alreadyRun) return;
    const hasDraft = Boolean(draftMeta);
    const ok = window.confirm(
      hasDraft
        ? "Reset to calculation from Payroll Master? The saved draft will be discarded. This cannot be undone."
        : "Reset to calculation from Payroll Master? Unsaved edits will be discarded.",
    );
    if (!ok) return;
    setDraftSaving(true);
    try {
      if (hasDraft) {
        const res = await fetch(
          `/api/payroll/drafts?year=${encodeURIComponent(runYear)}&month=${encodeURIComponent(String(parseInt(runMonth, 10)))}`,
          {
            method: "DELETE",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({ version: draftMeta?.version, clientId: payrollLease.clientId, leaseToken: payrollLease.leaseToken }),
          },
        );
        const data = await res.json();
        if (!res.ok) throw new Error(data?.error || data?.message || "Failed to reset draft");
      }
      runRowEditsRef.current.clear();
      editedRunRowKeysRef.current.clear();
      changedDraftFieldsRef.current.clear();
      resolvedPayrollByUserIdRef.current.clear();
      draftPayloadByUserRef.current.clear();
      setDraftMeta(null);
      setDraftDirty(false);
      // Force preview reload
      setPreview(null);
      setPreviewLoading(true);
      const qs = buildPaginatedQuery({
        page: previewPage,
        perPage: previewPerPage,
        search: debouncedPreviewSearch,
        filters: {
          division: previewDivisionName || undefined,
          department: previewDepartmentName || undefined,
          designation: previewDesignationName || undefined,
        },
      });
      const res = await fetch(`/api/payroll/run?year=${runYear}&month=${runMonth}&runDay=${runDay}&${qs}`);
      const data = await res.json();
      if (!res.ok) throw new Error(data?.error || "Failed to reload calculation");
      setPreview(data.preview ?? null);
      setPreviewMeta((data.preview?.meta as PaginationMeta) ?? emptyPaginationMeta(previewPerPage));
      setPayrollConfig(data.payrollConfig ?? data.preview?.payrollConfig ?? null);
      showToast("success", "Reset to calculation.");
    } catch (err: unknown) {
      showToast("error", err instanceof Error ? err.message : "Reset failed");
    } finally {
      setDraftSaving(false);
      setPreviewLoading(false);
    }
  }

  function discardUnsavedPayrollEdits() {
    if (!draftDirty) return;
    if (!window.confirm("Discard unsaved screen edits and reload the last saved draft or current payroll preview?")) return;
    runRowEditsRef.current.clear();
    editedRunRowKeysRef.current.clear();
    changedDraftFieldsRef.current.clear();
    resolvedPayrollByUserIdRef.current.clear();
    if (!draftMeta) draftPayloadByUserRef.current.clear();
    draftDirtyRef.current = false;
    setDraftDirty(false);
    setDraftRevision((n) => n + 1);
    setResolvedRevision((n) => n + 1);
    showToast("success", draftMeta ? "Reloaded the last saved draft." : "Reloaded the current payroll preview.");
  }

  function exitAuditMode() {
    setAuditMode(false);
    auditDirtyRef.current = false;
    setAuditDirty(false);
    setAuditReasonOpen(false);
    setAuditReason("");
    originalAuditByUserRef.current.clear();
    auditDirectFieldsRef.current.clear();
  }

  async function enterAuditMode() {
    if (!canShowAuditGeneratedAction({ alreadyRun: preview?.alreadyRun, isAdmin: canManage })) {
      showToast("error", "Only an Admin can audit generated payroll.");
      return;
    }
    if (preview?.isLocked) {
      showToast(
        "error",
        "This payroll period is locked. Unlock the period before amending generated payroll.",
      );
      return;
    }
    try {
      const rows = await collectAllRunRowsForExport();
      const snap = new Map<string, PayrollAuditSnapshot>();
      for (const row of rows) {
        const rec = row as Record<string, unknown>;
        const uid = String(row.employeeUserId ?? "");
        if (!uid || !rowHasGeneratedPayrollId(rec)) continue;
        snap.set(uid, snapshotGeneratedPayrollRow(rec));
      }
      originalAuditByUserRef.current = snap;
      setAuditMode(true);
      auditDirtyRef.current = false;
      setAuditDirty(false);
      showToast("success", "AUDIT MODE — Generated Payroll. Edits are not saved until you Update Generated Payroll.");
    } catch (err: unknown) {
      showToast("error", err instanceof Error ? err.message : "Failed to open generated payroll for audit.");
    }
  }

  function collectChangedAuditRows(): Array<{
    row: Record<string, unknown>;
    changes: ReturnType<typeof diffPayrollAuditSnapshots>;
  }> {
    const out: Array<{
      row: Record<string, unknown>;
      changes: ReturnType<typeof diffPayrollAuditSnapshots>;
    }> = [];
    const seen = new Set<string>();
    const currentPeriodPrefix = `${payrollPeriodKey(runYear, runMonth)}:`;
    const source = [
      ...Array.from(resolvedPayrollByUserIdRef.current.entries())
        .filter(([key]) => key.startsWith(currentPeriodPrefix))
        .map(([, row]) => row),
      ...editableRows,
    ];
    for (const row of source) {
      const rec = row as Record<string, unknown>;
      const uid = String(row.employeeUserId ?? "");
      if (!uid || seen.has(uid) || !rowHasGeneratedPayrollId(rec)) continue;
      seen.add(uid);
      const before = originalAuditByUserRef.current.get(uid) ?? snapshotGeneratedPayrollRow(rec);
      const after = snapshotGeneratedPayrollRow(rec);
      const changes = diffPayrollAuditSnapshots(before, after);
      if (changes.length === 0) continue;
      out.push({ row: rec, changes });
    }
    return out;
  }

  function openUpdateGeneratedModal() {
    if (preview?.isLocked) {
      showToast(
        "error",
        "This payroll period is locked. Unlock the period before amending generated payroll.",
      );
      return;
    }
    const changed = collectChangedAuditRows();
    if (changed.length === 0) {
      showToast("error", "No payroll values were changed.");
      return;
    }
    setAuditReason("");
    setAuditReasonOpen(true);
  }

  async function confirmUpdateGeneratedPayroll() {
    const reason = auditReason.trim();
    if (!reason) {
      showToast("error", "A reason for the payroll amendment is required.");
      return;
    }
    const changed = collectChangedAuditRows();
    if (changed.length === 0) {
      showToast("error", "No payroll values were changed.");
      return;
    }
    setAuditSaving(true);
    try {
      const rowsPayload = changed.map(({ row: r }) => ({
        monthlyPayrollId: String(r.monthlyPayrollId ?? ""),
        employeeUserId: r.employeeUserId,
        payDays: r.payDays,
        grossPay: r.grossPay,
        netPay: r.netPay,
        deductions: r.deductions,
        incentive: r.incentive ?? 0,
        prBonus: r.prBonus ?? 0,
        reimbursement: r.reimbursement ?? 0,
        tds: r.tds ?? 0,
        daArrear: r.daArrear,
        transportArrear: r.transportArrear,
        grossArrear: r.grossArrear,
        cpfArrear: r.cpfArrear,
        netArrear: r.netArrear,
        leaveRemarks: (r.govRecalc as Record<string, unknown> | undefined)?.leaveRemarks,
        governmentMonthly: r.governmentMonthly,
        directEditedFields: Array.from(auditDirectFieldsRef.current.get(String(r.employeeUserId ?? "")) ?? []),
      }));
      const res = await fetch("/api/payroll/run/audit", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ reason, year: Number(runYear), month: Number(runMonth), revision: Number(preview?.revision ?? 0), clientId: payrollLease.clientId, leaseToken: payrollLease.leaseToken, rows: rowsPayload }),
      });
      const data = await res.json();
      if (!res.ok) {
        throw new Error(data?.error || data?.message || "Failed to update generated payroll");
      }
      showToast(
        "success",
        `Updated generated payroll for ${data.updated} employee${data.updated === 1 ? "" : "s"}.`,
      );
      setAuditReasonOpen(false);
      setAuditReason("");
      auditDirtyRef.current = false;
      setAuditDirty(false);
      originalAuditByUserRef.current.clear();
      auditDirectFieldsRef.current.clear();
      runRowEditsRef.current.clear();
      resolvedPayrollByUserIdRef.current.clear();
      exitAuditMode();
      const refreshRes = await fetch(
        `/api/payroll/run?year=${runYear}&month=${runMonth}&runDay=${runDay}&all=1`,
      );
      const refreshData = await refreshRes.json();
      if (refreshRes.ok && refreshData.preview) {
        setPreview(refreshData.preview);
        setPayrollConfig(refreshData.payrollConfig ?? null);
        const snap = new Map<string, PayrollAuditSnapshot>();
        for (const row of (refreshData.preview.rows ?? []) as Array<Record<string, unknown>>) {
          const uid = String(row.employeeUserId ?? "");
          if (!uid || !rowHasGeneratedPayrollId(row)) continue;
          snap.set(uid, snapshotGeneratedPayrollRow(row));
        }
        originalAuditByUserRef.current = snap;
      } else {
        setPreview(null);
        showToast("error", "Payroll amendment was saved, but the refreshed payroll state could not be loaded.");
      }
      setResolvedRevision((n) => n + 1);
    } catch (err: unknown) {
      const message = err instanceof Error ? err.message : "Failed to update generated payroll";
      showToast("error", message);
      if (message === PAYROLL_REVISION_CONFLICT) {
        if (auditDirtyRef.current) showToast("error", "Your amendment edits are still on screen and unsaved. Copy them down or press Save again after the page state is refreshed; nothing was reloaded.");
        offerPayrollConflictReload(auditDirtyRef.current);
      }
    } finally {
      setAuditSaving(false);
    }
  }

  async function openAuditHistory() {
    const selected =
      editableRows.find((r) => rowHasGeneratedPayrollId(r as Record<string, unknown>)) ??
      editableRows[0];
    const id = String((selected as Record<string, unknown> | undefined)?.monthlyPayrollId ?? "");
    if (!id) {
      showToast("error", "Select an employee with generated payroll to view audit history.");
      return;
    }
    setAuditHistoryOpen(true);
    setAuditHistoryLoading(true);
    try {
      const res = await fetch(`/api/payroll/monthly/${id}/audits`);
      const data = await res.json();
      if (!res.ok) throw new Error(data?.error || "Failed to load audit history");
      setAuditHistory(Array.isArray(data.audits) ? data.audits : []);
    } catch (err: unknown) {
      showToast("error", err instanceof Error ? err.message : "Failed to load audit history");
      setAuditHistory([]);
    } finally {
      setAuditHistoryLoading(false);
    }
  }

  /** Resolves true when a file was saved (the Downloads menu closes on success). */
  async function downloadRunExcel(kind: "detail" | "summary"): Promise<boolean> {
    try {
      // With no active filters, always use the complete period, never the
      // currently visible page of the preview table.
      // Preview/search filters are display state. The standard payroll reports
      // are complete unless the user explicitly selects a filtered scope.
      const rows = await collectAllRunRowsForExport();
      if (rows.length === 0) {
        showToast(
          "error",
          hasActiveRunFilters
            ? "No employees match the current filters."
            : "No employees to export.",
        );
        return false;
      }
      const runExcelFileName =
        kind === "summary"
          ? payrollExtractWorkbookFilename(runMonth, runYear)
          : payrollDetailWorkbookFilename(runMonth, runYear);
      downloadPayrollRunWorkbook(
        rows.map((r) => {
          const anyRow = r as Record<string, unknown>;
          return {
            employeeUserId: r.employeeUserId,
            employeeName: r.employeeName,
            employeeCode: (anyRow.employeeCode as string | null | undefined) ?? null,
            division: (anyRow.division as string | null | undefined) ?? null,
            department: (anyRow.department as string | null | undefined) ?? null,
            designation: (anyRow.designation as string | null | undefined) ?? null,
            payDays: r.payDays,
            grossPay: r.grossPay,
            netPay: r.netPay,
            deductions: r.deductions,
            incentive: r.incentive,
            prBonus: r.prBonus,
            reimbursement: r.reimbursement,
            tds: r.tds,
            ctc: r.ctc,
            takeHome: r.takeHome,
            bankAccountNumber: (anyRow.bankAccountNumber as string | null | undefined) ?? null,
            payrollMode: r.payrollMode,
            governmentMonthly: r.governmentMonthly as Record<string, unknown> | null,
          };
        }),
        {
          month: parseInt(runMonth, 10),
          year: parseInt(runYear, 10),
          status: workbookStatus(),
          includeDetail: kind === "detail",
          includeSummary: kind === "summary" || kind === "detail",
          divisionName: previewDivisionName || undefined,
          departmentName: previewDepartmentName || undefined,
          designationName: previewDesignationName || undefined,
          payrollFields: payrollConfig?.fields ?? [],
          filename: runExcelFileName,
        },
      );
      showToast("success", `${runExcelFileName} downloaded.`);
      return true;
    } catch (err: unknown) {
      showToast("error", err instanceof Error ? err.message : "Export failed");
      return false;
    }
  }

  async function downloadGeneratedExcel() {
    if (!preview?.existingPeriodId) {
      showToast("error", "No generated payroll period to export.");
      return;
    }
    try {
      const rows = await collectAllRunRowsForExport();
      if (rows.length === 0) {
        showToast(
          "error",
          hasActiveRunFilters
            ? "No employees match the current filters."
            : "No employees to export.",
        );
        return;
      }
      const params = new URLSearchParams({ periodId: preview.existingPeriodId });
      const res = await fetch(`/api/payroll/export?${params.toString()}`);
      const contentType = res.headers.get("content-type") ?? "";
      if (!res.ok) {
        let message = "Failed to download Excel";
        if (contentType.includes("application/json")) {
          const data = await res.json();
          message = data?.error || data?.message || message;
        }
        throw new Error(message);
      }
      const blob = await res.blob();
      const cd = res.headers.get("content-disposition");
      const match = cd?.match(/filename="?([^";\n]+)"?/i);
      triggerBlobDownload(
        blob,
        match?.[1] ?? payrollDetailWorkbookFilename(runMonth, runYear),
      );
      showToast("success", "Excel downloaded.");
    } catch (err: unknown) {
      showToast("error", err instanceof Error ? err.message : "Export failed");
    }
  }

  async function downloadBankLetter(format: BankLetterExportFormat = "docx"): Promise<boolean> {
    setBankLetterLoading(true);
    try {
      // A payroll document is complete by default; audit/search state cannot
      // reduce its recipient population.
      const rows = await collectAllRunRowsForExport();
      if (rows.length === 0) {
        showToast(
          "error",
          hasActiveRunFilters
            ? "Bank letter cannot be generated. No employees match the current filters."
            : "Bank letter cannot be generated. No employees were provided.",
        );
        return false;
      }
      const employees = rows.map((r) =>
        mapRowToBankLetterEmployee(r as BankLetterEmployeeInput & Record<string, unknown>),
      );
      const validated = validateBankLetterEmployees(employees);
      if (!validated.ok) {
        showToast("error", validated.message);
        return false;
      }

      const filename = payrollBankLetterFilenameForFormat(format, runMonth, runYear);

      if (format === "xlsx") {
        const blob = buildBankLetterExcelBlob(employees, runMonth, runYear);
        triggerBlobDownload(blob, filename);
        showToast("success", `${filename} downloaded.`);
        return true;
      }

      if (format === "pdf") {
        const blob = await buildBankLetterPdfBlob(employees, runMonth, runYear);
        triggerBlobDownload(blob, filename);
        showToast("success", `${filename} downloaded.`);
        return true;
      }

      const source = preview?.alreadyRun
        ? "finalized"
        : draftDirty
          ? "unsaved"
          : draftMeta
            ? "draft"
            : "calculated";

      const res = await fetch("/api/payroll/bank-letter", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          year: parseInt(runYear, 10),
          month: parseInt(runMonth, 10),
          source,
          employeeCount: employees.length,
          draftId: draftMeta?.id ?? undefined,
          draftVersion: draftMeta?.version ?? undefined,
          employees,
        }),
      });

      const contentType = res.headers.get("content-type") ?? "";
      if (!res.ok) {
        let message = "Failed to download bank letter";
        if (contentType.includes("application/json")) {
          const data = await res.json();
          message =
            data?.error ||
            data?.message ||
            data?.errors?.employees?.[0] ||
            (typeof data?.errors === "object"
              ? Object.values(data.errors as Record<string, string[]>).flat()[0]
              : null) ||
            message;
        }
        showToast("error", message);
        return false;
      }

      const blob = await res.blob();
      triggerBlobDownload(blob, filename);
      showToast("success", `${filename} downloaded.`);
      return true;
    } catch (err: unknown) {
      showToast("error", err instanceof Error ? err.message : "Failed to download bank letter");
      return false;
    } finally {
      setBankLetterLoading(false);
    }
  }

  async function handleRunPayroll(e: FormEvent) {
    e.preventDefault();
    if (draftHydrationLoading || draftLoadError) {
      showToast("error", draftLoadError || "Wait for the selected period's saved draft to load before generating payroll.");
      return;
    }
    if (auditMode) {
      openUpdateGeneratedModal();
      return;
    }
    if (preview?.alreadyRun && preview?.payrollComplete !== false) {
      showToast("error", "Payroll has already been generated for this month. Use Audit Generated Payroll.");
      return;
    }
    // Unsaved edits are detected from the edit masks (not just the dirty flag) and are
    // saved first with the merge-and-retry save; Generate never proceeds past edits that
    // exist only in this browser.
    // What the screen showed and what the user edited, captured before the save clears the marks.
    const periodKeyForGenerate = payrollPeriodKey(runYear, runMonth);
    const shownBeforeGenerate = storedRowsByEmployee(draftPayloadByUserRef.current);
    const userEditedBeforeGenerate = new Map<string, Set<string>>();
    for (const [rowKey, fields] of changedDraftFieldsRef.current) {
      const uid = rowKey.startsWith(`${periodKeyForGenerate}:`) ? rowKey.slice(periodKeyForGenerate.length + 1) : rowKey;
      userEditedBeforeGenerate.set(uid, new Set(fields));
    }
    const gate = await ensureDraftSavedBeforeGenerate({
      hasUnsaved: () => hasUnsavedDraftEdits(changedDraftFieldsRef.current, editedRunRowKeysRef.current, draftDirtyRef.current),
      confirmSave: () =>
        window.confirm(
          "You have unsaved draft changes. They will be saved to the draft first so finalized values stay auditable.\n\nOK: save the draft and continue. Cancel: stop here (your edits stay on screen).",
        ),
      save: () => savePayrollDraft(),
    });
    if (!gate.proceed) {
      showToast("error", gate.message);
      return;
    }
    // Generate from the LATEST saved draft (the user's typed fields are already saved in it
    // and win). If another session changed values the user did not edit, say so first.
    if (draftMeta || draftPayloadByUserRef.current.size > 0) {
      try {
        const source = await chooseLatestDraftForGenerate({
          shown: shownBeforeGenerate,
          userEdited: userEditedBeforeGenerate,
          fetchLatest: async () => {
            const latestRes = await fetch(
              `/api/payroll/drafts?year=${encodeURIComponent(runYear)}&month=${encodeURIComponent(String(parseInt(runMonth, 10)))}`,
              { cache: "no-store" },
            );
            const latest = await latestRes.json();
            if (!latestRes.ok) throw new Error(latest?.message || latest?.error || "Could not load the latest saved draft");
            const stored = draftStoredMapFromEmployees(periodKeyForGenerate, (latest.employees ?? []) as DraftEmployeeApi[]);
            return {
              rows: storedRowsByEmployee(stored),
              stored,
              draft: latest.draft as { id?: string; version?: number; updatedAt?: string | null; employeeCount?: number } | null,
            };
          },
          confirmChanges: (changes) => {
            const nameOf = (uid: string) =>
              String((editableRows.find((r) => r.employeeUserId === uid) as { employeeName?: string | null } | undefined)?.employeeName ?? uid);
            return window.confirm(
              `Another session changed saved draft values you did not edit:\n\n${describeExternalChanges(changes, nameOf)}\n\nOK: generate using the latest saved draft (your own edits are included). Cancel: stop; nothing is generated.`,
            );
          },
        });
        if (!source.proceed) {
          showToast("error", source.message);
          return;
        }
        // Generate from exactly what the server holds now.
        draftPayloadByUserRef.current = source.latest.stored;
        editedRunRowKeysRef.current.clear();
        resolvedPayrollByUserIdRef.current.clear();
        if (source.latest.draft?.id) {
          setDraftMeta({
            id: String(source.latest.draft.id),
            version: Number(source.latest.draft.version ?? 1),
            updatedAt: source.latest.draft.updatedAt ?? null,
            employeeCount: Number(source.latest.draft.employeeCount ?? source.latest.stored.size),
          });
        }
      } catch (err) {
        showToast("error", err instanceof Error ? err.message : "Could not load the latest saved draft; payroll was not generated.");
        return;
      }
    }
    const sourceLabel = draftMeta
      ? "saved draft values"
      : "current calculated preview values";
    if (
      !window.confirm(
        `Generate / finalize payroll for ${runMonth}/${runYear} using ${sourceLabel}?\n\nThis creates salary slips and cannot be undone from this screen.`,
      )
    ) {
      return;
    }
    setRunError(null);
    setRunning(true);
    try {
      const useCompleteMissing = Boolean(preview?.alreadyRun && preview?.payrollComplete === false);
      const params = new URLSearchParams({
        year: runYear,
        month: runMonth,
        runDay,
        all: "1",
      });

      const previewRes = await fetch(`/api/payroll/run?${params.toString()}`);
      const previewData = await previewRes.json();
      if (!previewRes.ok) {
        throw new Error(previewData?.error || "Failed to load payroll rows for generation");
      }

      const allRows = (previewData.preview?.rows ?? []) as typeof editableRows;
      const sourceRows = (useCompleteMissing
        ? allRows.filter((r) => r.payslipPending)
        : allRows
      ).map((r) => mergeRunRowWithEditsAndDraft(r));

      if (useCompleteMissing && sourceRows.length === 0) {
        throw new Error("No pending employees to add payslips for.");
      }
      if (!useCompleteMissing && sourceRows.length === 0) {
        throw new Error("No employees to generate payroll for.");
      }
      const rowsPayload = sourceRows.map((r) => ({
        employeeUserId: r.employeeUserId,
        payDays: r.payDays,
        grossPay: r.grossPay,
        netPay: r.netPay,
        pfEmployee: r.pfEmployee,
        pfEmployer: r.pfEmployer,
        esicEmployee: r.esicEmployee,
        esicEmployer: r.esicEmployer,
        profTax: r.profTax,
        deductions: r.deductions,
        incentive: r.incentive ?? 0,
        prBonus: r.prBonus ?? 0,
        reimbursement: r.reimbursement ?? 0,
        tds: r.tds ?? 0,
        takeHome: r.takeHome,
        ctc: r.ctc,
        arrearLineIds: Array.isArray(r.arrearLineIds)
          ? r.arrearLineIds
          : Array.isArray(r.arrearLines)
            ? r.arrearLines
                .map((line) => line?.id)
                .filter((id): id is string => typeof id === "string" && id.length > 0)
            : [],
        ...(r.payrollMode === "government" && r.govRecalc
          ? {
              payrollMode: r.payrollMode,
              leaveRemarks: r.govRecalc.leaveRemarks ?? null,
              governmentMonthly: {
                ...(typeof r.governmentMonthly === "object" && r.governmentMonthly
                  ? (r.governmentMonthly as Record<string, unknown>)
                  : {}),
                leaveRemarks: r.govRecalc.leaveRemarks ?? null,
              },
              governmentDeductionDefaults: r.govRecalc.deductionDefaults,
              governmentEarningPaidOverrides: r.govRecalc.earningPaidOverrides,
            }
          : {}),
      }));
      const res = await fetch("/api/payroll/run", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(
          useCompleteMissing
            ? {
                year: parseInt(runYear, 10),
                month: parseInt(runMonth, 10),
                runDay: parseInt(runDay, 10),
                clientId: payrollLease.clientId,
                leaseToken: payrollLease.leaseToken,
                completeMissingPayslips: true,
                revision: Number(preview?.revision ?? 0),
                rows: rowsPayload,
              }
            : {
                year: parseInt(runYear, 10),
                month: parseInt(runMonth, 10),
                runDay: parseInt(runDay, 10),
                revision: Number(preview?.revision ?? 0),
                clientId: payrollLease.clientId,
                leaseToken: payrollLease.leaseToken,
                rows: rowsPayload,
              },
        ),
      });
      const data = await res.json();
      if (!res.ok) {
        const firstFieldError =
          data?.errors && typeof data.errors === "object"
            ? Object.values(data.errors as Record<string, string[]>).flat()[0]
            : undefined;
        throw new Error(data?.message || firstFieldError || data?.error || "Failed to run payroll");
      }
      showToast(
        "success",
        useCompleteMissing
          ? `Added ${data.payslipsGenerated} missing payslip(s). Excel updated.`
          : `Payroll generated: ${data.payslipsGenerated} payslips. Excel saved to storage.`,
      );
      dispatchHrmsChange("payroll_period");
      runRowEditsRef.current.clear();
      resolvedPayrollByUserIdRef.current.clear();
      draftPayloadByUserRef.current.clear();
      setDraftMeta(null);
      setDraftDirty(false);
      // Stay on Run tab and refetch preview to show generated records + Download Excel
      const refreshRes = await fetch(
        `/api/payroll/run?year=${runYear}&month=${runMonth}&runDay=${runDay}`
      );
      const refreshData = await refreshRes.json();
      if (refreshRes.ok && refreshData.preview) {
        setPreview(refreshData.preview);
        setPayrollConfig(refreshData.payrollConfig ?? null);
      } else {
        setPreview(null);
        showToast("error", "Payroll was generated, but the saved run could not be reloaded. Refresh this page.");
      }
    } catch (e: any) {
      setRunError(e?.message || "Failed to run payroll");
      showToast("error", e?.message || "Failed to run payroll");
      if (e?.message === PAYROLL_REVISION_CONFLICT) {
        const unsaved = hasUnsavedDraftEdits(changedDraftFieldsRef.current, editedRunRowKeysRef.current, draftDirtyRef.current);
        if (unsaved) showToast("error", "Payroll changed in another session. Your edits are still on screen and unsaved; press Save Draft, then Generate again. Nothing was reloaded.");
        offerPayrollConflictReload(unsaved);
      }
    } finally {
      setRunning(false);
    }
  }

  // Cursor back in the Run Payroll employee search each time the preview finishes refreshing.
  useRefocusSearch("run-payroll-search", previewLoading || draftHydrationLoading);

  if (!canManage) {
    return null;
  }

  const payrollPageTitle = tab === "run" ? "Run Payroll" : "Salary Slips";
  const runInitialLoading = tab === "run" && previewLoading && preview === null;
  const slipsPageLoading =
    tab === "slips" && (employeesLoading || (Boolean(selectedEmployeeId) && slipsLoading));

                        return (
    <section className="flex min-h-0 flex-col gap-3">
      <PageHeader title={payrollPageTitle} className="!mb-0" />

      {runInitialLoading ? (
        <AppPageLoader message="Loading payroll run..." />
      ) : tab === "run" && (
            <form
          onSubmit={handleRunPayroll}
          className="page-workspace flex min-h-[min(calc(100dvh-9rem),820px)] flex-col overflow-hidden"
        >
          <PayrollPreviewToolbar
            runMonth={runMonth}
            runYear={runYear}
            onMonthChange={(v) => {
              switchRunPeriod(v, runYear);
            }}
            onYearChange={(v) => {
              switchRunPeriod(runMonth, v);
            }}
            periodName={preview?.periodName}
            running={running || draftSaving || auditSaving}
            showGenerate={!preview?.alreadyRun || preview?.payrollComplete === false}
            generateDisabled={
              previewLoading || draftHydrationLoading || Boolean(draftLoadError) ||
              !payrollLease.ready || !payrollLease.acquired ||
              (!!preview?.alreadyRun && preview?.payrollComplete !== false) ||
              (editableRows.length > 0 && filteredEditableRows.length === 0) ||
              preview?.prePayrollValidation?.canCalculate === false
            }
            generateLabel={
              preview?.alreadyRun && preview?.payrollComplete === false
                ? "Add missing payslips"
                : "Generate"
            }
            extraActions={
              canShowAuditGeneratedAction({ alreadyRun: preview?.alreadyRun, isAdmin: canManage }) ? (
                <>
                  {!auditMode ? (
                    <Button
                      type="button"
                      size="sm"
                      variant="outline"
                      disabled={running || auditSaving}
                      onClick={() => void enterAuditMode()}
                    >
                      Audit Generated Payroll
                    </Button>
                  ) : (
                    <>
                      <Button
                        type="button"
                        size="sm"
                        loading={auditSaving}
                        disabled={running || auditSaving || !auditDirty || !!preview?.isLocked}
                        onClick={openUpdateGeneratedModal}
                      >
                        Update Generated Payroll
                      </Button>
                      <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={running || auditSaving}
                        onClick={() => void openAuditHistory()}
                      >
                        View Audit History
                      </Button>
                      <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={running || auditSaving}
                        onClick={() => {
                          if (auditDirty && !window.confirm("Discard unsaved audit edits?")) return;
                          const auditPeriodKey = payrollPeriodKey(runYear, runMonth);
                          exitAuditMode();
                          void (async () => {
                            const refreshRes = await fetch(
                              `/api/payroll/run?year=${runYear}&month=${runMonth}&runDay=${runDay}`,
                            );
                            const refreshData = await refreshRes.json();
                            const responseMatchesPeriod = Number(refreshData.preview?.year) === Number(runYear) && Number(refreshData.preview?.month) === Number(runMonth);
                            if (activePeriodKeyRef.current === auditPeriodKey && refreshRes.ok && refreshData.preview && responseMatchesPeriod) {
                              runRowEditsRef.current.clear();
                              resolvedPayrollByUserIdRef.current.clear();
                              setPreview(refreshData.preview);
                              setPayrollConfig(refreshData.payrollConfig ?? null);
                            }
                          })();
                        }}
                      >
                        Cancel Audit
                      </Button>
                    </>
                  )}
                </>
              ) : null
            }
            search={previewSearch}
            onSearchChange={(v) => {
              setPreviewSearch(v);
              setPreviewPage(1);
            }}
            divisionFilter={previewDivisionFilter}
            onDivisionFilterChange={(v) => {
              setPreviewDivisionFilter(v);
              setPreviewDepartmentFilter("");
              setPreviewPage(1);
            }}
            divisionOptions={runDivisionFilterOptions}
            departmentFilter={previewDepartmentFilter}
            onDepartmentFilterChange={(v) => {
              setPreviewDepartmentFilter(v);
              setPreviewPage(1);
            }}
            departmentOptions={runDepartmentFilterOptions}
            designationFilter={previewDesignationFilter}
            onDesignationFilterChange={(v) => {
              setPreviewDesignationFilter(v);
              setPreviewPage(1);
            }}
            designationOptions={runDesignationFilterOptions}
            orgFiltersLoading={runOrgFiltersLoading}
            totals={previewTotals}
            filteredCount={filteredEditableRows.length}
            totalCount={previewMeta.total || editableRows.length}
            statusKind={
              auditMode
                ? "audit"
                : preview?.alreadyRun
                ? "finalized"
                : draftDirty
                  ? "unsaved"
                  : draftMeta
                    ? "draft"
                    : "calculated"
            }
            statusLabel={
              auditMode
                ? `AUDIT MODE — Generated Payroll${auditDirty ? " • Unsaved amendments" : ""}`
                : isGeneratedPayrollMonth(preview)
                ? `${previewMeta.total || editableRows.length} employees • Generated`
                : draftDirty
                  ? `${previewMeta.total || editableRows.length} employees • Unsaved changes`
                  : draftMeta
                    ? `${draftMeta.employeeCount || previewMeta.total || editableRows.length} employees • Draft saved${
                        draftMeta.updatedAt
                          ? ` at ${new Date(draftMeta.updatedAt).toLocaleString("en-IN", {
                              day: "2-digit",
                              month: "short",
                              year: "numeric",
                              hour: "numeric",
                              minute: "2-digit",
                            })}`
                          : ""
                      }`
                    : `${previewMeta.total || editableRows.length} employees • Calculated`
            }
            draftSaving={draftSaving}
            saveDraftDisabled={leaveLookupBusy || previewLoading || draftHydrationLoading || Boolean(draftLoadError) || !draftDirty || !!preview?.alreadyRun || editableRows.length === 0 || !payrollLease.ready || !payrollLease.acquired}
            onSaveDraft={preview?.alreadyRun ? undefined : () => void savePayrollDraft()}
            onResetUnsavedEdits={preview?.alreadyRun || !draftDirty || !payrollLease.acquired ? undefined : discardUnsavedPayrollEdits}
            onDiscardDraft={preview?.alreadyRun || !draftMeta || !payrollLease.acquired ? undefined : () => void resetPayrollDraft()}
            downloadsSlot={
              <>
                <DownloadsMenu
                  runMonth={runMonth}
                  runYear={runYear}
                  running={running || draftSaving || auditSaving}
                  exportDisabled={previewLoading || draftHydrationLoading || Boolean(draftLoadError) || (editableRows.length === 0 && !draftMeta && !preview?.alreadyRun)}
                  onPreviewExcel={() => downloadRunExcel("detail")}
                  onExtract={() => downloadRunExcel("summary")}
                />
                <PostPayrollReportsMenu
                  runMonth={runMonth}
                  runYear={runYear}
                  canManage={canManage}
                  running={running || draftSaving || auditSaving}
                  exportDisabled={previewLoading || draftHydrationLoading || Boolean(draftLoadError) || (editableRows.length === 0 && !draftMeta && !preview?.alreadyRun)}
                  bankLetterLoading={bankLetterLoading}
                  onBankLetter={(format) => downloadBankLetter(format)}
                />
                {canManage ? (
                <EmployeePayrollExportButton
                  ref={employeeExportRef}
                  defaultMonth={monthKey(runYear, runMonth)}
                  hideTrigger
                  buttonLabel="Export Employee Payroll"
                  resolveEmployeeUserIds={
                    hasActiveRunFilters
                      ? async () => {
                          const rows = await collectFilteredRunRowsForExport();
                          return rows
                            .map((r) => String(r.employeeUserId ?? ""))
                            .filter(Boolean);
                        }
                      : undefined
                  }
                />
                ) : null}
              </>
            }
          >
              {canManage && (!payrollLease.ready || !payrollLease.acquired) && (
                <div role="status" className="mb-2 flex flex-wrap items-center gap-3 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-950">
                  <span>{!payrollLease.ready ? "Securing payroll editing session…" : payrollLease.message || "This payroll period is read-only in this tab."}</span>
                  {payrollLease.ready && <Button size="sm" variant="outline" onClick={() => void takeOverAndRefreshPayroll()}>Take over &amp; refresh</Button>}
                </div>
              )}
              {draftHydrationLoading && <p role="status" className="text-sm text-slate-600">Loading saved data for {selectedRunPeriodKey}…</p>}
              {draftLoadError && <p role="alert" className="text-sm text-red-700">{draftLoadError}</p>}
              {runError && <p className="text-sm text-red-600">{runError}</p>}
              {preview?.prePayrollValidation && !preview.alreadyRun && (
                <div className={`rounded-md px-3 py-2 text-sm ${preview.prePayrollValidation.canCalculate ? "bg-emerald-50 text-emerald-900" : "bg-red-50 text-red-900"}`}>
                  {preview.prePayrollValidation.canCalculate
                    ? `Pre-payroll validation passed for ${previewMeta.total || editableRows.length} employees.`
                    : `Pre-payroll validation blocked: ${preview.prePayrollValidation.blockingErrorCount} error(s), ${preview.prePayrollValidation.warningCount} warning(s).`}
                  {!preview.prePayrollValidation.canCalculate && preview.prePayrollValidation.blockingErrors.slice(0, 3).map((issue) => (
                    <div key={`${issue.employee}-${issue.code}`}>{issue.employee}: {issue.message}</div>
                  ))}
                </div>
              )}
              {preview?.alreadyRun && (
              <div className="flex flex-wrap items-center gap-2 text-sm">
                <span className={`rounded-lg px-2.5 py-1 ${auditMode ? "bg-violet-50 text-violet-950" : "bg-amber-50 text-amber-900"}`}>
                    {auditMode ? "Generated • Editing" : "Generated"}
                  {preview.isLocked ? " • Period locked" : null}
                  {preview.payrollComplete === false && typeof preview.missingPayslipCount === "number"
                    ? ` ${preview.missingPayslipCount} missing slip(s).`
                    : null}
                      </span>
                  {preview?.existingPeriodId ? (
                    <Button
                      type="button"
                      size="sm"
                      variant="outline"
                      onClick={() => void downloadGeneratedExcel()}
                    >
                      Download Excel
                    </Button>
                  ) : null}
                </div>
              )}
          </PayrollPreviewToolbar>

          {!preview?.alreadyRun && !previewLoading && draftMasterChanges.length > 0 ? (
            <div className="shrink-0 px-2 pt-2 sm:px-3">
              <DraftMasterChangeBanner changes={draftMasterChanges} />
            </div>
          ) : null}

          <div className="min-h-0 flex-1 overflow-hidden p-2 sm:p-3">
              {previewLoading ? (
              <AppPageLoader variant="inline" message="Loading payroll run..." submessage="" />
              ) : editableRows.length ? (
              filteredEditableRows.length ? (
                previewAllGovernment && preview?.daysInMonth ? (
                    <GovernmentRunPreviewTable
                    rows={filteredEditableRows as GovernmentRunPreviewRow[]}
                    runYear={parseInt(runYear, 10)}
                    runMonth={parseInt(runMonth, 10)}
                      daysInMonth={preview.daysInMonth}
                    effectiveRunDay={
                      preview.effectiveRunDay ?? preview.workingDaysThroughRunDay ?? preview.daysInMonth
                    }
                      readOnly={(!auditMode && !!preview?.alreadyRun) || running || auditSaving || previewLoading || draftHydrationLoading || !payrollLease.acquired}
                      customEarningFields={runPayrollCustomEarningFields}
                      customDeductionFields={runPayrollCustomDeductionFields}
                      payrollFieldDefs={payrollConfig?.fields ?? []}
                      preserveSavedFields={Boolean(preview?.alreadyRun || draftMeta)}
                      showMasterOverrides={!preview?.alreadyRun}
                      onUpdate={updateEditableRow}
                      leaveBusy={leaveLookupBusy}
                      onLeaveShown={onLeaveShown}
                    />
                ) : preview?.daysInMonth ? (
                  <PrivateRunPreviewCards
                    rows={filteredEditableRows}
                    daysInMonth={preview.daysInMonth}
                    effectiveRunDay={
                      preview.effectiveRunDay ?? preview.workingDaysThroughRunDay ?? preview.daysInMonth
                    }
                    readOnly={(!auditMode && !!preview?.alreadyRun) || running || auditSaving || previewLoading || draftHydrationLoading || !payrollLease.acquired}
                    pfLabel={previewHasGovernment ? "CPF" : "PF"}
                    onUpdate={updateEditableRow}
                  />
                ) : null
              ) : (
                <EmptyState
                  title="No matches"
                  description="Try a different division, department, or search term."
                />
              )
            ) : !preview?.alreadyRun ? (
              <EmptyState
                title="No payroll data"
                description="Generate payroll for the selected month, or add employees in Payroll Master."
              />
            ) : null}
            {editableRows.length > 0 ? (
              <div className="mt-2 border-t border-slate-100 pt-2">
                <PaginationControls
                  meta={previewMeta}
                  loading={previewLoading}
                  onPageChange={setPreviewPage}
                  onPerPageChange={(n) => {
                    setPreviewPerPage(n);
                    setPreviewPage(1);
                  }}
                />
              </div>
            ) : null}
          </div>
        </form>
      )}

      {slipsPageLoading ? (
        <AppPageLoader message="Loading salary slips..." />
      ) : tab === "slips" && (
        <div className="card space-y-3">
          <div className="flex flex-wrap items-end gap-2 border-b border-slate-100 pb-3">
            <SelectField
              label="Employee"
                value={selectedEmployeeId}
              onChange={setSelectedEmployeeId}
              loading={employeesLoading}
              searchable
              placeholder="Select employee"
              options={employees.map((e) => ({
                value: e.id,
                label: e.name || e.email || e.id,
              }))}
              className="min-w-[220px] flex-1 max-w-sm"
            />
            {selectedEmployeeId && slipsData && (
              <>
                <SelectField
                  label="Month"
                    value={slipMonth}
                  onChange={setSlipMonth}
                  options={[1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12].map((m) => ({
                    value: String(m).padStart(2, "0"),
                    label: ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"][m - 1],
                  }))}
                  className="w-28"
                />
                <SelectField
                  label="Year"
                    value={slipYear}
                  onChange={setSlipYear}
                  options={(() => {
                      const joinYear = slipsData.user?.dateOfJoining
                        ? parseInt(slipsData.user.dateOfJoining.slice(0, 4), 10)
                        : new Date().getFullYear() - 2;
                      const currentYear = new Date().getFullYear();
                      const years = [];
                      for (let y = currentYear; y >= Math.max(joinYear, 2020); y--) years.push(y);
                    return years.map((y) => ({ value: String(y), label: String(y) }));
                    })()}
                  className="w-28"
                />
                <Button
                  size="sm"
                    onClick={handleSlipDownloadPdf}
                  loading={pdfDownloading}
                  disabled={pdfDownloading || !hasSlipForPeriod}
                >
                  <Download className="h-4 w-4" />
                  Download PDF
                </Button>
              </>
            )}
          </div>

          {slipsError ? (
            <AppPageError
              message="Unable to load data. Please try again."
              onRetry={() => {
                if (selectedEmployeeId) {
                  setSlipsError(null);
                  setSlipsLoading(true);
                  void (async () => {
                    try {
                      const qs = new URLSearchParams({
                        user_id: selectedEmployeeId,
                        employeeUserId: selectedEmployeeId,
                      });
                      const res = await fetch(`/api/payslips/employee?${qs.toString()}`);
                      const data = await res.json();
                      if (!res.ok) throw new Error(data?.error || "Failed to load payslips");
                      setSlipsData({
                        company: data.company,
                        user: data.user,
                        payslips: data.payslips || [],
                      });
                    } catch (e: unknown) {
                      setSlipsError(e instanceof Error ? e.message : "Failed to load payslips");
                    } finally {
                      setSlipsLoading(false);
                    }
                  })();
                }
              }}
            />
          ) : !slipsData || !selectedEmployeeId ? (
            <EmptyState
              icon={FileText}
              title="Select an employee to preview salary slip."
            />
          ) : (
            (() => {
              const key = slipPeriodKey;
              const slip = slipsData.payslips.find((p) => p.periodMonth === key);
              const company = slipsData.company;
              const user = slipsData.user;

              if (!slip) {
                return (
                  <EmptyState
                    icon={FileText}
                    title="No payslip"
                    description="No salary slip was generated for the selected period."
                  />
                );
              }

              const salaryDate = new Date(slip.generatedAt).toLocaleDateString("en-IN", {
                day: "numeric",
                month: "long",
                year: "numeric",
              });
              const dojFormatted = user?.dateOfJoining
                ? new Date(user.dateOfJoining + "T12:00:00").toLocaleDateString("en-IN", {
                    day: "numeric",
                    month: "short",
                    year: "numeric",
                  })
                : "—";

              const n = (x: number) => formatMoney(x ?? 0);
              const totalPerf = slip.incentive + slip.prBonus + slip.reimbursement;
              // Bank credit: salary after statutory deductions, minus TDS, plus variable pay (aligned with payroll preview).
              // Do not use slip.netPay alone — it may already equal take-home in some runs, which would double-count bonus/reimbursement.
              const salaryAfterDeductions = slip.grossPay - slip.deductions;
              const takeHome = roundMoney(
                salaryAfterDeductions - slip.tds + slip.incentive + slip.prBonus + slip.reimbursement
              );

              const cellClass = "border border-black px-3 py-2 align-top text-sm";
              const thClass = "border border-black px-3 py-2 text-left font-semibold text-sm";

              const gov = slip.governmentMonthly;
              const adminLeaveRemarks = typeof slip.leaveRemarks === "string" ? slip.leaveRemarks.trim() : "";
              if (gov) {
                return (
                  <div className="mx-auto w-full max-w-[190mm]">
                    <AdminPayrollRemarksNote remarks={adminLeaveRemarks} />
                    <div className="flex justify-center overflow-x-auto py-2">
                      <GovernmentPayslipPrint
                        ref={payslipRef}
                        company={company}
                        user={{
                          name: user?.name,
                          employeeCode: user?.employeeCode,
                          designation: user?.designation,
                          department: user?.department,
                          departmentName: user?.departmentName,
                          dateOfJoining: user?.dateOfJoining,
                          uanNumber: user?.uanNumber,
                          pfNumber: user?.pfNumber,
                          cpfNumber: user?.cpfNumber ?? user?.pfNumber,
                        }}
                        slip={{
                          generatedAt: slip.generatedAt,
                          periodStart: slip.periodStart,
                          payDays: slip.payDays,
                          unpaidLeaves: slip.unpaidLeaves,
                          bankName: slip.bankName,
                          bankAccountNumber: slip.bankAccountNumber,
                          netPay: slip.netPay,
                        }}
                        gov={gov as GovernmentMonthlySlip}
                        leavePayslip={slip.leavePayslip ?? null}
                        payrollFieldDefs={payrollConfig?.fields}
                      />
                    </div>
                  </div>
                );
              }

              return (
                <div className="mx-auto w-full max-w-[190mm]">
                  <AdminPayrollRemarksNote remarks={adminLeaveRemarks} />
                  <div className="flex justify-center overflow-x-auto py-2">
                <div
                  ref={payslipRef}
                  className="payslip-print-area overflow-x-auto rounded-lg border border-black bg-white p-4 print:overflow-visible print:max-w-[190mm] print:p-6"
                  style={{ minWidth: "min(100%, 190mm)" }}
                >
                  <table className="payslip-header-table w-full border-collapse" style={{ border: "1px solid #000" }}>
                    <tbody>
                      <tr>
                        <td colSpan={2} className="border border-black px-4 py-4 text-center">
                          <div className="text-base font-bold text-slate-900">{company?.name || "Company"}</div>
                          {company?.address && (
                            <div className="mt-0.5 text-sm text-slate-600">{company.address}</div>
                          )}
                          <div className="mt-2 text-base font-bold uppercase tracking-wide">Salary Slip</div>
                          <div className="text-sm font-semibold">
                            {["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"][
                              parseInt(slipMonth, 10) - 1
                            ]}{" "}
                            {slipYear}
                          </div>
                        </td>
                      </tr>
                      <tr>
                        <td className={`w-1/2 ${cellClass}`}>
                          <div className="space-y-1.5 text-sm leading-relaxed">
                            <div><span className="text-slate-600">Employee Name:</span> {user?.name || "—"}</div>
                            <div><span className="text-slate-600">Designation:</span> {resolvePayslipDesignation(user)}</div>
                            <div><span className="text-slate-600">Department:</span> {resolvePayslipDepartment(user)}</div>
                            <div><span className="text-slate-600">Salary Date:</span> {salaryDate}</div>
                          </div>
                        </td>
                        <td className={`w-1/2 ${cellClass}`}>
                          <div className="space-y-1.5 text-sm leading-relaxed">
                            <div><span className="text-slate-600">Joining Date:</span> {dojFormatted}</div>
                            <div><span className="text-slate-600">Aadhaar:</span> {user?.aadhaar || "—"}</div>
                            <div><span className="text-slate-600">PAN:</span> {user?.pan || "—"}</div>
                          </div>
                        </td>
                      </tr>
                      <tr>
                        <td className={cellClass}>
                          <div className="space-y-1.5 text-sm leading-relaxed">
                            <div><span className="text-slate-600">Total Paid Days:</span> {slip.payDays}</div>
                            <div><span className="text-slate-600">Unpaid Leaves:</span> {slip.unpaidLeaves}</div>
                          </div>
                        </td>
                        <td className={cellClass}>
                          <div className="space-y-1.5 text-sm leading-relaxed">
                            <div><span className="text-slate-600">ESIC number:</span> {user?.esicNumber || "—"}</div>
                            <div><span className="text-slate-600">UAN number:</span> {user?.uanNumber || "—"}</div>
                            <div><span className="text-slate-600">PF number:</span> {user?.pfNumber || "—"}</div>
                          </div>
                        </td>
                      </tr>
                      <tr>
                        <td colSpan={2} className="border border-black p-0">
                          <table className="payslip-financial-table w-full border-collapse text-sm">
                              <>
                            <colgroup>
                              <col /><col /><col /><col /><col /><col /><col />
                            </colgroup>
                            <thead>
                              <tr>
                                <th className={`${thClass} w-20`}>Earnings</th>
                                <th className="border border-black px-3 py-2 text-right w-14 font-semibold text-sm">Actual</th>
                                <th className="border border-black px-3 py-2 text-right w-14 font-semibold text-sm">Paid</th>
                                <th className={`${thClass} w-24`}>Employee Deductions</th>
                                <th className="border border-black px-3 py-2 text-right w-14 font-semibold text-sm">Amount</th>
                                <th className={`${thClass} w-24`}>Performance Earnings</th>
                                <th className="border border-black px-3 py-2 text-right w-14 font-semibold text-sm">Amount</th>
                              </tr>
                            </thead>
                            <tbody>
                              <tr>
                                <td className={cellClass}>Basic</td>
                                <td className={`${cellClass} text-right`}>{n(slip.basic)}</td>
                                <td className={`${cellClass} text-right`}>{n(slip.basic)}</td>
                                <td className={cellClass}>Professional Tax</td>
                                <td className={`${cellClass} text-right`}>{n(slip.professionalTax)}</td>
                                <td className={cellClass}>Bonus</td>
                                <td className={`${cellClass} text-right`}>{n(slip.prBonus)}</td>
                              </tr>
                              <tr>
                                <td className={cellClass}>HRA</td>
                                <td className={`${cellClass} text-right`}>{n(slip.hra)}</td>
                                <td className={`${cellClass} text-right`}>{n(slip.hra)}</td>
                                <td className={cellClass}>PF</td>
                                <td className={`${cellClass} text-right`}>{n(slip.pfEmployee)}</td>
                                <td className={cellClass}>Incentive</td>
                                <td className={`${cellClass} text-right`}>{n(slip.incentive)}</td>
                              </tr>
                              <tr>
                                <td className={cellClass}>Medical</td>
                                <td className={`${cellClass} text-right`}>{n(slip.medical)}</td>
                                <td className={`${cellClass} text-right`}>{n(slip.medical)}</td>
                                <td className={cellClass}>ESIC</td>
                                <td className={`${cellClass} text-right`}>{n(slip.esicEmployee)}</td>
                                <td className={cellClass}>Reimbursement</td>
                                <td className={`${cellClass} text-right`}>{n(slip.reimbursement)}</td>
                              </tr>
                              <tr>
                                <td className={cellClass}>Trans</td>
                                <td className={`${cellClass} text-right`}>{n(slip.trans)}</td>
                                <td className={`${cellClass} text-right`}>{n(slip.trans)}</td>
                                <td colSpan={2} className={cellClass}></td>
                                <td colSpan={2} className={cellClass}></td>
                              </tr>
                              <tr>
                                <td className={cellClass}>LTA</td>
                                <td className={`${cellClass} text-right`}>{n(slip.lta)}</td>
                                <td className={`${cellClass} text-right`}>{n(slip.lta)}</td>
                                <td colSpan={2} className={cellClass}></td>
                                <td colSpan={2} className={cellClass}></td>
                              </tr>
                              <tr>
                                <td className={cellClass}>Personal</td>
                                <td className={`${cellClass} text-right`}>{n(slip.personal)}</td>
                                <td className={`${cellClass} text-right`}>{n(slip.personal)}</td>
                                <td colSpan={2} className={cellClass}></td>
                                <td colSpan={2} className={cellClass}></td>
                              </tr>
                              <tr>
                                <td className={`${cellClass} font-medium`}>GROSS</td>
                                <td className={`${cellClass} text-right font-medium`}>{n(slip.grossPay)}</td>
                                <td className={`${cellClass} text-right font-medium`}>{n(slip.grossPay)}</td>
                                <td className={`${cellClass} font-medium`}>Total Deduction</td>
                                <td className={`${cellClass} text-right font-medium`}>{n(slip.deductions)}</td>
                                <td className={`${cellClass} font-medium`}>Total</td>
                                <td className={`${cellClass} text-right font-medium`}>{n(totalPerf)}</td>
                              </tr>
                              <tr>
                                <td className={`${cellClass} font-medium`}>Net Payable Salary</td>
                                <td className={`${cellClass} text-right font-medium`}>{n(takeHome)}</td>
                                <td className={`${cellClass} text-right font-medium`}>{n(takeHome)}</td>
                                <td colSpan={2} className={cellClass}></td>
                                <td colSpan={2} className={cellClass}></td>
                              </tr>
                              <tr>
                                <td className={`${cellClass} font-bold`}>Net Pay</td>
                                <td colSpan={5} className={cellClass}></td>
                                <td className={`${cellClass} text-right font-bold`}>{n(takeHome)}</td>
                              </tr>
                            </tbody>
                              </>
                          </table>
                        </td>
                      </tr>
                    </tbody>
                  </table>
                </div>
                  </div>
                </div>
              );
            })()
          )}
        </div>
      )}

      <Modal
        open={auditReasonOpen}
        onClose={() => {
          if (!auditSaving) setAuditReasonOpen(false);
        }}
        title="Update Generated Payroll"
        description="This updates the existing generated payroll records. It does not create a second payroll for the month."
        size="md"
        footer={
          <>
            <Button type="button" variant="outline" disabled={auditSaving} onClick={() => setAuditReasonOpen(false)}>
              Cancel
            </Button>
            <Button
              type="button"
              loading={auditSaving}
              disabled={auditSaving || auditReason.trim() === ""}
              onClick={() => void confirmUpdateGeneratedPayroll()}
            >
              Confirm Update
            </Button>
          </>
        }
      >
        <label className="label-field" htmlFor="audit-reason">
          Reason for amendment
        </label>
        <textarea
          id="audit-reason"
          value={auditReason}
          onChange={(e) => setAuditReason(e.target.value)}
          rows={3}
          className="input-field mt-1 w-full"
          placeholder="Water deduction was omitted during original payroll generation."
        />
        <div className="mt-3 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm">
          <p className="mb-1 font-medium text-slate-800">Change summary</p>
          {collectChangedAuditRows().length === 0 ? (
            <p className="text-slate-500">No field changes detected.</p>
          ) : (
            <ul className="space-y-2">
              {collectChangedAuditRows().map(({ row, changes }) => (
                <li key={String(row.employeeUserId)}>
                  <p className="font-medium text-slate-700">{String(row.employeeName ?? row.employeeUserId)}</p>
                  <ul className="mt-0.5 list-disc pl-5 text-slate-600">
                    {changes.slice(0, 12).map((c) => (
                      <li key={c.field}>{formatAuditChangeLine(c)}</li>
                    ))}
                    {changes.length > 12 ? <li>+{changes.length - 12} more</li> : null}
                  </ul>
                </li>
              ))}
            </ul>
          )}
        </div>
      </Modal>

      <Modal
        open={auditHistoryOpen}
        onClose={() => setAuditHistoryOpen(false)}
        title="Payroll Audit History"
        description="Amendments to this generated payroll row."
        size="lg"
      >
        {auditHistoryLoading ? (
          <p className="text-sm text-slate-500">Loading history…</p>
        ) : auditHistory.length === 0 ? (
          <p className="text-sm text-slate-500">No amendments recorded for this employee yet.</p>
        ) : (
          <ul className="space-y-3">
            {auditHistory.map((entry) => (
              <li key={entry.id} className="rounded-lg border border-slate-200 p-3 text-sm">
                <p className="font-medium text-slate-800">
                  {entry.createdAt
                    ? new Date(entry.createdAt).toLocaleString("en-IN")
                    : "Unknown date"}
                  {" · "}
                  {entry.changedByName || entry.changedBy || "Admin"}
                </p>
                <p className="mt-1 text-slate-700">{entry.changeReason}</p>
                <ul className="mt-2 list-disc pl-5 text-slate-600">
                  {(entry.changedFields ?? []).map((c) => (
                    <li key={`${entry.id}-${c.field}`}>{formatAuditChangeLine(c)}</li>
                  ))}
                </ul>
              </li>
            ))}
          </ul>
        )}
      </Modal>
    </section>
  );
}

export default function PayrollPage() {
  return (
    <Suspense fallback={<AppPageLoader message="Loading payroll run..." />}>
      <PayrollPageContent />
    </Suspense>
  );
}
