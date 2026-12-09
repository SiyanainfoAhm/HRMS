"use client";

import { useState } from "react";
import type { MasterChange } from "@/lib/payrollDraftMasterSync";
import { fmtIn } from "./payrollRunPreviewShared";

function fmtValue(key: string, n: number): string {
  return key === "daPercent" || key === "hraPercent" ? `${n}%` : fmtIn(n);
}

/**
 * Information only: the Payroll Master changed after this draft was saved. The draft already shows the new values
 * (it is always recalculated from the current master); this lists what changed per employee.
 */
export function DraftMasterChangeBanner({ changes }: { changes: MasterChange[] }) {
  const [open, setOpen] = useState(false);
  const [hidden, setHidden] = useState(false);
  if (changes.length === 0 || hidden) return null;
  const shown = open ? changes : changes.slice(0, 3);
  return (
    <div
      role="status"
      data-testid="draft-master-change-banner"
      className="mb-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-[12px] text-amber-950"
    >
      <div className="flex items-start justify-between gap-3">
        <p className="font-semibold">
          Payroll Master values updated in this draft since it was saved, for {changes.length} employee
          {changes.length === 1 ? "" : "s"}.
          <span className="font-normal">
            {" "}
            The draft already uses the new values
            {changes.some((c) => c.ignoredTyped.length > 0)
              ? "; check the amounts marked as no longer used."
              : "; nothing needs to be done."}
          </span>
        </p>
        <button type="button" className="shrink-0 text-[11px] text-amber-800 underline" onClick={() => setHidden(true)}>
          Hide
        </button>
      </div>
      <ul className="mt-1.5 space-y-1">
        {shown.map((c) => (
          <li key={c.employeeUserId} className="leading-snug">
            <span className="font-medium">
              {c.employeeCode ? `${c.employeeCode} · ` : ""}
              {c.employeeName}
            </span>
            {": "}
            {c.fields.map((f) => `${f.label} ${fmtValue(f.key, f.from)} → ${fmtValue(f.key, f.to)}`).join(", ")}
            {c.ignoredTyped.length > 0 ? (
              <span className="font-medium">
                {c.fields.length > 0 ? "; " : ""}
                typed in this draft before the update and no longer used (Payroll Master value applies, type it again if
                still needed):{" "}
                {c.ignoredTyped.map((t) => `${t.label} ${fmtIn(t.typed)} → ${fmtIn(t.now)}`).join(", ")}
              </span>
            ) : null}
            <span className="text-amber-800">
              {" "}
              (CPF {fmtIn(c.cpf.from)} → {fmtIn(c.cpf.to)}, Total deductions {fmtIn(c.totalDeductions.from)} →{" "}
              {fmtIn(c.totalDeductions.to)}, Net pay {fmtIn(c.netPay.from)} → {fmtIn(c.netPay.to)})
            </span>
          </li>
        ))}
      </ul>
      {changes.length > 3 ? (
        <button type="button" className="mt-1 text-[11px] text-amber-800 underline" onClick={() => setOpen((v) => !v)}>
          {open ? "Show fewer" : `Show all ${changes.length}`}
        </button>
      ) : null}
    </div>
  );
}
