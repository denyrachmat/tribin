/**
 * Transfer Location — item search actually filters.
 *
 * Bug (HEAD 8f5c18aa1): the table search box called `getItem()` with no
 * argument, and the dropdown's `@filter` sent `filter.value` (the search box)
 * instead of the text typed into the dropdown. Both paths reloaded the full
 * list. This asserts the typed text reaches `getItem()` as a `like` filter and
 * that the pre-existing IS_ITMCD / STOCK guards stay in the payload.
 *
 * Run: node tribinapp/tests/transferLocItemFilter.test.mjs
 *      node tribinapp/tests/transferLocItemFilter.test.mjs <path-to.vue>
 */

import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { dirname, join, resolve } from "node:path";

const here = dirname(fileURLToPath(import.meta.url));
const DEFAULT_SFC = join(
  here,
  "..",
  "src/pages/warehouse/transferLocation/transferLocIndex.vue"
);
const SFC = process.argv[2] ? resolve(process.argv[2]) : DEFAULT_SFC;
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

console.log(`transferLocIndex item filter — ${SFC}`);

// The one helper that decides what goes to the server. Evaluated from source so
// the check tests behaviour, not the presence of a string.
function loadBuildItemFilter() {
  const m = source.match(
    /const buildItemFilter = \(val\) =>[\s\S]*?\n\s*:\s*\[\];/
  );
  assert.ok(m, "buildItemFilter is missing (typed text cannot reach getItem)");
  const filterCol = { value: "" };
  const fn = new Function(
    "filterCol",
    `${m[0].replace(/^const /, "var ")} return buildItemFilter;`
  )(filterCol);
  return { fn, filterCol };
}

check("empty input sends no filter, so clearing restores the full list", () => {
  const { fn } = loadBuildItemFilter();
  assert.deepEqual(fn(""), []);
  assert.deepEqual(fn(undefined), []);
  assert.deepEqual(fn(null), []);
});

check("typed text is sent as a `like` filter on the chosen column", () => {
  const { fn, filterCol } = loadBuildItemFilter();
  filterCol.value = "MITM_ITMNM";
  assert.deepEqual(fn("GENSET"), [
    { cols: "MITM_ITMNM", param: "like", value: "GENSET" },
  ]);
});

check("no column chosen falls back to MITM_ITMNMREAL, not undefined", () => {
  const { fn } = loadBuildItemFilter();
  assert.deepEqual(fn("GENSET"), [
    { cols: "MITM_ITMNMREAL", param: "like", value: "GENSET" },
  ]);
});

check("the table search box feeds the filter with the search text", () => {
  assert.match(
    source,
    /@update:model-value="onFilterChanged"/,
    "search box must call a handler that reads `filter`"
  );
  const m = source.match(
    /const onFilterChanged = async \(\) => \{[\s\S]*?\n\};/
  );
  assert.ok(m, "onFilterChanged is missing");
  assert.match(
    m[0],
    /getItem\(buildItemFilter\(filter\.value\)\)/,
    "onFilterChanged must pass the search box text"
  );
});

check("the dropdown filters by the text typed into it, not the search box", () => {
  const item = source.match(/if \(fun === "item"\) \{[\s\S]*?\n    \}/);
  assert.ok(item, "the item branch of filterFn is missing");
  assert.match(
    item[0],
    /getItem\(buildItemFilter\(val\)\)/,
    "dropdown must filter by `val`"
  );
  assert.doesNotMatch(
    item[0],
    /filter\.value/,
    "dropdown must not reuse the search box value"
  );
});

check("IS_ITMCD = 1 and STOCK > 0 survive in the request payload", () => {
  const body = source.match(/\.post\("item\/searchItemDyn", \{[\s\S]*?\n    \}\)/);
  assert.ok(body, "the searchItemDyn request is missing");
  assert.match(body[0], /cols: "IS_ITMCD",\s*param: "=",\s*value: 1/);
  assert.match(body[0], /cols: "STOCK",\s*param: ">",\s*value: 0/);
  assert.match(body[0], /\.\.\.col/, "the caller's filter must be appended");
});

console.log(`\n${passed} passed, ${failures.length} failed`);
if (failures.length) process.exit(1);
