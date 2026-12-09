import { roundMoney } from "./money";
import { RUN_PAYROLL_CPF_ARREAR_LINE, RUN_PAYROLL_DEDUCTION_LINES, RUN_PAYROLL_EARNING_LINES, type RunPayrollLine } from "./runPayrollFields";
import { daCpfOf } from "./daCpf";
import type { GovernmentMonthlyComputed } from "@/lib/governmentPayroll";
import { calendarDaysInMonth, equivalentPayableDays, leaveSalaryAdjustment } from "@/lib/payrollLeaveDays";

/** Run Payroll Excel export — no duplicate PT/Professional Tax or TakeHome/Net Pay columns. */
/**
 * Column order of the Run Payroll workbook (Preview Excel / Extract / saved export), one list for both builders.
 * Grouped: identity, earnings, GrossTotal, deductions, TotalDeductions, NetSalary, then memo columns.
 * Custom earnings are inserted before GrossTotal and custom deductions before TotalDeductions
 * (see buildPayrollExcelHeaders); every column's group is in PAYROLL_EXCEL_GROUPS below.
 */
/** Internal row shape produced by the row builders; the exported columns are chosen from it by PAYROLL_EXCEL_HEADER below. */
const PAYROLL_EXCEL_LEGACY_HEADER = [
  "AccountNumber",
  "EmployeeName",
  "Division",
  "Department",
  "Designation",
  "PayLevel",
  "PayDays",
  "Basic",
  "DA",
  "HRA",
  "Medical",
  "TransportTA",
  "ExtraWorkAllowance",
  "NightAllowance",
  "NightHours",
  "NightAllowanceRate",
  "NightAllowanceCeiling",
  "NightAllowanceEligible",
  "UniformAllowance",
  "EducationAllowance",
  "DAArrears",
  "TransportArrears",
  "GrossArrears",
  "Encashment",
  "EncashmentDA",
  "Incentive",
  "PRBonus",
  "Reimbursement",
  "GrossTotal",
  "IncomeTax",
  "ProfessionalTax",
  "LIC",
  "CPF",
  "DACPF",
  "GPF",
  "VPF",
  "PFLoan",
  "PostOffice",
  "CreditSociety",
  "Electricity",
  "ElectricityUnits",
  "Water",
  "Mess",
  "BankRecovery",
  "Welfare",
  "HPL",
  "EOL",
  "Remarks",
  "VehCharge",
  "OtherDeduction",
  "QuarterRentDeduction",
  "CPF Arr",
  "TotalDeductions",
  "NetSalary",
  "CTC",
  "TDS",
  "EmployeePF",
  "EmployerPF",
  "EmployeeESIC",
  "EmployerESIC",
  "QuarterAssigned",
  "QuarterName",
  "QuarterType",
  "QuarterRent",
  "NetPay",
  "Net Arrears",
  "CalendarDays",
  "EOLDays",
  "HPLDays",
  "EquivalentPayableDays",
  "EOLSalaryAdjustment",
  "HPLSalaryAdjustment",
] as const;

export type PayrollExcelGroup = "identity" | "info" | "earning" | "total_earnings" | "deduction" | "total_deductions" | "net";

/** Classification of every fixed column. Typed as a full Record, so a column without a group does not compile. */
const PAYROLL_EXCEL_LEGACY_GROUPS: Record<(typeof PAYROLL_EXCEL_LEGACY_HEADER)[number], PayrollExcelGroup> = {
  "AccountNumber": "identity",
  "EmployeeName": "identity",
  "Division": "identity",
  "Department": "identity",
  "Designation": "identity",
  "PayLevel": "identity",
  "PayDays": "info",
  "Basic": "earning",
  "DA": "earning",
  "HRA": "earning",
  "Medical": "earning",
  "TransportTA": "earning",
  "ExtraWorkAllowance": "earning",
  "NightAllowance": "earning",
  "NightHours": "info",
  "NightAllowanceRate": "info",
  "NightAllowanceCeiling": "info",
  "NightAllowanceEligible": "info",
  "UniformAllowance": "earning",
  "EducationAllowance": "earning",
  "DAArrears": "earning",
  "TransportArrears": "earning",
  "GrossArrears": "earning",
  "Encashment": "earning",
  "EncashmentDA": "earning",
  "Incentive": "earning",
  "PRBonus": "earning",
  "Reimbursement": "earning",
  "GrossTotal": "total_earnings",
  "IncomeTax": "deduction",
  "ProfessionalTax": "deduction",
  "LIC": "deduction",
  "CPF": "deduction",
  "DACPF": "deduction",
  "GPF": "deduction",
  "VPF": "deduction",
  "PFLoan": "deduction",
  "PostOffice": "deduction",
  "CreditSociety": "deduction",
  "Electricity": "deduction",
  "ElectricityUnits": "info",
  "Water": "deduction",
  "Mess": "deduction",
  "BankRecovery": "deduction",
  "Welfare": "deduction",
  "HPL": "deduction",
  "EOL": "deduction",
  "Remarks": "info",
  "VehCharge": "deduction",
  "OtherDeduction": "deduction",
  "QuarterRentDeduction": "deduction",
  "CPF Arr": "info",
  "TotalDeductions": "total_deductions",
  "NetSalary": "net",
  "CTC": "info",
  "TDS": "info",
  "EmployeePF": "info",
  "EmployerPF": "info",
  "EmployeeESIC": "info",
  "EmployerESIC": "info",
  "QuarterAssigned": "info",
  "QuarterName": "info",
  "QuarterType": "info",
  "QuarterRent": "info",
  "NetPay": "info",
  "Net Arrears": "info",
  "CalendarDays": "info",
  "EOLDays": "info",
  "HPLDays": "info",
  "EquivalentPayableDays": "info",
  "EOLSalaryAdjustment": "info",
  "HPLSalaryAdjustment": "info",
};

