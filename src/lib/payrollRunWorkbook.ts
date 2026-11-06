import { roundMoney } from "./money";
import { daCpfOf } from "./daCpf";
import { PAYROLL_LABELS } from "./payrollLabels";
import * as XLSX from "xlsx-js-style";
import { calendarDaysInMonth, equivalentPayableDays } from "@/lib/payrollLeaveDays";
import { totalArrearsPaid } from "@/lib/payrollArrearCalc";
import {
  RUN_PAYROLL_ARREAR_KEYS,
  RUN_PAYROLL_DEDUCTION_LINES,
  RUN_PAYROLL_EARNING_LINES,
  runPayrollSnakeKey,
  type RunPayrollLine,
} from "@/lib/runPayrollFields";
import {
  buildPayrollExcelHeaders,
  buildPayrollExcelRow,
  collectDynamicPayrollExcelColumns,
  retiredEmptyExcelColumns,
  applyExcelVisibility,
  countedFieldKeys,
  hiddenExcelFieldKeys,
  OTHER_DEDUCTIONS_HEADER,
  OTHER_EARNINGS_HEADER,
  payrollExcelAmountColumnIndices,
  type DynamicPayrollExcelColumn,
  type GovernmentMonthlyRow,
} from "@/lib/payrollExcelExport";
import type { GovernmentMonthlyComputed } from "@/lib/governmentPayroll";
import { assertExportHeaders } from "@/lib/exportHeaderGuard";
import {
  applyBodyCellStyle,
  applyColumnHeaderStyle,
  applyCurrencyCellStyle,
  applyFinalNetCurrencyStyle,
  applyFinalNetRowStyle,
  applyIdentifierCellStyle,
  applyIntegerCellStyle,
  applyMetaStyle,
  applyReportTitleStyle,
  applySectionHeaderStyle,
  applyStatusBannerStyle,
  applyTotalCurrencyStyle,
  applyTotalRowStyle,
  autoFitColumnsWithLimits,
  configurePayrollPrintSetup,
  contentColumnWidths,
  mergeCells,
  pairItems,
  writeStyledCell,
  type XlsxCellStyle,
  INR_NUM_FMT,
} from "@/lib/payrollExcelStyles";
import {
  payrollDetailWorkbookFilename,
  payrollExtractWorkbookFilename,
} from "@/lib/payrollDownloadFilenames";

const MONTH_NAMES = [
  "",
  "January",
  "February",
  "March",
  "April",
  "May",
  "June",
  "July",
  "August",
  "September",
  "October",
  "November",
  "December",
];

export type PayrollWorkbookStatus = "Calculated Preview" | "Draft" | "Unsaved Preview" | "Finalized";
export type PayrollWorkbookField = {
  fieldKey?: string;
  field_key?: string;
  fieldLabel?: string;
  field_label?: string;
  fieldGroup?: "earnings" | "deductions" | "statutory" | string;
  field_group?: "earnings" | "deductions" | "statutory" | string;
  fieldType?: string;
  field_type?: string;
  isActive?: boolean;
  is_active?: boolean;
  showInRunPayroll?: boolean;
  show_in_run_payroll?: boolean;
  showInExcelExports?: boolean;
  show_in_excel_exports?: boolean;
  includeInTotalEarnings?: boolean;
  include_in_total_earnings?: boolean;
  includeInTotalDeductions?: boolean;
  include_in_total_deductions?: boolean;
};

/** Header lines for the active Run Payroll org filters. Omitted when that filter is "all". */
export function payrollOrgFilterHeaderLines(opts: {
  divisionName?: string | null;
  departmentName?: string | null;
  designationName?: string | null;
}): string[] {
  const lines: string[] = [];
  const division = opts.divisionName?.trim();
  const department = opts.departmentName?.trim();
  const designation = opts.designationName?.trim();
  if (division) lines.push(`Division Name : ${division}`);
  if (department) lines.push(`Department Name : ${department}`);
  if (designation) lines.push(`Designation Name : ${designation}`);
  return lines;
}

export type PayrollRunExportRow = {
  employeeUserId: string;
  employeeName?: string | null;
  employeeCode?: string | null;
  division?: string | null;
  department?: string | null;
  designation?: string | null;
  payDays?: number | null;
  grossPay?: number | null;
  netPay?: number | null;
  deductions?: number | null;
  incentive?: number | null;
  prBonus?: number | null;
  reimbursement?: number | null;
  tds?: number | null;
  ctc?: number | null;
  takeHome?: number | null;
  bankAccountNumber?: string | null;
  payrollMode?: string | null;
  governmentMonthly?: GovernmentMonthlyComputed | Record<string, unknown> | null;
};

type NamedAmount = { label: string; amount: number };

function num(v: unknown): number {
  const n = Number(v);
  return Number.isFinite(n) ? n : 0;
}

function gmNum(gm: Record<string, unknown> | null | undefined, camel: string, snake: string): number {
  if (!gm) return 0;
  return num(gm[camel] ?? gm[snake]);
}

function parseCustomBag(raw: unknown): Record<string, number> {
  if (!raw) return {};
  if (typeof raw === "string") {
    try {
      return parseCustomBag(JSON.parse(raw));
    } catch {
      return {};
    }
  }
  if (typeof raw !== "object") return {};
  const out: Record<string, number> = {};
  for (const [k, v] of Object.entries(raw as Record<string, unknown>)) {
    out[k] = num(v);
  }
  return out;
}

function titleFromFieldKey(key: string): string {
  return key
    .replace(/_/g, " ")
    .replace(/([a-z])([A-Z])/g, "$1 $2")
    .split(" ")
    .filter(Boolean)
    .map((w) => w.charAt(0).toUpperCase() + w.slice(1))
    .join(" ");
}

