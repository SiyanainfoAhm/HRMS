"use client";

import { APP_NAME, DEFAULT_COMPANY_CODE, INSTITUTE_LABEL, ORGANIZATION_NAME } from "@/lib/appBranding";
import { dispatchHrmsChange } from "@/lib/hrmsChangeBus";
import { isAdminRole, normalizeRole, type AppRole } from "@/lib/roles";
import { useAuth } from "@/contexts/AuthContext";
import { FormEvent, useEffect, useMemo, useState } from "react";
import { useToast } from "@/components/ToastProvider";
import { AppPageError } from "@/components/ui/AppPageError";
import { AppPageLoader } from "@/components/ui/AppPageLoader";
import { DatePickerField } from "@/components/ui/DatePickerField";
import { EmptyState } from "@/components/ui/EmptyState";
import { PageHeader } from "@/components/ui/PageHeader";
import { SalaryIncrementPanel } from "@/components/settings/SalaryIncrementPanel";
import { PayrollConfigurationSettings } from "@/components/settings/PayrollConfigurationSettings";
import { QuartersSettings } from "@/components/settings/QuartersSettings";
import { NightAllowanceSettings } from "@/components/settings/NightAllowanceSettings";
import { ElectricityTariffSettings } from "@/components/settings/ElectricityTariffSettings";
import { PayrollDraftAuditLogs } from "@/components/settings/PayrollDraftAuditLogs";
import { cn } from "@/lib/cn";
import {
  DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS,
  normalizeTransportAllowanceSettings,
  transportBandLabels,
  transportSettingsToApiPayload,
} from "@/lib/transportAllowanceSettings";

/** Tells the user which hand-entered amounts a DA/HRA revision left as they were (e.g. transport set to 0). */
function keptManualNote(kept: unknown): string {
  if (!Array.isArray(kept) || kept.length === 0) return "";
  const shown = kept.slice(0, 5).join("; ");
  const more = kept.length > 5 ? ` and ${kept.length - 5} more` : "";
  return ` Hand-entered amounts kept unchanged for: ${shown}${more}.`;
}