type PayrollExcelHeader = (typeof PAYROLL_EXCEL_LEGACY_HEADER)[number];

/** Run Payroll line key -> internal row key (the row builders below were written against these names). */
const LEGACY_KEY_BY_LINE: Record<string, string> = {
  basicPaid: "Basic", daPaid: "DA", transportPaid: "TransportTA", hraPaid: "HRA", medicalPaid: "Medical",
  extraWorkAllowancePaid: "ExtraWorkAllowance", nightAllowancePaid: "NightAllowance", uniformAllowancePaid: "UniformAllowance",
  educationAllowancePaid: "EducationAllowance", daArrearsPaid: "DAArrears", transportArrearsPaid: "TransportArrears",
  encashmentPaid: "Encashment", grossArrear: "GrossArrears", netArrear: "Net Arrears",
  incomeTax: "IncomeTax", pt: "ProfessionalTax", lic: "LIC", cpf: "CPF", daCpf: "DACPF", vpf: "VPF", pfLoan: "PFLoan",
  postOffice: "PostOffice", creditSociety: "CreditSociety", electricity: "Electricity", water: "Water", mess: "Mess",
  loanRecovery: "BankRecovery", welfare: "Welfare", hpl: "HPL", eol: "EOL", vehCharge: "VehCharge", quarterRent: "QuarterRentDeduction",
  other: "OtherDeduction", cpfArrear: "CPF Arr",
};

type ExportColumn = { header: string; legacyKey: string; group: PayrollExcelGroup; /** Payroll Fields key, for "Show in Excel exports". */ fieldKey?: string };
const lineColumn = (l: RunPayrollLine, group: PayrollExcelGroup): ExportColumn => ({ header: l.label, legacyKey: LEGACY_KEY_BY_LINE[l.key] ?? l.key, group, fieldKey: l.fieldKey });

/**
 * The exported fixed columns, in order, built from the Run Payroll field list (lib/runPayrollFields): identity, the
 * earnings lines (screen order and labels, CPF Arr right after Gross Arrears), the deduction lines, then the totals and the Net Arrears memo.
 * GPF is a configurable field with a fixed place; Incentive / PR Bonus / Reimbursement are the
 * side-panel earnings of the screen; EncashmentDA is a retired line that is only emitted while a row still carries it.
 * Nothing that is not on Run Payroll (CTC, TDS, PF/ESIC, night-allowance internals, a second Quarter Rent
 * or second Net column, ...) is exported.
 */
const EXPORT_COLUMNS: readonly ExportColumn[] = (() => {
  const col = (header: string, group: PayrollExcelGroup, legacyKey = header, fieldKey?: string): ExportColumn => ({ header, legacyKey, group, fieldKey });
  const out: ExportColumn[] = [
    col("AccountNumber", "identity"), col("EmployeeName", "identity"), col("Division", "identity"), col("Department", "identity"),
    col("Designation", "identity"), col("PayLevel", "identity"), col("PayDays", "info"),
  ];
  for (const l of RUN_PAYROLL_EARNING_LINES) {
    if (l.memo) continue;
    out.push(lineColumn(l, "earning"));
    if (l.key === "encashmentPaid") out.push(col("EncashmentDA", "earning"));
    // CPF Arr sits with the arrears (DA, TR, Gross, CPF Arr, Net): a memo whose amount is the DA CPF deduction, not a deduction column.
    if (l.key === "grossArrear") out.push(lineColumn(RUN_PAYROLL_CPF_ARREAR_LINE, "info"));
  }
  out.push(col("Incentive", "earning"), col("PRBonus", "earning"), col("Reimbursement", "earning"), col("GrossTotal", "total_earnings"));
  for (const l of RUN_PAYROLL_DEDUCTION_LINES) out.push(lineColumn(l, "deduction"));
  out.push(col("GPF", "deduction", "GPF", "gpf"), col("TotalDeductions", "total_deductions"), col("NetSalary", "net"));
  for (const l of RUN_PAYROLL_EARNING_LINES) if (l.memo) out.push(lineColumn(l, "info"));
  return out;
})();

/** Fixed export columns in order (display labels). */
export const PAYROLL_EXCEL_HEADER: readonly string[] = EXPORT_COLUMNS.map((c) => c.header);

/** Classification of every fixed export column. */
export const PAYROLL_EXCEL_GROUPS: Record<string, PayrollExcelGroup> = Object.fromEntries(EXPORT_COLUMNS.map((c) => [c.header, c.group]));

/** Keep only the Run Payroll columns (renamed to the screen labels); dynamic custom columns pass through. */
function projectToRunPayrollColumns(legacy: Record<string, string | number>, dynamicCols: DynamicPayrollExcelColumn[]): Record<string, string | number> {
  const out: Record<string, string | number> = {};
  for (const c of EXPORT_COLUMNS) out[c.header] = legacy[c.legacyKey] ?? 0;
  for (const c of dynamicCols) if (c.label in legacy) out[c.label] = legacy[c.label];
  return out;
}

type PayslipExcelInput = {
  payroll_mode?: string | null;
  employee_user_id: string;
  bank_account_number?: string | null;
  ctc?: number | null;
  gross_pay?: number | null;
  net_pay?: number | null;
  pay_days?: number | null;
  days_in_month?: number | null;
  basic?: number | null;
  hra?: number | null;
  medical?: number | null;
  trans?: number | null;
  lta?: number | null;
  personal?: number | null;
  deductions?: number | null;
  pf_employee?: number | null;
  pf_employer?: number | null;
  esic_employee?: number | null;
  esic_employer?: number | null;
  professional_tax?: number | null;
  incentive?: number | null;
  pr_bonus?: number | null;
  reimbursement?: number | null;
  tds?: number | null;
};

