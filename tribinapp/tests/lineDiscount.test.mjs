/**
 * Tests for the quotation line-discount state machine.
 *
 * Run with:  node tribinapp/tests/lineDiscount.test.mjs
 * Exits 0 on all-pass, 1 on any failure. No framework, no network, no DB.
 *
 * Every assertion is written so it FAILS on the bug it describes rather than
 * merely exercising the code: the negative cases (empty box, junk text, an
 * absent key meaning "no override") are the ones that matter, because each one
 * would otherwise silently re-apply a discount the user removed.
 */

import assert from "node:assert/strict";

import {
  DISC_STATE,
  applyResolved,
  clearDiscount,
  createLineDiscount,
  discStateView,
  fromStoredRow,
  isInvalid,
  netOf,
  onBlur,
  parseStoredParts,
  payloadFor,
  revertToResolved,
  setOverride,
} from "../src/pages/transaction/sales/quotation/lineDiscount.mjs";

let passed = 0;
const failures = [];

function test(name, fn) {
  try {
    fn();
    passed += 1;
    console.log(`  ok   ${name}`);
  } catch (e) {
    failures.push([name, e]);
    console.log(`  FAIL ${name}\n       ${e.message}`);
  }
}

const resolvedLine = (amount, gross = 1000000, parts = []) =>
  applyResolved(createLineDiscount(), { amount, parts, gross, source: "engine" });

console.log("lineDiscount state machine");

// --------------------------------------------------------------- auto-apply
test("a line with no decision submits nothing, so the backend snapshots it", () => {
  const d = resolvedLine(50000);
  assert.equal(d.state, DISC_STATE.RESOLVED);
  // The whole point: an ABSENT discamt key is what makes the backend resolve.
  // Sending 0 here would clear every auto-applied discount in the company.
  assert.deepEqual(payloadFor(d), {});
});

test("the resolved figure is what the box shows and what the line carries", () => {
  const d = resolvedLine(50000);
  assert.equal(d.amount, 50000);
  assert.equal(d.input, "50000");
});

// ------------------------------------------------------------------ override
test("typing a figure marks the line overridden and recomputes the net", () => {
  const d = setOverride(resolvedLine(50000), "75000", 1000000);
  assert.equal(d.state, DISC_STATE.OVERRIDDEN);
  assert.equal(d.amount, 75000);
  // net = (price x qty) - discount, immediately, with no reload
  assert.equal(netOf(d, 500000, 2), 925000);
});

test("an override is submitted so the backend snapshots exactly what was confirmed", () => {
  const d = setOverride(resolvedLine(50000), "75000", 1000000);
  assert.deepEqual(payloadFor(d), { discamt: 75000 });
});

test("an override larger than the resolved figure still sends the override", () => {
  const d = setOverride(resolvedLine(50000), "120000", 1000000);
  assert.equal(d.amount, 120000);
  assert.deepEqual(payloadFor(d), { discamt: 120000 });
});

test("typing zero is the same statement as clearing", () => {
  const d = setOverride(resolvedLine(50000), "0", 1000000);
  assert.equal(d.state, DISC_STATE.CLEARED);
  assert.equal(d.amount, 0);
  assert.deepEqual(payloadFor(d), { discamt: 0 });
});

test("thousands separators are accepted, not silently read as a small number", () => {
  const d = setOverride(resolvedLine(50000), "1,250,000", 5000000);
  assert.equal(d.amount, 1250000);
  assert.equal(d.error, "");
});

test("a partial decimal is applied at 2dp", () => {
  const d = setOverride(resolvedLine(0), "123.456", 1000000);
  assert.equal(d.amount, 123.46);
});

// ---------------------------------------------------------------- clear / rev
test("clearing submits 0, never an absent key", () => {
  const d = clearDiscount(resolvedLine(50000));
  assert.equal(d.state, DISC_STATE.CLEARED);
  assert.deepEqual(payloadFor(d), { discamt: 0 });
});

test("clear is not the same as never-had-a-discount: 0 is sent, not omitted", () => {
  const cleared = payloadFor(clearDiscount(resolvedLine(50000)));
  const untouched = payloadFor(resolvedLine(50000));
  assert.notDeepEqual(cleared, untouched);
});