function gmDeductions(gm: Record<string, unknown> | null | undefined): Record<string, number> {
  const d = (gm?.deductions ?? {}) as Record<string, unknown>;
  return {
    incomeTax: num(d.incomeTax ?? d.income_tax ?? gm?.income_tax_amount),
    pt: num(d.pt ?? d.professionalTax ?? gm?.pt_amount),
    lic: num(d.lic ?? gm?.lic_amount),
    cpf: num(d.cpf ?? gm?.cpf_amount),
    daCpf: daCpfOf(gm),
    vpf: num(d.vpf ?? gm?.vpf_amount),
    pfLoan: num(d.pfLoan ?? d.pf_loan ?? gm?.pf_loan_amount),
    postOffice: num(d.postOffice ?? d.post_office ?? gm?.post_office_amount),
    creditSociety: num(d.creditSociety ?? d.credit_society ?? gm?.credit_society_amount),
    electricity: num(d.electricity ?? gm?.electricity_amount),
    water: num(d.water ?? gm?.water_amount),
    mess: num(d.mess ?? gm?.mess_amount),
    loanRecovery: num(d.loanRecovery ?? d.loan_recovery ?? gm?.loan_recovery_amount),
    welfare: num(d.welfare ?? gm?.welfare_amount),
    hpl: num(d.hpl ?? gm?.hpl_amount),
    eol: num(d.eol ?? gm?.eol_amount),
    vehCharge: num(d.vehCharge ?? d.veh_charge ?? gm?.veh_charge_amount),
    other: num(d.other ?? d.otherDeduction ?? gm?.other_deduction_amount),
    quarterRent: num(d.quarterRent ?? d.quarter_rent ?? gm?.quarter_rent_amount),
  };
}

function addAmount(map: Record<string, number>, label: string, amount: number) {
  map[label] = (map[label] ?? 0) + amount;
}

/**
 * `visibility` = Settings > Payroll Fields > "Show in Excel exports": an unticked field's row is left out and its amount moves into
 * "Other Earnings" / "Other Deductions" (only when non-zero), so the rows still add up to the totals.
 */
