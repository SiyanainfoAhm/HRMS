import { MONEY_DECIMALS, roundMoney, sumMoney } from "./money";
/**
 * Bank Letter exports: Word (server template), Excel + PDF (client).
 */
import * as XLSX from "xlsx-js-style";
import type { BankLetterEmployeePayload } from "@/lib/payrollBankLetter";
import { formatPayrollMonthYear } from "@/lib/payrollDownloadFilenames";
import { contentColumnWidths } from "@/lib/payrollExcelStyles";
import { assertExportHeaders } from "@/lib/exportHeaderGuard";
import { BANK_LETTER_PAPER, cmToInches, cmToPoints, inchesToMm } from "@/lib/printPaper";

export type BankLetterExportFormat = "docx" | "xlsx" | "pdf";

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
] as const;

/** Indian grouping, whole rupees (money rule), e.g. 1,27,858 */
export function formatBankLetterAmount(amount: number): string {
  const n = roundMoney(Number(amount) || 0);
  const negative = n < 0;
  const abs = Math.abs(n);
  const [intRaw, dec = ""] = abs.toFixed(MONEY_DECIMALS).split(".");
  const last3 = intRaw.slice(-3);
  let rest = intRaw.slice(0, -3);
  if (rest) {
    rest = rest.replace(/\B(?=(\d{2})+(?!\d))/g, ",");
    return `${negative ? "-" : ""}${rest},${last3}${dec ? `.${dec}` : ""}`;
  }
  return `${negative ? "-" : ""}${last3}${dec ? `.${dec}` : ""}`;
}

export function bankLetterSalaryMonthLabel(month: number | string, year: number | string): string {
  const m = typeof month === "string" ? parseInt(month, 10) : month;
  const y = typeof year === "string" ? parseInt(year, 10) : year;
  if (!Number.isFinite(m) || m < 1 || m > 12 || !Number.isFinite(y)) {
    throw new Error(`Invalid payroll month/year: ${month}/${year}`);
  }
  return `${MONTH_NAMES[m]} ${y}`;
}

export function bankLetterLetterDateNow(d = new Date()): string {
  const dd = String(d.getDate()).padStart(2, "0");
  const mm = String(d.getMonth() + 1).padStart(2, "0");
  const yyyy = d.getFullYear();
  return `${dd}/${mm}/${yyyy}`;
}

export function payrollBankLetterFilenameForFormat(
  format: BankLetterExportFormat,
  month: number | string,
  year: number | string,
): string {
  const base = `Bank Letter ${formatPayrollMonthYear(month, year)}`;
  if (format === "xlsx") return `${base}.xlsx`;
  if (format === "pdf") return `${base}.pdf`;
  return `${base}.docx`;
}

function totalAmount(employees: BankLetterEmployeePayload[]): number {
  return sumMoney(...employees.map((e) => Number(e.netPay) || 0));
}

/** Indian lakh/crore grouping for a numeric cell, e.g. 1,27,858.00. */
const INDIAN_AMOUNT_FORMAT =
  MONEY_DECIMALS === 0
    ? "[>=10000000]##\\,##\\,##\\,##0;[>=100000]##\\,##\\,##0;##,##0"
    : "[>=10000000]##\\,##\\,##\\,##0.00;[>=100000]##\\,##\\,##0.00;##,##0.00";

