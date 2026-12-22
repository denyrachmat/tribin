/**
 * Per-line discount state for the quotation form.
 *
 * Pure functions only - no HTTP, no Vue - so the state machine and the money
 * arithmetic can be exercised by a plain test runner (see lineDiscount.test.mjs).
 * The form owns the network call; this module owns the transitions.
 *
 * THE STATES, and what each one SENDS to saveAPI:
 *
 *   resolved + engine   the engine's figure, freshly computed this session, and
 *                       the user has not touched it. Sends NO discamt key, so the
 *                       backend resolves and snapshots the line itself.
 *   resolved + stored   a figure read back off an ISSUED quotation. Sends
 *                       discamt = that figure, AND the backend keeps the
 *                       snapshot on record anyway: saveAPI treats an absent key
 *                       on a re-save as "keep what is stored", not "re-resolve
 *                       from the live masters". The explicit key is the belt,
 *                       the backend guard is the braces - either alone closes
 *                       the defect; together they survive a caller that drops
 *                       the key (the defect this guards).
 *   overridden          the user typed a different amount. Sends discamt = the
 *                       typed figure; the backend snapshots exactly that.
 *   cleared             the user removed the discount from this line. Sends
 *                       discamt = 0 (never null/absent - an absent key would
 *                       silently re-apply the resolved discount).
 *
 * A legacy row (DISCAMT NULL, never computed) stays resolved + sourceless and
 * omits the key, so the backend resolves it on the next save as it always has.
 *
 * `input` is the single source of truth for what the text box shows. `amount`
 * is the figure that is actually applied to the line. They agree except while
 * the user is mid-edit with an unparseable or empty box.
 */

export const DISC_STATE = {
  RESOLVED: "resolved",
  OVERRIDDEN: "overridden",
  CLEARED: "cleared",
};

/** Money is 18,2 in the database; keep every figure on the wire at 2dp. */
export const round2 = (n) => Math.round((Number(n) + Number.EPSILON) * 100) / 100;

/** The visible state of the discount controls: label, colours, tooltip. */
export const DISC_STATE_VIEW = {
  [DISC_STATE.RESOLVED]: {
    label: "Auto",
    color: "blue",
    textColor: "white",
    hint: "Discount applied automatically from the customer / item-category master.",
  },
  [DISC_STATE.OVERRIDDEN]: {
    label: "Manual",
    color: "orange",
    textColor: "white",
    hint: "This line carries a manual discount. Your figure is what will be saved.",
  },
  [DISC_STATE.CLEARED]: {
    label: "Cleared",
    color: "grey",
    textColor: "white",
    hint: "No discount on this line (0). Saved as an explicit 0, so re-saving cannot re-apply one.",
  },
};

export function discStateView(disc) {
  return DISC_STATE_VIEW[(disc && disc.state) || DISC_STATE.RESOLVED];
}

/** A fresh line: nothing resolved yet, no discount applied. */
export function createLineDiscount() {
  return {
    state: DISC_STATE.RESOLVED,
    input: "0",
    amount: 0,
    parts: [],
    resolved: 0,
    resolvedParts: [],
    resolvedGross: 0,
    // "engine" once the server has answered, "stored" when it came off a saved
    // quotation. Null until either has happened.
    source: null,
    loading: false,
    error: "",
    // Race guard: late answers from a superseded request are dropped.
    reqId: 0,
  };
}

/** Adopt a figure from the server (preview-line) or from the stored snapshot. */
export function applyResolved(disc, { amount, parts, gross, source }) {
  const resolved = round2(amount || 0);
  const next = {
    ...disc,
    resolved,
    resolvedParts: Array.isArray(parts) ? parts : [],
    resolvedGross: round2(gross || 0),
    source: source || disc.source,
    loading: false,
    error: "",
  };

  // A user decision outranks a background refresh: keep the override / clear,
  // only move the baseline underneath it so "revert" restores the current figure.
  if (disc.state === DISC_STATE.OVERRIDDEN || disc.state === DISC_STATE.CLEARED) {
    return next;
  }

  next.state = DISC_STATE.RESOLVED;
  next.amount = resolved;
  next.parts = next.resolvedParts;
  next.input = String(resolved);
  return next;
}

/**
 * Restore the resolved discount, dropping any override. Used by the revert
 * action and when the line's item changes (a manual figure typed for one item
 * must not silently carry over to another).
 */
export function revertToResolved(disc) {
  return {
    ...disc,
    state: DISC_STATE.RESOLVED,
    amount: disc.resolved,
    parts: disc.resolvedParts,
    input: String(disc.resolved),
    error: "",
  };
}

/**
 * Handle a keystroke in the discount box. Recomputes the applied amount
 * immediately so the derived net follows the typing, per the acceptance
 * criterion.
 */
export function setOverride(disc, raw, gross = null) {
  const text = raw === null || raw === undefined ? "" : String(raw);
  const trimmed = text.trim();

  if (trimmed === "") {
    // Transient empty box (backspace / select-all): leave the applied figure
    // alone. onDiscountBlur turns an abandoned empty box into a revert.
    return { ...disc, input: text, error: "" };
  }

  const value = Number(trimmed.replace(/,/g, ""));

  if (!Number.isFinite(value)) {
    return { ...disc, input: text, error: "Discount must be a number." };
  }

  if (value < 0) {
    return { ...disc, input: text, error: "Discount cannot be negative." };
  }

  if (gross !== null && round2(value) > round2(gross)) {
    return {
      ...disc,
      input: text,
      error: `Discount cannot exceed the line gross (${round2(gross)}).`,
    };
  }

  const amount = round2(value);

  // Typing exactly 0 is the same statement as the clear action.
  if (amount === 0) {
    return {
      ...disc,
      state: DISC_STATE.CLEARED,
      input: text,
      amount: 0,
      parts: [],
      error: "",
    };
  }

  return {
    ...disc,
    state: DISC_STATE.OVERRIDDEN,
    input: text,
    amount,
    // The resolved parts no longer describe what is applied; the breakdown panel
    // shows the manual figure and the resolved figure side by side instead.
    parts: [],
    error: "",
  };
}

