/**
 * Run with: npx --yes tsx src/lib/bankLetterFanfold.test.ts
 * Bank Letter Excel / PDF built in the browser print on the dot matrix fanfold paper (printPaper.ts, 10 x 12 in):
 * custom paper at 100% (no shrink), 1 cm / 1.2 cm margins, headings repeated on every page, "Page x of y", Arial / no
 * shading; the cell values stay as they were.
 */
import * as XLSX from "xlsx-js-style";
import { buildBankLetterExcelBlob, buildBankLetterPdfBlob } from "./payrollBankLetterExport";
import { BANK_LETTER_PAPER } from "./printPaper";

function assert(cond: unknown, msg: string): asserts cond {
  if (!cond) throw new Error(msg);
}

const employees = Array.from({ length: 82 }, (_, i) => ({
  employeeUserId: `u${i + 1}`,
  employeeCode: String(i + 1).padStart(3, "0"),
  employeeName: i === 4 ? "Veena Ranganath Jade Kulkarni Deshpande" : `Employee Number ${i + 1}`,
  bankAccountNumber: `501007020${String(44119 + i).padStart(5, "0")}`,
  netPay: 50000 + i * 1000,
}));

async function excel(): Promise<void> {
  const bytes = new Uint8Array(await buildBankLetterExcelBlob(employees, 11, 2026, "30/11/2026").arrayBuffer());
  const zip = XLSX.CFB.read(bytes, { type: "array" });
  const sheet = new TextDecoder().decode(XLSX.CFB.find(zip, "/xl/worksheets/sheet1.xml")!.content as Uint8Array);
  const book = new TextDecoder().decode(XLSX.CFB.find(zip, "/xl/workbook.xml")!.content as Uint8Array);
  const styles = new TextDecoder().decode(XLSX.CFB.find(zip, "/xl/styles.xml")!.content as Uint8Array);

  assert(/<pageSetup paperWidth="254mm" paperHeight="305mm" orientation="portrait" scale="100"\/>/.test(sheet), `custom paper at 100%: ${sheet.match(/<pageSetup[^>]*>/)?.[0]}`);
  assert(!/fitToPage="1"|fitToWidth/.test(sheet), "no shrink to fit");
  assert(/<pageMargins left="0.3937" right="0.3937" top="0.4724" bottom="0.4724"/.test(sheet), `margins: ${sheet.match(/<pageMargins[^>]*>/)?.[0]}`);
  assert(/<oddFooter>&amp;C.*Page &amp;P of &amp;N<\/oddFooter>/.test(sheet), "Page x of y footer");
  assert(sheet.indexOf("<pageMargins") < sheet.indexOf("<pageSetup") && sheet.indexOf("<pageSetup") < sheet.indexOf("<headerFooter"), "schema order margins, setup, footer");
  assert(/<definedName name="_xlnm.Print_Titles" localSheetId="0">(?:'|&apos;)Bank Letter(?:'|&apos;)!\$5:\$5<\/definedName>/.test(book), "headings repeat on every page");
  assert(styles.includes('name val="Arial"') || styles.includes("<name val=\"Arial\"/>"), "Arial");
  assert(!/<fgColor rgb="(FF)?E2E8F0"/i.test(styles), "no shading");

  // Values unchanged and the file still opens.
  const ws = XLSX.read(bytes, { type: "array" }).Sheets["Bank Letter"];
  assert(ws["D10"]?.v === employees[4].bankAccountNumber && ws["D10"]?.t === "s", "account stays text");
  assert(ws["E10"]?.v === 54000, "amount unchanged");
  assert(ws[`E${6 + 82 + 1}`]?.v === employees.reduce((s, e) => s + e.netPay, 0), "grand total at the end");
}

async function pdf(): Promise<void> {
  const blob = await buildBankLetterPdfBlob(employees, 11, 2026, "30/11/2026");
  const raw = Buffer.from(await blob.arrayBuffer()).toString("latin1");
  const boxes = [...raw.matchAll(/\/MediaBox \[([^\]]*)\]/g)].map((m) => m[1].trim().split(/\s+/).map(Number));
  assert(boxes.length > 1, "several pages");
  for (const b of boxes) assert(Math.abs(b[2] - BANK_LETTER_PAPER.widthIn * 72) < 0.01 && Math.abs(b[3] - BANK_LETTER_PAPER.heightIn * 72) < 0.01, `page 720 x 864 pt, got ${b}`);
  const pages = boxes.length;
  for (let p = 1; p <= pages; p++) assert(raw.includes(`(Page ${p} of ${pages})`), `Page ${p} of ${pages}`);
  assert((raw.match(/\(Account Number\)/g) ?? []).length === pages, "headings on every page");
  assert(raw.includes("(Veena Ranganath Jade Kulkarni Deshpande)"), "a long name fits its column on one line");
  assert(!/\b0\.886 0\.91 0\.941 rg\b/.test(raw), "no shaded heading band");
}

Promise.all([excel(), pdf()]).then(
  () => console.log("bankLetterFanfold.test.ts passed"),
  (e) => {
    console.error(e);
    process.exit(1);
  },
);