export function aggregatePayrollSummary(
  rows: PayrollRunExportRow[],
  visibility?: { hiddenKeys: ReadonlySet<string>; countedCustomKeys?: ReadonlySet<string> },
) {
  const hiddenKeys = visibility?.hiddenKeys ?? new Set<string>();
  const customCounted = (key: string): boolean => (visibility?.countedCustomKeys ? visibility.countedCustomKeys.has(key) : true);
  const lineHidden = (l: RunPayrollLine): boolean =>
    Boolean(l.fieldKey && (hiddenKeys.has(l.fieldKey) || (l.key === "daCpf" && hiddenKeys.has("cpf_arrears"))));
  let otherEarnings = 0;
  let otherDeductions = 0;
  // Heads come from the Run Payroll field list (same labels), so the summary only has heads that exist on the screen.
  const earningLines = RUN_PAYROLL_EARNING_LINES.filter((l) => !l.memo && !RUN_PAYROLL_ARREAR_KEYS.has(l.key));
  const arrearLines = RUN_PAYROLL_EARNING_LINES.filter((l) => RUN_PAYROLL_ARREAR_KEYS.has(l.key));
  const earnings: Record<string, number> = Object.fromEntries(earningLines.map((l) => [l.label, 0]));
  const arrears: Record<string, number> = Object.fromEntries(arrearLines.map((l) => [l.label, 0]));
  const deductions: Record<string, number> = Object.fromEntries(RUN_PAYROLL_DEDUCTION_LINES.map((l) => [l.label, 0]));
  let encashmentDaTotal = 0; // retired line: shown only while some row still carries an amount
  // Heads that exist on every export. Free-entry (custom) heads that add up to zero in every row are left out, so a
  // rebuilt draft that stores 0 for Past Arrears / Encashment Arrears does not add a row and shift the ones below it.
  const standardEarningLabels = new Set(Object.keys(earnings));
  const standardDeductionLabels = new Set(Object.keys(deductions));
  // The DA CPF row (gmDeductions.daCpf) is the CPF Arr, read through daCpfOf, so the rows add up to Total Deductions.
  const labelOf = (key: string): string => RUN_PAYROLL_EARNING_LINES.find((l) => l.key === key)?.label ?? key;
  let cpfArrearTotal = 0;
  // Leave is already deducted from Basic / DA / HRA / Medical, so it is reported as information, never as a deduction.
  const leave = { hpl: { employees: 0, days: 0, amount: 0 }, eol: { employees: 0, days: 0, amount: 0 } };

  let totalEarnings = 0;
  let totalDeductions = 0;
  let totalNet = 0;
  let totalArrears = 0;

  for (const r of rows) {
    const gm = (r.governmentMonthly ?? null) as Record<string, unknown> | null;
    if (gm) {
      for (const l of earningLines) earnings[l.label] += gmNum(gm, l.key, runPayrollSnakeKey(l.key));
      encashmentDaTotal += gmNum(gm, "encashmentDaPaid", "encashment_da_paid");

      for (const [key, amount] of Object.entries(
        parseCustomBag(gm.customEarnings ?? gm.custom_earnings),
      )) {
        if (hiddenKeys.has(key)) {
          if (customCounted(key)) otherEarnings += amount;
          continue;
        }
        addAmount(earnings, titleFromFieldKey(key), amount);
      }

      for (const l of arrearLines) arrears[l.label] += gmNum(gm, l.key, runPayrollSnakeKey(l.key));

      const d = gmDeductions(gm);
      for (const l of RUN_PAYROLL_DEDUCTION_LINES) deductions[l.label] += d[l.key] ?? 0;
      const cpfArr = gmNum(gm, "cpfArrear", "cpf_arrear");
      cpfArrearTotal += cpfArr;
      for (const t of ["hpl", "eol"] as const) {
        const days = gmNum(gm, `${t}Days`, `${t}_days`);
        // hplAdjustment / eolAdjustment is the amount cut for leave; hplBasisAmount / eolBasisAmount is only the reference basis.
        const amount = gmNum(gm, `${t}Adjustment`, `${t}_adjustment`);
        if (days > 0 || amount > 0) leave[t].employees += 1;
        leave[t].days += days;
        leave[t].amount += amount;
      }

      for (const [key, amount] of Object.entries(
        parseCustomBag(gm.customDeductions ?? gm.custom_deductions),
      )) {
        if (hiddenKeys.has(key)) {
          if (customCounted(key)) otherDeductions += amount;
          continue;
        }
        addAmount(deductions, titleFromFieldKey(key), amount);
      }

      totalEarnings += gmNum(gm, "totalEarnings", "total_earnings");
      totalDeductions += gmNum(gm, "totalDeductions", "total_deductions");
      totalNet += gmNum(gm, "netSalary", "net_salary") || num(r.netPay);
      totalArrears += totalArrearsPaid(
        gmNum(gm, "daArrearsPaid", "da_arrears_paid"),
        gmNum(gm, "transportArrearsPaid", "transport_arrears_paid"),
        gmNum(gm, "grossArrear", "gross_arrear"),
      );
    } else {
      totalEarnings += num(r.grossPay);
      totalDeductions += num(r.deductions);
      totalNet += num(r.takeHome ?? r.netPay);
    }
  }

  if (encashmentDaTotal !== 0) earnings["Encashment DA"] = encashmentDaTotal;

  // FoxPro / CIRT printed summary: TR Arrears are part of the Transport row, DA Arrears stay a row of their own, and there
  // are no separate TR Arrears / Gross Arrears rows in the earnings, so the earnings rows add up to Gross Salary Payable.
  const daArrears = roundMoney(arrears[labelOf("daArrearsPaid")] ?? 0);
  const trArrears = roundMoney(arrears[labelOf("transportArrearsPaid")] ?? 0);
  earnings[labelOf("transportPaid")] = roundMoney((earnings[labelOf("transportPaid")] ?? 0) + trArrears);
  const grossArrears = roundMoney(daArrears + trArrears);
  const arrearsInfo = {
    daArrears,
    trArrears,
    grossArrears,
    cpfArrear: roundMoney(cpfArrearTotal),
    netArrears: roundMoney(grossArrears - cpfArrearTotal),
  };
  // HPL / EOL are not deduction lines (see above). A legacy typed HPL / EOL deduction is kept as a row, so the rows still add up.
  for (const l of RUN_PAYROLL_DEDUCTION_LINES) {
    if ((l.key === "hpl" || l.key === "eol") && roundMoney(deductions[l.label] ?? 0) === 0) delete deductions[l.label];
  }
  const leaveInfo = {
    hpl: { employees: leave.hpl.employees, days: leave.hpl.days, amount: roundMoney(leave.hpl.amount) },
    eol: { employees: leave.eol.employees, days: leave.eol.days, amount: roundMoney(leave.eol.amount) },
    total: roundMoney(leave.hpl.amount + leave.eol.amount),
  };
  // "Show in Excel exports": unticked lines leave the rows and their amounts go to the Other rows.
  const hiddenDaArrears = arrearLines.some((l) => l.key === "daArrearsPaid" && lineHidden(l));
  if (hiddenDaArrears) otherEarnings += daArrears;
  for (const l of earningLines) {
    if (lineHidden(l) && l.label in earnings) {
      otherEarnings += earnings[l.label];
      delete earnings[l.label];
    }
  }
  for (const l of RUN_PAYROLL_DEDUCTION_LINES) {
    if (lineHidden(l) && l.label in deductions) {
      otherDeductions += deductions[l.label];
      delete deductions[l.label];
    }
  }
  for (const [map, standard] of [[earnings, standardEarningLabels], [deductions, standardDeductionLabels]] as const) {
    for (const label of Object.keys(map)) if (!standard.has(label) && roundMoney(map[label]) === 0) delete map[label];
  }
  if (Math.abs(otherEarnings) > 0.004) earnings[OTHER_EARNINGS_HEADER] = roundMoney(otherEarnings);
  if (Math.abs(otherDeductions) > 0.004) deductions[OTHER_DEDUCTIONS_HEADER] = roundMoney(otherDeductions);

  return {
    employeeCount: rows.length,
    earnings,
    /** Earnings-block arrears row: DA Arrears only (TR Arrears are inside Transport, Gross Arrears is an information line). */
    arrears: (hiddenDaArrears ? {} : { [labelOf("daArrearsPaid")]: daArrears }) as Record<string, number>,
    arrearsInfo,
    leaveInfo,
    deductions,
    totalEarnings: roundMoney(totalEarnings),
    totalArrears: roundMoney(totalArrears),
    totalDeductions: roundMoney(totalDeductions),
    netPayable: roundMoney(totalNet),
    earningsExcludingArrears: roundMoney(totalEarnings - totalArrears),
  };
}

/**
 * The summary is an audit report, not a compact voucher: retain zero-value
 * components so users can distinguish "configured at zero" from "omitted".
 */
function summaryEntries(map: Record<string, number>): NamedAmount[] {
  return Object.entries(map)
    .map(([label, amount]) => ({ label, amount }));
}

function cell(
  ws: XLSX.WorkSheet,
  r: number,
  c: number,
  value: string | number | null | undefined,
  style?: XlsxCellStyle,
) {
  writeStyledCell(XLSX.utils.encode_cell, ws as unknown as Record<string, unknown>, r, c, value, style);
}

function fillMergedRange(
  ws: XLSX.WorkSheet,
  merges: Array<{ s: { r: number; c: number }; e: { r: number; c: number } }>,
  r: number,
  c1: number,
  c2: number,
  value: string | number,
  style: XlsxCellStyle,
) {
  cell(ws, r, c1, value, style);
  for (let c = c1 + 1; c <= c2; c++) {
    cell(ws, r, c, "", style);
  }
  mergeCells(merges, r, c1, r, c2);
}

