// Story 116 repair: pre-merge screenshot evidence for the vanilla
// theme. Renders the real theme tokens/components CSS, theme
// toggle script and plugin purchase script with clearly labelled
// sample data (never the live catalogue), clicks the purchase
// flow, and writes screenshots for the CI artifact. Sample data
// cannot prove the real catalogue: post-deploy test2 smoke, QA
// and Sohail's phone check remain required after any merge.
import { copyFileSync, mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..");
const OUT = join(ROOT, "test-results", "preview-screenshots");
mkdirSync(OUT, { recursive: true });
const read = (rel) => readFileSync(join(ROOT, rel), "utf8");
copyFileSync(join(ROOT, "wp-content/themes/chilly-vanilla/assets/hero.svg"), join(OUT, "hero.svg"));
const tokens = read("wp-content/themes/chilly-vanilla/assets/tokens.css");
const components = read("wp-content/themes/chilly-vanilla/assets/components.css");
const toggleJs = read("wp-content/themes/chilly-vanilla/assets/theme-toggle.js");
const purchaseJs = read("wp-content/plugins/example-hello-v2/assets/purchase.js");
// Drift guard: preview markup uses only hooks the plugin renders.
const plugin = read("wp-content/plugins/example-hello-v2/example-hello-v2.php");
for (const hook of ["chilly-plan-form", "chilly-plan-row", "chilly-add-to-cart",
  "chilly-days-input", "chilly-travellers-input", "chilly-selected-price",
  "chilly-checkout-btn", "data-dryrun-panel", "chilly-cart-count"]) {
  if (!plugin.includes(hook)) throw new Error(`plugin hook missing: ${hook}`);
}

const header = `<header><div class="chilly-header">
<p class="chilly-logo"><a href="/"><span class="chilly-logo-mark" aria-hidden="true">&#10038;</span>chilly<span>.</span></a></p>
<div class="chilly-header-controls"><p class="chilly-login-wrap"><a class="chilly-login-link" href="/login/">Login</a></p>
<a class="chilly-cart-link" href="/cart/">Cart <span class="chilly-cart-count" hidden>0</span></a>
<button type="button" class="chilly-theme-toggle" aria-pressed="false" aria-label="Switch to dark mode">&#9790;</button>
<span class="chilly-locale-controls"><label class="chilly-locale-label" for="chilly-language"><span class="screen-reader-text">Language</span><select id="chilly-language" class="chilly-language-select" aria-label="Language"><option value="en">English</option><option value="es">Español</option></select></label><label class="chilly-locale-label" for="chilly-currency"><span class="screen-reader-text">Currency</span><select id="chilly-currency" class="chilly-currency-select" aria-label="Currency"><option value="USD">USD</option><option value="AED" disabled>AED (soon)</option></select></label></span></div></div></header>`;
const footer = `<footer><div class="chilly-footer"><p class="chilly-footer-legal"><small>Preview sample data only. Staging dry-run: no payment or provisioning is taken on this site.</small></p></div></footer>`;
const sample = `<p class="chilly-dryrun-note" data-preview-sample="1">Preview sample data — not the live catalogue.</p>`;

function planCard(id, title, type, price, oneDay, checked) {
  const fine = `Data: sample · Validity: ${oneDay ? "1 day" : "30 days"} · Speed: not provided by supplier · Fair use: sample · Network: not provided by supplier · Hotspot: not provided by supplier · Activation: not provided by supplier`;
  return `<li class="chilly-plan-card chilly-plan-row" data-plan-type="${type}">
<label class="chilly-plan-select"><input type="radio" name="chilly-plan" value="${id}" data-price-label="USD ${price.toFixed(2)}" data-price-usd="${price}" data-one-day="${oneDay ? 1 : 0}" data-plan-title="${title}" data-destination="India" data-fine-print="${fine}"${checked ? " checked" : ""} /><span>Select plan</span></label>
<div class="chilly-plan-main"><span class="chilly-plan-name">${title}</span><span class="chilly-plan-meta">Sample data · ${oneDay ? "1 day" : "30 days"} validity</span>
<details class="chilly-plan-details"><summary>Plan details</summary><span class="chilly-plan-fine"><span class="chilly-fine-item"><strong>Validity:</strong> ${oneDay ? "1 day" : "30 days"}</span><span class="chilly-fine-item"><strong>Speed:</strong> not provided by supplier</span></span></details></div>
<div class="chilly-plan-price-wrap"><span class="chilly-plan-price" data-chilly-price-usd="${price}">USD ${price.toFixed(2)}</span><a class="chilly-plan-view" href="/product/sample-${id}/">View plan</a></div></li>`;
}
const checkoutBar = `<div class="chilly-checkout-bar"><span>Selected plan: <strong class="chilly-selected-price" data-chilly-price-usd="2">USD 2.00</strong> <span class="chilly-price-breakdown"></span></span>
<span class="chilly-days-selector"><span class="chilly-days-label">Days</span><button type="button" class="chilly-days-minus" aria-label="Remove one day">&minus;</button><input class="chilly-days-input" type="number" min="1" max="30" step="1" value="1" aria-label="Number of days" /><button type="button" class="chilly-days-plus" aria-label="Add one day">+</button></span>
<span class="chilly-travellers-selector"><span class="chilly-travellers-label">Travellers</span><button type="button" class="chilly-travellers-minus" aria-label="Remove one traveller">&minus;</button><input class="chilly-travellers-input" type="number" min="1" max="10" step="1" value="1" aria-label="Number of travellers" /><button type="button" class="chilly-travellers-plus" aria-label="Add one traveller">+</button></span>
<button type="button" class="chilly-add-to-cart">Add to cart</button>
<a class="chilly-view-cart" href="/cart/">View cart</a>
<span class="chilly-added-note" role="status"></span>
<button type="button" class="chilly-checkout-btn" disabled aria-disabled="true" data-dry-run="1">
Checkout (dry-run)</button></div>
<p class="chilly-dryrun-note">Dry-run staging: adding to cart takes no payment and provisions no eSIM.</p>`;

const destCard = (name, plans, price) => `<li data-dest-name="${name}" data-dest-plans="${plans}" data-dest-min-price-usd="${price}"><a href="/product-category/${name.toLowerCase()}/"><span class="chilly-dest-main"><span class="chilly-dest-name">${name}</span><span class="chilly-dest-meta">${plans} plans · from <span data-chilly-price-usd="${price}">USD ${price.toFixed(2)}</span></span></span><span aria-hidden="true">&rsaquo;</span></a></li>`;

const pages = {
  home: `<main id="chilly-main"><section class="chilly-hero"><div class="chilly-hero-card">
<p class="chilly-eyebrow">Travel eSIM, ready before you fly</p><h1>Land connected. Skip the roaming bill.</h1>
<p>Search your destination, pick a plan, install by QR code, and turn on data when you arrive.</p>
<form class="chilly-search" method="get" role="search" action="/"><div class="chilly-search-pill"><label class="screen-reader-text" for="s1">Where are you travelling?</label><input id="s1" class="chilly-search-input" type="search" name="chilly_destination" placeholder="Where are you travelling?" maxlength="80" /><button class="chilly-search-btn" type="submit">Search</button></div></form>
<div class="chilly-chips"><p class="chilly-chip">Instant QR delivery</p><p class="chilly-chip">Keep your number</p><p class="chilly-chip">Fine print before checkout</p></div></div></section>
<section class="chilly-section"><h2>Popular destinations</h2>${sample}
<div data-popular-destinations="live"><ul class="chilly-dest-list">${destCard("India", 6, 2)}${destCard("Japan", 4, 3.5)}${destCard("Thailand", 5, 2.5)}${destCard("United Arab Emirates", 3, 9)}</ul>
<p class="chilly-show-all-wrap"><a class="chilly-show-all" href="/destinations/">Show all destinations</a></p></div></section></main>`,
  india: `<main id="chilly-main"><section class="chilly-section chilly-destination" data-destination-page="live" data-plan-count="3" data-plan-picker="1">
<nav class="chilly-breadcrumb" aria-label="Breadcrumb"><a href="/">Home</a> &rsaquo; <a href="/destinations/">Destinations</a> &rsaquo; <span aria-current="page">India</span></nav>
<h1 class="chilly-dest-title">India eSIM plans</h1>${sample}
<p class="chilly-dest-sub">Every fact below comes from the published plan. Fine print is shown before checkout.</p>
<div class="chilly-plan-toggle" role="group" aria-label="Plan type">
<button type="button" class="chilly-data-toggle-btn" data-filter="all" data-plan-filter="all" aria-pressed="true">All plans (3)</button>
<button type="button" class="chilly-data-toggle-btn" data-filter="unlimited" data-plan-filter="unlimited" aria-pressed="false">Unlimited (1)</button>
<button type="button" class="chilly-data-toggle-btn" data-filter="fixed" data-plan-filter="fixed" aria-pressed="false">Fixed (2)</button></div>
<p class="chilly-unlimited-note">Unlimited includes daily plans that continue at the fair-use speed shown on each plan after the daily allowance.</p>
<form class="chilly-plan-form"><ul class="chilly-plan-grid">
${planCard(1, "India Unlimited sample 1 day", "unlimited", 2, true, true)}
${planCard(2, "India sample 5GB 30 days", "fixed", 5, false, false)}
${planCard(3, "India sample 10GB 30 days", "fixed", 8, false, false)}
</ul><p class="chilly-plan-empty chilly-no-matching-plans chilly-empty" hidden>No plans of this type for this destination yet. Choose All plans to see every published plan.</p>
${checkoutBar}</form></section></main>`,
  single: `<main id="chilly-main" class="chilly-section"><h1>India Unlimited sample 1 day</h1>${sample}
<p><span class="chilly-plan-price">USD 2.00</span></p>
<form class="chilly-plan-form chilly-single-purchase" data-plan-purchase="1">
<div class="chilly-plan-row" data-plan-type="unlimited"><label class="chilly-plan-select"><input type="radio" name="chilly-plan" value="1" data-price-label="USD 2.00" data-price-usd="2" data-one-day="1" data-plan-title="India Unlimited sample 1 day" data-destination="India" data-fine-print="Validity: 1 day · Speed: not provided by supplier" checked /><span>Select this plan</span></label></div>
${checkoutBar}</form>
<div class="chilly-product-fineprint"><h2>Plan fine print</h2><span class="chilly-plan-fine"><span class="chilly-fine-item"><strong>Validity:</strong> 1 day</span><span class="chilly-fine-item"><strong>Speed:</strong> not provided by supplier</span></span></div></main>`,
  cart: `<main id="chilly-main" class="chilly-section"><h1>Cart</h1>${sample}
<section class="chilly-dryrun-cart" data-dryrun-panel="cart"><h2>Your cart (dry-run)</h2>
<div class="chilly-cart-items"></div>
<p class="chilly-cart-empty">Your cart is empty. <a href="/destinations/">Browse destinations</a></p>
<p class="chilly-cart-total-row">Total: <strong class="chilly-cart-total">USD 0.00</strong></p>
<p class="chilly-cart-actions"><button type="button" class="chilly-clear-cart">Clear cart</button>
<a class="chilly-go-checkout" href="/checkout/?chilly-dry-run=1">Go to checkout</a></p></section></main>`,
  checkout: `<main id="chilly-main" class="chilly-section"><h1>Checkout</h1>${sample}
<section class="chilly-dryrun-checkout" data-dryrun-panel="checkout"><h2>Checkout summary (dry-run)</h2>
<div class="chilly-cart-items"></div>
<p class="chilly-cart-empty">Your cart is empty. <a href="/destinations/">Browse destinations</a></p>
<p class="chilly-cart-total-row">Total: <strong class="chilly-cart-total">USD 0.00</strong></p>
<label class="chilly-terms-consent" data-terms-consent="1"><input type="checkbox" name="chilly_terms_accept" value="1" required aria-describedby="chilly-terms-note" /> I have read and agree to the <a href="/terms/">Terms</a> and <a href="/refund-policy/">Refund policy</a>.</label>
<p class="chilly-terms-note" id="chilly-terms-note" data-terms-state="unticked" aria-live="polite">Tick the box to confirm you accept the terms. Payment stays disabled on this dry-run staging site either way.</p>
<p><button type="button" class="chilly-pay-btn" disabled aria-disabled="true" data-dry-run="1">Pay (dry-run disabled)</button></p>
<p class="chilly-dryrun-note">Dry-run staging: no payment is taken, no eSIM is provisioned and no order is created.</p></section></main>`,
};

function html(title, body) {
  return `<!DOCTYPE html><html lang="en" data-theme="light"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><title>${title} preview</title>
<style>${tokens}\n${components}</style></head><body>${header}${body}${footer}
<script>${toggleJs}</script><script>${purchaseJs}</script></body></html>`;
}
for (const [name, body] of Object.entries(pages)) {
  writeFileSync(join(OUT, `${name}.html`), html(name, body));
}

let chromium;
try { ({ chromium } = await import("playwright")); }
catch { ({ chromium } = await import("/home/hatch/workspace/tools/playwright-cli/node_modules/playwright-core/index.mjs")); }
const launchOpts = process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE
  ? { executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE } : {};
const browser = await chromium.launch(launchOpts);
const views = [
  { name: "mobile", width: 390, height: 844 },
  { name: "tablet", width: 834, height: 1112 },
  { name: "desktop", width: 1440, height: 900 },
];
const results = [];
try {
  for (const view of views) {
    for (const scheme of ["light", "dark"]) {
      const context = await browser.newContext({
        viewport: { width: view.width, height: view.height },
        colorScheme: scheme,
      });
      const page = await context.newPage();
      const errors = [];
      page.on("console", (m) => { if (m.type() === "error") errors.push(m.text()); });
      page.on("pageerror", (e) => errors.push(String(e)));
      const goto = async (name) => {
        await page.goto(`file://${join(OUT, name + ".html")}`);
        await page.evaluate((s) => {
          document.documentElement.setAttribute("data-theme", s);
        }, scheme);
        await page.waitForTimeout(150);
        const overflow = await page.evaluate(() =>
          document.documentElement.scrollWidth - document.documentElement.clientWidth);
        if (overflow > 1) throw new Error(`${name} ${view.name}-${scheme} overflow ${overflow}`);
      };
      for (const name of ["home", "india", "single"]) {
        await goto(name);
        await page.screenshot({ path: join(OUT, `${name}-${view.name}-${scheme}.png`) });
      }
      // Real clicks: toggle, days, travellers, add to cart.
      await goto("india");
      await page.click('[data-plan-filter="unlimited"]');
      const visible = await page.evaluate(() =>
        [...document.querySelectorAll(".chilly-plan-card")].filter((c) => !c.hidden).length);
      if (visible !== 1) throw new Error(`unlimited visible ${visible} want 1`);
      await page.click('[data-plan-filter="all"]');
      await page.click(".chilly-days-plus");
      await page.click(".chilly-travellers-plus");
      await page.click(".chilly-travellers-plus");
      const selected = await page.evaluate(() => ({
        total: document.querySelector(".chilly-selected-price")?.textContent,
        breakdown: document.querySelector(".chilly-price-breakdown")?.textContent,
        checkoutOff: document.querySelector(".chilly-checkout-btn")?.disabled,
      }));
      if (selected.total !== "USD 12.00"
          || !selected.breakdown.includes("× 2 days × 3 travellers")
          || !selected.checkoutOff) {
        throw new Error(`purchase maths ${JSON.stringify(selected)}`);
      }
      await page.click(".chilly-add-to-cart");
      const added = await page.evaluate(() => ({
        note: document.querySelector(".chilly-added-note")?.textContent,
        badge: document.querySelector(".chilly-cart-count")?.textContent,
        stored: JSON.parse(localStorage.getItem("chilly-dryrun-cart") || "[]"),
      }));
      if (!/Added to cart/.test(added.note) || added.badge !== "3"
          || added.stored.length !== 1 || added.stored[0].days !== 2
          || added.stored[0].travellers !== 3) {
        throw new Error(`add to cart ${JSON.stringify(added)}`);
      }
      await page.screenshot({ path: join(OUT, `india-purchase-${view.name}-${scheme}.png`) });
      for (const name of ["cart", "checkout"]) {
        await goto(name);
        const panel = await page.evaluate(() => ({
          items: document.querySelectorAll(".chilly-cart-item").length,
          total: document.querySelector(".chilly-cart-total")?.textContent,
          text: document.body.innerText,
        }));
        if (panel.items !== 1 || panel.total !== "USD 12.00"
            || !panel.text.includes("× 2 days × 3 travellers")) {
          throw new Error(`${name} panel ${JSON.stringify(panel).slice(0, 300)}`);
        }
        await page.screenshot({ path: join(OUT, `${name}-${view.name}-${scheme}.png`) });
      }
      if (errors.length) throw new Error(`console errors ${errors.join(" | ")}`);
      results.push({ view: view.name, scheme, visible, selected, added: added.note });
      console.log(`preview PASS ${view.name}-${scheme} selected=${selected.total} breakdown=${selected.breakdown}`);
      await context.close();
    }
  }
} finally {
  await browser.close();
}
writeFileSync(join(OUT, "results.json"), JSON.stringify({
  sampleData: true,
  note: "Preview sample data only; not the live catalogue. Post-deploy test2 smoke, QA and phone check remain required.",
  results,
}, null, 2));
console.log(`preview screenshots written to ${OUT}`);