test("revert restores the resolved figure from the override", () => {
  const d = revertToResolved(setOverride(resolvedLine(50000), "75000", 1000000));
  assert.equal(d.state, DISC_STATE.RESOLVED);
  assert.equal(d.amount, 50000);
  assert.equal(d.input, "50000");
  assert.deepEqual(payloadFor(d), {});
});

test("revert restores the resolved figure from the cleared state", () => {
  const d = revertToResolved(clearDiscount(resolvedLine(50000)));
  assert.equal(d.state, DISC_STATE.RESOLVED);
  assert.equal(d.amount, 50000);
  assert.deepEqual(payloadFor(d), {});
});

test("clearing a line that never had a discount still sends an explicit 0", () => {
  // Otherwise the backend would recompute one on save and the line the user
  // emptied would come back with a discount on the printed document.
  const d = clearDiscount(resolvedLine(0));
  assert.deepEqual(payloadFor(d), { discamt: 0 });
});

// ------------------------------------------------------------ state features
test("the three states are visibly distinct", () => {
  const labels = [
    discStateView(resolvedLine(1)).label,
    discStateView(setOverride(resolvedLine(1), "2", 100)).label,
    discStateView(clearDiscount(resolvedLine(1))).label,
  ];
  assert.equal(new Set(labels).size, 3, `labels must differ, got ${labels.join("/")}`);
  const colors = [
    discStateView(resolvedLine(1)).color,
    discStateView(setOverride(resolvedLine(1), "2", 100)).color,
    discStateView(clearDiscount(resolvedLine(1))).color,
  ];
  assert.equal(new Set(colors).size, 3, `colors must differ, got ${colors.join("/")}`);
});

// ------------------------------------------------------------------ bad input
test("junk text is flagged and does NOT silently apply as 0", () => {
  const d = setOverride(resolvedLine(50000), "abc", 1000000);
  assert.ok(d.error, "expected an error");
  assert.equal(d.amount, 50000, "the applied figure must not move to 0 on junk");
  assert.equal(isInvalid(d, 500000, 2), true);
});

test("a negative amount is rejected", () => {
  const d = setOverride(resolvedLine(50000), "-5", 1000000);
  assert.ok(d.error);
  assert.equal(d.amount, 50000);
});

test("a discount above the line gross is rejected", () => {
  const d = setOverride(resolvedLine(0), "1000001", 1000000);
  assert.ok(d.error);
  assert.equal(isInvalid(d, 500000, 2), true);
  assert.equal(isInvalid(setOverride(resolvedLine(0), "1000000", 1000000), 500000, 2), false);
});

test("an empty box mid-edit leaves the applied figure alone", () => {
  const d = setOverride(resolvedLine(50000), "", 1000000);
  assert.equal(d.input, "");
  assert.equal(d.amount, 50000, "an empty box must not read as a 0 override");
  assert.equal(d.state, DISC_STATE.RESOLVED);
});

test("an abandoned empty box reverts to auto on blur", () => {
  const d = onBlur(setOverride(resolvedLine(50000), "", 1000000));
  assert.equal(d.state, DISC_STATE.RESOLVED);
  assert.equal(d.amount, 50000);
  assert.deepEqual(payloadFor(d), {});
});

// --------------------------------------------------------- resolve vs stored
test("a user decision survives a later resolve, and picks up the new baseline", () => {
  const d = setOverride(resolvedLine(50000), "75000", 1000000);
  const after = applyResolved(d, { amount: 90000, parts: [], gross: 1000000, source: "engine" });
  assert.equal(after.state, DISC_STATE.OVERRIDDEN, "the override must not be discarded");
  assert.equal(after.amount, 75000);
  // Reverting after the refresh must restore the CURRENT resolved figure.
  assert.equal(revertToResolved(after).amount, 90000);
});

test("a stored snapshot is re-declared on re-save, not silently re-resolved", () => {
  const d = fromStoredRow({
    TQUODETA_PRC: 250000,
    TQUODETA_ITMQT: 4,
    TQUODETA_DISCAMT: 100000,
    TQUODETA_DISCDETAIL: JSON.stringify([
      { code: "D1", src: "CUS", type: "PERCENT", value: 10, amount: 100000 },
    ]),
  });
  assert.equal(d.state, DISC_STATE.RESOLVED);
  assert.equal(d.amount, 100000);
  assert.equal(d.source, "stored");
  assert.equal(d.parts.length, 1);
  // The re-save must re-send the stored figure: saveAPI reads an absent key as
  // "resolve it yourself", so omitting it would let a later master-rate edit
  // silently replace the negotiated 100,000 (defect t_fb555c8d).
  assert.deepEqual(payloadFor(d), { discamt: 100000 });
});