function writePairedAmountRows(
  ws: XLSX.WorkSheet,
  startRow: number,
  items: NamedAmount[],
): number {
  let row = startRow;
  for (const [left, right] of pairItems(items)) {
    cell(ws, row, 0, left?.label ?? "", applyBodyCellStyle({ align: "left" }));
    cell(
      ws,
      row,
      1,
      left ? left.amount : "",
      left ? applyCurrencyCellStyle() : applyBodyCellStyle({ align: "right" }),
    );
    cell(ws, row, 2, right?.label ?? "", applyBodyCellStyle({ align: "left" }));
    cell(
      ws,
      row,
      3,
      right ? right.amount : "",
      right ? applyCurrencyCellStyle() : applyBodyCellStyle({ align: "right" }),
    );
    (ws["!rows"] as Array<{ hpt?: number }>)[row] = { hpt: 18 };
    row += 1;
  }
  return row;
}

function writeFullWidthTotal(
  ws: XLSX.WorkSheet,
  merges: Array<{ s: { r: number; c: number }; e: { r: number; c: number } }>,
  row: number,
  label: string,
  amount: number,
  variant: "total" | "gross",
) {
  cell(ws, row, 0, label, applyTotalRowStyle(variant));
  cell(ws, row, 1, "", applyTotalRowStyle(variant));
  mergeCells(merges, row, 0, row, 1);
  cell(ws, row, 2, amount, applyTotalCurrencyStyle(variant));
  cell(ws, row, 3, "", applyTotalCurrencyStyle(variant));
  mergeCells(merges, row, 2, row, 3);
  (ws["!rows"] as Array<{ hpt?: number }>)[row] = { hpt: 20 };
}

