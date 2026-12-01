/**
 * Transfer Location — CG Transfer Qty is typed as a total and split across the
 * barcode rows (card t_0befe849).
 *
 * The helpers are evaluated from the REAL SFC source, so this fails when the
 * behaviour regresses, not just when a string disappears. It covers the five
 * scenarios the card names:
 *
 *   1. type 2 on remaining [3,1]  -> rows [2,0], never above a row's remaining
 *   2. type above capacity       -> clamped to sum(remaining) + notification
 *   3. edit a barcode row        -> the total follows (two-way sync)
 *   4. loc transfer              -> passthrough, no barcode rows
 *   5. YES disabled              -> zero-total barcode item or blocked row
 *
 * Run: node tribinapp/tests/transferQtyAlloc.test.mjs
 */

import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { dirname, join, resolve } from "node:path";

const here = dirname(fileURLToPath(import.meta.url));
const SFC = resolve(
  process.argv[2] ||
    join(here, "..", "src/pages/warehouse/transferLocation/transferConfirmation.vue")
);
const source = readFileSync(SFC, "utf8");

const failures = [];
let passed = 0;
function check(name, fn) {
  try {
    fn();
    passed += 1;
    console.log(`  ok   ${name}`);
  } catch (e) {
    failures.push([name, e]);
    console.log(`  FAIL ${name}\n       ${e.message}`);
  }
}

// Pull a region of the <script setup> out of the SFC and hand it to a factory so
// the assertions run against the shipped code, not a copy of it.
function slice(fromMarker, toMarker) {
  const start = source.indexOf(fromMarker);
  const end = source.indexOf(toMarker);
  assert.ok(start !== -1, `missing source marker: ${fromMarker}`);
  assert.ok(end > start, `missing source marker: ${toMarker}`);
  return source.slice(start, end);
}

function loadHelpers() {
  const body = slice(
    "// A cross-CG move is driven by the per-barcode quantities",
    "// Keep the item's QTY"
  );
  // `isCgTransfer` is a computed ref in the SFC; a plain { value } stands in.
  const isCgTransfer = { value: true };
  const $q = { notify: (n) => ($q.notices ||= []).push(n.message) };
  const f = new Function(
    "isCgTransfer",
    "$q",
    `${body}\nreturn { isBarcodeDriven, barcodeTotal, barcodeCapacity, allocateBarcodes, qtyDisplay, onQtyInput };`
  );
  const helpers = f(isCgTransfer, $q);
  return { ...helpers, isCgTransfer, $q };
}

function loadSync() {
  const body = slice("// Keep the item's QTY", "// A barcode scanner types");
  const dataTRF = { value: { ITMCD: [] } };
  const reg = {};
  const watch = (g, cb) => {
    reg.getter = g;
    reg.cb = cb;
  };
  const f = new Function(
    "dataTRF",
    "watch",
    "isBarcodeDriven",
    "barcodeTotal",
    `${body}`
  );
  const helpers = loadHelpers();
  f(dataTRF, watch, helpers.isBarcodeDriven, helpers.barcodeTotal);
  const run = () => {
    reg.getter();
    reg.cb();
  };
  return { dataTRF, run };
}

function loadGate() {
  const body = slice("const anyQtyZero = computed(", "const buildConflictRows");
  const dataTRF = { value: { ITMCD: [] } };
  const blocked = { value: [] };
  const computed = (fn) => ({ get value() { return fn(); } });
  const helpers = loadHelpers();
  const f = new Function(
    "computed",
    "dataTRF",
    "blocked",
    "isBarcodeDriven",
    "barcodeTotal",
    `${body}\nreturn { anyQtyZero, missingQty, canSubmit };`
  );
  return {
    dataTRF,
    blocked,
    ...f(computed, dataTRF, blocked, helpers.isBarcodeDriven, helpers.barcodeTotal),
  };
}

const mk = (rem, name = "CM-185-003") => ({
  MITM_ITMNM: name,
  QTY: 0,
  BARCODES: rem.map((r, i) => ({ barcode: `BC${i}`, remaining: r, qty: 0 })),
});
const q = (itm) => itm.BARCODES.map((b) => b.qty);

console.log(`transferConfirmation Transfer Qty — ${SFC}`);

