/**
 * Exercise the REAL api_web 422 interceptor in tribinapp/src/boot/axios.js.
 *
 * axios.js imports quasar/axios and registers two axios instances, so the file
 * is loaded with those imports stubbed (Notify captured, boot a pass-through)
 * and the error handler of api_web is invoked directly with a 422 response.
 * The body is the exact JSON ReceiveOrderController returns for the open-DO
 * guard, the shape that used to throw inside the interceptor.
 */
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { dirname, join } from "node:path";

const here = dirname(fileURLToPath(import.meta.url));
const root = join(here, "..");
const src = readFileSync(join(root, "src/boot/axios.js"), "utf8");

// strip the module imports; provide stubs in scope
const body = src
  .replace(/^import .*$/gm, "")
  .replace(/export default boot\(/m, "boot(")
  .replace(/^export \{ api, api_web \}/m, "");

const notified = [];
const rejects = [];
function makeAxios() {
  const inst = {
    interceptors: {
      request: { use: () => {} },
      response: { use: (ok, err) => (inst._err = err) },
    },
    get _handler() {
      return inst._err;
    },
  };
  return inst;
}
let webInst;
const axiosStub = {
  create: () => {
    const i = makeAxios();
    webInst = i;
    return i;
  },
};
const Notify = { create: (o) => notified.push(o.message) };
const boot = (fn) => fn;

const fn = new Function(
  "axios", "Notify", "boot", "messagesFrom422", "process",
  `${body}\n; return api_web;`
);
const { messagesFrom422 } = await import("../src/boot/apiErrorMessages.js");
// process must expose env used at module scope
process.env.API = "https://x/api/";
process.env.API_WEB = "https://x/";
const apiWeb = fn(axiosStub, Notify, boot, messagesFrom422, process);

// grab the error interceptor of the LAST created instance that got one
const errHandler = apiWeb._handler;

let passed = 0, failures = 0;
const check = async (name, run) => {
  notified.length = 0;
  try {
    await run();
    passed++;
    console.log(`  ok   ${name}`);
  } catch (e) {
    failures++;
    console.log(`  FAIL ${name}\n       ${e.message}`);
  }
};

const guard = {
  message: {
    TSLO_SLOCD: [
      "SO 261/PT/SLO/IV/2026 masih punya DO belum dikonfirmasi: SP-26-0444, SP-26-0282/1. Konfirmasi DO tersebut sebelum Re-create.",
    ],
  },
};

await check("open-DO guard 422 shows the guard text once", async () => {
  await errHandler({ response: { status: 422, data: guard } }).catch(() => {});
  assert.equal(notified.length, 1, `notified: ${JSON.stringify(notified)}`);
  assert.ok(notified[0].includes("masih punya DO belum dikonfirmasi: SP-26-0444"));
});

await check("string message + errors map notifies once (no duplicate)", async () => {
  await errHandler({
    response: { status: 422, data: { message: "Tidak bisa hapus", errors: { docs: ["a"] } } },
  }).catch(() => {});
  assert.deepEqual(notified, ["Tidak bisa hapus"]);
});

await check("errors-map-only payload shows its message", async () => {
  await errHandler({
    response: { status: 422, data: { errors: { X: ["bad field"] } } },
  }).catch(() => {});
  assert.deepEqual(notified, ["bad field"]);
});

await check("handler never throws (promise rejects, caller .catch survives)", async () => {
  let threw = null;
  await errHandler({ response: { status: 422, data: guard } }).catch((r) => (threw = r));
  assert.ok(threw, "the promise must still reject for the caller");
});

console.log(`\n${passed} passed, ${failures} failed`);
if (failures) process.exit(1);