export function buildMonthlySummarySheet(
  rows: PayrollRunExportRow[],
  opts: {
    month: number;
    year: number;
    status: PayrollWorkbookStatus;
    exportedBy?: string;
    divisionName?: string | null;
    departmentName?: string | null;
    designationName?: string | null;
    payrollFields?: PayrollWorkbookField[];
  },
): XLSX.WorkSheet {
  const summary = aggregatePayrollSummary(rows, {
    hiddenKeys: hiddenExcelFieldKeys(opts.payrollFields),
    countedCustomKeys: opts.payrollFields ? countedFieldKeys(opts.payrollFields) : undefined,
  });
  const exportedAt = new Date().toLocaleString("en-IN", {
    day: "2-digit",
    month: "short",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
    hour12: true,
  });

  const ws = XLSX.utils.aoa_to_sheet([]) as XLSX.WorkSheet;
  const merges: Array<{ s: { r: number; c: number }; e: { r: number; c: number } }> = [];
  ws["!rows"] = [];

  const LAST_COL = 3;
  // Section letters are generated in order, so adding/removing a section never leaves a gap.
  let sectionIndex = 0;
  const sectionTitle = (title: string) => `${String.fromCharCode(65 + sectionIndex++)}. ${title}`;
  const monthName = (MONTH_NAMES[opts.month] ?? String(opts.month)).toUpperCase();

  // Title (two lines, matching official statement)
  fillMergedRange(
    ws,
    merges,
    0,
    0,
    LAST_COL,
    "SUMMARY OF SALARY PAYABLE TO CIRT EMPLOYEES",
    applyReportTitleStyle(),
  );
  (ws["!rows"] as Array<{ hpt?: number }>)[0] = { hpt: 26 };

  fillMergedRange(
    ws,
    merges,
    1,
    0,
    LAST_COL,
    `FOR ${monthName} ${opts.year}`,
    applyReportTitleStyle(),
  );
  (ws["!rows"] as Array<{ hpt?: number }>)[1] = { hpt: 24 };

  // Metadata
  const metaParts = [
    `Status: ${opts.status}`,
    `Employees: ${summary.employeeCount}`,
    `Exported: ${exportedAt}`,
  ];
  if (opts.exportedBy) metaParts.push(`Exported by: ${opts.exportedBy}`);
  fillMergedRange(ws, merges, 2, 0, LAST_COL, metaParts.join("  |  "), applyMetaStyle());
  (ws["!rows"] as Array<{ hpt?: number }>)[2] = { hpt: 18 };

  const filterLines = payrollOrgFilterHeaderLines(opts);
  let row = 3;
  for (const line of filterLines) {
    fillMergedRange(ws, merges, row, 0, LAST_COL, line, applyMetaStyle());
    (ws["!rows"] as Array<{ hpt?: number }>)[row] = { hpt: 18 };
    row += 1;
  }
  // Blank before the first section
  row += 1;

  // A. Earnings
  fillMergedRange(ws, merges, row, 0, LAST_COL, sectionTitle("GROSS SALARY / EARNINGS"), applySectionHeaderStyle());
  (ws["!rows"] as Array<{ hpt?: number }>)[row] = { hpt: 22 };
  row += 1;

  for (let c = 0; c < 4; c++) {
    cell(
      ws,
      row,
      c,
      c % 2 === 0 ? "Particulars" : "Amount (₹)",
      applyColumnHeaderStyle(),
    );
  }
  (ws["!rows"] as Array<{ hpt?: number }>)[row] = { hpt: 18 };
  row += 1;

  const earningItems = [
    ...summaryEntries(summary.earnings),
    ...summaryEntries(summary.arrears),
  ];
  row = writePairedAmountRows(ws, row, earningItems);

  writeFullWidthTotal(ws, merges, row, "GROSS SALARY PAYABLE", summary.totalEarnings, "gross");
  row += 1;

  // Blank between sections
  row += 1;

  // B. Deductions
  fillMergedRange(ws, merges, row, 0, LAST_COL, sectionTitle("DEDUCTIONS"), applySectionHeaderStyle());
  (ws["!rows"] as Array<{ hpt?: number }>)[row] = { hpt: 22 };
  row += 1;

  for (let c = 0; c < 4; c++) {
    cell(
      ws,
      row,
      c,
      c % 2 === 0 ? "Particulars" : "Amount (₹)",
      applyColumnHeaderStyle(),
    );
  }
  (ws["!rows"] as Array<{ hpt?: number }>)[row] = { hpt: 18 };
  row += 1;

  row = writePairedAmountRows(ws, row, summaryEntries(summary.deductions));

  writeFullWidthTotal(ws, merges, row, "TOTAL DEDUCTIONS", summary.totalDeductions, "total");
  row += 1;

  // Blank
  row += 1;

  // C. Final totals
  fillMergedRange(ws, merges, row, 0, LAST_COL, sectionTitle("FINAL TOTALS"), applySectionHeaderStyle());
  (ws["!rows"] as Array<{ hpt?: number }>)[row] = { hpt: 22 };
  row += 1;

  cell(ws, row, 0, "Particulars", applyColumnHeaderStyle());
  cell(ws, row, 1, "", applyColumnHeaderStyle());
  mergeCells(merges, row, 0, row, 1);
  cell(ws, row, 2, "Amount", applyColumnHeaderStyle());
  cell(ws, row, 3, "", applyColumnHeaderStyle());
  mergeCells(merges, row, 2, row, 3);
  row += 1;

  const finalRows: Array<{
    label: string;
    value: number;
    kind: "int" | "money" | "net" | "gross";
  }> = [
    { label: "Employee Count", value: summary.employeeCount, kind: "int" },
    { label: "Total Earnings excluding arrears", value: summary.earningsExcludingArrears, kind: "money" },
    { label: "Total Arrears", value: summary.totalArrears, kind: "money" },
    { label: "Gross Salary Payable", value: summary.totalEarnings, kind: "gross" },
    { label: "Total Deductions", value: summary.totalDeductions, kind: "money" },
    { label: "NET SALARY PAYABLE", value: summary.netPayable, kind: "net" },
  ];

  for (const item of finalRows) {
    if (item.kind === "net") {
      cell(ws, row, 0, item.label, applyFinalNetRowStyle());
      cell(ws, row, 1, "", applyFinalNetRowStyle());
      mergeCells(merges, row, 0, row, 1);
      cell(ws, row, 2, item.value, applyFinalNetCurrencyStyle());
      cell(ws, row, 3, "", applyFinalNetCurrencyStyle());
      mergeCells(merges, row, 2, row, 3);
      (ws["!rows"] as Array<{ hpt?: number }>)[row] = { hpt: 24 };
    } else if (item.kind === "int") {
      cell(ws, row, 0, item.label, applyBodyCellStyle({ align: "left" }));
      cell(ws, row, 1, "", applyBodyCellStyle({ align: "left" }));
      mergeCells(merges, row, 0, row, 1);
      cell(ws, row, 2, item.value, applyIntegerCellStyle({ bold: true }));
      cell(ws, row, 3, "", applyIntegerCellStyle({ bold: true }));
      mergeCells(merges, row, 2, row, 3);
      (ws["!rows"] as Array<{ hpt?: number }>)[row] = { hpt: 18 };
    } else {
      const variant = item.kind === "gross" ? "gross" : "total";
      cell(ws, row, 0, item.label, applyTotalRowStyle(variant));
      cell(ws, row, 1, "", applyTotalRowStyle(variant));
      mergeCells(merges, row, 0, row, 1);
      cell(ws, row, 2, item.value, applyTotalCurrencyStyle(variant));
      cell(ws, row, 3, "", applyTotalCurrencyStyle(variant));
      mergeCells(merges, row, 2, row, 3);
      (ws["!rows"] as Array<{ hpt?: number }>)[row] = { hpt: 20 };
    }
    row += 1;
  }

  // Leave adjustments: information only. Leave is already deducted from Basic / DA / HRA / Medical.
  row += 1;
  fillMergedRange(ws, merges, row, 0, LAST_COL, sectionTitle("LEAVE ADJUSTMENTS (already deducted from earnings; not part of Total Deductions)"), applySectionHeaderStyle());
  (ws["!rows"] as Array<{ hpt?: number }>)[row] = { hpt: 22 };
  row += 1;
  ["Type", "Employees", "Days", "Amount (₹)"].forEach((h, c) => cell(ws, row, c, h, applyColumnHeaderStyle()));
  (ws["!rows"] as Array<{ hpt?: number }>)[row] = { hpt: 18 };
  row += 1;
  const leaveRows: Array<{ label: string; employees: number | ""; days: number | ""; amount: number; bold?: boolean }> = [
    { label: "HPL (half pay leave)", ...summary.leaveInfo.hpl },
    { label: "EOL (extraordinary leave)", ...summary.leaveInfo.eol },
    { label: "Total leave adjustments", employees: "", days: "", amount: summary.leaveInfo.total, bold: true },
  ];
  for (const lr of leaveRows) {
    cell(ws, row, 0, lr.label, applyBodyCellStyle({ align: "left" }));
    cell(ws, row, 1, lr.employees, applyIntegerCellStyle({ bold: lr.bold }));
    cell(ws, row, 2, lr.days, applyIntegerCellStyle({ bold: lr.bold }));
    cell(ws, row, 3, lr.amount, applyCurrencyCellStyle({ bold: lr.bold }));
    (ws["!rows"] as Array<{ hpt?: number }>)[row] = { hpt: 18 };
    row += 1;
  }

  const lastRow0 = row - 1;
  ws["!merges"] = merges;
  ws["!cols"] = autoFitColumnsWithLimits([34, 18, 34, 18], { min: 14, max: 40 });
  configurePayrollPrintSetup(ws as unknown as Record<string, unknown>, {
    lastRow0,
    lastCol0: LAST_COL,
    freezeRows: 0,
    landscape: true,
    titleRows: 3 + filterLines.length,
  });

  return ws;
}

