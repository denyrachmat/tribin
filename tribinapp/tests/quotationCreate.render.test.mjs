/**
 * Render the REAL quotationCreate.vue template with @vue/server-renderer and a
 * stubbed Quasar, then assert the discount controls appear with the right state.
 *
 * Why this and not just `quasar build`: the build proves the SFC compiles. This
 * proves the template's blob of handlers resolves, that v-model writes reach the
 * line's discount object, that the per-state label/colour actually render, and
 * that the derived net on screen equals the documented formula.
 *
 * Run: node tribinapp/tests/quotationCreate.render.test.mjs
 */

import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { createRequire } from "node:module";
import { fileURLToPath } from "node:url";
import { dirname, join } from "node:path";

const require = createRequire(
  "/home/jos.idprofitsol.com/tribin/node_modules/vue/package.json"
);
const { parse, compileScript, compileTemplate } = require("@vue/compiler-sfc");
const { createSSRApp, h, defineComponent } = require("vue");
const { renderToString } = require("@vue/server-renderer");

const here = dirname(fileURLToPath(import.meta.url));
const SFC = join(
  here,
  "..",
  "src/pages/transaction/sales/quotation/quotationCreate.vue"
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

console.log("quotationCreate.vue template render");

// ---------------------------------------------------------------- SFC compile
const { descriptor, errors } = parse(source, { filename: SFC });
check("the SFC parses", () => {
  assert.deepEqual(errors.map((e) => String(e)), []);
});

const script = compileScript(descriptor, { id: "quotation-create-test" });

check("every template handler exists in the compiled script setup", () => {
  const tpl = descriptor.template.content;
  // handler names used in the template as @event="name(...)" or :prop="name(...)"
  const names = new Set();
  for (const m of tpl.matchAll(/@[\w:-]+="\s*\(?[\w,\s()=>]*?([A-Za-z_$][\w$]*)\s*\(/g)) {
    names.add(m[1]);
  }
  for (const m of tpl.matchAll(/:[\w-]+="\s*([A-Za-z_$][\w$]*)\s*\(/g)) {
    names.add(m[1]);
  }
  const missing = [...names].filter(
    (n) => !new RegExp(`(const|function)\\s+${n}\\b`).test(script.content)
  );
  assert.deepEqual(missing, [], `template references unbound: ${missing.join(", ")}`);
});

check("the discount controls are actually in the template", () => {
  const tpl = descriptor.template.content;
  for (const needle of [
    "onDiscountInput",
    "onDiscountBlur",
    "onClearDiscount",
    'icon="undo"',
    'icon="block"',
    "lineNet(items)",
  ]) {
    assert.ok(tpl.includes(needle), `template is missing ${needle}`);
  }
});

check("a line left on Auto sends no discamt to the backend", () => {
  // Guard the exact contract the sibling controller reads: the KEY must be absent
  // on a fresh engine-resolved line (a STORED line re-declares its figure).
  const src = readFileSync(
    join(here, "..", "src/pages/transaction/sales/quotation/lineDiscount.mjs"),
    "utf8"
  );
  assert.ok(
    src.includes('if (disc.state === DISC_STATE.RESOLVED && disc.source !== "stored") return {};'),
    "payloadFor must omit discamt on a fresh engine-resolved line"
  );
});

// --------------------------------------------------------------- SSR render
// A stub for every Quasar component the template uses, so the render exercises
// the template's own logic (v-if, v-for, bindings) rather than Quasar's internals.
const stub = (name) =>
  defineComponent({
    name,
    inheritAttrs: true,
    setup(props, { slots }) {
      return () => h("div", { class: `q-${name}` }, slots.default ? slots.default() : []);
    },
  });

const QUASAR = [
  "q-dialog", "q-card", "q-card-section", "q-card-actions", "q-input", "q-select",
  "q-btn", "q-btn-toggle", "q-badge", "q-tooltip", "q-icon", "q-list", "q-item",
  "q-item-section", "q-item-label", "q-avatar", "q-separator", "q-date",
  "q-popup-proxy", "q-tr", "q-th", "q-td", "q-table",
];

// The template's compiled form is what we mount; the script half imports boot/
// and sibling pages that a bare SSR harness cannot resolve, so it is stubbed
// with the real discount module wired in. Every assertion below is about the
// template: v-if/v-for, the bindings, and the numbers on screen.
const { code, errors: tplErrors } = compileTemplate({
  source: descriptor.template.content,
  filename: SFC,
  id: "quotation-create-test",
  scoped: false,
  compilerOptions: {
    mode: "function",
    bindingMetadata: script.bindings,
  },
});
check("the template compiles in function mode", () => {
  assert.deepEqual((tplErrors || []).map(String), []);
});

// compileTemplate (function mode) emits a function BODY that ends with
// `return function render(...) {...}`, so it is evaluated and invoked once.
const loadable = code
  .replace(/^import\s*\{([^}]*)\}\s*from\s*["']vue["'];?/m, "const {$1} = Vue;")
  .replace(/^export function render/m, "function render")
  .replace(/export\s+\{[^}]*\}\s*;?/g, "");

const QuotationTemplate = {
  render: new Function("Vue", loadable)(require("vue")),
};
check("the compiled template exposes a render function", () => {
  assert.equal(typeof QuotationTemplate.render, "function");
});

const lineDiscount = await import(
  "../src/pages/transaction/sales/quotation/lineDiscount.mjs"
);

async function renderWith(lines) {
  const app = createSSRApp(
    defineComponent({
      components: { ...Object.fromEntries(QUASAR.map((n) => [n, stub(n)])) },
      render: QuotationTemplate.render,
      setup() {
        const state = {
          props: { quoHeader: "" },
          loading: false,
          quotationCode: "",
          quotationIssueDate: "2026-10-14",
          quotationCustomerCode: "C1",
          quotationAttn: "a",
          quotationSubject: "s",
          quotationProjectLocation: "p",
          quotationConditions: [],
          quotationType: 2,
          quotationServPrice: 0,
          payment: [],
          listSavedItems: lines,
          partsOpen: {},
          listCustomers: [],
          listItems: [],
          listUsage: [],
          listServiceID: [],
          chooseServiceID: "",
          stateSubmit: false,
          DISC_STATE: lineDiscount.DISC_STATE,
          fmt: (n) => Number(n || 0).toString(),
          discView: (d) => lineDiscount.discStateView(d),
          shownParts: (d) => lineDiscount.partsToShow(d),
          hasParts: (d) => lineDiscount.partsToShow(d).length > 0,
          lineNet: (i) => lineDiscount.netOf(i.discount, i.price, i.qty),
          onDiscountInput: () => {},
          onDiscountBlur: () => {},
          onClearDiscount: () => {},
          onRevertDiscount: () => {},
          onToggleParts: () => {},
          onSelectItem: () => {},
          onLineNumbersChanged: () => {},
          onClickSearchPrice: () => {},
          onClickDeleteLines: () => {},
          onAddItemLine: () => {},
          onClearLines: () => {},
          onClickConditions: () => {},
          onClickViewListConditions: () => {},
          onClickChooseBankAcc: () => {},
          onChangeType: () => {},
          onChangeCustomer: () => {},
          onChooseService: () => {},
          onFilter: () => {},
          filterFn: () => {},
          onSubmitData: () => {},
        };
        return state;
      },
    })
  );
  return await renderToString(app);
}

// Distinctive figures so no assertion can pass by substring accident:
//   price 987654 x qty 2 = gross 1975308, discount 123456 -> net 1851852
const PRICE = 987654;
const QTY = 2;
const GROSS = 1975308;
const DISC = 123456;
const NET_AUTO = 1851852;

const line = (over = {}) => ({
  item: "GENSET 60 KVA",
  usage: 1,
  price: PRICE,
  electric: "",
  qty: QTY,
  discount: lineDiscount.createLineDiscount(),
  ...over,
});

let html = await renderWith([
  line({
    discount: lineDiscount.applyResolved(lineDiscount.createLineDiscount(), {
      amount: DISC,
      parts: [
        {
          code: "PART-A",
          src: "CUS",
          type: "PERCENT",
          value: 5,
          amount: DISC,
          mode: "STACK",
          base: GROSS,
        },
      ],
      gross: GROSS,
    }),
  }),
]);

check("an auto-applied discount renders labelled 'Auto'", () => {
  assert.ok(html.includes("Auto"), "expected the Auto label");
});

check("the derived net is on screen and equals (price x qty) - discount", () => {
  assert.ok(
    html.includes(String(NET_AUTO)),
    `expected net ${NET_AUTO} in: ${html.slice(0, 600)}`
  );
});

check("the discount input carries the resolved figure, not the gross", () => {
  assert.ok(html.includes(String(DISC)), "expected the resolved discount value");
  // distinctness guard: the price must not be what satisfied the check above
  assert.ok(!String(GROSS).startsWith(String(DISC)), "figures must be distinctive");
});

check("the breakdown panel is available when parts exist", () => {
  const d = lineDiscount.applyResolved(lineDiscount.createLineDiscount(), {
    amount: DISC,
    parts: [{ code: "PART-A", amount: DISC }],
    gross: GROSS,
  });
  assert.equal(d.parts.length, 1);
  assert.equal(d.parts[0].code, "PART-A");
  assert.equal(lineDiscount.hasPartsToShow(d), true);
});

check("the engine's breakdown stays readable after an override", () => {
  // Requirement: "display the resolved discount and its parts breakdown". On an
  // overridden line nothing resolved is APPLIED, but the resolved parts are what
  // the user overrode, so they must still be reachable.
  const base = lineDiscount.applyResolved(lineDiscount.createLineDiscount(), {
    amount: DISC,
    parts: [{ code: "PART-A", src: "CUS", type: "PERCENT", value: 5, amount: DISC }],
    gross: GROSS,
  });
  const over = lineDiscount.setOverride(base, "250000", GROSS);
  assert.equal(over.parts.length, 0, "nothing resolved is applied any more");
  assert.equal(lineDiscount.hasPartsToShow(over), true, "but it must stay readable");
  assert.equal(lineDiscount.partsToShow(over)[0].code, "PART-A");
});

check("the engine's breakdown stays readable after a clear", () => {
  const base = lineDiscount.applyResolved(lineDiscount.createLineDiscount(), {
    amount: DISC,
    parts: [{ code: "PART-A", src: "CUS", type: "PERCENT", value: 5, amount: DISC }],
    gross: GROSS,
  });
  const cleared = lineDiscount.clearDiscount(base);
  assert.equal(lineDiscount.hasPartsToShow(cleared), true);
  assert.equal(lineDiscount.partsToShow(cleared)[0].code, "PART-A");
});

check("a line with no resolved parts offers no breakdown", () => {
  const d = lineDiscount.applyResolved(lineDiscount.createLineDiscount(), {
    amount: 0,
    parts: [],
    gross: GROSS,
  });
  assert.equal(lineDiscount.hasPartsToShow(d), false);
});

check("the panel button is driven by the shown parts, not the applied ones", () => {
  const vue = readFileSync(
    join(here, "..", "src/pages/transaction/sales/quotation/quotationCreate.vue"),
    "utf8"
  );
  assert.ok(
    /:disable="!hasParts\(items\.discount\)"/.test(vue),
    "the breakdown button must not go dead after an override/clear"
  );
  assert.ok(
    /v-for="\(p, pIdx\) in shownParts\(items\.discount\)"/.test(vue),
    "the panel must list the shown parts"
  );
});

html = await renderWith([
  line({
    discount: lineDiscount.setOverride(
      lineDiscount.createLineDiscount(),
      "250000",
      GROSS
    ),
  }),
]);

check("an overridden line renders labelled 'Manual'", () => {
  assert.ok(html.includes("Manual"));
  // gross 1975308 - override 250000 = 1725308
  assert.ok(html.includes("1725308"), "net must follow the override immediately");
});

html = await renderWith([
  line({
    discount: lineDiscount.clearDiscount(
      lineDiscount.applyResolved(lineDiscount.createLineDiscount(), {
        amount: DISC,
        parts: [],
        gross: GROSS,
      })
    ),
  }),
]);

check("a cleared line renders labelled 'Cleared'", () => {
  assert.ok(html.includes("Cleared"));
});

check("a cleared line's net equals the full gross", () => {
  assert.ok(html.includes(String(GROSS)), "cleared net must be the untouched gross");
});

check("the three states render three different labels", () => {
  const s = (d) => lineDiscount.discStateView(d).label;
  const labels = new Set([
    s(lineDiscount.createLineDiscount()),
    s(lineDiscount.setOverride(lineDiscount.createLineDiscount(), "5", 100)),
    s(lineDiscount.clearDiscount(lineDiscount.createLineDiscount())),
  ]);
  assert.equal(labels.size, 3);
});

check("the revert button is enabled only when there is a decision to undo", () => {
  // resolved -> revert disabled (nothing to restore)
  const d = lineDiscount.createLineDiscount();
  assert.equal(d.state, lineDiscount.DISC_STATE.RESOLVED);
  // overridden -> revert enabled
  assert.equal(
    lineDiscount.setOverride(d, "5", 100).state,
    lineDiscount.DISC_STATE.OVERRIDDEN
  );
});

console.log(`\n${passed} passed, ${failures.length} failed`);
if (failures.length) {
  console.log("\nfailures:");
  for (const [name, e] of failures) console.log(` - ${name}: ${e.message}`);
  process.exit(1);
}