/** Build HDFC-style bank letter Excel workbook. */
export function buildBankLetterExcelBlob(
  employees: BankLetterEmployeePayload[],
  month: number | string,
  year: number | string,
  letterDate = bankLetterLetterDateNow(),
): Blob {
  const salaryMonth = bankLetterSalaryMonthLabel(month, year);
  const total = totalAmount(employees);

  // Fanfold dot matrix printing: Arial 10-11, no shading, a thin rule under the headings.
  const headerStyle = {
    font: { name: "Arial", bold: true, sz: 10 },
    alignment: { horizontal: "center", vertical: "center", wrapText: true },
    border: { bottom: { style: "thin", color: { rgb: "000000" } } },
  };
  const titleStyle = { font: { name: "Arial", bold: true, sz: 11 }, alignment: { horizontal: "left" } };
  const metaStyle = { font: { name: "Arial", sz: 11 } };
  const textStyle = { font: { name: "Arial", sz: 10 }, alignment: { vertical: "center" } };
  const amountStyle = {
    font: { name: "Arial", sz: 10 },
    alignment: { horizontal: "right", vertical: "center" },
  };
  const totalStyle = {
    font: { name: "Arial", bold: true, sz: 11 },
    alignment: { horizontal: "right", vertical: "center" },
  };

  const headerLabels = ["Sr No", "Employee ID", "Employee Name", "Account Number", "Amount (Rs.)"];
  assertExportHeaders(headerLabels, "Bank Letter");
  const rows: unknown[][] = [
    ["BANK SALARY LETTER"],
    [`DATE: ${letterDate}`],
    [`Salary for the month of ${salaryMonth}`],
    [],
    headerLabels,
  ];

  employees.forEach((e, i) => {
    rows.push([
      i + 1,
      e.employeeCode,
      e.employeeName,
      e.bankAccountNumber,
      roundMoney(Number(e.netPay) || 0),
    ]);
  });

  rows.push([]);
  rows.push(["", "", "", "Total", total]);
  rows.push([]);
  rows.push([`For Rs. ${formatBankLetterAmount(total)} /- drawn in your favour.`]);

  const ws = XLSX.utils.aoa_to_sheet(rows);

  const ref = ws["!ref"];
  if (ref) {
    const titleCell = ws["A1"];
    if (titleCell && typeof titleCell === "object") Object.assign(titleCell, { s: titleStyle });
    for (const addr of ["A2", "A3"] as const) {
      const cell = ws[addr];
      if (cell && typeof cell === "object") Object.assign(cell, { s: metaStyle });
    }
    for (const col of ["A", "B", "C", "D", "E"]) {
      const cell = ws[`${col}5`];
      if (cell && typeof cell === "object") Object.assign(cell, { s: headerStyle });
    }
    // Keep account numbers as text (leading zeros).
    employees.forEach((_, i) => {
      const r = 6 + i;
      const acct = ws[`D${r}`];
      if (acct && typeof acct === "object") {
        Object.assign(acct, { t: "s", z: "@", s: textStyle });
      }
      for (const col of ["A", "B", "C"]) {
        const cell = ws[`${col}${r}`];
        if (cell && typeof cell === "object") Object.assign(cell, { s: textStyle });
      }
      // Sr No is a plain serial: format '0', never a thousands separator.
      const sr = ws[`A${r}`];
      if (sr && typeof sr === "object") Object.assign(sr, { t: "n", z: "0" });
      const amt = ws[`E${r}`];
      if (amt && typeof amt === "object") Object.assign(amt, { t: "n", z: INDIAN_AMOUNT_FORMAT, s: amountStyle });
    });
    const totalRow = 6 + employees.length + 1;
    const totalLabel = ws[`D${totalRow}`];
    const totalVal = ws[`E${totalRow}`];
    if (totalLabel && typeof totalLabel === "object") Object.assign(totalLabel, { s: totalStyle });
    if (totalVal && typeof totalVal === "object") Object.assign(totalVal, { t: "n", z: INDIAN_AMOUNT_FORMAT, s: totalStyle });

    ws["!cols"] = contentColumnWidths(ws as unknown as Record<string, unknown>, {
      firstRow0: 4,
      lastRow0: totalRow - 1,
      lastCol0: 4,
      min: 8,
      max: 50,
    });
    ws["!autofilter"] = { ref: `A5:E${5 + employees.length}` };
    ws["!views"] = [{ state: "frozen", ySplit: 5, topLeftCell: "A6", activePane: "bottomLeft" }];
    for (const addr of ["A1", "A2", "A3", `A${totalRow + 2}`]) {
      const cell = ws[addr];
      if (cell && typeof cell === "object" && !(cell as { s?: unknown }).s) Object.assign(cell, { s: metaStyle });
    }
  }
  // Fanfold margins (inches); the footer ("Page x of y") sits inside the bottom margin.
  const side = cmToInches(BANK_LETTER_PAPER.marginSideCm);
  const tb = cmToInches(BANK_LETTER_PAPER.marginTopBottomCm);
  ws["!margins"] = { left: side, right: side, top: tb, bottom: tb, header: 0, footer: Math.round((tb / 2) * 10000) / 10000 };

  const wb = XLSX.utils.book_new();
  XLSX.utils.book_append_sheet(wb, ws, "Bank Letter");
  // The column headings (row 5) repeat at the top of every printed page.
  wb.Workbook = { Names: [{ Name: "_xlnm.Print_Titles", Ref: "'Bank Letter'!$5:$5", Sheet: 0 }] };
  const out = applyBankLetterPageSetup(XLSX.write(wb, { bookType: "xlsx", type: "array" }) as ArrayBuffer);
  return new Blob([out], {
    type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
  });
}