/** Row from cirt_monthly_payroll table. */
export type GovernmentMonthlyRow = {
  pay_level?: number | null;
  basic_paid?: number | null;
  da_paid?: number | null;
  hra_paid?: number | null;
  medical_paid?: number | null;
  transport_paid?: number | null;
  extra_work_allowance_paid?: number | null;
  night_allowance_paid?: number | null;
  uniform_allowance_paid?: number | null;
  education_allowance_paid?: number | null;
  da_arrears_paid?: number | null;
  transport_arrears_paid?: number | null;
  gross_arrear?: number | null;
  cpf_arrear?: number | null;
  net_arrear?: number | null;
  encashment_paid?: number | null;
  encashment_da_paid?: number | null;
  income_tax_amount?: number | null;
  pt_amount?: number | null;
  lic_amount?: number | null;
  cpf_amount?: number | null;
  da_cpf_amount?: number | null;
  vpf_amount?: number | null;
  pf_loan_amount?: number | null;
  post_office_amount?: number | null;
  credit_society_amount?: number | null;
  electricity_amount?: number | null;
  electricity_units_consumed?: number | null;
  days_in_month?: number | null;
  eol_days?: number | null;
  hpl_days?: number | null;
  eol_basis_amount?: number | null;
  hpl_basis_amount?: number | null;
  eol_reference_month?: number | null;
  eol_reference_year?: number | null;
  hpl_reference_month?: number | null;
  hpl_reference_year?: number | null;
  eol_reference_days_in_month?: number | null;
  hpl_reference_days_in_month?: number | null;
  night_hours?: number | null;
  night_allowance_rate?: number | null;
  night_allowance_amount?: number | null;
  night_allowance_basic_ceiling?: number | null;
  night_allowance_eligible?: boolean | null;
  water_amount?: number | null;
  mess_amount?: number | null;
  loan_recovery_amount?: number | null;
  horticulture_amount?: number | null;
  welfare_amount?: number | null;
  hpl_amount?: number | null;
  eol_amount?: number | null;
  leave_remarks?: string | null;
  veh_charge_amount?: number | null;
  other_deduction_amount?: number | null;
  total_earnings?: number | null;
  total_deductions?: number | null;
  net_salary?: number | null;
  custom_earnings?: unknown;
  custom_deductions?: unknown;
  has_quarter?: boolean | null;
  quarter_name?: string | null;
  quarter_type?: string | null;
  quarter_rent_amount?: number | null;
};

/** Dynamic columns appended after fixed headers (admin-configured earning/deduction fields). */
export type DynamicPayrollExcelColumn = { key: string; label: string; group?: "earnings" | "deductions" | "statutory" };

function parseCustomBag(raw: unknown): Record<string, number> {
  if (raw == null || raw === "") return {};
  let obj: Record<string, unknown> = {};
  if (typeof raw === "string") {
    try {
      obj = JSON.parse(raw) as Record<string, unknown>;
    } catch {
      return {};
    }
  } else if (typeof raw === "object") {
    obj = raw as Record<string, unknown>;
  }
  const out: Record<string, number> = {};
  for (const [k, v] of Object.entries(obj)) {
    const n = Number(v);
    if (Number.isFinite(n)) out[k] = n;
  }
  return out;
}

function titleFromFieldKey(key: string): string {
  return key
    .split("_")
    .filter(Boolean)
    .map((w) => w.charAt(0).toUpperCase() + w.slice(1))
    .join(" ");
}

// These are configurable employee-level values, but have a fixed accounting
// classification in every payroll export. Keeping them out of the generic
// dynamic tail prevents a second GPF column.
const CANONICAL_CUSTOM_EXPORT_KEYS = new Set(["gpf"]);
const FIXED_PAYROLL_EXPORT_KEYS = new Set([
  "gross_basic", "basic", "da", "transport", "hra", "medical",
  "extra_work_allowance", "night_allowance", "uniform_allowance", "education_allowance",
  "encashment", "da_arrears", "transport_arrears", "gross_arrears",
  "income_tax", "professional_tax", "lic", "cpf", "da_cpf", "gpf", "vpf", "post_office",
  "credit_society", "electricity", "water", "mess", "loan_recovery", "welfare", "hpl", "eol",
  "quarter_rent", "other_deduction",
  // Fixed named columns (CPF Arr is a deduction, Net Arrears a memo column), read from the monthly row.
  "cpf_arrears", "net_arrears",
]);

function customAmount(raw: unknown, key: string): number {
  return n(parseCustomBag(raw)[key]);
}

/** A custom column named like a fixed column or another custom column gets "(Custom)" so no two headers match. */
function uniqueExcelLabel(rawLabel: string, cols: DynamicPayrollExcelColumn[]): string {
  // A blank or numeric label (e.g. "0") must never become a header: see exportHeaderGuard.
  const trimmed = String(rawLabel ?? "").trim();
  const label = trimmed === "" || Number.isFinite(Number(trimmed)) ? "Custom Field" : trimmed;
  const taken = new Set([...PAYROLL_EXCEL_HEADER, OTHER_EARNINGS_HEADER, OTHER_DEDUCTIONS_HEADER, ...cols.map((c) => c.label)].map((h) => String(h).toLowerCase()));
  return taken.has(label.toLowerCase()) ? `${label} (Custom)` : label;
}