function governmentMonthlyToDbShape(
  gm: Record<string, unknown> | null | undefined,
): GovernmentMonthlyRow | null {
  if (!gm) return null;
  const d = gmDeductions(gm);
  return {
    pay_level: num(gm.payLevel ?? gm.pay_level) || null,
    basic_paid: gmNum(gm, "basicPaid", "basic_paid"),
    da_paid: gmNum(gm, "daPaid", "da_paid"),
    hra_paid: gmNum(gm, "hraPaid", "hra_paid"),
    medical_paid: gmNum(gm, "medicalPaid", "medical_paid"),
    transport_paid: gmNum(gm, "transportPaid", "transport_paid"),
    extra_work_allowance_paid: gmNum(gm, "extraWorkAllowancePaid", "extra_work_allowance_paid"),
    night_allowance_paid: gmNum(gm, "nightAllowancePaid", "night_allowance_paid"),
    uniform_allowance_paid: gmNum(gm, "uniformAllowancePaid", "uniform_allowance_paid"),
    education_allowance_paid: gmNum(gm, "educationAllowancePaid", "education_allowance_paid"),
    da_arrears_paid: gmNum(gm, "daArrearsPaid", "da_arrears_paid"),
    transport_arrears_paid: gmNum(gm, "transportArrearsPaid", "transport_arrears_paid"),
    encashment_paid: gmNum(gm, "encashmentPaid", "encashment_paid"),
    encashment_da_paid: gmNum(gm, "encashmentDaPaid", "encashment_da_paid"),
    income_tax_amount: d.incomeTax,
    pt_amount: d.pt,
    lic_amount: d.lic,
    cpf_amount: d.cpf,
    da_cpf_amount: d.daCpf,
    vpf_amount: d.vpf,
    pf_loan_amount: d.pfLoan,
    post_office_amount: d.postOffice,
    credit_society_amount: d.creditSociety,
    electricity_amount: d.electricity,
    electricity_units_consumed: gmNum(gm, "electricityUnitsConsumed", "electricity_units_consumed"),
    days_in_month: gmNum(gm, "daysInMonth", "days_in_month"),
    eol_days: gmNum(gm, "eolDays", "eol_days"),
    hpl_days: gmNum(gm, "hplDays", "hpl_days"),
    eol_reference_month: gmNum(gm, "eolReferenceMonth", "eol_reference_month"),
    eol_reference_year: gmNum(gm, "eolReferenceYear", "eol_reference_year"),
    hpl_reference_month: gmNum(gm, "hplReferenceMonth", "hpl_reference_month"),
    hpl_reference_year: gmNum(gm, "hplReferenceYear", "hpl_reference_year"),
    eol_reference_days_in_month: calendarDaysInMonth(gmNum(gm, "eolReferenceYear", "eol_reference_year"), gmNum(gm, "eolReferenceMonth", "eol_reference_month")) || undefined,
    hpl_reference_days_in_month: calendarDaysInMonth(gmNum(gm, "hplReferenceYear", "hpl_reference_year"), gmNum(gm, "hplReferenceMonth", "hpl_reference_month")) || undefined,
    night_hours: gmNum(gm, "nightHours", "night_hours"),
    night_allowance_rate: gmNum(gm, "nightAllowanceRate", "night_allowance_rate"),
    night_allowance_amount: gmNum(gm, "nightAllowanceAmount", "night_allowance_amount"),
    water_amount: d.water,
    mess_amount: d.mess,
    loan_recovery_amount: d.loanRecovery,
    welfare_amount: d.welfare,
    hpl_amount: d.hpl,
    eol_amount: d.eol,
    leave_remarks: (gm.leaveRemarks ?? gm.leave_remarks ?? null) as string | null,
    veh_charge_amount: d.vehCharge,
    other_deduction_amount: d.other,
    gross_arrear: gmNum(gm, "grossArrear", "gross_arrear"),
    cpf_arrear: gmNum(gm, "cpfArrear", "cpf_arrear"),
    net_arrear: gmNum(gm, "netArrear", "net_arrear"),
    total_earnings: gmNum(gm, "totalEarnings", "total_earnings"),
    total_deductions: gmNum(gm, "totalDeductions", "total_deductions"),
    net_salary: gmNum(gm, "netSalary", "net_salary"),
    custom_earnings: gm.customEarnings ?? gm.custom_earnings,
    custom_deductions: gm.customDeductions ?? gm.custom_deductions,
    has_quarter: Boolean(gm.hasQuarter ?? gm.has_quarter),
    quarter_name: (gm.quarterName ?? gm.quarter_name ?? null) as string | null,
    quarter_type: (gm.quarterType ?? gm.quarter_type ?? null) as string | null,
    quarter_rent_amount: d.quarterRent,
  };
}

const TEXT_HEADERS = new Set([
  "AccountNumber",
  "EmployeeName",
  "EmployeeCode",
  "Division",
  "Department",
  "Designation",
  "Remarks",
  "NightAllowanceEligible",
  "QuarterName",
  "QuarterType",
]);