/** Called when the box loses focus: an emptied box means "go back to auto". */
export function onBlur(disc) {
  if (String(disc.input).trim() === "") {
    return revertToResolved(disc);
  }
  return disc;
}

/** The clear action: no discount on this line, permanently until changed. */
export function clearDiscount(disc) {
  return {
    ...disc,
    state: DISC_STATE.CLEARED,
    input: "0",
    amount: 0,
    parts: [],
    error: "",
  };
}

/** Loading / error flags for the in-flight resolve of one line. */
export function markLoading(disc, loading, reqId = null) {
  return {
    ...disc,
    loading: !!loading,
    reqId: reqId === null ? disc.reqId : reqId,
  };
}

export function markError(disc, message) {
  return { ...disc, loading: false, error: message || "" };
}

/**
 * net = (unit price x qty) - discount. DERIVED, never stored: exactly the
 * formula the backend documents, so the screen and the database cannot drift.
 */
export function netOf(disc, price, qty) {
  const gross = round2((Number(price) || 0) * (Number(qty) || 0));
  const net = round2(gross - (disc ? disc.amount : 0));
  return net < 0 ? 0 : net;
}

/** True when the override cannot be accepted by the backend. */
export function isInvalid(disc, price, qty) {
  if (!disc) return false;
  if (disc.error) return true;
  const gross = round2((Number(price) || 0) * (Number(qty) || 0));
  return round2(disc.amount) > gross;
}

/**
 * The discount fields for one DET row.
 *
 * A freshly resolved ENGINE line sends NOTHING, so the backend computes and
 * snapshots it. Everything else carries an explicit discamt, because absence
 * means "resolve it yourself" to the backend:
 *
 *   - a user decision (override or clear) is the figure the user confirmed;
 *   - a figure that came off a SAVED quotation ("stored") must be re-declared.
 *     The snapshot is immutable when READ back but the user's real loop is to
 *     RE-SAVE the document, and an absent key there re-resolves from the live
 *     masters - which silently replaces a negotiated override, or an
 *     auto-applied figure, with whatever the masters say today.
 */
export function payloadFor(disc) {
  if (!disc) return {};
  if (disc.state === DISC_STATE.RESOLVED && disc.source !== "stored") return {};
  return { discamt: round2(disc.amount) };
}

/** Parse the stored TQUODETA_DISCDETAIL JSON, tolerating null / junk. */
export function parseStoredParts(raw) {
  if (raw === null || raw === undefined || raw === "") return [];
  if (Array.isArray(raw)) return raw;
  try {
    const parsed = JSON.parse(raw);
    return Array.isArray(parsed) ? parsed : [];
  } catch (e) {
    return [];
  }
}

/**
 * The parts breakdown to put on screen for a line.
 *
 * On an overridden / cleared line `parts` is empty (nothing resolved is applied),
 * but the engine's breakdown is still what the salesperson needs to see - it is
 * what they overrode or removed. Showing `resolvedParts` there keeps the
 * requirement "display the resolved discount and its parts breakdown" true in
 * every state, rather than only on an untouched line.
 */
export function partsToShow(disc) {
  if (!disc) return [];
  if (disc.state === DISC_STATE.RESOLVED) return disc.parts;
  return disc.resolvedParts.length ? disc.resolvedParts : disc.parts;
}

/** True when there is any breakdown worth opening the panel for. */
export function hasPartsToShow(disc) {
  return partsToShow(disc).length > 0;
}

/**
 * Build the line's discount state from a saved quotation row.
 *
 * The stored snapshot is shown as-is and NOT re-resolved: a quotation is a
 * printed document, and re-resolving on open would let a master-rate edit
 * rewrite a figure the customer already holds. The figure only moves when the
 * user acts on the line.
 *
 * NULL and 0 are DIFFERENT, and conflating them is a data-loss bug:
 *   NULL  the row predates the feature; no discount was ever computed, so the
 *         line stays on Auto and the backend resolves it on the next save.
 *   0     the discount was computed and is zero - either nothing applied, or
 *         the user cleared it. Treated as CLEARED so re-saving sends an
 *         explicit 0 and cannot resurrect a discount the user removed.
 */
export function fromStoredRow(row) {
  const raw = row ? row.TQUODETA_DISCAMT : null;
  const computed =
    raw !== null && raw !== undefined && raw !== "" ? round2(raw) : null;

  const parts = parseStoredParts(row ? row.TQUODETA_DISCDETAIL : null);

  const d = applyResolved(createLineDiscount(), {
    amount: computed === null ? 0 : computed,
    parts,
    gross: row ? round2((Number(row.TQUODETA_PRC) || 0) * (Number(row.TQUODETA_ITMQT) || 0)) : 0,
    // Only a COMPUTED figure makes the line "stored". A legacy NULL row has no
    // snapshot to re-declare, so it must stay sourceless and keep omitting the
    // key - carrying 'stored' on it would send discamt 0 and freeze every legacy
    // line at zero forever.
    source: computed === null ? null : "stored",
  });

  // A stored 0 is a decision on the record: keep it, do not let the next save
  // re-resolve the line back to the engine's figure.
  if (computed !== null && computed === 0) {
    return {
      ...d,
      state: DISC_STATE.CLEARED,
      input: "0",
      amount: 0,
      parts: [],
    };
  }

  return d;
}
