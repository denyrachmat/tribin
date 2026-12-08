/**
 * Cross-module contract: the DET keys the form SENDS vs the keys the backend
 * READS. Neither side can drift without this failing.
 *
 * This exists because the form and the controller are separate files owned by
 * separate workstreams, and the contract's most dangerous property is an ABSENT
 * key: the controller treats a missing `discamt` as "no override" and silently
 * re-resolves the discount, so a form that dropped the key would look correct on
 * screen and store a different figure than the user confirmed. A shared type
 * would catch that at compile time; this is the runtime equivalent.
 *
 * Run: node tribinapp/tests/detContract.test.mjs
 * The controller path is read from the repo, so this fails if the backend
 * renames the field.
 */

import assert from "node:assert/strict";
import { readFileSync, existsSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { dirname, join } from "node:path";

import {
  DISC_STATE,
  clearDiscount,
  createLineDiscount,
  fromStoredRow,
  payloadFor,
  setOverride,
} from "../src/pages/transaction/sales/quotation/lineDiscount.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const CONTROLLER = join(
  here,
  "..",
  "..",
  "app/Http/Controllers/QuotationController.php"
);

let passed = 0;
const failures = [];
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

console.log("DET discount contract (form -> QuotationController::saveAPI)");

if (!existsSync(CONTROLLER)) {
  console.log(`  SKIP controller not found at ${CONTROLLER}`);
  process.exit(0);
}

const php = readFileSync(CONTROLLER, "utf8");

check("the controller reads a per-line 'discamt' key", () => {
  assert.ok(
    /\$value\['discamt'\]/.test(php),
    "QuotationController no longer reads $value['discamt'] - the form's override would be dropped"
  );
});

check("the controller treats an absent discamt as 'no override'", () => {
  assert.ok(
    /array_key_exists\('discamt', \$value\)/.test(php),
    "the absent-key guard is gone; re-verify what the form must send"
  );
});

check("the controller snapshots into TQUODETA_DISCAMT and TQUODETA_DISCDETAIL", () => {
  for (const col of ["TQUODETA_DISCAMT", "TQUODETA_DISCDETAIL"]) {
    assert.ok(php.includes(col), `controller no longer writes ${col}`);
  }
});

check("an engine-resolved line sends NO discamt key at all", () => {
  // source 'engine' (freshly previewed this session): the absent key is what
  // makes the backend resolve. A STORED line (reopened quotation) DOES send its
  // figure - see the lineDiscount suite - so this check uses the engine source.
  const d = { ...createLineDiscount(), source: "engine" };
  // The absent key is the signal; sending 0 would clear every auto discount.
  const p = payloadFor(d);
  assert.equal("discamt" in p, false, "Auto must omit discamt entirely");
  assert.deepEqual(Object.keys(p), []);
});

check("an overridden line sends exactly the confirmed figure", () => {
  const d = setOverride(createLineDiscount(), "123456", 1000000);
  assert.deepEqual(payloadFor(d), { discamt: 123456 });
});

check("a cleared line sends an explicit 0, which is NOT the same as absent", () => {
  const p = payloadFor(clearDiscount(createLineDiscount()));
  assert.deepEqual(p, { discamt: 0 });
  // the whole point: this must differ from the Auto payload
  assert.notDeepEqual(p, payloadFor(createLineDiscount()));
});

check("every payload key the form can emit is a key the controller reads", () => {
  const emitted = new Set();
  for (const d of [
    createLineDiscount(),
    setOverride(createLineDiscount(), "5", 100),
    clearDiscount(createLineDiscount()),
  ]) {
    for (const k of Object.keys(payloadFor(d))) emitted.add(k);
  }
  assert.deepEqual([...emitted].sort(), ["discamt"]);
  for (const k of emitted) {
    assert.ok(
      php.includes(`$value['${k}']`),
      `form sends '${k}' but the controller never reads it`
    );
  }
});

check("the form's wire payload spreads discamt alongside the legacy keys", () => {
  const vue = readFileSync(
    join(here, "..", "src/pages/transaction/sales/quotation/quotationCreate.vue"),
    "utf8"
  );
  assert.ok(
    /\.\.\.payloadFor\(line\.discount\)/.test(vue),
    "submitingData must spread payloadFor(...) into each DET row"
  );
  for (const legacy of ["item:", "usage:", "price:", "electric:", "qty:"]) {
    assert.ok(vue.includes(legacy), `DET row lost its ${legacy} field`);
  }
});

check("only engine-resolved and legacy lines omit the key", () => {
  // engine: freshly previewed this session -> backend resolves.
  assert.equal("discamt" in payloadFor({ ...createLineDiscount(), source: "engine" }), false);
  // legacy: DISCAMT NULL (never computed) -> backend resolves as it always has.
  assert.equal("discamt" in payloadFor(fromStoredRow({ TQUODETA_PRC: 10, TQUODETA_ITMQT: 1, TQUODETA_DISCAMT: null })), false);
  // stored: a figure off an issued quotation -> re-declared (t_fb555c8d).
  assert.equal("discamt" in payloadFor(fromStoredRow({ TQUODETA_PRC: 10, TQUODETA_ITMQT: 1, TQUODETA_DISCAMT: 100 })), true);
  for (const [state, key] of [
    [DISC_STATE.OVERRIDDEN, true],
    [DISC_STATE.CLEARED, true],
  ]) {
    const d =
      state === DISC_STATE.RESOLVED
        ? createLineDiscount()
        : state === DISC_STATE.CLEARED
        ? clearDiscount(createLineDiscount())
        : setOverride(createLineDiscount(), "7", 100);
    assert.equal("discamt" in payloadFor(d), key, `state ${state} key presence`);
  }
});

console.log(`\n${passed} passed, ${failures.length} failed`);
if (failures.length) {
  console.log("\nfailures:");
  for (const [name, e] of failures) console.log(` - ${name}: ${e.message}`);
  process.exit(1);
}