export function buildEmployeeDetailSheet(
  rows: PayrollRunExportRow[],
  opts: {
    month: number;
    year: number;
    status: PayrollWorkbookStatus;
    divisionName?: string | null;
    departmentName?: string | null;
    designationName?: string | null;
    payrollFields?: PayrollWorkbookField[];
  },
): XLSX.WorkSheet {
  const govRows = rows
    .map((r) => governmentMonthlyToDbShape(r.governmentMonthly as Record<string, unknown> | null))
    .filter((g): g is GovernmentMonthlyRow => g != null) as unknown as Array<Record<string, unknown>>;
  const exportableFields = opts.payrollFields?.filter((f) =>
    (f.isActive ?? f.is_active ?? true) &&
    (f.showInRunPayroll ?? f.show_in_run_payroll ?? true) &&
    (f.fieldType ?? f.field_type ?? "number") === "number" &&
    ["earnings", "deductions", "statutory"].includes(String(f.fieldGroup ?? f.field_group ?? "")),
  );
  const fieldLabelByKey = exportableFields
    ? new Map(exportableFields.map((f) => [String(f.fieldKey ?? f.field_key ?? ""), String(f.fieldLabel ?? f.field_label ?? "")]))
    : undefined;
  const fieldGroupByKey = exportableFields
    ? new Map(exportableFields.map((f) => [String(f.fieldKey ?? f.field_key ?? ""), String(f.fieldGroup ?? f.field_group ?? "") as "earnings" | "deductions" | "statutory"]))
    : undefined;
  const dynamicCols: DynamicPayrollExcelColumn[] = collectDynamicPayrollExcelColumns(
    govRows,
    fieldLabelByKey,
    exportableFields ? new Set(fieldLabelByKey?.keys()) : undefined,
    fieldGroupByKey,
  );
  const fullHeaders = buildPayrollExcelHeaders(dynamicCols, retiredEmptyExcelColumns(govRows));
  const rowObjs = rows.map((r) => {
    const gm = governmentMonthlyToDbShape(r.governmentMonthly as Record<string, unknown> | null);
    const payslip = {
      employee_user_id: r.employeeUserId,
      payroll_mode: r.payrollMode ?? "government",
      bank_account_number: r.bankAccountNumber ?? null,
      ctc: r.ctc ?? null,
      gross_pay: r.grossPay ?? null,
      net_pay: r.netPay ?? null,
      pay_days: r.payDays ?? null,
      days_in_month: new Date(opts.year, opts.month, 0).getDate(),
      deductions: r.deductions ?? null,
      incentive: r.incentive ?? null,
      pr_bonus: r.prBonus ?? null,
      reimbursement: r.reimbursement ?? null,
      tds: r.tds ?? null,
    };
    const rowObj = buildPayrollExcelRow(
      payslip,
      String(r.employeeName ?? ""),
      gm ? { kind: "row", row: gm } : null,
      dynamicCols,
      { division: r.division, department: r.department, designation: r.designation },
    ) as Record<string, string | number>;
    const calendarDays = Number(gm?.days_in_month ?? payslip.days_in_month ?? 0);
    const eolDays = Number(gm?.eol_days ?? 0);
    const hplDays = Number(gm?.hpl_days ?? 0);
    rowObj.CalendarDays = calendarDays;
    rowObj.EOLDays = eolDays;
    rowObj.HPLDays = hplDays;
    rowObj.EquivalentPayableDays = equivalentPayableDays(calendarDays, eolDays, hplDays);
    return rowObj;
  });
  // Settings > Payroll Fields > "Show in Excel exports": unticked fields leave the sheet, their amounts go to Other Earnings / Other Deductions.
  const headers = applyExcelVisibility({
    headers: fullHeaders,
    rowObjects: rowObjs,
    dynamicCols,
    hiddenKeys: hiddenExcelFieldKeys(opts.payrollFields),
    countedDynamicKeys: opts.payrollFields ? countedFieldKeys(opts.payrollFields) : undefined,
  });
  assertExportHeaders(headers, "Run Payroll Preview Excel / Extract");
  const amountCols = new Set(payrollExcelAmountColumnIndices(headers));

  const banner =
    opts.status === "Finalized"
      ? "FINALIZED"
      : opts.status === "Draft"
        ? "DRAFT — NOT FINALIZED"
        : "PREVIEW — NOT FINALIZED";
  const statusKind =
    opts.status === "Finalized" ? "final" : opts.status === "Draft" ? "draft" : "preview";

  const ws = XLSX.utils.aoa_to_sheet([]) as XLSX.WorkSheet;
  const merges: Array<{ s: { r: number; c: number }; e: { r: number; c: number } }> = [];
  ws["!rows"] = [];

  const lastCol = Math.max(0, headers.length - 1);

  fillMergedRange(
    ws,
    merges,
    0,
    0,
    lastCol,
    `CIRT PAYROLL – ${(MONTH_NAMES[opts.month] ?? opts.month).toString().toUpperCase()} ${opts.year}`,
    applyReportTitleStyle(),
  );
  (ws["!rows"] as Array<{ hpt?: number }>)[0] = { hpt: 28 };

  fillMergedRange(ws, merges, 1, 0, lastCol, banner, applyStatusBannerStyle(statusKind));
  (ws["!rows"] as Array<{ hpt?: number }>)[1] = { hpt: 20 };

  const filterLines = payrollOrgFilterHeaderLines(opts);
  let nextRow = 2;
  for (const line of filterLines) {
    fillMergedRange(ws, merges, nextRow, 0, lastCol, line, applyMetaStyle());
    (ws["!rows"] as Array<{ hpt?: number }>)[nextRow] = { hpt: 18 };
    nextRow += 1;
  }
  const headerRow = filterLines.length > 0 ? nextRow : 3;
  headers.forEach((h, c) => {
    cell(ws, headerRow, c, h, applyColumnHeaderStyle());
  });
  (ws["!rows"] as Array<{ hpt?: number }>)[headerRow] = { hpt: 30 };

  const dataStart = headerRow + 1;
  const totalAcc: Record<string, number> = {};
  for (const h of headers) {
    if (!TEXT_HEADERS.has(h) && h !== "PayLevel") totalAcc[h] = 0;
  }

  rows.forEach((r, idx) => {
    const rowObj = rowObjs[idx];
    const excelRow = dataStart + idx;
    const alt = idx % 2 === 1;
    let remarksLen = 0;

    headers.forEach((h, c) => {
      const raw = rowObj[h];
      const isText = TEXT_HEADERS.has(h) || typeof raw === "string";
      const isAmount = amountCols.has(c) && !isText;
      let value: string | number = raw ?? "";
      if (isAmount && raw != null && !(typeof raw === "string" && raw === "")) {
        value = num(raw);
        if (h in totalAcc) totalAcc[h] += value;
      }
      if (h === "Remarks") remarksLen = String(value ?? "").length;

      if (isAmount) {
        cell(ws, excelRow, c, value === "" ? 0 : value, applyCurrencyCellStyle({ alt }));
      } else if (h === "AccountNumber") {
        // Keep as text so leading zeros / long account numbers are preserved.
        const acct = raw == null ? "" : String(raw);
        const style = applyBodyCellStyle({ align: "left", alt });
        style.numFmt = "@";
        cell(ws, excelRow, c, acct, style);
      } else if (h === "PayDays" || h === "PayLevel") {
        cell(ws, excelRow, c, num(raw), applyIdentifierCellStyle()); // day count / level: format '0', no thousands separator
      } else if (h === "NightHours" || h === "ElectricityUnits") {
        cell(ws, excelRow, c, num(raw), applyIntegerCellStyle());
      } else {
        cell(ws, excelRow, c, value, applyBodyCellStyle({ align: "left", alt }));
      }
    });

    (ws["!rows"] as Array<{ hpt?: number }>)[excelRow] = {
      hpt: remarksLen > 40 ? Math.min(60, 18 + Math.ceil(remarksLen / 30) * 12) : 18,
    };
  });

  const totalsRow = dataStart + rows.length;
  headers.forEach((h, c) => {
    if (c === 0) {
      cell(ws, totalsRow, c, "TOTALS", applyTotalRowStyle("gross"));
      return;
    }
    if (h in totalAcc && !TEXT_HEADERS.has(h)) {
      cell(ws, totalsRow, c, totalAcc[h], applyTotalCurrencyStyle("gross"));
    } else {
      cell(ws, totalsRow, c, "", applyTotalRowStyle("gross"));
    }
  });
  (ws["!rows"] as Array<{ hpt?: number }>)[totalsRow] = { hpt: 22 };

  // Prefer SUM formulas for key numeric columns where practical
  const formulaTargets = ["GrossTotal", "TotalDeductions", "NetPay", "Basic", "DA"];
  for (const h of formulaTargets) {
    const c = headers.indexOf(h);
    if (c < 0 || rows.length === 0) continue;
    const start = XLSX.utils.encode_cell({ r: dataStart, c });
    const end = XLSX.utils.encode_cell({ r: totalsRow - 1, c });
    const ref = XLSX.utils.encode_cell({ r: totalsRow, c });
    (ws as Record<string, unknown>)[ref] = {
      t: "n",
      f: `SUM(${start}:${end})`,
      s: applyTotalCurrencyStyle("gross"),
      z: INR_NUM_FMT,
    };
  }

  ws["!merges"] = merges;

  ws["!cols"] = contentColumnWidths(ws as unknown as Record<string, unknown>, {
    firstRow0: headerRow,
    lastRow0: totalsRow,
    lastCol0: lastCol,
    min: 10,
    max: 50,
  });

  const autoFilterRef = `A${headerRow + 1}:${XLSX.utils.encode_col(lastCol)}${totalsRow}`;
  configurePayrollPrintSetup(ws as unknown as Record<string, unknown>, {
    lastRow0: totalsRow,
    lastCol0: lastCol,
    freezeRows: headerRow + 1,
    freezeCols: 2,
    landscape: true,
    titleRows: headerRow + 1,
    autoFilterRef,
  });

  // Ensure ref covers all used cells
  (ws as { "!ref"?: string })["!ref"] = `A1:${XLSX.utils.encode_col(lastCol)}${totalsRow + 1}`;

  return ws;
}