check("scenario 1: typing 2 on remaining [3,1] fills rows [2,0]", () => {
  const { onQtyInput } = loadHelpers();
  const itm = mk([3, 1]);
  onQtyInput(itm, "2");
  assert.deepEqual(q(itm), [2, 0]);
  assert.strictEqual(itm.QTY, 2);
  assert.ok(q(itm)[0] <= 3, "row 1 must never exceed its remaining");
});

check("scenario 1b: a total spills in display order across a row that is empty", () => {
  const { onQtyInput } = loadHelpers();
  const itm = mk([0, 4]);
  onQtyInput(itm, "3");
  assert.deepEqual(q(itm), [0, 3]);
});

check("scenario 1c: retyping a smaller total clears the leftover rows", () => {
  const { onQtyInput } = loadHelpers();
  const itm = mk([3, 3]);
  onQtyInput(itm, "6");
  assert.deepEqual(q(itm), [3, 3]);
  onQtyInput(itm, "1");
  assert.deepEqual(q(itm), [1, 0]);
});

check("scenario 1d: 4-barcode item (CM-185-003 shape) splits in order", () => {
  const { onQtyInput } = loadHelpers();
  const itm = mk([2, 2, 2, 2]);
  onQtyInput(itm, "5");
  assert.deepEqual(q(itm), [2, 2, 1, 0]);
});

check("scenario 2: above capacity is clamped and reported", () => {
  const { onQtyInput, $q } = loadHelpers();
  $q.notices = [];
  const itm = mk([3, 1]);
  onQtyInput(itm, "9");
  assert.strictEqual(itm.QTY, 4, "field must show only what can be supplied");
  assert.deepEqual(q(itm), [3, 1]);
  assert.deepEqual($q.notices, ["Maksimal 4 untuk CM-185-003"]);
});

check("scenario 2b: non-numeric and negative input become 0 and reset the rows", () => {
  const { onQtyInput } = loadHelpers();
  const itm = mk([3, 1]);
  onQtyInput(itm, "1");
  onQtyInput(itm, "-5");
  assert.strictEqual(itm.QTY, 0);
  assert.deepEqual(q(itm), [0, 0]);
});

check("scenario 3: editing a barcode row moves the total", () => {
  const { dataTRF, run } = loadSync();
  const itm = mk([3, 1]);
  dataTRF.value.ITMCD = [itm];
  itm.BARCODES[0].qty = 1;
  itm.BARCODES[1].qty = 1;
  run();
  assert.strictEqual(itm.QTY, 2, "the sent QTY must equal the barcode rows");
});

check("scenario 4: a loc item passes the typed value straight through", () => {
  const { onQtyInput, isCgTransfer } = loadHelpers();
  isCgTransfer.value = false;
  const itm = { MITM_ITMNM: "X", QTY: 0, BARCODES: [] };
  onQtyInput(itm, "7");
  assert.strictEqual(itm.QTY, "7");
  assert.deepEqual(itm.BARCODES, []);
});

check("scenario 5: a barcode item at 0 keeps YES disabled", () => {
  const gate = loadGate();
  gate.dataTRF.value.ITMCD = [mk([3, 1])];
  assert.strictEqual(gate.missingQty.value.length, 1);
  assert.strictEqual(gate.canSubmit.value, false);
});

check("scenario 5b: filled quantity enables YES, a blocked row disables it", () => {
  const gate = loadGate();
  const itm = mk([3, 1]);
  itm.BARCODES[0].qty = 2;
  itm.QTY = 2;
  gate.dataTRF.value.ITMCD = [itm];
  assert.strictEqual(gate.missingQty.value.length, 0);
  assert.strictEqual(gate.canSubmit.value, true);

  gate.blocked.value = [{ item_code: "CM-185-003", reason: "no barcoded stock" }];
  assert.strictEqual(gate.canSubmit.value, false);
});

check("the field is typeable and the label no longer claims a read-only sum", () => {
  const input = source.match(/<q-input[\s\S]*?@update:model-value="\(v\) => onQtyInput\(itm, v\)"[\s\S]*?\/>/);
  assert.ok(input, "the Transfer Qty input is missing");
  assert.doesNotMatch(input[0], /:disable/, "the total field must stay editable on CG");
  assert.doesNotMatch(source, /sum of barcodes/, "the label must not claim a read-only sum");
});

console.log(`\n${passed} passed, ${failures.length} failed`);
if (failures.length) process.exit(1);