export function SettingsContent() {
  const { role } = useAuth();
  const { showToast } = useToast();
  const canManage = useMemo(() => isAdminRole(role), [role]);
  const isAdmin = isAdminRole(role);
  const canViewCompanySettings = useMemo(() => isAdminRole(role), [role]);

  const [activeTab, setActiveTab] = useState<"company" | "roles" | "org" | "designations" | "increment" | "payroll-fields" | "quarters" | "night-allowance" | "electricity" | "payroll-audit">("company");

  const [company, setCompany] = useState<any | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const [isCompanyDialogOpen, setIsCompanyDialogOpen] = useState(false);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [form, setForm] = useState({
    name: "",
    code: "",
    industry: "",
    industryOther: "",
    phone: "",
    addressLine1: "",
    addressLine2: "",
    city: "",
    state: "",
    country: "",
    postalCode: "",
    professionalTaxMonthly: "200",
    defaultDaPercent: "53",
    defaultHraPercent: "30",
    transportAllowanceLevel9Plus: String(DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.level9Plus),
    transportAllowanceLevel38: String(DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.level38),
    transportAllowanceLevel12: String(DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.level12),
    transportAllowanceLevel12Enhanced: String(DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.level12Enhanced),
    transportAllowanceBasicThreshold: String(DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.basicThreshold),
    transportAllowanceHighMinLevel: String(DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.highMinLevel),
    transportAllowanceMidMinLevel: String(DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.midMinLevel),
    payrollRevisionEffectiveFrom: new Date().toISOString().slice(0, 10),
    /** "onwards" = the new DA from the date onwards (current rate); "period" = DA for a past period only. */
    payrollRevisionMode: "onwards" as "onwards" | "period",
    payrollRevisionEffectiveTo: "",
  });
  const [initialDaHra, setInitialDaHra] = useState({ da: "53", hra: "30" });
  const [daRevisionConfirmOpen, setDaRevisionConfirmOpen] = useState(false);
  // DA for a past period only (Settings): DA changed, HRA not, "Only for a past period" chosen.
  const pastPeriodDa =
    form.payrollRevisionMode === "period" &&
    form.defaultDaPercent !== initialDaHra.da &&
    form.defaultHraPercent === initialDaHra.hra;
  const pastPeriodError = !pastPeriodDa
    ? null
    : !form.payrollRevisionEffectiveTo
      ? "Choose the last day of the period."
      : form.payrollRevisionEffectiveTo < form.payrollRevisionEffectiveFrom
        ? "The period cannot end before it starts."
        : null;

  // Settings modules
  const [isShiftsDialogOpen, setIsShiftsDialogOpen] = useState(false);
  const [isOrgDialogOpen, setIsOrgDialogOpen] = useState(false);
  const [isDesignationsDialogOpen, setIsDesignationsDialogOpen] = useState(false);
  const [isRolesDialogOpen, setIsRolesDialogOpen] = useState(false);
  const [orgDialogMode, setOrgDialogMode] = useState<"division" | "department">("division");

  const [shifts, setShifts] = useState<any[]>([]);
  const [divisions, setDivisions] = useState<any[]>([]);
  const [departments, setDepartments] = useState<any[]>([]);
  const [designations, setDesignations] = useState<any[]>([]);
  const [roles, setRoles] = useState<any[]>([]);

  const [moduleError, setModuleError] = useState<string | null>(null);
  const [moduleTabLoading, setModuleTabLoading] = useState(false);
  const [moduleSaving, setModuleSaving] = useState(false);
  const [confirmState, setConfirmState] = useState<null | { kind: "shifts" | "divisions" | "departments" | "designations" | "roles"; id: string; title: string }>(null);

  function formatTime12h(value: string): string {
    const raw = String(value || "");
    const parts = raw.split(":");
    const hh = Number(parts[0] ?? "0");
    const mm = parts[1] ?? "00";
    if (!Number.isFinite(hh)) return "";
    const suffix = hh >= 12 ? "PM" : "AM";
    const hour12 = ((hh + 11) % 12) + 1;
    return `${String(hour12).padStart(2, "0")}:${mm.padStart(2, "0")} ${suffix}`;
  }

  type TimePeriod = "AM" | "PM";
  type Time12 = { hour: number; minute: number; period: TimePeriod };

  function toTime12(value24: string): Time12 {
    const raw = String(value24 || "00:00").slice(0, 5);
    const [hStr, mStr] = raw.split(":");
    const hh = Number(hStr ?? "0");
    const mm = Number(mStr ?? "0");
    const period: TimePeriod = hh >= 12 ? "PM" : "AM";
    const hour = ((hh + 11) % 12) + 1;
    return { hour, minute: Number.isFinite(mm) ? mm : 0, period };
  }

  function to24h(t: Time12): string {
    let h = t.hour;
    if (t.period === "AM") {
      if (h === 12) h = 0;
    } else {
      if (h !== 12) h += 12;
    }
    return `${String(h).padStart(2, "0")}:${String(t.minute).padStart(2, "0")}`;
  }

  function minutesSinceMidnight(t: Time12): number {
    const [hh, mm] = to24h(t).split(":").map(Number);
    return (hh || 0) * 60 + (mm || 0);
  }

  const [shiftForm, setShiftForm] = useState({
    id: "",
    name: "",
    start: { hour: 9, minute: 0, period: "AM" as TimePeriod },
    end: { hour: 6, minute: 0, period: "PM" as TimePeriod },
    isNightShift: false,
  });
  const [divisionForm, setDivisionForm] = useState({ id: "", name: "", description: "" });
  const [departmentForm, setDepartmentForm] = useState({ id: "", name: "", description: "", divisionId: "" });
  const [designationForm, setDesignationForm] = useState({ id: "", title: "", level: "" });
  const [roleForm, setRoleForm] = useState({ id: "", roleKey: "employee", name: "", description: "", isDefault: false });

  useEffect(() => {
    if (activeTab === "company") return;
    let cancelled = false;
    (async () => {
      setModuleTabLoading(true);
      setModuleError(null);
      try {
        if (activeTab === "roles") await refreshRoles();
        if (activeTab === "designations") await refreshDesignations();
        if (activeTab === "org") await refreshOrg();
      } catch (e: any) {
        if (!cancelled) setModuleError(e?.message || "Failed to load settings data");
      } finally {
        if (!cancelled) setModuleTabLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [activeTab]);

  async function refreshShifts() {
    const res = await fetch("/api/settings/shifts");
    const data = await res.json();
    if (!res.ok) throw new Error(data?.error || "Failed to load shifts");
    setShifts(data.shifts || []);
  }

  async function refreshOrg() {
    const [divRes, depRes] = await Promise.all([fetch("/api/settings/divisions"), fetch("/api/settings/departments")]);
    const divData = await divRes.json();
    const depData = await depRes.json();
    if (!divRes.ok) throw new Error(divData?.error || "Failed to load divisions");
    if (!depRes.ok) throw new Error(depData?.error || "Failed to load departments");
    setDivisions(divData.divisions || []);
    setDepartments(depData.departments || []);
  }

  async function refreshDesignations() {
    const res = await fetch("/api/settings/designations");
    const data = await res.json();
    if (!res.ok) throw new Error(data?.error || "Failed to load designations");
    setDesignations(data.designations || []);
  }

  async function refreshRoles() {
    const res = await fetch("/api/settings/roles");
    const data = await res.json();
    if (!res.ok) throw new Error(data?.error || "Failed to load roles");
    setRoles(data.roles || []);
  }

  async function openShifts() {
    setModuleError(null);
    setShiftForm({
      id: "",
      name: "",
      start: { hour: 9, minute: 0, period: "AM" },
      end: { hour: 6, minute: 0, period: "PM" },
      isNightShift: false,
    });
    setIsShiftsDialogOpen(true);
    try {
      await refreshShifts();
    } catch (e: any) {
      setModuleError(e?.message || "Failed to load shifts");
    }
  }

  async function openOrg() {
    setModuleError(null);
    setDivisionForm({ id: "", name: "", description: "" });
    setDepartmentForm({ id: "", name: "", description: "", divisionId: "" });
    setIsOrgDialogOpen(true);
    try {
      await refreshOrg();
    } catch (e: any) {
      setModuleError(e?.message || "Failed to load organization");
    }
  }

  async function openDesignations() {
    setModuleError(null);
    setDesignationForm({ id: "", title: "", level: "" });
    setIsDesignationsDialogOpen(true);
    try {
      await refreshDesignations();
    } catch (e: any) {
      setModuleError(e?.message || "Failed to load designations");
    }
  }

  async function openRoles() {
    setModuleError(null);
    setRoleForm({ id: "", roleKey: "employee", name: "", description: "", isDefault: false });
    setIsRolesDialogOpen(true);
    try {
      await refreshRoles();
    } catch (e: any) {
      setModuleError(e?.message || "Failed to load roles");
    }
  }

  async function saveShift(e: FormEvent) {
    e.preventDefault();
    setModuleSaving(true);
    setModuleError(null);
    try {
      if (!shiftForm.name.trim()) throw new Error("Shift name is required");
      const startM = minutesSinceMidnight(shiftForm.start);
      const endM = minutesSinceMidnight(shiftForm.end);
      if (startM === endM) throw new Error("Start and end time cannot be the same");
      if (!shiftForm.isNightShift && endM <= startM) {
        throw new Error("End time must be after start time (enable Night shift for overnight shifts)");
      }
      if (shiftForm.isNightShift && endM > startM) {
        // Allow, but usually overnight means end is next day; still ok if they want a daytime night-shift toggle.
      }
      const start24 = to24h(shiftForm.start);
      const end24 = to24h(shiftForm.end);
      const res = await fetch("/api/settings/shifts", {
        method: shiftForm.id ? "PUT" : "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          id: shiftForm.id || undefined,
          name: shiftForm.name,
          is_night_shift: shiftForm.isNightShift,
          start_time: start24,
          end_time: end24,
        }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data?.error || "Failed to save shift");
      await refreshShifts();
      setShiftForm({
        id: "",
        name: "",
        start: { hour: 9, minute: 0, period: "AM" },
        end: { hour: 6, minute: 0, period: "PM" },
        isNightShift: false,
      });
      setIsShiftsDialogOpen(false);
      if (isAdmin) showToast("success", "Settings updated successfully");
    } catch (e: any) {
      setModuleError(e?.message || "Failed to save shift");
      showToast("error", e?.message || "Failed to save shift");
    } finally {
      setModuleSaving(false);
    }
  }

  async function saveDivision(e: FormEvent) {
    e.preventDefault();
    setModuleSaving(true);
    setModuleError(null);
    try {
      const res = await fetch("/api/settings/divisions", {
        method: divisionForm.id ? "PUT" : "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(divisionForm),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data?.error || "Failed to save division");
      await refreshOrg();
      setDivisionForm({ id: "", name: "", description: "" });
      setIsOrgDialogOpen(false);
      if (isAdmin) showToast("success", "Settings updated successfully");
    } catch (e: any) {
      setModuleError(e?.message || "Failed to save division");
      showToast("error", e?.message || "Failed to save division");
    } finally {
      setModuleSaving(false);
    }
  }

  async function saveDepartment(e: FormEvent) {
    e.preventDefault();
    setModuleSaving(true);
    setModuleError(null);
    try {
      const res = await fetch("/api/settings/departments", {
        method: departmentForm.id ? "PUT" : "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ ...departmentForm, divisionId: departmentForm.divisionId || null }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data?.error || "Failed to save department");
      await refreshOrg();
      setDepartmentForm({ id: "", name: "", description: "", divisionId: "" });
      setIsOrgDialogOpen(false);
      if (isAdmin) showToast("success", "Settings updated successfully");
    } catch (e: any) {
      setModuleError(e?.message || "Failed to save department");
      showToast("error", e?.message || "Failed to save department");
    } finally {
      setModuleSaving(false);
    }
  }

  async function saveDesignation(e: FormEvent) {
    e.preventDefault();
    setModuleSaving(true);
    setModuleError(null);
    try {
      const res = await fetch("/api/settings/designations", {
        method: designationForm.id ? "PUT" : "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ ...designationForm, level: designationForm.level }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data?.error || "Failed to save designation");
      await refreshDesignations();
      setDesignationForm({ id: "", title: "", level: "" });
      setIsDesignationsDialogOpen(false);
      if (isAdmin) showToast("success", "Settings updated successfully");
    } catch (e: any) {
      setModuleError(e?.message || "Failed to save designation");
      showToast("error", e?.message || "Failed to save designation");
    } finally {
      setModuleSaving(false);
    }
  }

  async function saveRole(e: FormEvent) {
    e.preventDefault();
    setModuleSaving(true);
    setModuleError(null);
    try {
      const res = await fetch("/api/settings/roles", {
        method: roleForm.id ? "PUT" : "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(roleForm),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data?.error || "Failed to save role");
      await refreshRoles();
      setRoleForm({ id: "", roleKey: "employee", name: "", description: "", isDefault: false });
      setIsRolesDialogOpen(false);
      if (isAdmin) showToast("success", "Settings updated successfully");
    } catch (e: any) {
      setModuleError(e?.message || "Failed to save role");
      showToast("error", e?.message || "Failed to save role");
    } finally {
      setModuleSaving(false);
    }
  }

  async function toggleActive(kind: "shifts" | "divisions" | "departments" | "designations" | "roles", id: string, isActive: boolean) {
    setModuleSaving(true);
    setModuleError(null);
    try {
      const res = await fetch(`/api/settings/${kind}`, {
        method: "PATCH",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ id, is_active: isActive }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data?.error || "Failed to update status");
      if (kind === "shifts") await refreshShifts();
      if (kind === "divisions" || kind === "departments") await refreshOrg();
      if (kind === "designations") await refreshDesignations();
      if (kind === "roles") await refreshRoles();
      showToast("success", "Updated successfully");
    } catch (e: any) {
      setModuleError(e?.message || "Failed to update status");
      showToast("error", e?.message || "Failed to update status");
    } finally {
      setModuleSaving(false);
    }
  }

  async function deleteItem(kind: "shifts" | "divisions" | "departments" | "designations" | "roles", id: string) {
    setConfirmState({ kind, id, title: "Delete permanently? This cannot be undone." });
  }

  async function confirmDelete() {
    if (!confirmState) return;
    const { kind, id } = confirmState;
    setModuleSaving(true);
    setModuleError(null);
    try {
      const res = await fetch(`/api/settings/${kind}?id=${encodeURIComponent(id)}`, { method: "DELETE" });
      const data = await res.json();
      if (!res.ok) throw new Error(data?.error || "Failed to delete");
      if (kind === "shifts") await refreshShifts();
      if (kind === "divisions" || kind === "departments") await refreshOrg();
      if (kind === "designations") await refreshDesignations();
      if (kind === "roles") await refreshRoles();
      showToast("success", "Deleted successfully");
    } catch (e: any) {
      setModuleError(e?.message || "Failed to delete");
      showToast("error", e?.message || "Failed to delete");
    } finally {
      setModuleSaving(false);
      setConfirmState(null);
    }
  }

  useEffect(() => {
    let cancelled = false;
    (async () => {
      setLoading(true);
      setError(null);
      try {
        const res = await fetch("/api/company/me");
        const data = await res.json();
        if (!res.ok) throw new Error(data?.error || "Failed to load company profile");
        if (cancelled) return;
        setCompany(data.company);
      } catch (e: any) {
        if (!cancelled) setError(e?.message || "Failed to load company profile");
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  useEffect(() => {
    function onKeyDown(e: KeyboardEvent) {
      if (e.key === "Escape") setIsCompanyDialogOpen(false);
    }
    if (isCompanyDialogOpen) window.addEventListener("keydown", onKeyDown);
    return () => window.removeEventListener("keydown", onKeyDown);
  }, [isCompanyDialogOpen]);

  function openCompanyDialog() {
    if (!isAdmin) return;
    setFormError(null);
    const commonIndustries = [
      "IT / Software",
      "Manufacturing",
      "Retail",
      "Healthcare",
      "Education",
      "Finance",
      "Construction",
      "Logistics",
      "Hospitality",
      "Government",
    ];
    const existingIndustry = (company?.industry ?? "") as string;
    const isCommon = commonIndustries.includes(existingIndustry);
    setForm({
      name: ORGANIZATION_NAME,
      code: DEFAULT_COMPANY_CODE,
      industry: isCommon ? existingIndustry : existingIndustry ? "Other" : "",
      industryOther: isCommon ? "" : existingIndustry,
      phone: company?.phone ?? "",
      addressLine1: company?.address_line1 ?? "",
      addressLine2: company?.address_line2 ?? "",
      city: company?.city ?? "",
      state: company?.state ?? "",
      country: company?.country ?? "",
      postalCode: company?.postal_code ?? "",
      professionalTaxMonthly: String(company?.professional_tax_monthly ?? 200),
      defaultDaPercent: String(company?.default_da_percent ?? 53),
      defaultHraPercent: String(company?.default_hra_percent ?? 30),
      transportAllowanceLevel9Plus: String(
        company?.transport_allowance_level_9_plus ?? DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.level9Plus,
      ),
      transportAllowanceLevel38: String(
        company?.transport_allowance_level_3_8 ?? DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.level38,
      ),
      transportAllowanceLevel12: String(
        company?.transport_allowance_level_1_2 ?? DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.level12,
      ),
      transportAllowanceLevel12Enhanced: String(
        company?.transport_allowance_level_1_2_enhanced ??
          DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.level12Enhanced,
      ),
      transportAllowanceBasicThreshold: String(
        company?.transport_allowance_basic_threshold ??
          DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.basicThreshold,
      ),
      transportAllowanceHighMinLevel: String(
        company?.transport_allowance_high_min_level ??
          DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.highMinLevel,
      ),
      transportAllowanceMidMinLevel: String(
        company?.transport_allowance_mid_min_level ??
          DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.midMinLevel,
      ),
      payrollRevisionEffectiveFrom: new Date().toISOString().slice(0, 10),
      payrollRevisionMode: "onwards",
      payrollRevisionEffectiveTo: "",
    });
    setInitialDaHra({
      da: String(company?.default_da_percent ?? 53),
      hra: String(company?.default_hra_percent ?? 30),
    });
    setIsCompanyDialogOpen(true);
  }

  async function saveCompany(e?: FormEvent) {
    e?.preventDefault();
    if (!isAdmin) return;
    setSaving(true);
    setFormError(null);
    try {
      const {
        name: _name,
        code: _code,
        transportAllowanceLevel9Plus: _ta9,
        transportAllowanceLevel38: _ta38,
        transportAllowanceLevel12: _ta12,
        transportAllowanceLevel12Enhanced: _ta12e,
        transportAllowanceBasicThreshold: _taThresh,
        transportAllowanceHighMinLevel: _taHigh,
        transportAllowanceMidMinLevel: _taMid,
        ...editableForm
      } = form;
      const payload = {
        ...editableForm,
        industry: form.industry === "Other" ? form.industryOther.trim() : form.industry,
        professionalTaxMonthly: form.professionalTaxMonthly ? parseFloat(form.professionalTaxMonthly) : 200,
        defaultDaPercent: form.defaultDaPercent ? parseFloat(form.defaultDaPercent) : 53,
        defaultHraPercent: form.defaultHraPercent ? parseFloat(form.defaultHraPercent) : 30,
        ...transportSettingsToApiPayload({
          level9Plus: form.transportAllowanceLevel9Plus
            ? parseFloat(form.transportAllowanceLevel9Plus)
            : DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.level9Plus,
          level38: form.transportAllowanceLevel38
            ? parseFloat(form.transportAllowanceLevel38)
            : DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.level38,
          level12: form.transportAllowanceLevel12
            ? parseFloat(form.transportAllowanceLevel12)
            : DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.level12,
          level12Enhanced: form.transportAllowanceLevel12Enhanced
            ? parseFloat(form.transportAllowanceLevel12Enhanced)
            : DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.level12Enhanced,
          basicThreshold: form.transportAllowanceBasicThreshold
            ? parseFloat(form.transportAllowanceBasicThreshold)
            : DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.basicThreshold,
          highMinLevel: form.transportAllowanceHighMinLevel
            ? parseInt(form.transportAllowanceHighMinLevel, 10)
            : DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.highMinLevel,
          midMinLevel: form.transportAllowanceMidMinLevel
            ? parseInt(form.transportAllowanceMidMinLevel, 10)
            : DEFAULT_TRANSPORT_ALLOWANCE_SETTINGS.midMinLevel,
        }),
        payrollRevisionEffectiveFrom: form.payrollRevisionEffectiveFrom,
        ...(form.payrollRevisionMode === "period" ? { payrollRevisionEffectiveTo: form.payrollRevisionEffectiveTo } : {}),
        applyDaHraRevision: true,
      };
      const res = await fetch("/api/company/me", {
        method: "PUT",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
        cache: "no-store",
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data?.error || "Failed to save company profile");
      if (process.env.NODE_ENV === "development") {
        console.info("[Settings] company save", {
          payrollRevision: data.payroll_revision,
          defaultDa: data.company?.default_da_percent,
        });
      }
      setCompany(data.company);
      setIsCompanyDialogOpen(false);
      setDaRevisionConfirmOpen(false);
      const revision = data.payroll_revision;
      const arrearPreview = data.arrear_preview;
      const keptNote = keptManualNote(revision?.keptManual);
      if (revision?.period && !revision?.errors?.length) {
        dispatchHrmsChange("payroll_master");
        showToast(
          "success",
          `DA ${revision.period.daPercent}% applied to ${revision.period.from} – ${revision.period.to} for ${revision.revised} employee(s). The current DA and all other months are unchanged.${keptNote}`,
        );
      } else if (revision?.errors?.length) {
        const firstErr = revision.errors[0]?.message ?? "Payroll master revision failed";
        showToast("error", `Settings saved but payroll revision failed: ${firstErr}`);
      } else if (revision && revision.revised > 0) {
        dispatchHrmsChange("payroll_master");
        let msg = `Institute settings updated and payroll masters revised for ${revision.revised} employee(s).`;
        if (revision.skipped > 0) {
          msg += ` ${revision.skipped} already at the new rates.`;
        }
        if (arrearPreview?.pendingArrearPeriod) {
          msg += ` Pending DA arrears: ${arrearPreview.pendingArrearPeriod.from} to ${arrearPreview.pendingArrearPeriod.to}.`;
        } else if (arrearPreview?.note) {
          msg += ` ${arrearPreview.note}`;
        }
        showToast("success", msg + keptNote);
      } else if (revision && revision.skipped > 0) {
        dispatchHrmsChange("payroll_master");
        showToast("success", "Institute settings updated. All payroll masters already match the new DA/HRA.");
      } else {
        showToast("success", "Settings updated successfully");
      }
    } catch (e: any) {
      setFormError(e?.message || "Failed to save company profile");
      showToast("error", e?.message || "Failed to save company profile");
    } finally {
      setSaving(false);
    }
  }

  function handleCompanyFormSubmit(e: FormEvent) {
    e.preventDefault();
    const daChanged = form.defaultDaPercent !== initialDaHra.da;
    const hraChanged = form.defaultHraPercent !== initialDaHra.hra;
    if (pastPeriodError) {
      setFormError(pastPeriodError);
      return;
    }
    if (daChanged || hraChanged) {
      setDaRevisionConfirmOpen(true);
      return;
    }
    void saveCompany(e);
  }

  const tabBtn = (id: typeof activeTab, label: string) => (
    <button
      type="button"
      onClick={() => setActiveTab(id)}
      className={cn(
        "rounded-lg px-3 py-1.5 text-sm font-semibold transition-colors",
        activeTab === id
          ? "bg-brand-navy text-white shadow-sm"
          : "border border-brand-border bg-white text-slate-600 hover:bg-slate-50",
      )}
    >
      {label}
    </button>
  );

  return (
    <section className="space-y-4">
      <PageHeader title="Settings" description="Institute profile and organization structure" className="!mb-2" />

      {canViewCompanySettings ? (
        <>
          <div className="flex flex-wrap gap-2">
            {tabBtn("company", "Institute")}
            {tabBtn("roles", "Roles")}
            {tabBtn("org", "Divisions & Departments")}
            {tabBtn("designations", "Designations")}
            {isAdmin ? tabBtn("increment", "Salary Increment") : null}
            {isAdmin ? tabBtn("payroll-fields", "Payroll Fields") : null}
            {isAdmin ? tabBtn("quarters", "Quarters") : null}
            {isAdmin ? tabBtn("night-allowance", "Night Allowance") : null}
            {isAdmin ? tabBtn("electricity", "Electricity") : null}
            {isAdmin ? tabBtn("payroll-audit", "Payroll Audit Logs") : null}
          </div>

          {moduleError && <p className="text-sm text-red-600">{moduleError}</p>}

          {activeTab === "company" && (
            <div className="card">
              <div className="flex items-start justify-between gap-4">
                <div>
                  <h2 className="mb-1 text-lg font-semibold text-slate-900">{INSTITUTE_LABEL} profile</h2>
                </div>
                {isAdmin && (
                  <button type="button" className="btn btn-primary" onClick={openCompanyDialog} disabled={loading}>
                    Edit
                  </button>
                )}
              </div>
              {loading ? (
                <AppPageLoader variant="inline" message="Loading settings..." submessage="" />
              ) : error ? (
                <AppPageError
                  message="Unable to load data. Please try again."
                  onRetry={() => {
                    setLoading(true);
                    setError(null);
                    void (async () => {
                      try {
                        const res = await fetch("/api/company/me");
                        const data = await res.json();
                        if (!res.ok) throw new Error(data?.error || "Failed to load company profile");
                        setCompany(data.company);
                      } catch (e: unknown) {
                        setError(e instanceof Error ? e.message : "Failed to load company profile");
                      } finally {
                        setLoading(false);
                      }
                    })();
                  }}
                />
              ) : (
                <dl className="mt-4 grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
                  <div>
                    <dt className="text-xs font-medium uppercase tracking-wide text-slate-500">Organization</dt>
                    <dd className="mt-0.5 font-medium text-slate-900">{ORGANIZATION_NAME}</dd>
                  </div>
                  <div>
                    <dt className="text-xs font-medium uppercase tracking-wide text-slate-500">Application</dt>
                    <dd className="mt-0.5 font-medium text-slate-900">{APP_NAME}</dd>
                  </div>
                  <div>
                    <dt className="text-xs font-medium uppercase tracking-wide text-slate-500">Code</dt>
                    <dd className="mt-0.5 font-medium text-slate-900">{DEFAULT_COMPANY_CODE}</dd>
                  </div>
                  <div>
                    <dt className="text-xs font-medium uppercase tracking-wide text-slate-500">Industry</dt>
                    <dd className="mt-0.5 text-slate-800">{company?.industry || "—"}</dd>
                  </div>
                  <div>
                    <dt className="text-xs font-medium uppercase tracking-wide text-slate-500">Phone</dt>
                    <dd className="mt-0.5 text-slate-800">{company?.phone || "—"}</dd>
                  </div>
                  <div className="sm:col-span-2 lg:col-span-3">
                    <dt className="text-xs font-medium uppercase tracking-wide text-slate-500">Address</dt>
                    <dd className="mt-0.5 text-slate-800">
                      {(() => {
                        const a1 = typeof company?.address_line1 === "string" ? company.address_line1.trim() : "";
                        const a2 = typeof company?.address_line2 === "string" ? company.address_line2.trim() : "";
                        const city = typeof company?.city === "string" ? company.city.trim() : "";
                        const state = typeof company?.state === "string" ? company.state.trim() : "";
                        const pc = typeof company?.postal_code === "string" ? company.postal_code.trim() : "";
                        const country = typeof company?.country === "string" ? company.country.trim() : "";
                        const cityLine = [city, state].filter(Boolean).join(", ");
                        const cityPostal = [cityLine || null, pc || null].filter(Boolean).join(" ");
                        const hasAny = a1 || a2 || city || state || pc || country;
                        if (!hasAny) return "—";
                        return (
                          <span className="block space-y-0.5">
                            {a1 ? <span className="block">{a1}</span> : null}
                            {a2 ? <span className="block">{a2}</span> : null}
                            {cityPostal ? <span className="block">{cityPostal}</span> : null}
                            {country ? <span className="block">{country}</span> : null}
                          </span>
                        );
                      })()}
                    </dd>
                  </div>
                  <div>
                    <dt className="text-xs font-medium uppercase tracking-wide text-slate-500">PT monthly (₹)</dt>
                    <dd className="mt-0.5 tabular-nums text-slate-800">
                      {company?.professional_tax_monthly != null
                        ? Number(company.professional_tax_monthly).toLocaleString("en-IN")
                        : "—"}
                    </dd>
                  </div>
                  <div>
                    <dt className="text-xs font-medium uppercase tracking-wide text-slate-500">Default DA</dt>
                    <dd className="mt-0.5 text-slate-800">
                      {company?.default_da_percent != null ? `${Number(company.default_da_percent)}%` : "53%"}
                    </dd>
                  </div>
                  <div>
                    <dt className="text-xs font-medium uppercase tracking-wide text-slate-500">Default HRA</dt>
                    <dd className="mt-0.5 text-slate-800">
                      {company?.default_hra_percent != null ? `${Number(company.default_hra_percent)}%` : "30%"}
                    </dd>
                  </div>
                  <div className="md:col-span-2 lg:col-span-3">
                    <dt className="text-xs font-medium uppercase tracking-wide text-slate-500">
                      Transport Allowance
                    </dt>
                    <dd className="mt-2">
                      {(() => {
                        const ta = normalizeTransportAllowanceSettings(company);
                        const labels = transportBandLabels(ta);
                        const fmt = (n: number) =>
                          `₹${n.toLocaleString("en-IN", { maximumFractionDigits: 0 })}`;
                        return (
                          <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            <div>
                              <dt className="text-[11px] font-medium uppercase tracking-wide text-slate-500">
                                {labels.high}
                              </dt>
                              <dd className="mt-0.5 tabular-nums text-slate-800">{fmt(ta.level9Plus)}</dd>
                            </div>
                            <div>
                              <dt className="text-[11px] font-medium uppercase tracking-wide text-slate-500">
                                {labels.mid}
                              </dt>
                              <dd className="mt-0.5 tabular-nums text-slate-800">{fmt(ta.level38)}</dd>
                            </div>
                            <div>
                              <dt className="text-[11px] font-medium uppercase tracking-wide text-slate-500">
                                {labels.low}
                              </dt>
                              <dd className="mt-0.5 tabular-nums text-slate-800">{fmt(ta.level12)}</dd>
                            </div>
                            <div>
                              <dt className="text-[11px] font-medium uppercase tracking-wide text-slate-500">
                                {labels.lowEnhanced}
                              </dt>
                              <dd className="mt-0.5 tabular-nums text-slate-800">{fmt(ta.level12Enhanced)}</dd>
                            </div>
                            <div>
                              <dt className="text-[11px] font-medium uppercase tracking-wide text-slate-500">
                                Basic Pay Threshold
                              </dt>
                              <dd className="mt-0.5 tabular-nums text-slate-800">{fmt(ta.basicThreshold)}</dd>
                            </div>
                            <div>
                              <dt className="text-[11px] font-medium uppercase tracking-wide text-slate-500">
                                Pay Level Bands
                              </dt>
                              <dd className="mt-0.5 text-slate-800">
                                High ≥ {ta.highMinLevel} · Mid ≥ {ta.midMinLevel} · Low 1–
                                {Math.max(1, ta.midMinLevel - 1)}
                              </dd>
                            </div>
                          </dl>
                        );
                      })()}
                    </dd>
                  </div>
                </dl>
              )}
            </div>
          )}

          {false && (
            <div className="card space-y-3">
              <div className="flex items-start justify-between gap-4">
                <div>
                  <h2 className="mb-1 text-lg font-semibold text-slate-900">Shifts</h2>
                  <p className="muted">Shifts available for this company.</p>
                </div>
                {canManage && (
                  <button
                    type="button"
                    className="btn btn-primary"
                    onClick={() => {
                      setModuleError(null);
                      setShiftForm({
                        id: "",
                        name: "",
                        start: { hour: 9, minute: 0, period: "AM" },
                        end: { hour: 6, minute: 0, period: "PM" },
                        isNightShift: false,
                      });
                      setIsShiftsDialogOpen(true);
                    }}
                  >
                    Add shift
                  </button>
                )}
              </div>
              {moduleTabLoading ? (
                <AppPageLoader variant="inline" message="Loading settings..." submessage="" />
              ) : shifts.length === 0 ? (
                <p className="muted">No shifts yet.</p>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-left text-sm">
                    <thead className="text-slate-600">
                      <tr>
                        <th className="px-3 py-2">Name</th>
                        <th className="px-3 py-2">Start</th>
                        <th className="px-3 py-2">End</th>
                        <th className="px-3 py-2">Night</th>
                        <th className="px-3 py-2">Status</th>
                        <th className="px-3 py-2">Actions</th>
                      </tr>
                    </thead>
                    <tbody>
                      {shifts.map((s) => (
                        <tr key={s.id} className="border-t border-slate-200">
                          <td className="px-3 py-2">{s.name}</td>
                          <td className="px-3 py-2">{formatTime12h(String(s.start_time).slice(0, 5))}</td>
                          <td className="px-3 py-2">{formatTime12h(String(s.end_time).slice(0, 5))}</td>
                          <td className="px-3 py-2">{s.is_night_shift ? "Yes" : "No"}</td>
                          <td className="px-3 py-2">{s.is_active === false ? "Inactive" : "Active"}</td>
                          <td className="px-3 py-2">
                            <div className="flex flex-wrap gap-2">
                              {canManage && (
                                <button
                                  type="button"
                                  className="btn btn-outline"
                                  onClick={() => {
                                    setShiftForm({
                                      id: s.id,
                                      name: s.name,
                                      start: toTime12(String(s.start_time).slice(0, 5)),
                                      end: toTime12(String(s.end_time).slice(0, 5)),
                                      isNightShift: Boolean(s.is_night_shift),
                                    });
                                    setIsShiftsDialogOpen(true);
                                  }}
                                >
                                  Edit
                                </button>
                              )}
                              {isAdmin && (
                                <>
                                  <button
                                    type="button"
                                    className="btn btn-outline"
                                    disabled={moduleSaving}
                                    onClick={() => toggleActive("shifts", s.id, s.is_active === false)}
                                  >
                                    {s.is_active === false ? "Activate" : "Deactivate"}
                                  </button>
                                  <button
                                    type="button"
                                    className="btn btn-outline"
                                    disabled={moduleSaving}
                                    onClick={() => deleteItem("shifts", s.id)}
                                  >
                                    Delete
                                  </button>
                                </>
                              )}
                            </div>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </div>
          )}

          {activeTab === "roles" && (
            <div className="card space-y-3">
              <div className="flex items-start justify-between gap-4">
                <div>
                  <h2 className="mb-1 text-lg font-semibold text-slate-900">Roles</h2>
                  <p className="muted">System roles are Admin and Employee. Legacy role keys are shown as Admin.</p>
                </div>
              </div>
              {moduleTabLoading ? (
                <AppPageLoader variant="inline" message="Loading settings..." submessage="" />
              ) : roles.length === 0 ? (
                <EmptyState title="No roles" description="Contact an administrator to restore required system roles." />
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-left text-sm">
                    <thead className="text-slate-600">
                      <tr>
                        <th className="px-3 py-2">Key</th>
                        <th className="px-3 py-2">Name</th>
                        <th className="px-3 py-2">Default</th>
                        <th className="px-3 py-2">Status</th>
                        <th className="px-3 py-2">Actions</th>
                      </tr>
                    </thead>
                    <tbody>
                      {roles.map((r) => {
                        const isProtected =
                          r.is_default || r.role_key === "admin" || r.role_key === "employee" || r.role_key === "super_admin" || r.role_key === "hr" || r.role_key === "manager";
                        return (
                          <tr key={r.id} className="border-t border-slate-200">
                            <td className="px-3 py-2 capitalize">{normalizeRole(r.role_key)}</td>
                            <td className="px-3 py-2">{r.name}</td>
                            <td className="px-3 py-2">{r.is_default ? "Yes" : "No"}</td>
                            <td className="px-3 py-2">{r.is_active === false ? "Inactive" : "Active"}</td>
                            <td className="px-3 py-2">
                              <div className="flex flex-wrap gap-2">
                                {canManage && (
                                  <button
                                    type="button"
                                    className="btn btn-outline"
                                    onClick={() => {
                                      setRoleForm({
                                        id: r.id,
                                        roleKey: normalizeRole(r.role_key),
                                        name: r.name,
                                        description: r.description ?? "",
                                        isDefault: Boolean(r.is_default),
                                      });
                                      setIsRolesDialogOpen(true);
                                    }}
                                  >
                                    Edit
                                  </button>
                                )}
                                {isAdmin && (
                                  <>
                                    <button
                                      type="button"
                                      className="btn btn-outline"
                                      disabled={moduleSaving || isProtected}
                                      onClick={() => toggleActive("roles", r.id, r.is_active === false)}
                                      title={isProtected ? "Default roles cannot be deactivated" : undefined}
                                    >
                                      {r.is_active === false ? "Activate" : "Deactivate"}
                                    </button>
                                    <button
                                      type="button"
                                      className="btn btn-outline"
                                      disabled={moduleSaving || isProtected}
                                      onClick={() => deleteItem("roles", r.id)}
                                      title={isProtected ? "Default roles cannot be deleted" : undefined}
                                    >
                                      Delete
                                    </button>
                                  </>
                                )}
                              </div>
                            </td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              )}
            </div>
          )}

          {activeTab === "designations" && (
            <div className="card space-y-3">
              <div className="flex items-start justify-between gap-4">
                <div>
                  <h2 className="mb-1 text-lg font-semibold text-slate-900">Designations</h2>
                  <p className="muted">Titles available for this company.</p>
                </div>
                {canManage && (
                  <button
                    type="button"
                    className="btn btn-primary"
                    onClick={() => {
                      setModuleError(null);
                      setDesignationForm({ id: "", title: "", level: "" });
                      setIsDesignationsDialogOpen(true);
                    }}
                  >
                    Add designation
                  </button>
                )}
              </div>
              {moduleTabLoading ? (
                <AppPageLoader variant="inline" message="Loading settings..." submessage="" />
              ) : designations.length === 0 ? (
                <p className="muted">No designations yet.</p>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-left text-sm">
                    <thead className="text-slate-600">
                      <tr>
                        <th className="px-3 py-2">Title</th>
                        <th className="px-3 py-2">Level</th>
                        <th className="px-3 py-2">Status</th>
                        <th className="px-3 py-2">Actions</th>
                      </tr>
                    </thead>
                    <tbody>
                      {designations.map((d) => (
                        <tr key={d.id} className="border-t border-slate-200">
                          <td className="px-3 py-2">{d.title}</td>
                          <td className="px-3 py-2">{d.level ?? "-"}</td>
                          <td className="px-3 py-2">{d.is_active === false ? "Inactive" : "Active"}</td>
                          <td className="px-3 py-2">
                            <div className="flex flex-wrap gap-2">
                              {canManage && (
                                <button
                                  type="button"
                                  className="btn btn-outline"
                                  onClick={() => {
                                    setDesignationForm({ id: d.id, title: d.title, level: d.level ?? "" });
                                    setIsDesignationsDialogOpen(true);
                                  }}
                                >
                                  Edit
                                </button>
                              )}
                              {isAdmin && (
                                <>
                                  <button
                                    type="button"
                                    className="btn btn-outline"
                                    disabled={moduleSaving}
                                    onClick={() => toggleActive("designations", d.id, d.is_active === false)}
                                  >
                                    {d.is_active === false ? "Activate" : "Deactivate"}
                                  </button>
                                  <button
                                    type="button"
                                    className="btn btn-outline"
                                    disabled={moduleSaving}
                                    onClick={() => deleteItem("designations", d.id)}
                                  >
                                    Delete
                                  </button>
                                </>
                              )}
                            </div>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </div>
          )}

          {activeTab === "increment" && isAdmin && <SalaryIncrementPanel />}

          {activeTab === "payroll-fields" && isAdmin && <PayrollConfigurationSettings />}

          {activeTab === "quarters" && isAdmin && <QuartersSettings />}

          {activeTab === "night-allowance" && isAdmin && <NightAllowanceSettings />}
          {activeTab === "electricity" && isAdmin && <ElectricityTariffSettings />}
          {activeTab === "payroll-audit" && isAdmin && <PayrollDraftAuditLogs />}

          {activeTab === "org" && (
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
              <div className="card space-y-3">
                <div className="flex items-start justify-between gap-4">
                  <div>
                    <h2 className="mb-1 text-lg font-semibold text-slate-900">Divisions</h2>
                    <p className="muted">Divisions for {INSTITUTE_LABEL}.</p>
                  </div>
                  {canManage && (
                    <button
                      type="button"
                      className="btn btn-primary"
                      onClick={() => {
                        setModuleError(null);
                        setDivisionForm({ id: "", name: "", description: "" });
                        setOrgDialogMode("division");
                        setIsOrgDialogOpen(true);
                      }}
                    >
                      Add
                    </button>
                  )}
                </div>
                {moduleTabLoading ? (
                  <AppPageLoader variant="inline" message="Loading settings..." submessage="" />
                ) : divisions.length === 0 ? (
                  <p className="muted">No divisions yet.</p>
                ) : (
                  <ul className="space-y-2">
                    {divisions.map((d) => (
                      <li key={d.id} className="flex items-center justify-between border-t border-slate-200 pt-2">
                        <div>
                          <p className="text-sm font-medium text-slate-900">{d.name}</p>
                          <p className="text-xs text-slate-500">{d.is_active === false ? "Inactive" : "Active"}</p>
                        </div>
                        <div className="flex flex-wrap gap-2">
                          {canManage && (
                            <button
                              type="button"
                              className="btn btn-outline"
                              onClick={() => {
                                setDivisionForm({ id: d.id, name: d.name, description: d.description ?? "" });
                                setOrgDialogMode("division");
                                setIsOrgDialogOpen(true);
                              }}
                            >
                              Edit
                            </button>
                          )}
                          {isAdmin && (
                            <>
                              <button
                                type="button"
                                className="btn btn-outline"
                                disabled={moduleSaving}
                                onClick={() => toggleActive("divisions", d.id, d.is_active === false)}
                              >
                                {d.is_active === false ? "Activate" : "Deactivate"}
                              </button>
                              <button
                                type="button"
                                className="btn btn-outline"
                                disabled={moduleSaving}
                                onClick={() => deleteItem("divisions", d.id)}
                              >
                                Delete
                              </button>
                            </>
                          )}
                        </div>
                      </li>
                    ))}
                  </ul>
                )}
              </div>

              <div className="card space-y-3">
                <div className="flex items-start justify-between gap-4">
                  <div>
                    <h2 className="mb-1 text-lg font-semibold text-slate-900">Departments</h2>
                    <p className="muted">Departments for {INSTITUTE_LABEL}.</p>
                  </div>
                  {canManage && (
                    <button
                      type="button"
                      className="btn btn-primary"
                      onClick={() => {
                        setModuleError(null);
                        setDepartmentForm({ id: "", name: "", description: "", divisionId: "" });
                        setOrgDialogMode("department");
                        setIsOrgDialogOpen(true);
                      }}
                    >
                      Add
                    </button>
                  )}
                </div>
                {moduleTabLoading ? (
                  <AppPageLoader variant="inline" message="Loading settings..." submessage="" />
                ) : departments.length === 0 ? (
                  <p className="muted">No departments yet.</p>
                ) : (
                  <ul className="space-y-2">
                    {departments.map((d) => (
                      <li key={d.id} className="flex items-center justify-between border-t border-slate-200 pt-2">
                        <div>
                          <p className="text-sm font-medium text-slate-900">{d.name}</p>
                          <p className="text-xs text-slate-500">
                            {d.division_id ? `Division: ${divisions.find((x) => x.id === d.division_id)?.name ?? "—"}` : "No division"} ·{" "}
                            {d.is_active === false ? "Inactive" : "Active"}
                          </p>
                        </div>
                        <div className="flex flex-wrap gap-2">
                          {canManage && (
                            <button
                              type="button"
                              className="btn btn-outline"
                              onClick={() => {
                                setDepartmentForm({ id: d.id, name: d.name, description: d.description ?? "", divisionId: d.division_id ?? "" });
                                setOrgDialogMode("department");
                                setIsOrgDialogOpen(true);
                              }}
                            >
                              Edit
                            </button>
                          )}
                          {isAdmin && (
                            <>
                              <button
                                type="button"
                                className="btn btn-outline"
                                disabled={moduleSaving}
                                onClick={() => toggleActive("departments", d.id, d.is_active === false)}
                              >
                                {d.is_active === false ? "Activate" : "Deactivate"}
                              </button>
                              <button
                                type="button"
                                className="btn btn-outline"
                                disabled={moduleSaving}
                                onClick={() => deleteItem("departments", d.id)}
                              >
                                Delete
                              </button>
                            </>
                          )}
                        </div>
                      </li>
                    ))}
                  </ul>
                )}
              </div>
            </div>
          )}
        </>
      ) : (
        <div className="card">
          <h2 className="mb-1 text-lg font-semibold text-slate-900">Personal preferences</h2>
          <p className="muted">Employee preferences can be added here later.</p>
        </div>
      )}

      {isCompanyDialogOpen && canManage && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <button
            type="button"
            className="absolute inset-0 bg-black/40"
            aria-label="Close dialog"
            onClick={() => setIsCompanyDialogOpen(false)}
          />
          <div
            role="dialog"
            aria-modal="true"
            className="relative z-10 w-full max-w-3xl rounded-xl border border-slate-200 bg-white shadow-xl"
          >
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-5 py-4">
              <div>
                <h2 className="text-lg font-semibold text-slate-900">{INSTITUTE_LABEL} profile</h2>
                <p className="text-sm text-slate-500">Update institute details for CIRT Payroll.</p>
              </div>
              <button type="button" className="btn btn-outline" onClick={() => setIsCompanyDialogOpen(false)}>
                Close
              </button>
            </div>

            <form onSubmit={handleCompanyFormSubmit} className="max-h-[75vh] overflow-y-auto p-5">
              <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                <div className="md:col-span-2">
                  <label className="mb-1 block text-sm font-medium text-slate-700">Organization</label>
                  <p className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm font-medium text-slate-900">
                    {ORGANIZATION_NAME}
                  </p>
                  <p className="mt-1 text-xs text-slate-500">Fixed for this CIRT Payroll deployment.</p>
                </div>
                <div className="md:col-span-1">
                  <label className="mb-1 block text-sm font-medium text-slate-700">Application</label>
                  <p className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm font-medium text-slate-900">
                    {APP_NAME}
                  </p>
                </div>
                <div className="md:col-span-1">
                  <label className="mb-1 block text-sm font-medium text-slate-700">Code</label>
                  <p className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm font-medium text-slate-900">
                    {DEFAULT_COMPANY_CODE}
                  </p>
                </div>
                <div className="md:col-span-1">
                  <label className="mb-1 block text-sm font-medium text-slate-700">Industry</label>
                  <select
                    value={form.industry}
                    onChange={(e) => setForm((p) => ({ ...p, industry: e.target.value, industryOther: "" }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  >
                    <option value="">Select</option>
                    <option value="IT / Software">IT / Software</option>
                    <option value="Manufacturing">Manufacturing</option>
                    <option value="Retail">Retail</option>
                    <option value="Healthcare">Healthcare</option>
                    <option value="Education">Education</option>
                    <option value="Finance">Finance</option>
                    <option value="Construction">Construction</option>
                    <option value="Logistics">Logistics</option>
                    <option value="Hospitality">Hospitality</option>
                    <option value="Government">Government</option>
                    <option value="Other">Other</option>
                  </select>
                  {form.industry === "Other" && (
                    <input
                      type="text"
                      placeholder="Enter industry"
                      value={form.industryOther}
                      onChange={(e) => setForm((p) => ({ ...p, industryOther: e.target.value }))}
                      className="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                    />
                  )}
                </div>
                <div className="md:col-span-1">
                  <label className="mb-1 block text-sm font-medium text-slate-700">Phone</label>
                  <input
                    type="text"
                    value={form.phone}
                    onChange={(e) => setForm((p) => ({ ...p, phone: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                </div>
                <div className="md:col-span-3">
                  <h3 className="text-sm font-semibold text-slate-900">Address</h3>
                </div>
                <div className="md:col-span-3">
                  <label className="mb-1 block text-sm font-medium text-slate-700">Address line 1</label>
                  <input
                    type="text"
                    value={form.addressLine1}
                    onChange={(e) => setForm((p) => ({ ...p, addressLine1: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                </div>
                <div className="md:col-span-3">
                  <label className="mb-1 block text-sm font-medium text-slate-700">Address line 2</label>
                  <input
                    type="text"
                    value={form.addressLine2}
                    onChange={(e) => setForm((p) => ({ ...p, addressLine2: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                </div>
                <div className="md:col-span-1">
                  <label className="mb-1 block text-sm font-medium text-slate-700">City</label>
                  <input
                    type="text"
                    value={form.city}
                    onChange={(e) => setForm((p) => ({ ...p, city: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                </div>
                <div className="md:col-span-1">
                  <label className="mb-1 block text-sm font-medium text-slate-700">State</label>
                  <input
                    type="text"
                    value={form.state}
                    onChange={(e) => setForm((p) => ({ ...p, state: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                </div>
                <div className="md:col-span-1">
                  <label className="mb-1 block text-sm font-medium text-slate-700">Country</label>
                  <input
                    type="text"
                    value={form.country}
                    onChange={(e) => setForm((p) => ({ ...p, country: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                </div>
                <div className="md:col-span-1">
                  <label className="mb-1 block text-sm font-medium text-slate-700">Postal code</label>
                  <input
                    type="text"
                    value={form.postalCode}
                    onChange={(e) => setForm((p) => ({ ...p, postalCode: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                </div>
                <div className="md:col-span-1">
                  <label className="mb-1 block text-sm font-medium text-slate-700">
                    PT (monthly ₹, fixed)
                  </label>
                  <input
                    type="number"
                    min="0"
                    step="1"
                    value={form.professionalTaxMonthly}
                    onChange={(e) => setForm((p) => ({ ...p, professionalTaxMonthly: e.target.value }))}
                    placeholder="200"
                    title="Fixed deduction per month in payroll. Common: 200."
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                  <p className="mt-1 text-xs text-slate-500">Fixed per month, not prorated.</p>
                </div>
                <div className="md:col-span-1">
                  <label className="mb-1 block text-sm font-medium text-slate-700">
                    Default DA %
                  </label>
                  <input
                    type="number"
                    min="0"
                    max="200"
                    step="0.01"
                    value={form.defaultDaPercent}
                    onChange={(e) => setForm((p) => ({ ...p, defaultDaPercent: e.target.value }))}
                    placeholder="53"
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                  <p className="mt-1 text-xs text-slate-500">
                    Changing this creates a new payroll master version for every current employee when you save.
                  </p>
                </div>
                <div className="md:col-span-1">
                  <label className="mb-1 block text-sm font-medium text-slate-700">
                    Default HRA %
                  </label>
                  <input
                    type="number"
                    min="0"
                    max="200"
                    step="0.01"
                    value={form.defaultHraPercent}
                    onChange={(e) => setForm((p) => ({ ...p, defaultHraPercent: e.target.value }))}
                    placeholder="30"
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                  <p className="mt-1 text-xs text-slate-500">
                    Applied together with DA when revising all current payroll master records.
                  </p>
                </div>
                <div className="md:col-span-3 rounded-lg border border-slate-200 bg-slate-50/80 p-3">
                  <p className="text-sm font-medium text-slate-800">Transport Allowance</p>
                  <p className="mt-1 text-xs text-slate-500">
                    Edit Pay Level bands and base amounts. DA on Transport uses the employee&apos;s DA %
                    (or Default DA). The low band uses the enhanced amount when Basic Pay is at or above
                    the threshold.
                  </p>
                  {(() => {
                    const preview = normalizeTransportAllowanceSettings({
                      transportAllowanceLevel9Plus: form.transportAllowanceLevel9Plus,
                      transportAllowanceLevel38: form.transportAllowanceLevel38,
                      transportAllowanceLevel12: form.transportAllowanceLevel12,
                      transportAllowanceLevel12Enhanced: form.transportAllowanceLevel12Enhanced,
                      transportAllowanceBasicThreshold: form.transportAllowanceBasicThreshold,
                      transportAllowanceHighMinLevel: form.transportAllowanceHighMinLevel,
                      transportAllowanceMidMinLevel: form.transportAllowanceMidMinLevel,
                    });
                    const labels = transportBandLabels(preview);
                    return (
                      <>
                        <div className="mt-3 grid gap-3 md:grid-cols-2">
                          <div>
                            <label className="mb-1 block text-sm font-medium text-slate-700">
                              High band starts at Pay Level
                            </label>
                            <input
                              type="number"
                              min="2"
                              max="99"
                              step="1"
                              value={form.transportAllowanceHighMinLevel}
                              onChange={(e) =>
                                setForm((p) => ({
                                  ...p,
                                  transportAllowanceHighMinLevel: e.target.value,
                                }))
                              }
                              placeholder="9"
                              className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                            />
                            <p className="mt-1 text-xs text-slate-500">
                              Levels at or above this use the high amount ({labels.high}).
                            </p>
                          </div>
                          <div>
                            <label className="mb-1 block text-sm font-medium text-slate-700">
                              Mid band starts at Pay Level
                            </label>
                            <input
                              type="number"
                              min="1"
                              max="98"
                              step="1"
                              value={form.transportAllowanceMidMinLevel}
                              onChange={(e) =>
                                setForm((p) => ({
                                  ...p,
                                  transportAllowanceMidMinLevel: e.target.value,
                                }))
                              }
                              placeholder="3"
                              className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                            />
                            <p className="mt-1 text-xs text-slate-500">
                              Must be lower than the high band start. Mid = {labels.mid}; Low = {labels.low}.
                            </p>
                          </div>
                        </div>
                        <div className="mt-3 grid gap-3 md:grid-cols-3">
                          <div>
                            <label className="mb-1 block text-sm font-medium text-slate-700">
                              {labels.high} (₹)
                            </label>
                            <input
                              type="number"
                              min="0"
                              step="1"
                              value={form.transportAllowanceLevel9Plus}
                              onChange={(e) =>
                                setForm((p) => ({ ...p, transportAllowanceLevel9Plus: e.target.value }))
                              }
                              placeholder="7200"
                              className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                            />
                          </div>
                          <div>
                            <label className="mb-1 block text-sm font-medium text-slate-700">
                              {labels.mid} (₹)
                            </label>
                            <input
                              type="number"
                              min="0"
                              step="1"
                              value={form.transportAllowanceLevel38}
                              onChange={(e) =>
                                setForm((p) => ({ ...p, transportAllowanceLevel38: e.target.value }))
                              }
                              placeholder="3600"
                              className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                            />
                          </div>
                          <div>
                            <label className="mb-1 block text-sm font-medium text-slate-700">
                              {labels.low} (₹)
                            </label>
                            <input
                              type="number"
                              min="0"
                              step="1"
                              value={form.transportAllowanceLevel12}
                              onChange={(e) =>
                                setForm((p) => ({ ...p, transportAllowanceLevel12: e.target.value }))
                              }
                              placeholder="1350"
                              className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                            />
                          </div>
                          <div>
                            <label className="mb-1 block text-sm font-medium text-slate-700">
                              {labels.lowEnhanced} (₹)
                            </label>
                            <input
                              type="number"
                              min="0"
                              step="1"
                              value={form.transportAllowanceLevel12Enhanced}
                              onChange={(e) =>
                                setForm((p) => ({
                                  ...p,
                                  transportAllowanceLevel12Enhanced: e.target.value,
                                }))
                              }
                              placeholder="3600"
                              className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                            />
                          </div>
                          <div className="md:col-span-2">
                            <label className="mb-1 block text-sm font-medium text-slate-700">
                              Low-band Basic Pay Threshold (₹)
                            </label>
                            <input
                              type="number"
                              min="0"
                              step="1"
                              value={form.transportAllowanceBasicThreshold}
                              onChange={(e) =>
                                setForm((p) => ({
                                  ...p,
                                  transportAllowanceBasicThreshold: e.target.value,
                                }))
                              }
                              placeholder="24200"
                              className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                            />
                            <p className="mt-1 text-xs text-slate-500">
                              When Basic Pay is at or above this amount, {labels.low} uses the enhanced
                              Transport Allowance.
                            </p>
                          </div>
                        </div>
                      </>
                    );
                  })()}
                </div>
                {(form.defaultDaPercent !== initialDaHra.da || form.defaultHraPercent !== initialDaHra.hra) && (
                  <div className="md:col-span-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950">
                    <p className="font-medium">DA/HRA change — payroll master revision</p>
                    <p className="mt-1 text-xs">
                      Saving will close each employee&apos;s current master row (effective end = day before start date below)
                      and create a new row with the updated DA/HRA. Previous rows are kept for history.
                      {form.defaultDaPercent !== initialDaHra.da && (
                        <span className="mt-1 block">
                          If the effective date is before a payroll month you run, pending DA arrears for finalized
                          prior months are included in that selected payroll run (not based on today&apos;s date).
                        </span>
                      )}
                    </p>
                    {form.defaultDaPercent !== initialDaHra.da && form.defaultHraPercent === initialDaHra.hra && (
                      <fieldset className="mt-3 space-y-1 text-xs">
                        <legend className="mb-1 font-medium">This DA applies</legend>
                        <label className="flex items-start gap-2">
                          <input
                            type="radio"
                            name="da-revision-mode"
                            checked={form.payrollRevisionMode === "onwards"}
                            onChange={() => setForm((p) => ({ ...p, payrollRevisionMode: "onwards" }))}
                          />
                          <span>From the date below onwards (it becomes the current DA)</span>
                        </label>
                        <label className="flex items-start gap-2">
                          <input
                            type="radio"
                            name="da-revision-mode"
                            checked={form.payrollRevisionMode === "period"}
                            onChange={() => setForm((p) => ({ ...p, payrollRevisionMode: "period" }))}
                          />
                          <span>
                            Only for a past period (e.g. 60% from 01-04-2026 to 30-06-2026, to run those months). The
                            current DA of {initialDaHra.da}% and every other month stay as they are; no arrears are
                            created.
                          </span>
                        </label>
                      </fieldset>
                    )}
                    <div className="mt-2 flex flex-wrap gap-3">
                      <DatePickerField
                        label={pastPeriodDa ? "DA period from" : "Revision effective from"}
                        value={form.payrollRevisionEffectiveFrom}
                        onChange={(v) => setForm((p) => ({ ...p, payrollRevisionEffectiveFrom: v }))}
                        className="max-w-xs"
                      />
                      {pastPeriodDa && (
                        <DatePickerField
                          label="DA period to"
                          value={form.payrollRevisionEffectiveTo}
                          onChange={(v) => setForm((p) => ({ ...p, payrollRevisionEffectiveTo: v }))}
                          min={form.payrollRevisionEffectiveFrom || undefined}
                          error={pastPeriodError}
                          className="max-w-xs"
                        />
                      )}
                    </div>
                  </div>
                )}

                <div className="md:col-span-3 flex flex-wrap items-center justify-between gap-2">
                  {formError && <p className="text-sm text-red-600">{formError}</p>}
                  <div className="flex gap-2">
                    <button type="button" className="btn btn-outline" onClick={() => setIsCompanyDialogOpen(false)} disabled={saving}>
                      Cancel
                    </button>
                    <button type="submit" className="btn btn-primary" disabled={saving}>
                      {saving ? "Saving..." : "Save"}
                    </button>
                  </div>
                </div>
              </div>
            </form>
          </div>
        </div>
      )}

      {daRevisionConfirmOpen && (
        <div className="fixed inset-0 z-[90] flex items-center justify-center p-4">
          <button
            type="button"
            className="absolute inset-0 bg-black/40"
            aria-label="Close dialog"
            onClick={() => setDaRevisionConfirmOpen(false)}
          />
          <div role="dialog" aria-modal="true" className="relative z-10 w-full max-w-lg rounded-xl border border-slate-200 bg-white shadow-xl">
            <div className="border-b border-slate-200 px-5 py-4">
              <h3 className="text-base font-semibold text-slate-900">Apply DA/HRA revision</h3>
              <p className="mt-2 text-sm text-slate-600">
                Changing DA/HRA will update all current payroll master records and recalculate earnings and deductions
                for all employees.
              </p>
              <p className="mt-2 text-sm text-slate-600">
                {pastPeriodDa ? (
                  <>
                    DA {form.defaultDaPercent}% for {form.payrollRevisionEffectiveFrom} to {form.payrollRevisionEffectiveTo} only.
                    The current DA stays {initialDaHra.da}%.
                  </>
                ) : (
                  <>
                    DA: {initialDaHra.da}% → {form.defaultDaPercent}% · HRA: {initialDaHra.hra}% → {form.defaultHraPercent}%
                    · Effective from {form.payrollRevisionEffectiveFrom}.
                  </>
                )}
              </p>
              <p className="mt-2 text-sm text-slate-600">
                Pending DA arrears for already processed months (if any) will be included in the next payroll run—not
                immediately.
              </p>
            </div>
            <div className="flex justify-end gap-2 px-5 py-4">
              <button type="button" className="btn btn-outline" onClick={() => setDaRevisionConfirmOpen(false)} disabled={saving}>
                Cancel
              </button>
              <button type="button" className="btn btn-primary" onClick={() => void saveCompany()} disabled={saving}>
                {saving ? "Applying..." : "Apply revision"}
              </button>
            </div>
          </div>
        </div>
      )}

      {confirmState && (
        <div className="fixed inset-0 z-[90] flex items-center justify-center p-4">
          <button
            type="button"
            className="absolute inset-0 bg-black/40"
            aria-label="Close dialog"
            onClick={() => setConfirmState(null)}
          />
          <div role="dialog" aria-modal="true" className="relative z-10 w-full max-w-md rounded-xl border border-slate-200 bg-white shadow-xl">
            <div className="border-b border-slate-200 px-5 py-4">
              <h3 className="text-base font-semibold text-slate-900">Confirm delete</h3>
              <p className="mt-1 text-sm text-slate-500">{confirmState.title}</p>
            </div>
            <div className="flex justify-end gap-2 px-5 py-4">
              <button type="button" className="btn btn-outline" onClick={() => setConfirmState(null)} disabled={moduleSaving}>
                Cancel
              </button>
              <button type="button" className="btn btn-primary" onClick={confirmDelete} disabled={moduleSaving}>
                {moduleSaving ? "Deleting..." : "Delete"}
              </button>
            </div>
          </div>
        </div>
      )}

      {false && canManage && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <button type="button" className="absolute inset-0 bg-black/40" onClick={() => setIsShiftsDialogOpen(false)} />
          <div className="relative z-10 w-full max-w-4xl rounded-xl border border-slate-200 bg-white shadow-xl">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-5 py-4">
              <div>
                <h2 className="text-lg font-semibold text-slate-900">Shift management</h2>
                <p className="text-sm text-slate-500">Add and edit shifts for this company.</p>
              </div>
              <button type="button" className="btn btn-outline" onClick={() => setIsShiftsDialogOpen(false)}>
                Close
              </button>
            </div>
            <div className="max-h-[75vh] overflow-y-auto p-5 space-y-4">
              {moduleError && <p className="text-sm text-red-600">{moduleError}</p>}
              <form onSubmit={saveShift} className="card grid grid-cols-1 gap-4 md:grid-cols-4">
                <div className="md:col-span-2">
                  <label className="mb-1 block text-sm font-medium text-slate-700">Shift name</label>
                  <input
                    type="text"
                    required
                    value={shiftForm.name}
                    onChange={(e) => setShiftForm((p) => ({ ...p, name: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                </div>
                <div className="md:col-span-1">
                  <label className="mb-1 block text-sm font-medium text-slate-700">Start</label>
                  <div className="flex flex-wrap gap-2">
                    <select
                      value={shiftForm.start.hour}
                      onChange={(e) => setShiftForm((p) => ({ ...p, start: { ...p.start, hour: Number(e.target.value) } }))}
                      className="w-[76px] rounded-lg border border-slate-300 px-2 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                    >
                      {Array.from({ length: 12 }, (_, i) => i + 1).map((h) => (
                        <option key={h} value={h}>
                          {String(h).padStart(2, "0")}
                        </option>
                      ))}
                    </select>
                    <select
                      value={shiftForm.start.minute}
                      onChange={(e) => setShiftForm((p) => ({ ...p, start: { ...p.start, minute: Number(e.target.value) } }))}
                      className="w-[76px] rounded-lg border border-slate-300 px-2 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                    >
                      {Array.from({ length: 12 }, (_, i) => i * 5).map((m) => (
                        <option key={m} value={m}>
                          {String(m).padStart(2, "0")}
                        </option>
                      ))}
                    </select>
                    <select
                      value={shiftForm.start.period}
                      onChange={(e) => setShiftForm((p) => ({ ...p, start: { ...p.start, period: e.target.value as any } }))}
                      className="w-[92px] rounded-lg border border-slate-300 px-2 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                    >
                      <option value="AM">AM</option>
                      <option value="PM">PM</option>
                    </select>
                  </div>
                </div>
                <div className="md:col-span-1">
                  <label className="mb-1 block text-sm font-medium text-slate-700">End</label>
                  <div className="flex flex-wrap gap-2">
                    <select
                      value={shiftForm.end.hour}
                      onChange={(e) => setShiftForm((p) => ({ ...p, end: { ...p.end, hour: Number(e.target.value) } }))}
                      className="w-[76px] rounded-lg border border-slate-300 px-2 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                    >
                      {Array.from({ length: 12 }, (_, i) => i + 1).map((h) => (
                        <option key={h} value={h}>
                          {String(h).padStart(2, "0")}
                        </option>
                      ))}
                    </select>
                    <select
                      value={shiftForm.end.minute}
                      onChange={(e) => setShiftForm((p) => ({ ...p, end: { ...p.end, minute: Number(e.target.value) } }))}
                      className="w-[76px] rounded-lg border border-slate-300 px-2 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                    >
                      {Array.from({ length: 12 }, (_, i) => i * 5).map((m) => (
                        <option key={m} value={m}>
                          {String(m).padStart(2, "0")}
                        </option>
                      ))}
                    </select>
                    <select
                      value={shiftForm.end.period}
                      onChange={(e) => setShiftForm((p) => ({ ...p, end: { ...p.end, period: e.target.value as any } }))}
                      className="w-[92px] rounded-lg border border-slate-300 px-2 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                    >
                      <option value="AM">AM</option>
                      <option value="PM">PM</option>
                    </select>
                  </div>
                </div>
                <div className="md:col-span-4 flex flex-wrap items-center justify-between gap-2">
                  <label className="flex items-center gap-2 text-sm text-slate-700">
                    <input
                      type="checkbox"
                      checked={shiftForm.isNightShift}
                      onChange={(e) => setShiftForm((p) => ({ ...p, isNightShift: e.target.checked }))}
                    />
                    Night shift
                  </label>
                  <div className="flex gap-2">
                    {shiftForm.id && (
                      <button
                        type="button"
                        className="btn btn-outline"
                        onClick={() =>
                          setShiftForm({
                            id: "",
                            name: "",
                            start: { hour: 9, minute: 0, period: "AM" },
                            end: { hour: 6, minute: 0, period: "PM" },
                            isNightShift: false,
                          })
                        }
                        disabled={moduleSaving}
                      >
                        Cancel edit
                      </button>
                    )}
                    <button type="submit" className="btn btn-primary" disabled={moduleSaving}>
                      {moduleSaving ? "Saving..." : shiftForm.id ? "Update shift" : "Add shift"}
                    </button>
                  </div>
                </div>
              </form>
            </div>
          </div>
        </div>
      )}

      {isOrgDialogOpen && canManage && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <button type="button" className="absolute inset-0 bg-black/40" onClick={() => setIsOrgDialogOpen(false)} />
          <div className="relative z-10 w-full max-w-5xl rounded-xl border border-slate-200 bg-white shadow-xl">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-5 py-4">
              <div>
                <h2 className="text-lg font-semibold text-slate-900">Divisions & Departments</h2>
                <p className="text-sm text-slate-500">
                  {orgDialogMode === "division" ? "Add or edit a division." : "Add or edit a department."}
                </p>
              </div>
              <button type="button" className="btn btn-outline" onClick={() => setIsOrgDialogOpen(false)}>
                Close
              </button>
            </div>
            <div className="max-h-[75vh] overflow-y-auto p-5 space-y-4">
              {moduleError && <p className="text-sm text-red-600">{moduleError}</p>}
              {orgDialogMode === "division" ? (
                <form onSubmit={saveDivision} className="card space-y-3">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <h3 className="text-sm font-semibold text-slate-900">{divisionForm.id ? "Edit division" : "Add division"}</h3>
                    <button type="button" className="btn btn-outline" onClick={() => setIsOrgDialogOpen(false)} disabled={moduleSaving}>
                      Cancel
                    </button>
                  </div>
                  <input
                    type="text"
                    placeholder="Division name"
                    required
                    value={divisionForm.name}
                    onChange={(e) => setDivisionForm((p) => ({ ...p, name: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                  <input
                    type="text"
                    placeholder="Description (optional)"
                    value={divisionForm.description}
                    onChange={(e) => setDivisionForm((p) => ({ ...p, description: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                  <button type="submit" className="btn btn-primary" disabled={moduleSaving}>
                    {moduleSaving ? "Saving..." : divisionForm.id ? "Update" : "Add"}
                  </button>
                </form>
              ) : (
                <form onSubmit={saveDepartment} className="card space-y-3">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <h3 className="text-sm font-semibold text-slate-900">{departmentForm.id ? "Edit department" : "Add department"}</h3>
                    <button type="button" className="btn btn-outline" onClick={() => setIsOrgDialogOpen(false)} disabled={moduleSaving}>
                      Cancel
                    </button>
                  </div>
                  <input
                    type="text"
                    placeholder="Department name"
                    required
                    value={departmentForm.name}
                    onChange={(e) => setDepartmentForm((p) => ({ ...p, name: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                  <select
                    value={departmentForm.divisionId}
                    onChange={(e) => setDepartmentForm((p) => ({ ...p, divisionId: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  >
                    <option value="">No division</option>
                    {divisions.map((d) => (
                      <option key={d.id} value={d.id}>
                        {d.name}
                      </option>
                    ))}
                  </select>
                  <input
                    type="text"
                    placeholder="Description (optional)"
                    value={departmentForm.description}
                    onChange={(e) => setDepartmentForm((p) => ({ ...p, description: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                  <button type="submit" className="btn btn-primary" disabled={moduleSaving}>
                    {moduleSaving ? "Saving..." : departmentForm.id ? "Update" : "Add"}
                  </button>
                </form>
              )}
            </div>
          </div>
        </div>
      )}

      {isDesignationsDialogOpen && canManage && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <button type="button" className="absolute inset-0 bg-black/40" onClick={() => setIsDesignationsDialogOpen(false)} />
          <div className="relative z-10 w-full max-w-4xl rounded-xl border border-slate-200 bg-white shadow-xl">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-5 py-4">
              <div>
                <h2 className="text-lg font-semibold text-slate-900">Designations</h2>
                <p className="text-sm text-slate-500">Add and edit designations for this company.</p>
              </div>
              <button type="button" className="btn btn-outline" onClick={() => setIsDesignationsDialogOpen(false)}>
                Close
              </button>
            </div>
            <div className="max-h-[75vh] overflow-y-auto p-5 space-y-4">
              {moduleError && <p className="text-sm text-red-600">{moduleError}</p>}
              <form onSubmit={saveDesignation} className="card grid grid-cols-1 gap-4 md:grid-cols-4">
                <div className="md:col-span-3">
                  <label className="mb-1 block text-sm font-medium text-slate-700">Title</label>
                  <input
                    type="text"
                    required
                    value={designationForm.title}
                    onChange={(e) => setDesignationForm((p) => ({ ...p, title: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                </div>
                <div className="md:col-span-1">
                  <label className="mb-1 block text-sm font-medium text-slate-700">Level</label>
                  <input
                    type="number"
                    value={designationForm.level}
                    onChange={(e) => setDesignationForm((p) => ({ ...p, level: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                </div>
                <div className="md:col-span-4 flex justify-between">
                  <div />
                  <div className="flex gap-2">
                    {designationForm.id && (
                      <button type="button" className="btn btn-outline" onClick={() => setDesignationForm({ id: "", title: "", level: "" })}>
                        Cancel edit
                      </button>
                    )}
                    <button type="submit" className="btn btn-primary" disabled={moduleSaving}>
                      {moduleSaving ? "Saving..." : designationForm.id ? "Update" : "Add"}
                    </button>
                  </div>
                </div>
              </form>
            </div>
          </div>
        </div>
      )}

      {isRolesDialogOpen && canManage && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <button type="button" className="absolute inset-0 bg-black/40" onClick={() => setIsRolesDialogOpen(false)} />
          <div className="relative z-10 w-full max-w-4xl rounded-xl border border-slate-200 bg-white shadow-xl">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-5 py-4">
              <div>
                <h2 className="text-lg font-semibold text-slate-900">Role management</h2>
                <p className="text-sm text-slate-500">Add and edit roles for this company.</p>
              </div>
              <button type="button" className="btn btn-outline" onClick={() => setIsRolesDialogOpen(false)}>
                Close
              </button>
            </div>
            <div className="max-h-[75vh] overflow-y-auto p-5 space-y-4">
              {moduleError && <p className="text-sm text-red-600">{moduleError}</p>}
              <form onSubmit={saveRole} className="card grid grid-cols-1 gap-4 md:grid-cols-4">
                <div className="md:col-span-1">
                  <label className="mb-1 block text-sm font-medium text-slate-700">User role</label>
                  <select
                    value={roleForm.roleKey}
                    disabled={Boolean(roleForm.id)}
                    onChange={(e) => setRoleForm((p) => ({ ...p, roleKey: e.target.value as AppRole }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500 disabled:bg-slate-50"
                  >
                    <option value="employee">Employee</option>
                    <option value="admin">Admin</option>
                  </select>
                  {roleForm.id ? (
                    <p className="mt-1 text-xs text-slate-500">Role type cannot be changed after creation.</p>
                  ) : null}
                </div>
                <div className="md:col-span-2">
                  <label className="mb-1 block text-sm font-medium text-slate-700">Display name</label>
                  <input
                    type="text"
                    required
                    value={roleForm.name}
                    onChange={(e) => setRoleForm((p) => ({ ...p, name: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                </div>
                <div className="md:col-span-1">
                  <label className="mb-1 block text-sm font-medium text-slate-700">Default</label>
                  <label className="flex items-center gap-2 text-sm text-slate-700 mt-2">
                    <input
                      type="checkbox"
                      checked={roleForm.isDefault}
                      onChange={(e) => setRoleForm((p) => ({ ...p, isDefault: e.target.checked }))}
                    />
                    Is default
                  </label>
                </div>
                <div className="md:col-span-4">
                  <label className="mb-1 block text-sm font-medium text-slate-700">Description (optional)</label>
                  <input
                    type="text"
                    value={roleForm.description}
                    onChange={(e) => setRoleForm((p) => ({ ...p, description: e.target.value }))}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                  />
                </div>
                <div className="md:col-span-4 flex justify-between">
                  <div />
                  <div className="flex gap-2">
                    {roleForm.id && (
                      <button
                        type="button"
                        className="btn btn-outline"
                        onClick={() => setRoleForm({ id: "", roleKey: "employee", name: "", description: "", isDefault: false })}
                      >
                        Cancel edit
                      </button>
                    )}
                    <button type="submit" className="btn btn-primary" disabled={moduleSaving}>
                      {moduleSaving ? "Saving..." : roleForm.id ? "Update" : "Add"}
                    </button>
                  </div>
                </div>
              </form>
            </div>
          </div>
        </div>
      )}
    </section>
  );
}