export function buildPayrollRunWorkbook(
  rows: PayrollRunExportRow[],
  opts: {
    month: number;
    year: number;
    status: PayrollWorkbookStatus;
    exportedBy?: string;
    includeDetail?: boolean;
    includeSummary?: boolean;
    divisionName?: string | null;
    departmentName?: string | null;
    designationName?: string | null;
    payrollFields?: PayrollWorkbookField[];
  },
): XLSX.WorkBook {
  const includeDetail = opts.includeDetail !== false;
  const includeSummary = opts.includeSummary !== false;
  const wb = XLSX.utils.book_new();

  if (includeDetail) {
    XLSX.utils.book_append_sheet(wb, buildEmployeeDetailSheet(rows, opts), "Employee Detail");
  }
  if (includeSummary) {
    XLSX.utils.book_append_sheet(wb, buildMonthlySummarySheet(rows, opts), "Monthly Summary");
  }

  return wb;
}

export function downloadPayrollRunWorkbook(
  rows: PayrollRunExportRow[],
  opts: {
    month: number;
    year: number;
    status: PayrollWorkbookStatus;
    exportedBy?: string;
    includeDetail?: boolean;
    includeSummary?: boolean;
    filename?: string;
    divisionName?: string | null;
    departmentName?: string | null;
    designationName?: string | null;
    payrollFields?: PayrollWorkbookField[];
  },
): void {
  const wb = buildPayrollRunWorkbook(rows, opts);
  const includeDetail = opts.includeDetail !== false;
  const includeSummary = opts.includeSummary !== false;
  const filename =
    opts.filename ??
    (includeDetail
      ? payrollDetailWorkbookFilename(opts.month, opts.year)
      : includeSummary
        ? payrollExtractWorkbookFilename(opts.month, opts.year)
        : payrollDetailWorkbookFilename(opts.month, opts.year));
  XLSX.writeFile(wb, filename);
}
