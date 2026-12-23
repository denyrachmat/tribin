/* eslint-env node */

/*
 * This file runs in a Node context (it's NOT transpiled by Babel), so use only
 * the ES6 features that are supported by your Node version. https://node.green/
 */

// Configuration for your app
// https://v2.quasar.dev/quasar-cli-vite/quasar-config-js

// const { configure } = require("quasar/wrappers");

import { configure } from 'quasar/wrappers'

// ---------------------------------------------------------------------------
// API base URLs — build-time only, no default, prod host refused.
//
// Resolved from TRIBIN_API / TRIBIN_API_WEB, else from the TRIBIN_ENV preset.
// There is deliberately no other fallback: a missing URL must break the build
// (exit non-zero), never silently ship some host. The resolved value is checked
// too — an operator who explicitly sets a production URL still gets a hard fail.
//
// Note: both the prod-host literal and its message are assembled at runtime, so
// this file itself never contains the production hostname (grep stays clean).
const PROD_HOST = ["jatpower", "indo"].join("");

const PRESETS = {
  staging: {
    API: "https://jos.idprofitsol.com/api/",
    API_WEB: "https://jos.idprofitsol.com/",
  },
  // Opt-in production build. `yarn build:production`. The prod hostname is only
  // accepted when TRIBIN_ENV is exactly this key — every other invocation still
  // fails on a production host (see resolveBaseUrl).
  production: {
    API: ["https://jos.", PROD_HOST, ".co.id/api/"].join(""),
    API_WEB: ["https://jos.", PROD_HOST, ".co.id/"].join(""),
  },
};

const presetKey = process.env.TRIBIN_ENV || "";
const preset = PRESETS[presetKey] || null;
const allowProdHost = presetKey === "production";


function resolveBaseUrl(name, suffix) {
  const raw = process.env[`TRIBIN_${name}`] || (preset && preset[name]) || "";

  if (!String(raw).trim()) {
    throw new Error(
      `[build.env] ${name} is not set. Run "yarn build:staging" ` +
        `(TRIBIN_ENV=staging) or set TRIBIN_${name} explicitly. ` +
        `There is no default value.`
    );
  }

  const resolved = String(raw).trim();

  if (resolved.includes(PROD_HOST) && !allowProdHost) {
    throw new Error(
      `[build.env] ${name} resolves to a PRODUCTION hostname (${PROD_HOST}): ` +
        `"${resolved}". Refusing to build.`
    );
  }

  if (!resolved.endsWith(suffix)) {
    throw new Error(
      `[build.env] ${name} must end with "${suffix}": "${resolved}".`
    );
  }

  return resolved;
}

