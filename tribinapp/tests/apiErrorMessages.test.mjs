import assert from "node:assert/strict";
import { messagesFrom422 } from "../src/boot/apiErrorMessages.js";
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { dirname, join } from "node:path";

const here = dirname(fileURLToPath(import.meta.url));
let passed = 0;
const failures = [];
const check = (name, fn) => {
  try {
    fn();
    passed++;
    console.log(`  ok   ${name}`);
  } catch (e) {
    failures.push([name, e]);
    console.log(`  FAIL ${name}\n       ${e.message}`);
  }
};

console.log("api_web 422 message extraction");

// Shape 1: the Re-create SO open-DO guard.
const recreate = {
  message: {
    TSLO_SLOCD: [
      "SO 261/PT/SLO/IV/2026 masih punya DO belum dikonfirmasi: SP-26-0444, SP-26-0282/1. Konfirmasi DO tersebut sebelum Re-create.",
    ],
  },
};
check("message map is reported", () => {
  const m = messagesFrom422(recreate);
  assert.equal(m.length, 1);
  assert.ok(m[0].includes("masih punya DO belum dikonfirmasi: SP-26-0444"));
});

// Shape 2: DeliveryController guards (string message + errors map).
const delivery = { message: "Tidak bisa hapus", errors: { docs: ["a", "b"] } };
check("string message + errors map reports the string once, no duplicates", () => {
  const m = messagesFrom422(delivery);
  assert.deepEqual(m, ["Tidak bisa hapus"]);
});

// Shape 3: Laravel validation (errors map only).
const validation = { errors: { TDLVORD_CUSCD: ["Customer must match the base delivery"] } };
check("errors map alone is reported", () => {
  assert.deepEqual(messagesFrom422(validation), [
    "Customer must match the base delivery",
  ]);
});

check("a string body is reported", () => {
  assert.deepEqual(messagesFrom422("boom"), ["boom"]);
});

check("multi-key maps flatten, blank values dropped, duplicates collapsed", () => {
  const m = messagesFrom422({ message: { A: ["x", "  "], B: ["x", "y"] } });
  assert.deepEqual(m, ["x", "y"]);
});

check("absent/odd payloads yield no throw", () => {
  assert.deepEqual(messagesFrom422(undefined), []);
  assert.deepEqual(messagesFrom422({}), []);
  assert.deepEqual(messagesFrom422({ message: null }), []);
});

// The interceptor must route 422s through this helper, not walk .errors blindly.
check("axios.js 422 branch uses messagesFrom422 and no longer indexes errorss.errors", () => {
  const src = readFileSync(join(here, "..", "src/boot/axios.js"), "utf8");
  assert.ok(src.includes("messagesFrom422(errorss)"));
  assert.ok(!src.includes("Object.keys(errorss.errors)"));
});

console.log(`\n${passed} passed, ${failures.length} failed`);
if (failures.length) {
  for (const [n, e] of failures) console.log(` - ${n}: ${e.message}`);
  process.exit(1);
}