/** Collect unique dynamic field keys from government monthly rows for export. */
export function collectDynamicPayrollExcelColumns(
  govRows: Array<Record<string, unknown>>,
  fieldLabelByKey?: Map<string, string>,
  configuredKeys?: Set<string>,
  fieldGroupByKey?: Map<string, "earnings" | "deductions" | "statutory">,
): DynamicPayrollExcelColumn[] {
  const seen = new Set<string>();
  const cols: DynamicPayrollExcelColumn[] = [];
  if (configuredKeys && fieldGroupByKey) {
    for (const key of configuredKeys) {
      if (FIXED_PAYROLL_EXPORT_KEYS.has(key) || seen.has(key)) continue;
      const group = fieldGroupByKey.get(key);
      if (!group) continue;
      seen.add(key);
      cols.push({ key: `dyn_${key}`, label: uniqueExcelLabel(fieldLabelByKey?.get(key) ?? titleFromFieldKey(key), cols), group });
    }
  }
  for (const g of govRows) {
    for (const bag of [
      { values: parseCustomBag(g.customEarnings ?? g.custom_earnings), group: "earnings" as const },
      { values: parseCustomBag(g.customDeductions ?? g.custom_deductions), group: "deductions" as const },
    ]) {
      for (const key of Object.keys(bag.values)) {
        if (CANONICAL_CUSTOM_EXPORT_KEYS.has(key)) continue;
        if (FIXED_PAYROLL_EXPORT_KEYS.has(key)) continue;
        if (configuredKeys && !configuredKeys.has(key)) continue;
        const configuredGroup = fieldGroupByKey?.get(key);
        if (configuredGroup && (bag.group === "earnings" ? configuredGroup !== "earnings" : configuredGroup === "earnings")) continue;
        if (seen.has(key)) continue;
        seen.add(key);
        cols.push({
          key: `dyn_${key}`,
          label: uniqueExcelLabel(fieldLabelByKey?.get(key) ?? titleFromFieldKey(key), cols),
          // Settings group when configured, otherwise the bag the value was saved in.
          group: configuredGroup ?? bag.group,
        });
      }
    }
  }
  return cols;
}

/**
 * Headers in column order: the fixed list, with custom earnings inserted right before GrossTotal and custom
 * deductions (including statutory) right before TotalDeductions, so nothing that is an earning or a
 * deduction ever sits after its total.
 */
export function buildPayrollExcelHeaders(
  dynamicCols: DynamicPayrollExcelColumn[] = [],
  omit: readonly string[] = [],
): string[] {
  const earnings = dynamicCols.filter((c) => c.group === "earnings").map((c) => c.label);
  const deductions = dynamicCols.filter((c) => c.group !== "earnings").map((c) => c.label);
  const skip = new Set(omit);
  const out: string[] = [];
  for (const h of PAYROLL_EXCEL_HEADER) {
    if (h === "GrossTotal") out.push(...earnings);
    if (h === "TotalDeductions") out.push(...deductions);
    if (!skip.has(h)) out.push(h);
  }
  return out;
}

/**
 * Encashment DA was retired from Run Payroll, so its column is left out of an export unless some row
 * still carries a stored amount (an older month or an open draft keeps counting it). Pass the result as
 * `omit` to buildPayrollExcelHeaders.
 */
export function retiredEmptyExcelColumns(govRows: ReadonlyArray<Record<string, unknown>>): string[] {
  const hasEncashmentDa = govRows.some((g) => {
    const raw = g.encashment_da_paid ?? g.encashmentDaPaid;
    return Math.abs(Number(raw) || 0) > 0;
  });
  return hasEncashmentDa ? [] : ["EncashmentDA"];
}

/** Group of each header produced by buildPayrollExcelHeaders (same order). */
export function payrollExcelHeaderGroups(
  dynamicCols: DynamicPayrollExcelColumn[] = [],
  omit: readonly string[] = [],
): PayrollExcelGroup[] {
  const byLabel = new Map(dynamicCols.map((c) => [c.label, c.group === "earnings" ? "earning" : "deduction"] as const));
  return buildPayrollExcelHeaders(dynamicCols, omit).map((h) => PAYROLL_EXCEL_GROUPS[h] ?? byLabel.get(h) ?? "info");
}

// ---------------------------------------------------------------- "Show in Excel exports"

/** Catch-all columns that carry the amounts of earnings / deductions left out of an export, so the columns still add up to the totals. */
export const OTHER_EARNINGS_HEADER = "Other Earnings";
export const OTHER_DEDUCTIONS_HEADER = "Other Deductions";
PAYROLL_EXCEL_GROUPS[OTHER_EARNINGS_HEADER] = "earning";
PAYROLL_EXCEL_GROUPS[OTHER_DEDUCTIONS_HEADER] = "deduction";

type VisibilityField = {
  fieldKey?: string | null;
  field_key?: string | null;
  showInExcelExports?: boolean | null;
  show_in_excel_exports?: boolean | null;
};

/** Field keys with "Show in Excel exports" unticked (a field without the setting counts as ticked). */
export function hiddenExcelFieldKeys(fields: ReadonlyArray<VisibilityField> | null | undefined): Set<string> {
  const out = new Set<string>();
  for (const f of fields ?? []) {
    const shown = f.showInExcelExports ?? f.show_in_excel_exports ?? true;
    const key = String(f.fieldKey ?? f.field_key ?? "");
    if (shown === false && key) out.add(key);
  }
  return out;
}

type CountedField = VisibilityField & {
  fieldGroup?: string | null;
  field_group?: string | null;
  includeInTotalEarnings?: boolean | null;
  include_in_total_earnings?: boolean | null;
  includeInTotalDeductions?: boolean | null;
  include_in_total_deductions?: boolean | null;
};

/** Keys of the fields that are included in Total Earnings / Total Deductions (what an export must keep adding up). */
export function countedFieldKeys(fields: ReadonlyArray<CountedField> | null | undefined): Set<string> {
  const out = new Set<string>();
  for (const f of fields ?? []) {
    const key = String(f.fieldKey ?? f.field_key ?? "");
    const group = String(f.fieldGroup ?? f.field_group ?? "");
    const earn = f.includeInTotalEarnings ?? f.include_in_total_earnings ?? false;
    const ded = f.includeInTotalDeductions ?? f.include_in_total_deductions ?? false;
    if (key && ((group === "earnings" && earn) || ((group === "deductions" || group === "statutory") && ded))) out.add(key);
  }
  return out;
}

