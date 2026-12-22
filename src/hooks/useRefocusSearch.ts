"use client";

import { useEffect, useRef } from "react";

/** True when focus is in another field the user may be typing in (so the search must not take it away). */
function focusIsElsewhere(search: HTMLElement): boolean {
  const active = document.activeElement as HTMLElement | null;
  if (!active || active === document.body || active === search) return false;
  if (active.isContentEditable) return true;
  const tag = active.tagName;
  if (tag === "TEXTAREA" || tag === "SELECT") return true;
  if (tag === "INPUT") {
    const type = (active as HTMLInputElement).type;
    return !["button", "submit", "reset", "checkbox", "radio", "file", "image", "range", "color"].includes(type);
  }
  return false;
}

/** A modal / dialog is open: focus belongs there. */
function dialogOpen(): boolean {
  return Boolean(document.querySelector('[role="dialog"], [aria-modal="true"], dialog[open]'));
}

/**
 * Puts the cursor back in a page's search box (at the end of its text) each time the page's data finishes loading:
 * after typing a search, changing a filter or page, or any other refresh. It never takes focus from another field
 * being typed in, and never while a dialog is open. The input is found by its id, so it also works when the page
 * re-renders or remounts the search box during the load.
 */
export function useRefocusSearch(inputId: string, loading: boolean): void {
  const wasLoading = useRef(loading);
  useEffect(() => {
    const finished = wasLoading.current && !loading;
    wasLoading.current = loading;
    if (!finished) return;
    // Let the refreshed rows render first.
    const t = window.setTimeout(() => {
      const el = document.getElementById(inputId) as HTMLInputElement | null;
      if (!el || el.disabled || el.offsetParent === null) return;
      if (focusIsElsewhere(el) || dialogOpen()) return;
      if (document.activeElement !== el) el.focus({ preventScroll: true });
      try {
        const end = el.value.length;
        el.setSelectionRange(end, end);
      } catch {
        // type="search" in some browsers does not support selection ranges.
      }
    }, 0);
    return () => window.clearTimeout(t);
  }, [inputId, loading]);
}
