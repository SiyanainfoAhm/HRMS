/**
 * Bank Letter paper of the CIRT dot matrix printer (continuous fanfold), for the Excel / PDF letters built in the browser.
 * Mirrors backend/app/Support/PrintPaper.php (which also holds the Paybill paper and is used for the Word letter):
 * change both together.
 */
export const BANK_LETTER_PAPER = {
  widthIn: 10,
  heightIn: 12,
  /** Tractor-hole side margins. */
  marginSideCm: 1.0,
  marginTopBottomCm: 1.2,
} as const;

export const cmToInches = (cm: number): number => Math.round((cm / 2.54) * 10000) / 10000;
export const cmToPoints = (cm: number): number => (cm / 2.54) * 72;
export const inchesToMm = (inches: number): number => Math.round(inches * 25.4);
