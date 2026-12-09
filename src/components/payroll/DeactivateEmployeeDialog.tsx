"use client";

import { useEffect, useMemo, useState, type ReactNode } from "react";
import { Loader2 } from "lucide-react";
import { Button } from "@/components/ui/Button";
import { DatePickerField } from "@/components/ui/DatePickerField";
import { FormField } from "@/components/ui/FormField";
import { Input } from "@/components/ui/Input";
import { Modal } from "@/components/ui/Modal";
import { SelectField } from "@/components/ui/SelectField";
import {
  EDITABLE_BENEFIT_FIELDS,
  GRATUITY_CEILING,
  benefitEditError,
  benefitOverrides,
  earnedLeaveError,
  type BenefitEdits,
  type EditableBenefitKey,
} from "@/lib/retirementBenefit";

/** Server calculation (RetirementBenefitService::calculate). */
export type RetirementBenefit = {
  dateOfJoining: string;
  deactivationDate: string;
  serviceYears: number;
  serviceMonths: number;
  serviceDays: number;
  gratuityYears: number;
  lastBasic: number;
  daPercent: number;
  daAmount: number;
  basicPlusDa: number;
  gratuityAmount: number;
  gratuityCapped: boolean;
  gratuityCeiling: number;
  earnedLeaveDays: number;
  leaveEncashmentAmount: number;
  /** API keys of the values typed over the calculation that differ from it. */
  editedFields?: string[];
  /** The plain calculation (before any typed value). */
  auto?: Partial<Record<string, number>>;
  gratuityAboveCeiling?: boolean;
};

export type DeactivateEmployeeInput = {
  deactivationDate: string;
  earnedLeaveDays: number;
  reason: string;
  /** Values typed over the calculation (API keys); empty when the calculation is used as it is. */
  overrides: Partial<Record<EditableBenefitKey, number>>;
};

const REASONS = [
  { value: "retirement", label: "Retirement / superannuation" },
  { value: "resignation", label: "Resignation" },
  { value: "death", label: "Death" },
  { value: "other", label: "Other" },
];

/** Edit-form status -> preselected reason (the user can still change it). */
export function reasonForStatus(status: string): string {
  return status === "resigned" ? "resignation" : status === "deceased" ? "death" : "retirement";
}

const STATUS_TITLE: Record<string, string> = {
  retired: "Mark employee as retired",
  resigned: "Mark employee as resigned",
  deceased: "Mark employee as deceased",
};

const rupees = (n: number, paise = false) =>
  `₹${Number(n || 0).toLocaleString("en-IN", { minimumFractionDigits: paise ? 2 : 0, maximumFractionDigits: paise ? 2 : 0 })}`;

const ddmmyyyy = (iso: string) => (iso ? iso.slice(0, 10).split("-").reverse().join("-") : "");

/**
 * Deactivate an employee in Payroll Master with a deactivation (last working) date. Run Payroll pays them up to
 * that date in that month; gratuity and leave encashment are calculated by the server and recorded on confirm.
 * Every calculated value can be typed over; the server recalculates whatever depends on it and records which
 * values were typed.
 */