/**
 * xlsx-js-style writes page margins but no <pageSetup> (its "!pageSetup" is ignored). Add the fanfold paper
 * (paperWidth / paperHeight, which Excel prefers over a paperSize code), portrait at 100% (no shrink to fit) and a
 * centred "Page x of y" footer to the saved sheet, using SheetJS's own zip reader / writer.
 */
export function applyBankLetterPageSetup(xlsx: ArrayBuffer | Uint8Array): Uint8Array {
  const zip = XLSX.CFB.read(xlsx instanceof Uint8Array ? xlsx : new Uint8Array(xlsx), { type: "array" });
  const entry = XLSX.CFB.find(zip, "/xl/worksheets/sheet1.xml");
  if (!entry?.content) throw new Error("Bank letter workbook has no sheet to set the paper on.");
  const xml = new TextDecoder().decode(entry.content as Uint8Array);
  const setup =
    `<pageSetup paperWidth="${inchesToMm(BANK_LETTER_PAPER.widthIn)}mm" paperHeight="${inchesToMm(BANK_LETTER_PAPER.heightIn)}mm" orientation="portrait" scale="100"/>` +
    `<headerFooter><oddFooter>&amp;C&amp;"Arial,Regular"&amp;10Page &amp;P of &amp;N</oddFooter></headerFooter>`;
  const cleaned = xml.replace(/<pageSetup\b[^>]*\/>/g, "").replace(/<headerFooter\b[\s\S]*?<\/headerFooter>/g, "");
  if (!/<pageMargins\b[^>]*\/>/.test(cleaned)) throw new Error("Bank letter sheet has no page margins to place the paper after.");
  // Schema order: ... pageMargins, pageSetup, headerFooter, ... ignoredErrors.
  entry.content = new TextEncoder().encode(cleaned.replace(/(<pageMargins\b[^>]*\/>)/, `$1${setup}`));
  return XLSX.CFB.write(zip, { fileType: "zip", type: "array" }) as Uint8Array;
}