/**
 * Applies "Show in Excel exports" to an Employee Detail table (Preview Excel and the finalized export).
 *
 * A fixed column whose field is unticked, and an unticked custom column, are left out. What was counted in Gross / Total Deductions
 * moves into "Other Earnings" / "Other Deductions" (placed right before GrossTotal / TotalDeductions) so every row still adds up; those two
 * columns only appear when some row has a non-zero amount, so hiding an empty field simply removes its column. Columns that are not part of
 * a total (the Gross Arrears / Net Arrears / CPF Arr memos) are just dropped. `rowObjects` get the Other values added in place.
 *
 * `countedDynamicKeys` = custom field keys that are included in the totals (a custom field outside the totals is dropped, never folded).
 * Returns the headers to write. TDS Data and CPF / VPF never call this: their layouts are fixed.
 */
export function applyExcelVisibility(args: {
  headers: readonly string[];
  rowObjects: Array<Record<string, string | number>>;
  dynamicCols: ReadonlyArray<DynamicPayrollExcelColumn>;
  hiddenKeys: ReadonlySet<string>;
  countedDynamicKeys?: ReadonlySet<string>;
}): string[] {
  const { headers, rowObjects, dynamicCols, countedDynamicKeys } = args;
  if (args.hiddenKeys.size === 0) return [...headers];
  // DA CPF is the CPF Arr amount and the CPF Arr column repeats it as a memo: one choice hides both.
  const hiddenKeys = new Set(args.hiddenKeys);
  if (hiddenKeys.has("cpf_arrears") || hiddenKeys.has("da_cpf")) {
    hiddenKeys.add("cpf_arrears");
    hiddenKeys.add("da_cpf");
  }
  // Memo columns repeat or aggregate other columns (Gross Arrears = DA + TR arrears, CPF Arr = DA CPF): dropping them never moves an amount.
  const MEMO_LEGACY_KEYS = new Set(["GrossArrears", "Net Arrears", "CPF Arr"]);
  const kindOf = new Map<string, "earning" | "deduction" | "drop">();
  for (const c of EXPORT_COLUMNS) {
    if (!c.fieldKey || !hiddenKeys.has(c.fieldKey)) continue;
    kindOf.set(c.header, MEMO_LEGACY_KEYS.has(c.legacyKey) ? "drop" : c.group === "earning" ? "earning" : c.group === "deduction" ? "deduction" : "drop");
  }
  for (const d of dynamicCols) {
    const fieldKey = d.key.startsWith("dyn_") ? d.key.slice(4) : d.key;
    if (!hiddenKeys.has(fieldKey)) continue;
    const counted = countedDynamicKeys ? countedDynamicKeys.has(fieldKey) : true;
    kindOf.set(d.label, !counted ? "drop" : d.group === "earnings" ? "earning" : "deduction");
  }
  const hiddenHere = headers.filter((h) => kindOf.has(h));
  if (hiddenHere.length === 0) return [...headers];

  let anyOtherEarnings = false;
  let anyOtherDeductions = false;
  for (const row of rowObjects) {
    let e = 0;
    let d = 0;
    for (const h of hiddenHere) {
      const v = Number(row[h]) || 0;
      if (kindOf.get(h) === "earning") e += v;
      else if (kindOf.get(h) === "deduction") d += v;
    }
    row[OTHER_EARNINGS_HEADER] = roundMoney(e);
    row[OTHER_DEDUCTIONS_HEADER] = roundMoney(d);
    if (Math.abs(e) > 0.004) anyOtherEarnings = true;
    if (Math.abs(d) > 0.004) anyOtherDeductions = true;
  }
  const out: string[] = [];
  for (const h of headers) {
    if (h === "GrossTotal" && anyOtherEarnings) out.push(OTHER_EARNINGS_HEADER);
    if (h === "TotalDeductions" && anyOtherDeductions) out.push(OTHER_DEDUCTIONS_HEADER);
    if (!kindOf.has(h)) out.push(h);
  }

  return out;
}

function dynamicValuesFromGov(
  gov: GovernmentMonthlyRow | null | undefined,
  dynamicCols: DynamicPayrollExcelColumn[],
): Record<string, number | string> {
  if (!gov || dynamicCols.length === 0) return {};
  const earnings = parseCustomBag(gov.custom_earnings);
  const deductions = parseCustomBag(gov.custom_deductions);
  const out: Record<string, number | string> = {};
  for (const col of dynamicCols) {
    const fieldKey = col.key.replace(/^dyn_/, "");
    const merged = col.group === "earnings"
      ? earnings
      : col.group === "deductions" || col.group === "statutory"
        ? deductions
        : { ...earnings, ...deductions };
    out[col.label] = merged[fieldKey] ?? 0;
  }
  return out;
}

function n(v: unknown): number {
  const x = Number(v);
  return Number.isFinite(x) ? x : 0;
}

type QuarterExcelFields = Pick<
  Record<PayrollExcelHeader, string | number>,
  "QuarterAssigned" | "QuarterName" | "QuarterType" | "QuarterRent" | "QuarterRentDeduction"
>;

function quarterExcelColumns(opts: {
  hasQuarter?: boolean | null;
  quarterName?: string | null;
  quarterType?: string | null;
  quarterRent?: number | null;
}): QuarterExcelFields {
  const hasQuarter = Boolean(opts.hasQuarter);
  const rent = n(opts.quarterRent);
  return {
    QuarterAssigned: hasQuarter ? "Yes" : "No",
    QuarterName: String(opts.quarterName ?? ""),
    QuarterType: String(opts.quarterType ?? ""),
    QuarterRent: rent,
    QuarterRentDeduction: rent,
  };
}