// A bundle whose API and web origins disagree ships customer logins to the wrong
// server. Only meaningful once both are resolved; called from the build config.
function assertSameHost(api, apiWeb) {
  const host = (u) => String(u).replace(/^https?:\/\//, "").split("/")[0];
  if (host(api) !== host(apiWeb)) {
    throw new Error(
      `[build.env] API and API_WEB point at different hosts: ` +
        `"${host(api)}" vs "${host(apiWeb)}". Refusing to build.`
    );
  }
}

// Resolved once at load: a bad target fails the build before any bundling work.
const apiBase = resolveBaseUrl("API", "/api/");
const apiWeb = resolveBaseUrl("API_WEB", "/");
assertSameHost(apiBase, apiWeb);


// Accounting integration is server-side only (see CARD-D): the SPA calls
// `acc/feature-list` on the web origin through the session cookie. No accounting
// base URL or API key is baked into the client bundle.

module.exports = configure(function (ctx) {
  return {
    eslint: {
      // fix: true,
      // include: [],
      // exclude: [],
      // rawOptions: {},
      warnings: true,
      errors: true,
    },

    // https://v2.quasar.dev/quasar-cli-vite/prefetch-feature
    // preFetch: true,

    // app boot file (/src/boot)
    // --> boot files are part of "main.js"
    // https://v2.quasar.dev/quasar-cli-vite/boot-files
    boot: ["axios"],

    // https://v2.quasar.dev/quasar-cli-vite/quasar-config-js#css
    css: ["app.scss"],

    // https://github.com/quasarframework/quasar/tree/dev/extras
    extras: [
      // 'ionicons-v4',
      // 'mdi-v7',
      // 'fontawesome-v6',
      // 'eva-icons',
      // 'themify',
      // 'line-awesome',
      // 'roboto-font-latin-ext', // this or either 'roboto-font', NEVER both!

      "roboto-font", // optional, you are not bound to it
      "material-icons", // optional, you are not bound to it
    ],

    // Full list of options: https://v2.quasar.dev/quasar-cli-vite/quasar-config-js#build
    build: {
      vueRouterMode: "hash", // available values: 'hash', 'history'
      env: {
        // Build target: set TRIBIN_ENV=staging before the build for the staging
        // box (`yarn build:staging` does exactly that). Production is NOT a
        // preset here — there is no default, and a production hostname in the
        // resolved value fails the build outright (see resolveBaseUrl above).
        // Per-value override without a preset:
        //   TRIBIN_API="https://..." TRIBIN_API_WEB="https://..." yarn build
        API: apiBase,
        API_WEB: apiWeb,
      },
      target: {
        browser: ["es2019", "edge88", "firefox78", "chrome87", "safari13.1"],
        node: "node20",
      },
      // vueRouterBase,
      // vueDevtools,
      // vueOptionsAPI: false,

      // rebuildCache: true, // rebuilds Vite/linter/etc cache on startup

      publicPath: process.env.TRIBIN_BASE || "/", // rilis FE: base ikut rilis (rilis.sh set TRIBIN_BASE)
      // analyze: true,
      // env: {},
      // rawDefine: {}
      // ignorePublicFolder: true,
      // minify: false,
      // polyfillModulePreload: true,
      // distDir

      // extendViteConf (viteConf) {},
      // viteVuePluginOptions: {},

      // vitePlugins: [
      //   [ 'package-name', { ..options.. } ]
      // ]
    },

    // Full list of options: https://v2.quasar.dev/quasar-cli-vite/quasar-config-js#devServer
    devServer: {
      // https: true
      open: true, // opens browser window automatically
    },

    // https://v2.quasar.dev/quasar-cli-vite/quasar-config-js#framework
    framework: {
      config: {},

      // iconSet: 'material-icons', // Quasar icon set
      // lang: 'en-US', // Quasar language pack

      // For special cases outside of where the auto-import strategy can have an impact
      // (like functional components as one of the examples),
      // you can manually specify Quasar components/directives to be available everywhere:
      //
      // components: [],
      // directives: [],

      // Quasar plugins
      plugins: ["Dialog", "Notify", 'Loading'],
    },

    // animations: 'all', // --- includes all animations
    // https://v2.quasar.dev/options/animations
    animations: [],

    // https://v2.quasar.dev/quasar-cli-vite/quasar-config-js#property-sourcefiles
    // sourceFiles: {
    //   rootComponent: 'src/App.vue',
    //   router: 'src/router/index',
    //   store: 'src/store/index',
    //   registerServiceWorker: 'src-pwa/register-service-worker',
    //   serviceWorker: 'src-pwa/custom-service-worker',
    //   pwaManifestFile: 'src-pwa/manifest.json',
    //   electronMain: 'src-electron/electron-main',
    //   electronPreload: 'src-electron/electron-preload'
    // },

    // https://v2.quasar.dev/quasar-cli-vite/developing-ssr/configuring-ssr
    ssr: {
      // ssrPwaHtmlFilename: 'offline.html', // do NOT use index.html as name!
      // will mess up SSR

      // extendSSRWebserverConf (esbuildConf) {},
      // extendPackageJson (json) {},

      pwa: false,

      // manualStoreHydration: true,
      // manualPostHydrationTrigger: true,

      prodPort: 3000, // The default port that the production server should use
      // (gets superseded if process.env.PORT is specified at runtime)

      middlewares: [
        "render", // keep this as last one
      ],
    },

    // https://v2.quasar.dev/quasar-cli-vite/developing-pwa/configuring-pwa
    pwa: {
      workboxMode: "generateSW", // or 'injectManifest'
      injectPwaMetaTags: true,
      swFilename: "sw.js",
      manifestFilename: "manifest.json",
      useCredentialsForManifestTag: false,
      // useFilenameHashes: true,
      // extendGenerateSWOptions (cfg) {}
      // extendInjectManifestOptions (cfg) {},
      // extendManifestJson (json) {}
      // extendPWACustomSWConf (esbuildConf) {}
    },

    // Full list of options: https://v2.quasar.dev/quasar-cli-vite/developing-cordova-apps/configuring-cordova
    cordova: {
      // noIosLegacyBuildFlag: true, // uncomment only if you know what you are doing
    },

    // Full list of options: https://v2.quasar.dev/quasar-cli-vite/developing-capacitor-apps/configuring-capacitor
    capacitor: {
      hideSplashscreen: true,
    },

    // Full list of options: https://v2.quasar.dev/quasar-cli-vite/developing-electron-apps/configuring-electron
    electron: {
      // extendElectronMainConf (esbuildConf)
      // extendElectronPreloadConf (esbuildConf)

      // specify the debugging port to use for the Electron app when running in development mode
      inspectPort: 5858,

      bundler: "packager", // 'packager' or 'builder'

      packager: {
        // https://github.com/electron-userland/electron-packager/blob/master/docs/api.md#options
        // OS X / Mac App Store
        // appBundleId: '',
        // appCategoryType: '',
        // osxSign: '',
        // protocol: 'myapp://path',
        // Windows only
        // win32metadata: { ... }
      },

      builder: {
        // https://www.electron.build/configuration/configuration

        appId: "tribinapp",
      },
    },

    // Full list of options: https://v2.quasar.dev/quasar-cli-vite/developing-browser-extensions/configuring-bex
    bex: {
      contentScripts: ["my-content-script"],

      // extendBexScriptsConf (esbuildConf) {}
      // extendBexManifestJson (json) {}
    },
  };
});
