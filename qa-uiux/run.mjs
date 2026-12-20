// Story 17 UI/UX functional gate — test2 only, dry-run.
// Playwright CLI/library. Records clause results, never invents PASS.
import { mkdirSync, writeFileSync } from "node:fs";
let chromium;
try { ({ chromium } = await import("playwright")); }
catch { ({ chromium } = await import("/home/hatch/workspace/v2-bench2/node_modules/playwright/index.mjs")); }
const BASE = "https://test2.blackbyte.net";
const OUT = new URL(".", import.meta.url).pathname;
mkdirSync(OUT + "screenshots", { recursive: true });
const results = [];
const rec = (clause, view, pass, detail) => {
  results.push({ clause, view, pass: !!pass, detail: String(detail).slice(0, 400) });
  console.log(`${pass ? "PASS" : "FAIL"} [${view}] ${clause} :: ${String(detail).slice(0, 200)}`);
};
const views = [
  { name: "desktop-light", width: 1440, height: 900, scheme: "light" },
  { name: "desktop-dark", width: 1440, height: 900, scheme: "dark" },
  { name: "mobile-light", width: 390, height: 844, scheme: "light" },
  { name: "mobile-dark", width: 390, height: 844, scheme: "dark" },
];
const proxyUrl = process.env.https_proxy || process.env.HTTPS_PROXY || "";
let proxy;
if (proxyUrl) { const u = new URL(proxyUrl); proxy = { server: `${u.protocol}//${u.host}`, username: decodeURIComponent(u.username), password: decodeURIComponent(u.password) }; }
const browser = await chromium.launch(proxy ? { proxy } : {});
let firstProduct = null, firstCategory = null;
for (const view of views) {
  const ctx = await browser.newContext({ viewport: { width: view.width, height: view.height }, colorScheme: view.scheme });
  const page = await ctx.newPage();
  const errors = [], failed = [];
  page.on("console", m => { if (m.type() === "error") errors.push(m.text()); });
  page.on("pageerror", e => errors.push(String(e)));
  page.on("response", r => { if (r.status() >= 400) failed.push(`${r.status()} ${r.url()}`); });
  const go = async (path) => {
    const r = await page.goto(BASE + path, { waitUntil: "domcontentloaded", timeout: 45000 });
    await page.waitForTimeout(1200);
    return r;
  };
  try {
    // HOME + catalogue state
    let r = await go("/");
    rec("home-http", view.name, r && r.status() < 400, `status=${r?.status()}`);
    const home = await page.evaluate(() => ({
      text: document.body.innerText,
      catalogue: document.querySelector("[data-catalogue]")?.dataset || null,
      checkout: document.querySelector("[data-checkout-dry-run]")?.dataset || null,
      dest: document.querySelectorAll(".chilly-dest-list li").length,
      plans: document.querySelectorAll(".chilly-plan-grid li").length,
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      theme: document.documentElement.getAttribute("data-theme"),
      toggle: !!document.querySelector(".chilly-theme-toggle"),
      search: !!document.querySelector(".wp-block-search input, form[role=search] input, input[type=search]"),
      productLinks: [...document.querySelectorAll('a[href*="/product/"]')].map(a => a.getAttribute("href")).slice(0, 5),
      catLinks: [...document.querySelectorAll('a[href*="/product-category/"]')].map(a => a.getAttribute("href")).slice(0, 5),
    }));
    const c = home.catalogue;
    rec("catalogue-complete", view.name, c && c.state === "complete" && Number(c.published) === Number(c.total) && Number(c.total) >= 3000 && Number(c.destinations) >= 200, JSON.stringify(c));
    rec("home-hero-search", view.name, /Land connected/.test(home.text) && home.search, `search=${home.search}`);
    rec("home-destinations-plans", view.name, home.dest >= 50 && home.plans >= 3, `dest=${home.dest} plans=${home.plans}`);
    rec("home-priced-fineprint", view.name, /USD \d+\.\d{2}/.test(home.text) && /validity/i.test(home.text), "price+validity in text");
    rec("home-no-invented", view.name, !/190\+|SoftBank|KDDI|5G Ready|Sample Page|V2 Hello/.test(home.text), "no invented/nav leak");
    rec("home-overflow-theme", view.name, home.overflow <= 1 && home.theme === view.scheme && home.toggle, `overflow=${home.overflow} theme=${home.theme} toggle=${home.toggle}`);
    rec("checkout-dryrun-marker", view.name, home.checkout && home.checkout.state === "dry_run_complete" && home.checkout.balance === home.checkout.ledger, JSON.stringify(home.checkout));
    if (!firstProduct && home.productLinks.length) firstProduct = home.productLinks[0];
    if (!firstCategory && home.catLinks.length) firstCategory = home.catLinks[0];
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-home.png` });
    // toggle flip+persist
    await page.click(".chilly-theme-toggle");
    const flipped = await page.evaluate(() => ({ t: document.documentElement.getAttribute("data-theme"), s: localStorage.getItem("chilly-theme") }));
    rec("toggle-flip-persist", view.name, flipped.t !== view.scheme && flipped.s === flipped.t, JSON.stringify(flipped));
    await page.evaluate(() => localStorage.removeItem("chilly-theme"));

    // SEARCH real destination
    r = await go("/?s=Japan&post_type=product");
    const search = await page.evaluate(() => ({
      text: document.body.innerText.slice(0, 3000),
      products: document.querySelectorAll('a[href*="/product/"]').length,
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    }));
    rec("search-japan", view.name, r.status() < 400 && /japan/i.test(search.text) && search.products > 0 && search.overflow <= 1, `status=${r.status()} productLinks=${search.products} overflow=${search.overflow}`);
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-search.png` });

    // SHOP catalogue
    r = await go("/shop/");
    const shop = await page.evaluate(() => ({
      products: document.querySelectorAll('li.product, .wc-block-grid__product, a[href*="/product/"]').length,
      text: document.body.innerText.slice(0, 2000),
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    }));
    rec("shop-catalogue", view.name, r.status() < 400 && shop.products > 0 && shop.overflow <= 1, `status=${r.status()} items=${shop.products} overflow=${shop.overflow}`);
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-shop.png` });

    // DESTINATION category (first real link or japan)
    const catPath = firstCategory ? new URL(firstCategory, BASE).pathname : "/product-category/japan/";
    r = await go(catPath);
    const cat = await page.evaluate(() => ({
      products: document.querySelectorAll('a[href*="/product/"]').length,
      priced: /USD|\$\d/.test(document.body.innerText),
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    }));
    rec("destination-page", view.name, r.status() < 400 && cat.products > 0 && cat.priced && cat.overflow <= 1, `${catPath} status=${r.status()} links=${cat.products} priced=${cat.priced}`);
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-destination.png` });

    // PRODUCT + plan selection / dry-run purchasable state
    const prodPath = firstProduct ? new URL(firstProduct, BASE).pathname : "/product/ireland-50gb-180days/";
    r = await go(prodPath);
    const prod = await page.evaluate(() => ({
      text: document.body.innerText.slice(0, 4000),
      price: !!document.querySelector(".price, .woocommerce-Price-amount"),
      addBtn: !!document.querySelector(".single_add_to_cart_button, button[name=add-to-cart], .add_to_cart_button"),
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    }));
    rec("product-page", view.name, r.status() < 400 && prod.price && prod.overflow <= 1, `${prodPath} status=${r.status()} price=${prod.price} addBtn=${prod.addBtn}`);
    rec("product-fineprint", view.name, /validity|days|GB|data/i.test(prod.text), prod.text.replace(/\s+/g, " ").slice(0, 160));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-product.png` });

    // CART / CHECKOUT / ACCOUNT render (no order, no account creation)
    for (const [label, path, re] of [
      ["cart", "/cart/", /cart|basket|empty/i],
      ["checkout", "/checkout/", /checkout|billing|cart|empty/i],
      ["account", "/my-account/", /login|username|email|password|register/i],
    ]) {
      r = await go(path);
      const d = await page.evaluate(() => ({
        text: document.body.innerText.slice(0, 2500),
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        form: !!document.querySelector("form"),
      }));
      rec(`${label}-render`, view.name, r.status() < 400 && re.test(d.text) && d.overflow <= 1, `status=${r.status()} form=${d.form} overflow=${d.overflow}`);
      await page.screenshot({ path: `${OUT}screenshots/${view.name}-${label}.png` });
    }
    rec("console-errors", view.name, errors.length === 0, errors.slice(0, 3).join(" | ") || "none");
    rec("failed-requests", view.name, failed.length === 0, failed.slice(0, 5).join(" | ") || "none");
  } catch (e) {
    rec("view-exception", view.name, false, e.message);
    try { await page.screenshot({ path: `${OUT}screenshots/${view.name}-exception.png` }); } catch {}
  }
  await ctx.close();
  await new Promise(res => setTimeout(res, 2000)); // respect origin throttle
}
await browser.close();
const fails = results.filter(x => !x.pass);
writeFileSync(OUT + "results.json", JSON.stringify({ at: new Date().toISOString(), base: BASE, total: results.length, pass: results.length - fails.length, fail: fails.length, results }, null, 2));
console.log(`\nTOTAL ${results.length} PASS ${results.length - fails.length} FAIL ${fails.length}`);
process.exit(fails.length ? 1 : 0);