function govFromComputed(
  c: GovernmentMonthlyComputed,
  payLevel: number,
): Omit<
  Record<PayrollExcelHeader, string | number>,
  "AccountNumber" | "EmployeeName" | "Division" | "Department" | "Designation"
> {
  const d = c.deductions;
  return {
    PayLevel: payLevel,
    PayDays: 0,
    Basic: c.basicPaid,
    DA: c.daPaid,
    HRA: c.hraPaid,
    Medical: c.medicalPaid,
    TransportTA: c.transportPaid,
    ExtraWorkAllowance: c.extraWorkAllowancePaid,
    NightAllowance: c.nightAllowancePaid,
    NightHours: c.nightHours ?? 0,
    NightAllowanceRate: c.nightAllowanceRate ?? 0,
    NightAllowanceCeiling: c.nightAllowanceBasicCeiling ?? 0,
    NightAllowanceEligible: c.nightAllowanceEligible === false ? "No" : "Yes",
    UniformAllowance: c.uniformAllowancePaid,
    EducationAllowance: c.educationAllowancePaid,
    DAArrears: c.daArrearsPaid,
    TransportArrears: c.transportArrearsPaid,
    GrossArrears: n((c as unknown as Record<string, unknown>).grossArrear),
    Encashment: c.encashmentPaid,
    EncashmentDA: c.encashmentDaPaid,
    GrossTotal: c.totalEarnings,
    IncomeTax: d.incomeTax,
    LIC: d.lic,
    CPF: d.cpf,
    DACPF: daCpfOf(c),
    GPF: customAmount(c.customDeductions, "gpf"),
    VPF: d.vpf,
    PFLoan: d.pfLoan,
    PostOffice: d.postOffice,
    CreditSociety: d.creditSociety,
    Electricity: d.electricity,
    ElectricityUnits: c.electricityUnitsConsumed ?? 0,
    CalendarDays: 0,
    EOLDays: c.eolDays ?? 0,
    HPLDays: c.hplDays ?? 0,
    EquivalentPayableDays: 0,
    EOLSalaryAdjustment: leaveSalaryAdjustment(c.eolBasisAmount ?? 0, c.eolDays ?? 0, calendarDaysInMonth(c.eolReferenceYear ?? 0, c.eolReferenceMonth ?? 0) || 30),
    HPLSalaryAdjustment: leaveSalaryAdjustment(c.hplBasisAmount ?? 0, c.hplDays ?? 0, calendarDaysInMonth(c.hplReferenceYear ?? 0, c.hplReferenceMonth ?? 0) || 30, 0.5),
    Water: d.water,
    Mess: d.mess,
    BankRecovery: d.loanRecovery,
    Welfare: d.welfare,
    HPL: d.hpl,
    EOL: d.eol,
    Remarks: "",
    VehCharge: d.vehCharge,
    OtherDeduction: d.other,
    TotalDeductions: c.totalDeductions,
    NetSalary: c.netSalary,
    CTC: 0,
    Incentive: 0,
    PRBonus: 0,
    Reimbursement: 0,
    TDS: 0,
    EmployeePF: 0,
    EmployerPF: 0,
    EmployeeESIC: 0,
    EmployerESIC: 0,
    ProfessionalTax: d.pt,
    ...quarterExcelColumns({
      hasQuarter: c.hasQuarter,
      quarterRent: c.quarterRent,
    }),
    NetPay: c.netSalary,
    "CPF Arr": n((c as unknown as Record<string, unknown>).cpfArrear),
    "Net Arrears": n((c as unknown as Record<string, unknown>).netArrear),
  };
}

function govFromDbRow(
  r: GovernmentMonthlyRow,
): Omit<
  Record<PayrollExcelHeader, string | number>,
  "AccountNumber" | "EmployeeName" | "Division" | "Department" | "Designation"
