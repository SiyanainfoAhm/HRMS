/** Earned leave that can be encashed at retirement (CIRT rule). */
export const MAX_EARNED_LEAVE_DAYS = 300;

/** Gratuity ceiling (Rs 25 lakh); a typed gratuity above it is allowed but flagged. */
export const GRATUITY_CEILING = 2500000;

/** "" when the typed earned leave is usable, otherwise the message. Decimals allowed (half days), 0..300. */
export function earnedLeaveError(raw: string): string {
  if (raw.trim() === "") return "";
  const n = Number(raw);
  if (!Number.isFinite(n) || n < 0) return "Enter the earned leave days at credit (0 or more).";
  if (n > MAX_EARNED_LEAVE_DAYS) return `At most ${MAX_EARNED_LEAVE_DAYS} days of earned leave can be encashed.`;
  return "";
}

/**
 * Values of the deactivate dialog the user may type over the calculation. Keys are the API's (snake_case);
 * `field` is the matching key of the server's calculation result.
 */
export const EDITABLE_BENEFIT_FIELDS = {
  service_years: { field: "serviceYears", label: "Service years", whole: true, max: 80 },
  service_months: { field: "serviceMonths", label: "Service months", whole: true, max: 11 },
  service_days: { field: "serviceDays", label: "Service days", whole: true, max: 30 },
  gratuity_years: { field: "gratuityYears", label: "Years for gratuity", whole: true, max: 80 },
  last_basic: { field: "lastBasic", label: "Last Basic", whole: false, max: null },
  da_amount: { field: "daAmount", label: "DA", whole: false, max: null },
  gratuity_amount: { field: "gratuityAmount", label: "Gratuity", whole: false, max: null },
  leave_encashment_amount: { field: "leaveEncashmentAmount", label: "Leave encashment", whole: false, max: null },
} as const;

export type EditableBenefitKey = keyof typeof EDITABLE_BENEFIT_FIELDS;
export type BenefitEdits = Partial<Record<EditableBenefitKey, string>>;

/** "" when a typed value is usable, otherwise the message. */
export function benefitEditError(key: EditableBenefitKey, raw: string): string {
  if (raw.trim() === "") return "";
  const spec = EDITABLE_BENEFIT_FIELDS[key];
  const n = Number(raw);
  if (!Number.isFinite(n) || n < 0) return `${spec.label}: enter 0 or more.`;
  if (spec.whole && !Number.isInteger(n)) return `${spec.label}: whole numbers only.`;
  if (spec.max !== null && n > spec.max) return `${spec.label}: at most ${spec.max}.`;
  return "";
}

/** The typed values to send (blank = use the calculation), or null when one is invalid. */
export function benefitOverrides(edits: BenefitEdits): Partial<Record<EditableBenefitKey, number>> | null {
  const out: Partial<Record<EditableBenefitKey, number>> = {};
  for (const [key, raw] of Object.entries(edits) as Array<[EditableBenefitKey, string | undefined]>) {
    if (raw === undefined || raw.trim() === "") continue;
    if (benefitEditError(key, raw)) return null;
    out[key] = Number(raw);
  }
  return out;
}