export function DeactivateEmployeeDialog({
  open,
  masterId,
  employeeLabel,
  dateOfJoining,
  status = "inactive",
  loading,
  onConfirm,
  onCancel,
}: {
  open: boolean;
  masterId: string | null;
  employeeLabel: string;
  dateOfJoining?: string | null;
  /** Payroll Master status being set: inactive (Deactivate button), or retired / deceased / resigned (Edit form). */
  status?: string;
  loading: boolean;
  onConfirm: (input: DeactivateEmployeeInput) => void;
  onCancel: () => void;
}) {
  const [date, setDate] = useState("");
  const [leave, setLeave] = useState("");
  const [reason, setReason] = useState("retirement");
  const [edits, setEdits] = useState<BenefitEdits>({});
  const [calc, setCalc] = useState<RetirementBenefit | null>(null);
  const [calcError, setCalcError] = useState<string | null>(null);
  const [calcLoading, setCalcLoading] = useState(false);

  useEffect(() => {
    if (!open) return;
    setDate("");
    setLeave("");
    setReason(reasonForStatus(status));
    setEdits({});
    setCalc(null);
    setCalcError(null);
  }, [open, masterId, status]);

  const leaveErr = earnedLeaveError(leave);
  const leaveDays = leave.trim() === "" ? 0 : Number(leave);
  const overrides = useMemo(() => benefitOverrides(edits), [edits]);
  const overridesKey = JSON.stringify(overrides ?? {});
  const hasEdits = Object.values(edits).some((v) => v !== undefined && v.trim() !== "");

  // Live calculation from the server (the one formula), debounced while typing; typed values go along.
  useEffect(() => {
    if (!open || !masterId || !date || leaveErr || overrides === null) {
      if (!date || !open) setCalc(null);
      setCalcLoading(false);
      return;
    }
    const ctrl = new AbortController();
    // Show the loader straight away (also during the typing debounce), not only once the request starts.
    setCalcLoading(true);
    const t = window.setTimeout(async () => {
      try {
        const q = new URLSearchParams({ deactivation_date: date, earned_leave_days: String(leaveDays) });
        for (const [k, v] of Object.entries(JSON.parse(overridesKey) as Record<string, number>)) q.set(k, String(v));
        const res = await fetch(`/api/payroll/master/${masterId}/retirement-benefits?${q}`, { signal: ctrl.signal });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(data?.error || data?.message || "Could not calculate gratuity.");
        setCalc((data.retirementBenefit ?? null) as RetirementBenefit | null);
        setCalcError(null);
      } catch (e) {
        if ((e as { name?: string })?.name === "AbortError") return;
        setCalc(null);
        setCalcError(e instanceof Error ? e.message : "Could not calculate gratuity.");
      } finally {
        // A superseded request must not hide the loader of the request that replaced it.
        if (!ctrl.signal.aborted) setCalcLoading(false);
      }
    }, 300);
    return () => {
      ctrl.abort();
      window.clearTimeout(t);
    };
  }, [open, masterId, date, leaveDays, leaveErr, overrides, overridesKey]);

  const canConfirm = Boolean(date) && !leaveErr && overrides !== null && !calcError && !calcLoading && calc !== null;

  /** What the input shows: the typed text while it is being edited, else the (re)calculated value. */
  const shown = (key: EditableBenefitKey): string => {
    const typed = edits[key];
    if (typed !== undefined) return typed;
    if (!calc) return "";
    const v = Number((calc as unknown as Record<string, number>)[EDITABLE_BENEFIT_FIELDS[key].field] ?? 0);
    return key === "leave_encashment_amount" ? v.toFixed(2) : String(v);
  };
  const setEdit = (key: EditableBenefitKey, value: string) => setEdits((p) => ({ ...p, [key]: value }));
  const clearEdit = (key: EditableBenefitKey) =>
    setEdits((p) => {
      const next = { ...p };
      delete next[key];
      return next;
    });
  /** "Calculated: X · use it" under a field whose typed value differs from the calculation. */
  const autoHint = (key: EditableBenefitKey, money: "rupees" | "paise" | null) => {
    const auto = calc?.auto?.[EDITABLE_BENEFIT_FIELDS[key].field];
    if (!calc?.editedFields?.includes(key) || auto === undefined) return null;
    const text = money === "rupees" ? rupees(auto) : money === "paise" ? rupees(auto, true) : String(auto);
    return (
      <span>
        Calculated: {text} ·{" "}
        <button type="button" className="font-medium text-brand-blue underline" onClick={() => clearEdit(key)}>
          use calculated
        </button>
      </span>
    );
  };
  const field = (key: EditableBenefitKey, opts: { label?: string; money?: "rupees" | "paise" | null; hint?: ReactNode; className?: string }) => {
    const err = benefitEditError(key, edits[key] ?? "");
    const hint = autoHint(key, opts.money ?? null) ?? opts.hint ?? null;
    return (
      <div className={opts.className}>
        <FormField label={opts.label} htmlFor={`rb-${key}`} error={err || null}>
          <Input
            id={`rb-${key}`}
            inputMode="decimal"
            numeric
            invalid={Boolean(err)}
            aria-label={EDITABLE_BENEFIT_FIELDS[key].label}
            value={shown(key)}
            placeholder={calc ? String((calc as unknown as Record<string, number>)[EDITABLE_BENEFIT_FIELDS[key].field] ?? "") : undefined}
            onChange={(e) => setEdit(key, e.target.value)}
            className={calc?.editedFields?.includes(key) ? "border-amber-400 bg-amber-50" : undefined}
          />
        </FormField>
        {!err && hint ? <p className="mt-1 text-xs text-slate-500">{hint}</p> : null}
      </div>
    );
  };

  return (
    <Modal
      open={open}
      onClose={() => !loading && onCancel()}
      title={STATUS_TITLE[status] ?? "Deactivate employee"}
      description={employeeLabel}
      size="lg"
      footer={
        <>
          <Button type="button" variant="outline" disabled={loading} onClick={onCancel}>
            Cancel
          </Button>
          <Button
            type="button"
            variant="danger"
            loading={loading}
            disabled={!canConfirm}
            onClick={() => onConfirm({ deactivationDate: date, earnedLeaveDays: leaveDays, reason, overrides: overrides ?? {} })}
          >
            {status === "inactive" ? "Deactivate" : `Set status: ${status}`}
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <p className="text-sm text-slate-600">
          The employee stays in Run Payroll for the month of the deactivation date and is paid up to that day. From the
          next month they no longer appear.
        </p>
        <div className="grid gap-3 sm:grid-cols-2">
          <DatePickerField
            id="deactivation-date"
            label="Deactivation date (last working day)"
            value={date}
            onChange={setDate}
            min={dateOfJoining?.slice(0, 10) || undefined}
            required
            showQuickActions={false}
          />
          <SelectField id="deactivation-reason" label="Reason" value={reason} onChange={setReason} options={REASONS} />
        </div>
        <FormField label="Earned leave at credit (days, max 300)" htmlFor="earned-leave-days" error={leaveErr || null}>
          <Input
            id="earned-leave-days"
            inputMode="decimal"
            numeric
            invalid={Boolean(leaveErr)}
            value={leave}
            placeholder="0"
            onChange={(e) => setLeave(e.target.value)}
          />
        </FormField>

        {calcError ? (
          <p className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">
            {calcError}
          </p>
        ) : null}
        {!date ? (
          <p className="text-xs text-slate-500">Choose the deactivation date to see the gratuity and leave encashment.</p>
        ) : null}
        {calcLoading && !calc ? (
          <div
            className="flex items-center justify-center gap-2 rounded-lg border border-slate-200 bg-slate-50/80 p-6 text-sm text-slate-600"
            role="status"
            aria-live="polite"
          >
            <Loader2 className="h-5 w-5 animate-spin text-brand-blue" aria-hidden />
            Calculating gratuity and leave encashment…
          </div>
        ) : null}
        {calc ? (
          <div className="space-y-3 rounded-lg border border-slate-200 bg-slate-50/80 p-3 text-sm" aria-live="polite" aria-busy={calcLoading}>
            {calcLoading ? (
              <p className="flex items-center gap-2 text-xs font-medium text-brand-blue" role="status">
                <Loader2 className="h-4 w-4 animate-spin" aria-hidden />
                Recalculating…
              </p>
            ) : null}
            <div className="flex items-start justify-between gap-3">
              <p className="text-xs text-slate-600">
                Calculated from Payroll Master. Any value can be changed; the amounts that depend on it are recalculated.
                Changed values are highlighted and recorded.
              </p>
              {hasEdits ? (
                <button type="button" className="shrink-0 text-xs font-medium text-brand-blue underline" onClick={() => setEdits({})}>
                  Reset all
                </button>
              ) : null}
            </div>

            <div>
              <p className="label-field text-xs">Service</p>
              <div className="grid grid-cols-3 gap-2">
                {field("service_years", { label: "Years" })}
                {field("service_months", { label: "Months" })}
                {field("service_days", { label: "Days" })}
              </div>
              <p className="mt-1 text-xs text-slate-500">
                {ddmmyyyy(calc.dateOfJoining)} to {ddmmyyyy(calc.deactivationDate)}, both days included.
              </p>
            </div>

            <div className="grid gap-3 sm:grid-cols-3">
              {field("gratuity_years", { label: "Years for gratuity", hint: "More than 6 months counts as a full year." })}
              {field("last_basic", { label: "Last Basic", money: "rupees" })}
              {field("da_amount", { label: "DA", money: "rupees", hint: `${calc.daPercent}% of Basic` })}
            </div>

            <div className="grid gap-3 sm:grid-cols-2">
              {field("gratuity_amount", {
                label: "Gratuity (₹)",
                money: "rupees",
                hint: (
                  <>
                    {rupees(calc.basicPlusDa)} × 15 × {calc.gratuityYears} ÷ 26
                    {calc.gratuityCapped ? `, limited to the ceiling of ${rupees(calc.gratuityCeiling)}` : ""}
                  </>
                ),
              })}
              {field("leave_encashment_amount", {
                label: "Leave encashment (₹)",
                money: "paise",
                hint: (
                  <>
                    {rupees(calc.basicPlusDa)} ÷ 30 × {calc.earnedLeaveDays} days
                  </>
                ),
              })}
            </div>
            {calc.gratuityAboveCeiling ? (
              <p className="rounded border border-amber-300 bg-amber-50 p-2 text-xs text-amber-800" role="status">
                The gratuity entered is above the ceiling of {rupees(GRATUITY_CEILING)}. It will be recorded as entered.
              </p>
            ) : null}
            <p className="flex justify-between border-t border-slate-200 pt-2 font-semibold text-slate-800">
              <span>Total</span>
              <span className="tabular-nums">{rupees(calc.gratuityAmount + calc.leaveEncashmentAmount, true)}</span>
            </p>
          </div>
        ) : null}
      </div>
    </Modal>
  );
}