> {
  return {
    PayLevel: n(r.pay_level),
    PayDays: 0,
    Basic: n(r.basic_paid),
    DA: n(r.da_paid),
    HRA: n(r.hra_paid),
    Medical: n(r.medical_paid),
    TransportTA: n(r.transport_paid),
    ExtraWorkAllowance: n(r.extra_work_allowance_paid),
    NightAllowance: n(r.night_allowance_paid),
    NightHours: n(r.night_hours),
    NightAllowanceRate: n(r.night_allowance_rate),
    NightAllowanceCeiling: n(r.night_allowance_basic_ceiling),
    NightAllowanceEligible: r.night_allowance_eligible === false ? "No" : "Yes",
    UniformAllowance: n(r.uniform_allowance_paid),
    EducationAllowance: n(r.education_allowance_paid),
    DAArrears: n(r.da_arrears_paid),
    TransportArrears: n(r.transport_arrears_paid),
    GrossArrears: n(r.gross_arrear),
    Encashment: n(r.encashment_paid),
    EncashmentDA: n(r.encashment_da_paid),
    GrossTotal: n(r.total_earnings),
    IncomeTax: n(r.income_tax_amount),
    LIC: n(r.lic_amount),
    CPF: n(r.cpf_amount),
    DACPF: daCpfOf(r),
    GPF: customAmount(r.custom_deductions, "gpf"),
    VPF: n(r.vpf_amount),
    PFLoan: n(r.pf_loan_amount),
    PostOffice: n(r.post_office_amount),
    CreditSociety: n(r.credit_society_amount),
    Electricity: n(r.electricity_amount),
    ElectricityUnits: n(r.electricity_units_consumed),
    CalendarDays: n(r.days_in_month),
    EOLDays: n(r.eol_days),
    HPLDays: n(r.hpl_days),
    EquivalentPayableDays: equivalentPayableDays(n(r.days_in_month), n(r.eol_days), n(r.hpl_days)),
    EOLSalaryAdjustment: n(r.eol_amount) || leaveSalaryAdjustment(n(r.eol_basis_amount), n(r.eol_days), n(r.eol_reference_days_in_month) || calendarDaysInMonth(n(r.eol_reference_year), n(r.eol_reference_month)) || n(r.days_in_month)),
    HPLSalaryAdjustment: n(r.hpl_amount) || leaveSalaryAdjustment(n(r.hpl_basis_amount), n(r.hpl_days), n(r.hpl_reference_days_in_month) || calendarDaysInMonth(n(r.hpl_reference_year), n(r.hpl_reference_month)) || n(r.days_in_month), 0.5),
    Water: n(r.water_amount),
    Mess: n(r.mess_amount),
    BankRecovery: n(r.loan_recovery_amount ?? r.horticulture_amount),
    Welfare: n(r.welfare_amount),
    HPL: n(r.hpl_amount),
    EOL: n(r.eol_amount),
    Remarks: String(r.leave_remarks ?? ""),
    VehCharge: n(r.veh_charge_amount),
    OtherDeduction: n(r.other_deduction_amount),
    TotalDeductions: n(r.total_deductions),
    NetSalary: n(r.net_salary),
    CTC: 0,
    Incentive: 0,
    PRBonus: 0,
    Reimbursement: 0,
    TDS: 0,
    EmployeePF: 0,
    EmployerPF: 0,
    EmployeeESIC: 0,
    EmployerESIC: 0,
    ProfessionalTax: n(r.pt_amount),
    ...quarterExcelColumns({
      hasQuarter: r.has_quarter,
      quarterName: r.quarter_name,
      quarterType: r.quarter_type,
      quarterRent: r.quarter_rent_amount,
    }),
    NetPay: n(r.net_salary),
    "CPF Arr": n(r.cpf_arrear),
    "Net Arrears": n(r.net_arrear),
  };
}

export type GovernmentExcelSource =
  | { kind: "computed"; payLevel: number; comp: GovernmentMonthlyComputed }
  | { kind: "row"; row: GovernmentMonthlyRow };

/**
 * One payroll Excel row: government line items when mode is government (from computed run or DB row),
 * plus legacy PF/ESIC columns. Net Pay is the final payable amount (no separate TakeHome column).
 */
export function buildPayrollExcelRow(
  p: PayslipExcelInput,
  userName: string,
  gov: GovernmentExcelSource | null | undefined,
  dynamicCols: DynamicPayrollExcelColumn[] = [],
  org?: { division?: string | null; department?: string | null; designation?: string | null },
): Record<string, string | number> {
  return projectToRunPayrollColumns(buildLegacyPayrollExcelRow(p, userName, gov, dynamicCols, org), dynamicCols);
}