/** Build bank letter PDF (tabular salary advice). */
export async function buildBankLetterPdfBlob(
  employees: BankLetterEmployeePayload[],
  month: number | string,
  year: number | string,
  letterDate = bankLetterLetterDateNow(),
): Promise<Blob> {
  const { jsPDF } = await import("jspdf");
  const salaryMonth = bankLetterSalaryMonthLabel(month, year);
  const total = totalAmount(employees);

  // Fanfold paper (10 x 12 in), 100%: points throughout. Helvetica is the PDF standard font with Arial's metrics.
  const pdf = new jsPDF({ orientation: "portrait", unit: "pt", format: [BANK_LETTER_PAPER.widthIn * 72, BANK_LETTER_PAPER.heightIn * 72] });
  const pageW = pdf.internal.pageSize.getWidth();
  const pageH = pdf.internal.pageSize.getHeight();
  const margin = cmToPoints(BANK_LETTER_PAPER.marginSideCm);
  const topBottom = cmToPoints(BANK_LETTER_PAPER.marginTopBottomCm);
  const usable = pageW - margin * 2;
  const footerY = pageH - topBottom / 2; // "Page x of y" inside the bottom margin
  const bottom = pageH - topBottom;
  const rowH = 15;
  let y = topBottom + 11;

  /** Start a new page when `need` points do not fit above the bottom margin. */
  const ensureSpace = (need: number) => {
    if (y + need > bottom) {
      pdf.addPage();
      y = topBottom + 11;
      return true;
    }
    return false;
  };

  pdf.setFont("helvetica", "bold");
  pdf.setFontSize(11);
  pdf.text("BANK SALARY LETTER", margin, y);
  y += 18;

  pdf.setFont("helvetica", "normal");
  pdf.setFontSize(10);
  pdf.text(`DATE: ${letterDate}`, margin, y);
  y += 15;
  pdf.text(`Salary for the month of ${salaryMonth}.`, margin, y);
  y += 22;

  const fixed = 36 + 70 + 150 + 120;
  const cols = [
    { title: "Sr", w: 36 },
    { title: "Emp ID", w: 70 },
    { title: "Employee Name", w: usable - fixed },
    { title: "Account Number", w: 150 },
    { title: "Amount (Rs.)", w: 120 },
  ];

  // Column headings: repeated at the top of every page, a thin rule underneath, no shading.
  const drawHeader = () => {
    pdf.setFont("helvetica", "bold");
    pdf.setFontSize(10);
    let x = margin;
    cols.forEach((c, ci) => {
      if (ci === 4) pdf.text(c.title, x + c.w - 2, y, { align: "right" });
      else pdf.text(c.title, x + 2, y);
      x += c.w;
    });
    pdf.setDrawColor(0, 0, 0);
    pdf.setLineWidth(0.5);
    pdf.line(margin, y + 4, margin + usable, y + 4);
    y += rowH + 2;
    pdf.setFont("helvetica", "normal");
  };

  drawHeader();

  // Total line + the closing sentence: kept on the same page as the last employee row.
  const closingH = 8 + rowH + 22;
  pdf.setFontSize(10);
  employees.forEach((e, i) => {
    const isLast = i === employees.length - 1;
    if (ensureSpace(isLast ? rowH + closingH : rowH)) drawHeader();
    const values = [
      String(i + 1),
      e.employeeCode,
      e.employeeName,
      e.bankAccountNumber,
      formatBankLetterAmount(e.netPay),
    ];
    let x = margin;
    values.forEach((val, ci) => {
      const col = cols[ci];
      const align = ci === 4 ? "right" : "left";
      const textX = align === "right" ? x + col.w - 2 : x + 2;
      // One line per row: a row never splits or grows.
      const clipped = pdf.splitTextToSize(val, col.w - 4);
      pdf.text(clipped[0] ?? "", textX, y, { align: align as "left" | "right" });
      x += col.w;
    });
    y += rowH;
  });

  ensureSpace(closingH);
  y -= 6;
  pdf.setDrawColor(0, 0, 0);
  pdf.setLineWidth(0.5);
  pdf.line(margin, y, margin + usable, y);
  y += 14;
  pdf.setFont("helvetica", "bold");
  pdf.setFontSize(11);
  pdf.text("Total", margin + usable - cols[4].w - 10, y, { align: "right" });
  pdf.text(formatBankLetterAmount(total), margin + usable - 2, y, { align: "right" });
  y += 22;
  pdf.setFont("helvetica", "normal");
  pdf.setFontSize(10);
  pdf.text(`For Rs. ${formatBankLetterAmount(total)} /- drawn in your favour.`, margin, y);

  // "Page x of y" on every page.
  const pages = pdf.getNumberOfPages();
  pdf.setFont("helvetica", "normal");
  pdf.setFontSize(10);
  for (let p = 1; p <= pages; p++) {
    pdf.setPage(p);
    pdf.text(`Page ${p} of ${pages}`, pageW / 2, footerY, { align: "center" });
  }

  return pdf.output("blob");
}

export function triggerBlobDownload(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(url);
}