test("a legacy row with NULL DISCAMT reads as 0, not as a cleared line", () => {
  const d = fromStoredRow({
    TQUODETA_PRC: 1000,
    TQUODETA_ITMQT: 1,
    TQUODETA_DISCAMT: null,
    TQUODETA_DISCDETAIL: null,
  });
  assert.equal(d.amount, 0);
  // NULL means "never computed" -> the line must stay on Auto, so the backend
  // resolves it on the next save.
  assert.equal(d.state, DISC_STATE.RESOLVED);
  assert.equal(d.parts.length, 0);
  assert.deepEqual(payloadFor(d), {});
});

test("a stored 0 (cleared line) reopens as CLEARED and re-saves an explicit 0", () => {
  // The data-loss case: if this reopened as RESOLVED the next save would send no
  // discamt, the backend would re-resolve, and a discount the user removed would
  // reappear on the printed quotation.
  const d = fromStoredRow({
    TQUODETA_PRC: 1000,
    TQUODETA_ITMQT: 1,
    TQUODETA_DISCAMT: 0,
    TQUODETA_DISCDETAIL: null,
  });
  assert.equal(d.state, DISC_STATE.CLEARED);
  assert.equal(d.amount, 0);
  assert.deepEqual(payloadFor(d), { discamt: 0 });
});

test("NULL and 0 are distinguishable on reopen", () => {
  const legacy = fromStoredRow({ TQUODETA_PRC: 10, TQUODETA_ITMQT: 1, TQUODETA_DISCAMT: null });
  const cleared = fromStoredRow({ TQUODETA_PRC: 10, TQUODETA_ITMQT: 1, TQUODETA_DISCAMT: 0 });
  assert.notEqual(legacy.state, cleared.state);
  assert.notDeepEqual(payloadFor(legacy), payloadFor(cleared));
});

test("a string '0' off the wire is treated as a computed zero, not as legacy", () => {
  const d = fromStoredRow({ TQUODETA_PRC: 10, TQUODETA_ITMQT: 1, TQUODETA_DISCAMT: "0" });
  assert.equal(d.state, DISC_STATE.CLEARED);
});

test("an empty-string DISCAMT is treated as legacy NULL", () => {
  const d = fromStoredRow({ TQUODETA_PRC: 10, TQUODETA_ITMQT: 1, TQUODETA_DISCAMT: "" });
  assert.equal(d.state, DISC_STATE.RESOLVED);
  assert.deepEqual(payloadFor(d), {});
});

test("junk in the stored detail column does not throw and does not invent parts", () => {
  assert.deepEqual(parseStoredParts("{not json"), []);
  assert.deepEqual(parseStoredParts(null), []);
  assert.deepEqual(parseStoredParts('{"a":1}'), []);
  assert.deepEqual(parseStoredParts("[1,2]"), [1, 2]);
  const d = fromStoredRow({
    TQUODETA_PRC: 10,
    TQUODETA_ITMQT: 1,
    TQUODETA_DISCAMT: 5,
    TQUODETA_DISCDETAIL: "{not json",
  });
  assert.equal(d.amount, 5);
  assert.deepEqual(d.parts, []);
});

// ------------------------------------------------------------------ derived net
test("net is derived, and a cleared line's net equals its gross", () => {
  assert.equal(netOf(clearDiscount(resolvedLine(50000)), 300000, 3), 900000);
});

test("net floors at zero rather than going negative", () => {
  const d = resolvedLine(500000, 400000);
  assert.equal(netOf(d, 200000, 2), 0);
});

test("net follows qty and price changes without touching the discount", () => {
  const d = resolvedLine(50000, 1000000);
  assert.equal(netOf(d, 100000, 1), 50000);
  assert.equal(netOf(d, 100000, 5), 450000);
  assert.equal(d.amount, 50000);
});

console.log(`\n${passed} passed, ${failures.length} failed`);
if (failures.length) {
  console.log("\nfailures:");
  for (const [name, e] of failures) console.log(` - ${name}: ${e.message}`);
  process.exit(1);
}