function buildLegacyPayrollExcelRow(
  p: PayslipExcelInput,
  userName: string,
  gov: GovernmentExcelSource | null | undefined,
  dynamicCols: DynamicPayrollExcelColumn[] = [],
  org?: { division?: string | null; department?: string | null; designation?: string | null },
): Record<string, string | number> {
  const accountNum = p.bank_account_number != null ? String(p.bank_account_number) : "";
  const mode = p.payroll_mode === "government" ? "government" : "private";
  const netPay = n(p.net_pay);
  const professionalTax = n(p.professional_tax);

  const basePrivate: Omit<
    Record<PayrollExcelHeader, string | number>,
    "AccountNumber" | "EmployeeName" | "Division" | "Department" | "Designation"
  > = {
    PayLevel: 0,
    PayDays: n(p.pay_days),
    Basic: n(p.basic),
    DA: 0,
    HRA: n(p.hra),
    Medical: n(p.medical),
    TransportTA: n(p.trans),
    ExtraWorkAllowance: 0,
    NightAllowance: 0,
    NightHours: 0,
    NightAllowanceRate: 0,
    NightAllowanceCeiling: 0,
    NightAllowanceEligible: "Yes",
    UniformAllowance: 0,
    EducationAllowance: 0,
    DAArrears: 0,
    TransportArrears: 0,
    GrossArrears: 0,
    Encashment: 0,
    EncashmentDA: 0,
    GrossTotal: n(p.gross_pay),
    IncomeTax: n(p.tds),
    LIC: 0,
    CPF: 0,
    DACPF: 0,
    GPF: 0,
    VPF: 0,
    PFLoan: 0,
    PostOffice: 0,
    CreditSociety: 0,
    Electricity: 0,
    ElectricityUnits: 0,
    CalendarDays: n(p.days_in_month),
    EOLDays: 0,
    HPLDays: 0,
    EquivalentPayableDays: n(p.days_in_month),
    EOLSalaryAdjustment: 0,
    HPLSalaryAdjustment: 0,
    Water: 0,
    Mess: 0,
    BankRecovery: 0,
    Welfare: 0,
    HPL: 0,
    EOL: 0,
    Remarks: "",
    VehCharge: 0,
    OtherDeduction: 0,
    TotalDeductions: n(p.deductions),
    NetSalary: roundMoney(n(p.gross_pay) - n(p.deductions)),
    CTC: n(p.ctc),
    Incentive: n(p.incentive),
    PRBonus: n(p.pr_bonus),
    Reimbursement: n(p.reimbursement),
    TDS: n(p.tds),
    EmployeePF: n(p.pf_employee),
    EmployerPF: n(p.pf_employer),
    EmployeeESIC: n(p.esic_employee),
    EmployerESIC: n(p.esic_employer),
    ProfessionalTax: professionalTax,
    ...quarterExcelColumns({}),
    NetPay: netPay,
    "CPF Arr": 0,
    "Net Arrears": 0,
  };

  let body: Omit<
    Record<PayrollExcelHeader, string | number>,
    "AccountNumber" | "EmployeeName" | "Division" | "Department" | "Designation"
  >;

  if (mode === "government" && gov) {
    const g = gov.kind === "computed" ? govFromComputed(gov.comp, gov.payLevel) : govFromDbRow(gov.row);
    const calendarDays = gov.kind === "row"
      ? (n(gov.row.days_in_month) || n(p.days_in_month))
      : n(p.days_in_month);
    const eolDays = gov.kind === "row" ? n(gov.row.eol_days) : n(gov.comp.eolDays);
    const hplDays = gov.kind === "row" ? n(gov.row.hpl_days) : n(gov.comp.hplDays);
    const payDaysAfterLeave = equivalentPayableDays(calendarDays, eolDays, hplDays);
    body = {
      ...g,
      CalendarDays: calendarDays,
      EOLDays: eolDays,
      HPLDays: hplDays,
      EquivalentPayableDays: payDaysAfterLeave,
      EOLSalaryAdjustment: gov.kind === "row"
        ? (n(gov.row.eol_amount) || leaveSalaryAdjustment(n(gov.row.eol_basis_amount), n(gov.row.eol_days), n(gov.row.eol_reference_days_in_month) || calendarDaysInMonth(n(gov.row.eol_reference_year), n(gov.row.eol_reference_month)) || n(gov.row.days_in_month) || n(p.days_in_month)))
        : leaveSalaryAdjustment(gov.comp.eolBasisAmount ?? 0, gov.comp.eolDays ?? 0, calendarDaysInMonth(gov.comp.eolReferenceYear ?? 0, gov.comp.eolReferenceMonth ?? 0) || n(p.days_in_month) || 30),
      HPLSalaryAdjustment: gov.kind === "row"
        ? (n(gov.row.hpl_amount) || leaveSalaryAdjustment(n(gov.row.hpl_basis_amount), n(gov.row.hpl_days), n(gov.row.hpl_reference_days_in_month) || calendarDaysInMonth(n(gov.row.hpl_reference_year), n(gov.row.hpl_reference_month)) || n(gov.row.days_in_month) || n(p.days_in_month), 0.5))
        : leaveSalaryAdjustment(gov.comp.hplBasisAmount ?? 0, gov.comp.hplDays ?? 0, calendarDaysInMonth(gov.comp.hplReferenceYear ?? 0, gov.comp.hplReferenceMonth ?? 0) || n(p.days_in_month) || 30, 0.5),
      PayDays: payDaysAfterLeave,
      CTC: n(p.ctc),
      Incentive: n(p.incentive),
      PRBonus: n(p.pr_bonus),
      Reimbursement: n(p.reimbursement),
      TDS: n(p.tds),
      EmployeePF: 0,
      EmployerPF: 0,
      EmployeeESIC: n(p.esic_employee),
      EmployerESIC: n(p.esic_employer),
      ProfessionalTax: professionalTax > 0 ? professionalTax : n(g.ProfessionalTax),
      NetPay: netPay > 0 ? netPay : n(g.NetPay),
    };
  } else {
    body = basePrivate;
  }

  // If this employee has a saved monthly row with leave details, use the
  // leave-adjusted day count for every payroll mode. Keep stored days when no
  // monthly leave data exists.
  if (gov && mode !== "government") {
    const calendarDays = gov.kind === "row"
      ? (n(gov.row.days_in_month) || n(p.days_in_month))
      : n(p.days_in_month);
    const eolDays = gov.kind === "row" ? n(gov.row.eol_days) : n(gov.comp.eolDays);
    const hplDays = gov.kind === "row" ? n(gov.row.hpl_days) : n(gov.comp.hplDays);
    const payDaysAfterLeave = equivalentPayableDays(calendarDays, eolDays, hplDays);
    body.PayDays = payDaysAfterLeave;
    body.CalendarDays = calendarDays;
    body.EOLDays = eolDays;
    body.HPLDays = hplDays;
    body.EquivalentPayableDays = payDaysAfterLeave;
  }

  const govRow = gov?.kind === "row" ? gov.row : null;
  const quarterExport = quarterExportFromGov(govRow);

  return {
    AccountNumber: accountNum,
    EmployeeName: userName,
    Division: org?.division ?? "",
    Department: org?.department ?? "",
    Designation: org?.designation ?? "",
    ...body,
    ...dynamicValuesFromGov(govRow, dynamicCols),
    ...quarterExport,
  };
}

function quarterExportFromGov(gov: GovernmentMonthlyRow | null | undefined): QuarterExcelFields {
  if (!gov) return quarterExcelColumns({});
  return quarterExcelColumns({
    hasQuarter: gov.has_quarter,
    quarterName: gov.quarter_name,
    quarterType: gov.quarter_type,
    quarterRent: gov.quarter_rent_amount,
  });
}

/** Columns that must not appear in Run Payroll export (duplicate / deprecated display labels). */
export const PAYROLL_EXCEL_REMOVED_COLUMNS = ["PayrollMode", "PT", "TakeHome", "ElectricityUnitRate"] as const;

/** 0-based indices for monetary values; counts, rates, and identifiers remain plain numbers. */
export function payrollExcelAmountColumnIndices(headers: readonly string[]): number[] {
  const nonMonetary = new Set([
    "AccountNumber", "EmployeeName", "EmployeeCode", "Division", "Department", "Designation",
    "PayLevel", "PayDays", "NightHours", "NightAllowanceRate", "NightAllowanceCeiling",
    "NightAllowanceEligible", "ElectricityUnits", "CalendarDays", "EOLDays", "HPLDays", "EquivalentPayableDays", "Remarks",
    "QuarterAssigned", "QuarterName", "QuarterType",
  ]);
  return headers.flatMap((header, index) => (nonMonetary.has(header) ? [] : [index]));
}
