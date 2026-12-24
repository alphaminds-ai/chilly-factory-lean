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
  results.push({ clause, view, pass: !!pass, detail: String(detail).slice(0, 1200) });
  console.log(`${pass ? "PASS" : "FAIL"} [${view}] ${clause} :: ${String(detail).slice(0, 1200)}`);
};
const views = [
  { name: "desktop-light", width: 1440, height: 900, scheme: "light" },
  { name: "desktop-dark", width: 1440, height: 900, scheme: "dark" },
  { name: "mobile-light", width: 390, height: 844, scheme: "light" },
  { name: "mobile-dark", width: 390, height: 844, scheme: "dark" },
  { name: "tablet-light", width: 834, height: 1112, scheme: "light" },
  { name: "tablet-dark", width: 834, height: 1112, scheme: "dark" },
];
// Story 69: retry transient 429/5xx/timeout navigation only, bounded
// backoff; assertions never retry, console errors no exceptions.
// Deadline inside job timeout: remaining views FAIL, never cancelled.
const TRANSIENT = new Set([429, 500, 502, 503, 504]);
const QA_DEADLINE_MS = 35 * 60_000;
// Story 71: catalogue may honestly be importing (recent heartbeat)
// or inside the 180s stale window when QA starts; wait once bounded
// on the first view instead of instant-failing catalogue-complete.
const CATALOGUE_WAIT_MS = 240_000;
let catalogueWaited = false;
const qaStarted = Date.now();
// Story 141 (DEF-088): guest public cache, private no-store.
// Fresh request context sends no cookies, like a first guest.
const browser = await chromium.launch();
try {
  const probe = async (path, headers = {}, method = "GET") => {
    const t = Date.now();
    const ctx = await browser.newContext();
    try {
      const res = method === "POST"
        ? await ctx.request.post(BASE + path, { headers, maxRedirects: 0 })
        : await ctx.request.get(BASE + path, { headers, maxRedirects: 0 });
      const body = await res.text();
      const h = res.headers();
      return { status: res.status(), ms: Date.now() - t, body,
        cc: h["cache-control"] || "", ls: h["x-litespeed-cache"] || "",
        cf: h["cf-cache-status"] || "", setCookie: !!h["set-cookie"] };
    } finally { await ctx.close(); }
  };
  const home1 = await probe("/"), home2 = await probe("/");
  const dest1 = await probe("/destinations/"), dest2 = await probe("/destinations/");
  const cart = await probe("/cart/"), account = await probe("/my-account/");
  const checkout = await probe("/checkout/"), login = await probe("/login/");
  const dashboard = await probe("/wallet/"), wpLogin = await probe("/wp-login.php");
  const post = await probe("/", {}, "POST");
  const cookie = await probe("/", { cookie: "chilly_probe=1" });
  const query = await probe("/?chilly_probe=1");
  const auth = await probe("/", { authorization: "Bearer probe" });
  const logged = await probe("/", { cookie: "wordpress_logged_in_probe=1" });
  const referral = await probe("/", { cookie: "chilly_ref=probe" });
  const wooSession = await probe("/", { cookie: "wp_woocommerce_session_probe=1" });
  const catPath = (home1.body.match(/href="https:\/\/test2\.blackbyte\.net(\/product-category\/[^"]+)"/) || [])[1] || "";
  let prodPath = (home1.body.match(/href="https:\/\/test2\.blackbyte\.net(\/product\/[^"]+)"/) || [])[1] || "";
  const shop1 = await probe("/shop/"), shop2 = await probe("/shop/");
  const cat1 = catPath ? await probe(catPath) : null, cat2 = catPath ? await probe(catPath) : null;
  if (!prodPath && cat1) prodPath = (cat1.body.match(/href="https:\/\/test2\.blackbyte\.net(\/product\/[^"]+)"/) || [])[1] || "";
  const prod1 = prodPath ? await probe(prodPath) : null, prod2 = prodPath ? await probe(prodPath) : null;
  const pub = x => !!x && x.status === 200 && /public/.test(x.cc) && /max-age=60/.test(x.cc)
    && /s-maxage=300/.test(x.cc) && !/no-store/.test(x.cc) && !x.setCookie;
  const priv = x => !!x && /no-store/.test(x.cc) && !/public/.test(x.cc) && x.ls !== "hit";
  const slim = x => x && ({ status: x.status, ms: x.ms, cc: x.cc, ls: x.ls, cf: x.cf, setCookie: x.setCookie });
  rec("cache-141-public-private", "all",
    pub(home2) && pub(dest2) && pub(shop2) && pub(cat2) && pub(prod2)
      && home2.ls === "hit" && dest2.ls === "hit" && shop2.ls === "hit"
      && cat2.ls === "hit" && prod2.ls === "hit"
      && priv(cart) && priv(account) && priv(checkout) && priv(login)
      && priv(dashboard) && priv(wpLogin) && priv(post) && priv(cookie) && priv(query)
      && priv(auth) && priv(logged) && priv(referral) && priv(wooSession),
    JSON.stringify({ catPath, prodPath, home1: slim(home1), home2: slim(home2),
      dest1: slim(dest1), dest2: slim(dest2), shop1: slim(shop1), shop2: slim(shop2),
      cat1: slim(cat1), cat2: slim(cat2), prod1: slim(prod1), prod2: slim(prod2),
      cart: slim(cart), account: slim(account), checkout: slim(checkout), login: slim(login), dashboard: slim(dashboard), wpLogin: slim(wpLogin), post: slim(post), cookie: slim(cookie), query: slim(query),
      auth: slim(auth), logged: slim(logged), referral: slim(referral), wooSession: slim(wooSession) }));
} catch (e) { rec("cache-141-public-private", "all", false, e.message); }
let firstProduct = null, firstCategory = null;
for (const view of views) {
  const ctx = await browser.newContext({ viewport: { width: view.width, height: view.height }, colorScheme: view.scheme });
  const page = await ctx.newPage();
  const errors = [], failed = [];
  page.on("console", m => { if (m.type() === "error") errors.push(`${page.url()} :: ${m.text()}`); });
  page.on("pageerror", e => errors.push(`${page.url()} :: ${String(e)}`));
  page.on("response", r => { if (r.status() >= 400) failed.push(`${r.status()} ${r.url()}`); });
  const navRetry = async (navigate) => {
    for (let attempt = 1; ; attempt++) {
      if (Date.now() - qaStarted > QA_DEADLINE_MS)
        throw new Error("QA deadline exceeded");
      const eMark = errors.length, fMark = failed.length;
      try {
        const r = await navigate();
        if (!TRANSIENT.has(r?.status()) || attempt >= 3) return r;
        console.log(`QA transient [${view.name}] status=${r.status()} attempt=${attempt}`);
      } catch (e) {
        if (attempt >= 3 || !/timeout|net::|ECONN|socket/i.test(e.message)) throw e;
        console.log(`QA transient [${view.name}] ${e.message.split("\n")[0]} attempt=${attempt}`);
      }
      // Discard records of the retried transient page; asserted count.
      errors.length = eMark; failed.length = fMark;
      await page.waitForTimeout(attempt === 1 ? 5000 : 15000);
    }
  };
  const go = async (path) => {
    const r = await navRetry(() =>
      page.goto(BASE + path, { waitUntil: "domcontentloaded", timeout: 45000 }));
    await page.waitForTimeout(400);
    return r;
  };
  const reloadRetry = () => navRetry(() =>
    page.reload({ waitUntil: "domcontentloaded", timeout: 45000 }));
  // Story 77 (DEF-038): admin locked clauses fetch, never navigate.
  // wp-admin redirects anonymous visitors to wp-login, where the host
  // human challenge intercepts the browser and its console and failed
  // requests fail every view (QA 50896140964, 280/292). A request
  // with redirects off proves the same lock truthfully: WordPress
  // itself answers a redirect to the same-origin /wp-login.php path
  // and the body carries no admin data, and the challenge page is
  // never loaded, so no console or failed-request record is created
  // and none is exempted. A bare 403 proves only that this client was
  // refused (host or WAF block) and never passes; a 200 answer
  // (challenge or leaked page) never passes either. Unknown never
  // PASS. Future admin locked clauses, including backup readiness
  // from PR 116, reuse this helper instead of navigating to
  // wp-admin; the Story 77 test fails if any clause navigates.
  const adminLockedFetch = async (path) => {
    for (let attempt = 1; ; attempt++) {
      if (Date.now() - qaStarted > QA_DEADLINE_MS)
        throw new Error("QA deadline exceeded");
      try {
        const res = await ctx.request.get(BASE + path, { maxRedirects: 0, timeout: 45000 });
        const status = res.status();
        if (!TRANSIENT.has(status) || attempt >= 3)
          return { status, location: res.headers()["location"] || "", body: await res.text() };
        console.log(`QA transient [${view.name}] status=${status} attempt=${attempt}`);
      } catch (e) {
        if (attempt >= 3 || !/timeout|net::|ECONN|socket/i.test(e.message)) throw e;
        console.log(`QA transient [${view.name}] ${e.message.split("\n")[0]} attempt=${attempt}`);
      }
      await page.waitForTimeout(attempt === 1 ? 5000 : 15000);
    }
  };
  const adminLocked = (probe, markers) => {
    let loc;
    try { loc = new URL(probe.location, BASE); } catch { return false; }
    return [301, 302, 303, 307, 308].includes(probe.status)
      && loc.origin === new URL(BASE).origin
      && loc.pathname === "/wp-login.php"
      && markers.every(m => m instanceof RegExp ? !m.test(probe.body) : !probe.body.includes(m));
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
      factoryPage: document.querySelector("[data-factory-dashboard-page]")?.dataset || null,
    }));
    let c = home.catalogue;
    if (!catalogueWaited) {
      catalogueWaited = true;
      const waitStart = Date.now();
      let backoff = 5000;
      while (c?.state !== "complete" && Date.now() - waitStart < CATALOGUE_WAIT_MS) {
        if (Date.now() - qaStarted > QA_DEADLINE_MS) throw new Error("QA deadline exceeded");
        console.log(`QA catalogue poll [${view.name}] state=${c?.state} reason=${c?.reason} finished=${c?.finished} lockActive=${c?.lockActive} lockAge=${c?.lockAge} published=${c?.published}/${c?.total} destinations=${c?.destinations} categories=${c?.categories}`);
        await page.waitForTimeout(backoff);
        backoff = Math.min(backoff * 2, 30000);
        await reloadRetry();
        c = await page.evaluate(() => document.querySelector("[data-catalogue]")?.dataset || null);
      }
    }
    rec("catalogue-complete", view.name, c && c.state === "complete" && c.finished === "1" && c.reason === "ok" && Number(c.published) === Number(c.total) && Number(c.total) >= 3000 && Number(c.destinations) >= 200 && Number(c.categories) >= Number(c.destinations), JSON.stringify(c));
    rec("home-hero-search", view.name, /Land connected/.test(home.text) && home.search, `search=${home.search}`);
    rec("home-destinations-plans", view.name, home.dest >= 1 && home.dest <= 8 && home.plans === 0, `popular=${home.dest} plans=${home.plans}`);
    rec("home-priced-fineprint", view.name, /USD \d+\.\d{2}/.test(home.text) && /from USD/.test(home.text), "popular from-price in text");
    rec("home-no-invented", view.name, !/190\+|SoftBank|KDDI|5G Ready|Sample Page|V2 Hello/.test(home.text), "no invented/nav leak");
    rec("home-overflow-theme", view.name, home.overflow <= 1 && home.theme === view.scheme && home.toggle, `overflow=${home.overflow} theme=${home.theme} toggle=${home.toggle}`);
    // STORY 60: fresh visitor banner, equal choice, reject persists.
    const consent0 = await page.evaluate(() => { const b = document.querySelector("[data-cookie-consent]");
      const btns = [...document.querySelectorAll("[data-cookie-consent] [data-cookie-choice]")];
      return { visible: !!b && !b.hidden, labels: btns.map(x => x.textContent.trim()),
        heights: btns.map(x => Math.round(x.getBoundingClientRect().height)),
        ref: document.cookie.includes("chilly_ref="), choice: typeof window.chillyConsent === "function" ? window.chillyConsent() : "missing",
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth }; });
    await page.click('[data-cookie-consent] [data-cookie-choice="rejected"]');
    await reloadRetry(); await page.waitForTimeout(800);
    const consent1 = await page.evaluate(() => ({ hidden: document.querySelector("[data-cookie-consent]")?.hidden,
      choice: window.chillyConsent?.(), ref: document.cookie.includes("chilly_ref="),
      theme: document.documentElement.getAttribute("data-theme") }));
    rec("cookie-consent", view.name, consent0.visible && consent0.labels.join() === "Accept optional,Reject optional"
      && consent0.heights.every(h => h >= 48) && Math.abs(consent0.heights[0] - consent0.heights[1]) <= 1
      && !consent0.ref && consent0.choice === null && consent0.overflow <= 1
      && consent1.hidden && consent1.choice === "rejected" && !consent1.ref && consent1.theme === view.scheme,
      JSON.stringify({ consent0, consent1 }));
    // Story 122 autocomplete: UAE exact code, keyboard, empty,
    // currency refusal, floating gap at least 12px, WebMCP attrs.
    await page.fill(".chilly-search-input", "AE");
    await page.waitForSelector(".chilly-autocomplete li", { timeout: 10000 });
    const ac = await page.evaluate(() => {
      const list = document.querySelector(".chilly-autocomplete");
      const first = list?.querySelector("li");
      const ask = document.querySelector(".chilly-ai-btn, [data-chilly-chatbot-open], .chilly-chatbot-open");
      const lr = list?.getBoundingClientRect(), ar = ask?.getBoundingClientRect();
      return { first: first?.textContent || "", expanded:
        document.querySelector(".chilly-search-input")?.getAttribute("aria-expanded"),
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        toolname: document.querySelector(".chilly-search")?.getAttribute("toolname"),
        gap: lr && ar ? Math.max(ar.top - lr.bottom, lr.top - ar.bottom) : -1, askExists: !!ask };
    });
    await page.keyboard.press("ArrowDown");
    const acActive = await page.evaluate(() =>
      document.querySelector(".chilly-search-input")?.getAttribute("aria-activedescendant") || "");
    await page.keyboard.press("Escape");
    const acClosed = await page.evaluate(() =>
      document.querySelector(".chilly-autocomplete")?.hidden === true);
    const acCurrency = (await ctx.request.get(
      BASE + "/wp-json/chilly/v1/autocomplete?q=AE&currency=AED")).status();
    rec("autocomplete-122", view.name,
      /United Arab Emirates/.test(ac.first) && ac.expanded === "true"
      && ac.overflow <= 1 && ac.toolname === "search_destinations"
      && ac.askExists && ac.gap >= 12 && !!acActive && acClosed && acCurrency === 400,
      JSON.stringify({ ac, acActive, acClosed, acCurrency }));
    const hdr124 = await page.evaluate(() => {
      const vis = s => [...document.querySelectorAll(s)].some(e => {
        const r = e.getBoundingClientRect();
        return r.width > 0 && r.height > 0 && getComputedStyle(e).display !== "none"; });
      return { stars: (document.querySelector(".chilly-header .chilly-logo")?.textContent.match(/\u2736/g) || []).length,
        wooAccount: vis(".chilly-header .wp-block-woocommerce-customer-account"),
        miniCart: vis(".chilly-header .wc-block-mini-cart"),
        cartLinks: document.querySelectorAll(".chilly-header .chilly-cart-link").length };
    });
    rec("header-124", view.name, hdr124.stars === 1 && !hdr124.wooAccount
      && !hdr124.miniCart && hdr124.cartLinks === 1, JSON.stringify(hdr124));
    rec("factory-dashboard-page", view.name, home.factoryPage?.factoryDashboardPage === "ready" && home.factoryPage?.factoryDashboardShortcode === "1" && home.overflow <= 1, JSON.stringify(home.factoryPage));
    // Story 68/72: gates panel is admin-only; logged out = 200
    // locked/login page (DEF-032), no leak, no 404 console error.
    r = await go("/factory-dashboard/");
    const gatesQa = await page.evaluate(() => ({ text: document.body.innerText,
      locked: !!document.querySelector('[data-factory-dashboard="locked"]'),
      login: !!document.querySelector('a[href*="wp-login.php"]'),
      panel: !!document.querySelector('[data-gates-acdsp]'),
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth }));
    rec("gates-acdsp", view.name, r && r.status() === 200 && gatesQa.overflow <= 1 && gatesQa.locked && gatesQa.login && !gatesQa.panel && !/Ask Check Decide Save Pick gates|Factory staging dashboard|Awaiting approval/.test(gatesQa.text), `status=${r?.status()} ` + JSON.stringify(gatesQa).slice(0, 200));
    await go("/");
    rec("checkout-dryrun-marker", view.name, home.checkout && home.checkout.state === "dry_run_complete" && home.checkout.balance === home.checkout.ledger, JSON.stringify(home.checkout));
    if (!firstProduct && home.productLinks.length) firstProduct = home.productLinks[0];
    if (!firstCategory && home.catLinks.length) firstCategory = home.catLinks[0];
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-home.png` });
    // Story 101 (DEF-062): mirrored hierarchy, footer last,
    // stacked floating buttons. Rects and names recorded so a
    // failure names the overlap or duplicate, never only false.
    const mirror = await page.evaluate(() => {
      const names = [...document.querySelectorAll(
        "[data-popular-destinations] .chilly-dest-list li")]
        .map(li => (li.dataset.destName || "").trim().toLowerCase());
      const rect = s => { const r = document.querySelector(s)
        ?.getBoundingClientRect();
        return r ? { left: Math.round(r.left), right: Math.round(r.right),
          top: Math.round(r.top), bottom: Math.round(r.bottom),
          width: Math.round(r.width), height: Math.round(r.height) } : null; };
      const ask = rect(".chilly-ai-btn"), help = rect(".chilly-chat-btn");
      const search = rect(".chilly-hero .chilly-search-pill");
      const overlap = (a, b) => !!a && !!b && a.left < b.right
        && b.left < a.right && a.top < b.bottom && b.top < a.bottom;
      const footer = document.querySelector("footer .chilly-footer, footer");
      let afterFooterProductLinks = 0, seenFooter = false;
      for (const el of document.body.querySelectorAll("*")) {
        if (footer && (el === footer || footer.contains(el))) seenFooter = true;
        else if (seenFooter && el.tagName === "A"
          && /\/product\//.test(el.getAttribute("href") || ""))
          afterFooterProductLinks++;
      }
      const headings = [...document.querySelectorAll(
        "main h1, main h2")].map(h => h.textContent.trim());
      const at = t => headings.findIndex(h => h.includes(t));
      const sectionOrder = ["Land connected",
        "Popular destinations", "How it works"].map(at);
      return { headings, sectionOrder,
        sectionOrderOk: sectionOrder.every(i => i >= 0)
          && sectionOrder.every((v, i) => i === 0
            || sectionOrder[i - 1] < v),
        popularCount: names.length,
        popularUnique: new Set(names).size === names.length,
        popularNames: names,
        showAll: document.querySelector(".chilly-show-all")
          ?.getAttribute("href") || "",
        planGrid: document.querySelectorAll(".chilly-plan-grid li").length,
        photo: !!document.querySelector(".chilly-photo"),
        queryBelowFooter: !!document.querySelector(".wp-block-query"),
        afterFooterProductLinks, footerLast: afterFooterProductLinks === 0,
        ask, help, search,
        askHelpStacked: !!ask && (!help || help.height === 0
          || (!overlap(ask, help)
          && (ask.bottom <= help.top - 12 || help.bottom <= ask.top - 12))),
        searchClear: !overlap(ask, search) && !overlap(help, search),
        overflow: document.documentElement.scrollWidth
          - document.documentElement.clientWidth };
    });
    // Reviewer repair: open Ask Chilly and measure the panel
    // itself; closed buttons alone cannot catch panel overflow.
    const askHidden130 = view.width <= 1024;
    const askBtn130 = await page.evaluate(() => [...document.querySelectorAll(".chilly-ai-btn,.chilly-chat-btn")].map(e=>{const r=e.getBoundingClientRect();return getComputedStyle(e).display==="none"||r.height===0;}));
    if (!askHidden130) await page.click(".chilly-ai-btn");
    await page.waitForTimeout(200);
    const askOpen = await page.evaluate(() => {
      const panel = document.querySelector(".chilly-ai-panel");
      const r = panel?.getBoundingClientRect();
      const askPanel = r ? { left: Math.round(r.left),
        right: Math.round(r.right), top: Math.round(r.top),
        bottom: Math.round(r.bottom),
        width: Math.round(r.width),
        height: Math.round(r.height) } : null;
      return { askPanel,
        askPanelVisible: !!panel && !panel.hidden
          && !!askPanel && askPanel.width > 0
          && askPanel.height > 0,
        askPanelWithinViewport: !!askPanel
          && askPanel.left >= -1
          && askPanel.right <= window.innerWidth + 1,
        overflow: document.documentElement.scrollWidth
          - document.documentElement.clientWidth }; });
    rec("mirror-home-101", view.name,
      mirror.popularCount >= 1 && mirror.popularCount <= 8
      && mirror.popularUnique && /\/destinations\/$/.test(mirror.showAll)
      && mirror.planGrid === 0 && !mirror.photo && !mirror.queryBelowFooter
      && mirror.footerLast && mirror.askHelpStacked && mirror.searchClear
      && mirror.sectionOrderOk
      && (askHidden130 ? askBtn130.length>=1 && askBtn130.every(Boolean) : askOpen.askPanelVisible && askOpen.askPanelWithinViewport)
      && askOpen.overflow <= 1 && mirror.overflow <= 1,
      JSON.stringify({ mirror, askOpen }).slice(0, 1600));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-mirror-home-101.png` });
    if (!askHidden130) await page.click(".chilly-ai-btn");
    await page.waitForTimeout(100);

    // STORY 56 + 101: sort/filter on the full destinations page
    await go("/destinations/");
    const destRows = () => page.evaluate(() => [...document.querySelectorAll(".chilly-dest-list li[data-dest-name]")]
      .filter(li => !li.hidden).map(li => ({ name: li.dataset.destName,
        plans: Number(li.dataset.destPlans), price: li.dataset.destMinPriceUsd === "" ? null : Number(li.dataset.destMinPriceUsd) })));
    const sortedBy = (rows, key, dir) => rows.every((r, i) => i === 0 || dir * (key(rows[i - 1]) - key(r)) <= 0
      || (key(rows[i - 1]) === key(r) && rows[i - 1].name.localeCompare(r.name) <= 0));
    await page.selectOption(".chilly-dest-sort", "price"); await page.waitForTimeout(200);
    const byPrice = await destRows();
    await page.selectOption(".chilly-dest-sort", "plans"); await page.waitForTimeout(200);
    const byPlans = await destRows();
    await page.selectOption(".chilly-dest-sort", "name"); await page.waitForTimeout(200);
    const byName = await destRows();
    await page.fill(".chilly-dest-filter", "Japan"); await page.waitForTimeout(200);
    const filtered = await destRows();
    await page.fill(".chilly-dest-filter", "zzzz-no-match"); await page.waitForTimeout(200);
    const noMatch = await page.evaluate(() => ({ rows: [...document.querySelectorAll(".chilly-dest-list li")].filter(li => !li.hidden).length,
      empty: !document.querySelector(".chilly-dest-empty")?.hidden,
      status: document.querySelector(".chilly-dest-status")?.textContent || "",
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      heights: [".chilly-dest-filter", ".chilly-dest-sort"].map(s => document.querySelector(s)?.getBoundingClientRect().height || 0),
      labels: [".chilly-dest-filter", ".chilly-dest-sort"].every(s => !!document.querySelector(`label[for="${document.querySelector(s)?.id}"]`)) }));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-destination-sort-filter.png` });
    await page.fill(".chilly-dest-filter", ""); await page.waitForTimeout(200);
    const restored = await destRows();
    rec("data-destination-sort-filter-live", view.name,
      byPrice.length >= 50 && sortedBy(byPrice.filter(r => r.price !== null), r => r.price, 1)
      && sortedBy(byPlans, r => r.plans, -1)
      && byName.every((r, i) => i === 0 || byName[i - 1].name.localeCompare(r.name) <= 0)
      && filtered.length >= 1 && filtered.every(r => /japan/i.test(r.name))
      && noMatch.rows === 0 && noMatch.empty && /^0 of \d+ destinations$/.test(noMatch.status)
      && noMatch.overflow <= 1 && noMatch.labels && noMatch.heights.every(h => h >= 48)
      && restored.length === byName.length,
      `price0=${byPrice[0]?.name}:${byPrice[0]?.price} plans0=${byPlans[0]?.name}:${byPlans[0]?.plans} filtered=${filtered.length} status=${noMatch.status} restored=${restored.length}/${byName.length}`);
    await go("/");
    // STORY 53: type in hero search, dropdown least price, header controls
    await page.click(".chilly-search-input");
    await page.fill(".chilly-search-input", "Japan");
    await page.waitForSelector(".chilly-autocomplete li", { timeout: 10000 });
    const dd = await page.evaluate(() => {
      const box = document.querySelector(".chilly-autocomplete");
      const first = box?.querySelector(".chilly-search-link");
      const vis = sel => [...document.querySelectorAll(sel)].filter(e => {
        const r = e.getBoundingClientRect(), cs = getComputedStyle(e);
        return r.width > 0 && r.height > 0 && cs.display !== "none" && cs.visibility !== "hidden"; });
      const header = document.querySelector(".chilly-header");
      const controls = [".chilly-login-link", ".chilly-cart-link", ".chilly-theme-toggle",
        ".chilly-language-select", ".chilly-currency-select"].map(sel => vis(".chilly-header " + sel));
      const logo = document.querySelector(".chilly-header .chilly-logo");
      const rects = [...controls.flat(), ...(logo ? [logo] : [])].map(e => e.getBoundingClientRect());
      const overlap = rects.some((a, i) => rects.some((b, j) => j > i
        && a.left < b.right - 1 && a.right > b.left + 1 && a.top < b.bottom - 1 && a.bottom > b.top + 1));
      return { visible: !!box && !box.hidden, text: box?.innerText || "", href: first?.getAttribute("href") || "",
        lang: !!document.querySelector(".chilly-language-select"), cur: !!document.querySelector(".chilly-currency-select"),
        navVisible: vis(".chilly-header .wp-block-navigation, .chilly-header nav").length,
        hamburgerVisible: vis(".chilly-header .wp-block-navigation__responsive-container-open, .chilly-header .wp-block-navigation__responsive-container-close").length,
        getVisible: vis(".chilly-header .chilly-get-esim").length,
        controlCounts: controls.map(c => c.length), overlap,
        controlsIn: rects.every(r => r.left >= -1 && r.right <= innerWidth + 1 && r.height >= 44),
        headerText: header?.innerText || "",
        orderXY: [".chilly-login-link",".chilly-cart-link",".chilly-theme-toggle",".chilly-language-select",".chilly-currency-select"].map(sel=>{const e=document.querySelector(".chilly-header "+sel);const r=e?.getBoundingClientRect();return r?[Math.round(r.x),Math.round(r.y+r.height/2)]:[-1,-1];}),
        bannedText: /Destinations|How it works|Help centre|Compatibility|Get eSIM/.test(header?.innerText || ""),
        hamburgerLabel: [...document.querySelectorAll(".chilly-header button, .chilly-header a")]
          .some(e => /open menu|close menu|menu/i.test(e.getAttribute("aria-label") || "")
            && e.getBoundingClientRect().width > 0),
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth };
    });
    rec("search-dropdown-least-price", view.name, dd.visible && /Japan/.test(dd.text) && /from USD \d+\.\d{2}/.test(dd.text) && /product-category/.test(dd.href), JSON.stringify(dd).slice(0,300));
    rec("header-126-no-menu", view.name, dd.overflow <= 1 && dd.lang && dd.cur
      && dd.navVisible === 0 && dd.hamburgerVisible === 0 && dd.getVisible === 0
      && !dd.bannedText && !dd.hamburgerLabel
      && dd.controlCounts.every(n => n === 1) && !dd.overlap && dd.controlsIn
      && /Login/.test(dd.headerText) && /Cart/.test(dd.headerText)
      && /🇬🇧/.test(dd.headerText) && /\$ USD/.test(dd.headerText)
      && dd.orderXY.slice(1).every((p,i)=>Math.abs(p[1]-dd.orderXY[i][1])>10||p[0]-dd.orderXY[i][0]<=220)
      && dd.orderXY.every((p,i,a)=>i===0||p[1]>a[i-1][1]+10||(Math.abs(p[1]-a[i-1][1])<=10&&p[0]>a[i-1][0]))
      && Math.abs(dd.orderXY[0][1]-dd.orderXY[1][1])<=10,
      JSON.stringify(dd).slice(0,600));
    const us09 = await page.evaluate(() => {
      const sels = [".chilly-login-link", ".chilly-cart-link", ".chilly-theme-toggle",
        ".chilly-language-select", ".chilly-currency-select"];
      const els = sels.map(sel => document.querySelector(".chilly-header " + sel));
      const rects = els.map(e => e?.getBoundingClientRect());
      const header = document.querySelector(".chilly-header");
      const overlap = (a, b) => !!a && !!b && a.left < b.right - 1 && a.right > b.left + 1
        && a.top < b.bottom - 1 && a.bottom > b.top + 1;
      const bar = document.querySelector(".chilly-bottom-bar")?.getBoundingClientRect();
      const ask = [...document.querySelectorAll(".chilly-ai-btn, .chilly-chat-btn, .chilly-ai, .chilly-chat")]
        .map(e => e.getBoundingClientRect()).filter(r => r.width > 0 && r.height > 0);
      return {
        sizes: rects.map(r => r ? [Math.round(r.width), Math.round(r.height)] : null),
        targets44: rects.every(r => r && r.width >= 44 && r.height >= 44),
        truncation: els.every(e => {
          if (!e || e.scrollWidth > e.clientWidth + 1) return false;
          if (e.tagName !== "SELECT")
            return e.scrollHeight <= e.clientHeight + 1;
          const cs = getComputedStyle(e);
          const canvas = document.createElement("canvas").getContext("2d");
          canvas.font = cs.font;
          const textW = canvas.measureText(e.selectedOptions[0]?.textContent || "").width;
          const inner = e.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight) - 28;
          return textW <= inner + 1;
        }),
        edge: rects.every(r => r && r.left >= 8 && innerWidth - r.right >= 8),
        aligned: (() => {
          const centers = rects.map(r => r && (r.top + r.bottom) / 2);
          if (centers.some(c => c === null)) return false;
          const rows = [];
          for (const c of centers) {
            const row = rows.find(r => Math.abs(r - c) <= 6);
            if (row === undefined) rows.push(c);
          }
          const maxRows = innerWidth <= 640 ? 2 : 1;
          return rows.length <= maxRows
            && centers.every(c => rows.some(r => Math.abs(r - c) <= 6));
        })(),
        noMenu: ![...document.querySelectorAll(".chilly-header nav, .chilly-header .wp-block-navigation__responsive-container-open, .chilly-header .chilly-get-esim")]
          .some(e => e.getBoundingClientRect().width > 0),
        flagSymbol: /\u{1F1EC}\u{1F1E7}/u.test(els[3]?.selectedOptions[0]?.textContent || "")
          && /\$ USD/.test(els[4]?.selectedOptions[0]?.textContent || ""),
        askBarOverlap: !!bar && bar.height > 0 && ask.some(r => overlap(r, bar)),
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth };
    });
    rec("header-us09-145", view.name, us09.targets44 && us09.truncation && us09.edge
      && us09.aligned && us09.noMenu && us09.flagSymbol && !us09.askBarOverlap
      && us09.overflow <= 1, JSON.stringify(us09));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-header-us09-145.png` });
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-search-dropdown.png` });
    await page.click(".chilly-autocomplete .chilly-search-link");
    await page.waitForLoadState("domcontentloaded"); await page.waitForTimeout(800);
    rec("search-dropdown-clickthrough", view.name, /product-category/.test(page.url()), page.url());
    await go("/");
    const cur1 = await page.evaluate(() => {
      const sel = document.querySelector(".chilly-currency-select");
      const aed = sel?.querySelector('option[value="AED"]');
      return { aedDisabled: !!aed?.disabled, value: sel?.value || "",
        price: document.querySelector("[data-chilly-price-usd]")?.textContent || "" };
    });
    rec("currency-switch", view.name, cur1.aedDisabled && cur1.value === "USD"
      && /USD/.test(cur1.price) && !/AED/.test(cur1.price),
      JSON.stringify({ cur1 }));
    await page.evaluate(() => localStorage.removeItem("chilly-currency"));
    const openDrawerIfMobile = async () => false;
    const closeDrawerIfOpen = async () => {};
    await openDrawerIfMobile();
    await page.locator(".chilly-language-select:visible").first().selectOption("es");
    await page.waitForTimeout(300);
    // Story 126: no menu; Login and Cart translate in place.
    const langSnapshot = async () => page.evaluate(() => ({
      value: document.querySelector(".chilly-language-select")?.value || "",
      lang: document.documentElement.lang,
      saved: localStorage.getItem("chilly-language"),
      text: document.querySelector(".chilly-header")?.innerText || "",
      navVisible: [...document.querySelectorAll(".chilly-header .wp-block-navigation, .chilly-header nav")]
        .some(e => e.getBoundingClientRect().width > 0 && getComputedStyle(e).display !== "none") }));
    const lang1 = await langSnapshot();
    await reloadRetry(); await page.waitForTimeout(800);
    const lang2 = await langSnapshot();
    const langOk = l => l.value === "es" && l.lang === "es" && l.saved === "es"
      && /Iniciar sesión/.test(l.text) && /Carrito/.test(l.text)
      && l.navVisible === false;
    rec("language-switch", view.name, langOk(lang1) && langOk(lang2),
      JSON.stringify({ lang1: { ...lang1, text: lang1.text.slice(0, 160) },
        lang2: { ...lang2, text: lang2.text.slice(0, 160) } }).slice(0, 1000));
    const rtl = await page.evaluate(() => {
      const sel = document.querySelector(".chilly-language-select");
      sel.value = "ar"; sel.dispatchEvent(new Event("change", { bubbles: true }));
      const dir = document.documentElement.dir;
      sel.value = "en"; sel.dispatchEvent(new Event("change", { bubbles: true }));
      return dir;
    });
    const header126 = await page.evaluate(() => {
      const vis = sel => [...document.querySelectorAll(sel)].filter(e => {
        const r = e.getBoundingClientRect();
        return r.width > 0 && r.height >= 44 && getComputedStyle(e).display !== "none"; }).length;
      const aed = document.querySelector('.chilly-currency-select option[value="AED"]');
      return { login: vis(".chilly-header .chilly-login-link"), cart: vis(".chilly-header .chilly-cart-link"),
        theme: vis(".chilly-header .chilly-theme-toggle"), lang: vis(".chilly-header .chilly-language-select"),
        cur: vis(".chilly-header .chilly-currency-select"),
        nav: vis(".chilly-header .wp-block-navigation, .chilly-header nav"),
        hamburger: vis(".chilly-header .wp-block-navigation__responsive-container-open"),
        get: vis(".chilly-header .chilly-get-esim"),
        aedDisabled: !!aed?.disabled && /not available/.test(aed.title || "") };
    });
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-header-126.png` });
    rec("header-controls-126", view.name, rtl === "rtl"
      && header126.login === 1 && header126.cart === 1 && header126.theme === 1
      && header126.lang === 1 && header126.cur === 1 && header126.nav === 0
      && header126.hamburger === 0 && header126.get === 0 && header126.aedDisabled,
      JSON.stringify({ rtl, header126 }));
    await page.evaluate(() => { localStorage.removeItem("chilly-language"); localStorage.removeItem("chilly-currency"); });
    await reloadRetry(); await page.waitForTimeout(800);
    // toggle flip+persist
    await openDrawerIfMobile();
    await page.locator(".chilly-theme-toggle:visible").first().click();
    await closeDrawerIfOpen();
    const flipped = await page.evaluate(() => ({ t: document.documentElement.getAttribute("data-theme"), s: localStorage.getItem("chilly-theme") }));
    await reloadRetry();
    const persisted = await page.evaluate(() => document.documentElement.getAttribute("data-theme"));
    rec("toggle-flip-persist", view.name, flipped.t !== view.scheme && flipped.s === flipped.t && persisted === flipped.t, JSON.stringify({ ...flipped, persisted }));
    await page.evaluate(() => localStorage.removeItem("chilly-theme"));
    await reloadRetry();

    // PLAN SELECTION: first plan card link is selectable and navigates
    const planHref = await page.evaluate(() => document.querySelector("[data-popular-destinations] .chilly-dest-list li a")?.getAttribute("href") || "");
    rec("plan-selection-link", view.name, /\/product-category\//.test(planHref), planHref);
    if (planHref) {
      await page.click("[data-popular-destinations] .chilly-dest-list li a");
      await page.waitForLoadState("domcontentloaded");
      rec("plan-selection-navigates", view.name, /\/product-category\//.test(page.url()), page.url());
      await page.screenshot({ path: `${OUT}screenshots/${view.name}-plan-selected.png` });
    }
    // SEARCH real destination
    r = await go("/?s=Japan&post_type=product");
    const search = await page.evaluate(() => ({
      text: document.body.innerText.slice(0, 3000),
      products: Math.max(document.querySelectorAll('a[href*="/product/"]').length, document.querySelectorAll(".chilly-plan-row").length), // Story18 plan rows are selectable radios, not product links (DEF-011)
      japanLinks: [...document.querySelectorAll('a[href*="/product/"]')].filter(a => /japan/i.test(a.getAttribute("href") + a.textContent)).length,
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    }));
    rec("search-japan", view.name, r.status() < 400 && search.japanLinks > 0 && search.overflow <= 1, `status=${r.status()} japanLinks=${search.japanLinks} overflow=${search.overflow}`);
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-search.png` });

    // SHOP catalogue
    r = await go("/shop/");
    const shop = await page.evaluate(() => ({
      products: Math.max(document.querySelectorAll('li.product, .wc-block-grid__product, a[href*="/product/"]').length, document.querySelectorAll('.chilly-dest-list li').length),
      text: document.body.innerText.slice(0, 2000),
      firstProduct: document.querySelector('a[href*="/product/"]')?.getAttribute("href") || "",
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    }));
    if (!firstProduct && shop.firstProduct) firstProduct = shop.firstProduct;
    rec("shop-catalogue", view.name, r.status() < 400 && shop.products > 0 && shop.overflow <= 1, `status=${r.status()} items=${shop.products} overflow=${shop.overflow}`);
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-shop.png` });

    // DESTINATION category (first real link or japan)
    if (!firstCategory) throw new Error("no live destination link on home");
    const catPath = new URL(firstCategory, BASE).pathname;
    r = await go(catPath);
    const cat = await page.evaluate(() => ({
      products: Math.max(document.querySelectorAll('a[href*="/product/"]').length, document.querySelectorAll(".chilly-plan-row").length), // Story18 plan rows are selectable radios, not product links (DEF-011)
      japanLinks: [...document.querySelectorAll('a[href*="/product/"]')].filter(a => /japan/i.test(a.getAttribute("href") + a.textContent)).length,
      priced: /USD|\$\d/.test(document.body.innerText),
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    }));
    rec("destination-page", view.name, r.status() < 400 && cat.products > 0 && cat.priced && cat.overflow <= 1, `${catPath} status=${r.status()} links=${cat.products} priced=${cat.priced}`);
    // Story 29: readable slug links; old code slug redirects to pretty.
    const seg = catPath.replace(/\/$/, "").split("/").pop() || "";
    const jpRes = await ctx.request.get(BASE + "/wp-json/chilly/v1/autocomplete?q=Japan");
    const jp = ((await jpRes.json()).results || []).find(d => d.name === "Japan")?.url || "";
    let oldLands = "";
    if (jp) { await go("/product-category/jp/"); oldLands = page.url(); await go(catPath); }
    rec("pretty-destination-slugs", view.name,
      /^[a-z][a-z-]{2,}$/.test(seg) && /\/japan\/?$/.test(jp) && /\/japan\/?$/.test(oldLands),
      `seg=${seg} japan=${jp} old-jp-lands=${oldLands}`);
    // Story 18 destination clauses
    const dest = await page.evaluate(() => ({
      marker: document.querySelector("[data-destination-page]")?.dataset || null,
      crumb: !!document.querySelector(".chilly-breadcrumb"),
      h1: document.querySelector("h1")?.textContent || "",
      rows: document.querySelectorAll(".chilly-plan-row").length,
      checked: document.querySelectorAll(".chilly-plan-row input:checked").length,
      fine: /not provided by supplier|Fair use|Network/.test(document.body.innerText),
      selPrice: document.querySelector(".chilly-selected-price")?.textContent || "",
      btn: (() => { const b=document.querySelector(".chilly-checkout-btn"); return b ? {disabled:b.disabled, dry:b.dataset.dryRun, h:b.getBoundingClientRect().height} : null; })(),
      rowH: document.querySelector(".chilly-plan-row")?.getBoundingClientRect().height || 0,
      loginWall: !!document.querySelector('input[name="password"]'),
    }));
    rec("destination-breadcrumb-heading", view.name, dest.crumb && /eSIM plans/.test(dest.h1), `crumb=${dest.crumb} h1=${dest.h1}`);
    rec("destination-plan-rows", view.name, dest.marker?.destinationPage === "live" && dest.rows >= 1 && dest.checked === 1, JSON.stringify(dest.marker)+` rows=${dest.rows} checked=${dest.checked}`);
    await page.click(".chilly-plan-details summary");
    await page.waitForTimeout(200);
    const fineOpen = await page.evaluate(() => ({
      open: !!document.querySelector(".chilly-plan-details[open]"),
      fine: /not provided by supplier|Fair use|Network/.test(document.body.innerText),
      cards: document.querySelectorAll(".chilly-plan-row").length }));
    rec("destination-fineprint", view.name, fineOpen.open && fineOpen.fine && fineOpen.cards >= 1, JSON.stringify(fineOpen));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-destination-plans-101.png` });
    let selChanged = dest.rows < 2;
    if (dest.rows >= 2) {
      const before = dest.selPrice;
      await page.click(".chilly-plan-row:nth-of-type(2) input, .chilly-plan-form .chilly-plan-row:nth-child(2)");
      await page.waitForTimeout(300);
      const after = await page.evaluate(() => document.querySelector(".chilly-selected-price")?.textContent || "");
      const expected = await page.evaluate(() => document.querySelector(".chilly-plan-row input:checked")?.dataset.priceLabel || "");
      selChanged = !!after && after === expected;
      rec("destination-selection-price", view.name, selChanged, `before=${before} after=${after}`);
    } else rec("destination-selection-price", view.name, !!dest.selPrice, `single row price=${dest.selPrice}`);
    rec("destination-checkout-dryrun", view.name, dest.btn && dest.btn.disabled && dest.btn.dry === "1" && !dest.loginWall, JSON.stringify(dest.btn)+` loginWall=${dest.loginWall}`);
    rec("destination-tap-targets", view.name, dest.rowH >= 48 && dest.btn && dest.btn.h >= 48, `rowH=${dest.rowH} btnH=${dest.btn?.h}`);
    // Story 54: days selector, Unlimited/Fixed toggle, dry-run cart/checkout
    const s54 = await page.evaluate(() => {
      const one = document.querySelector('.chilly-plan-row input[data-one-day="1"]');
      if (one) { one.checked = true; one.dispatchEvent(new Event("change", { bubbles: true })); }
      const btns = [...document.querySelectorAll(".chilly-data-toggle-btn")].map(b => b.textContent.trim());
      const btnCounts = btns.map(t => Number((t.match(/\((\d+)\)/) || [])[1]));
      return { hasOneDay: !!one, unit: one ? parseFloat(one.dataset.priceUsd) : 0, btns, btnCounts,
        rows: document.querySelectorAll(".chilly-plan-row").length,
        unlimited: document.querySelectorAll('.chilly-plan-row[data-plan-type="unlimited"]').length,
        fixed: document.querySelectorAll('.chilly-plan-row[data-plan-type="fixed"]').length };
    });
    await page.click(".chilly-days-plus"); await page.click(".chilly-days-plus");
    await page.waitForTimeout(200);
    const daysState = await page.evaluate(() => ({
      days: document.querySelector(".chilly-days-input")?.value,
      selectorVisible: !document.querySelector(".chilly-days-selector")?.hidden,
      breakdown: document.querySelector(".chilly-price-breakdown")?.textContent || "",
      total: document.querySelector(".chilly-selected-price")?.textContent || "",
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth }));
    const expectedTotal = "USD " + (s54.unit * 3).toFixed(2);
    rec("days-selector-total", view.name, s54.hasOneDay && daysState.days === "3" && daysState.selectorVisible &&
      daysState.total === expectedTotal && daysState.breakdown.includes("× 3 days") &&
      daysState.breakdown.includes(expectedTotal) && daysState.overflow <= 1,
      `unit=${s54.unit} days=${daysState.days} total=${daysState.total} expected=${expectedTotal} breakdown=${daysState.breakdown}`);
    await page.click(".chilly-days-minus"); await page.waitForTimeout(150);
    const afterMinus = await page.evaluate(() => document.querySelector(".chilly-days-input")?.value);
    await page.click('.chilly-data-toggle-btn[data-filter="fixed"]'); await page.waitForTimeout(200);
    const fixedState = await page.evaluate(() => ({
      visible: [...document.querySelectorAll(".chilly-plan-row")].filter(r => !r.hidden).length,
      visibleTypes: [...new Set([...document.querySelectorAll(".chilly-plan-row")].filter(r => !r.hidden).map(r => r.dataset.planType))],
      pressed: document.querySelector('.chilly-data-toggle-btn[data-filter="fixed"]')?.getAttribute("aria-pressed") }));
    await page.click('.chilly-data-toggle-btn[data-filter="unlimited"]'); await page.waitForTimeout(200);
    const unlState = await page.evaluate(() => ({
      visible: [...document.querySelectorAll(".chilly-plan-row")].filter(r => !r.hidden).length,
      visibleTypes: [...new Set([...document.querySelectorAll(".chilly-plan-row")].filter(r => !r.hidden).map(r => r.dataset.planType))],
      noMatch: !document.querySelector(".chilly-no-matching-plans")?.hidden,
      addDisabled: !!document.querySelector(".chilly-add-to-cart")?.disabled,
      selPrice: document.querySelector(".chilly-selected-price")?.textContent || "" }));
    await page.click('.chilly-data-toggle-btn[data-filter="all"]'); await page.waitForTimeout(200);
    const allState = await page.evaluate(() => [...document.querySelectorAll(".chilly-plan-row")].filter(r => !r.hidden).length);
    rec("data-type-toggle", view.name, s54.btns.length === 3 &&
      s54.btnCounts[0] === s54.rows && s54.btnCounts[1] === s54.unlimited && s54.btnCounts[2] === s54.fixed &&
      s54.unlimited + s54.fixed === s54.rows &&
      fixedState.visible === s54.fixed && fixedState.visibleTypes.join() === "fixed" && fixedState.pressed === "true" &&
      unlState.visible === s54.unlimited && (s54.unlimited === 0
        ? (unlState.noMatch && unlState.addDisabled && unlState.selPrice === "—")
        : unlState.visibleTypes.join() === "unlimited") &&
      allState === s54.rows && afterMinus === "2",
      `btns=${s54.btns.join("|")} rows=${s54.rows} unl=${s54.unlimited} fixed=${s54.fixed} fixedVis=${fixedState.visible} unlVis=${unlState.visible} allVis=${allState}`);
    const clampState = await page.evaluate(() => {
      const input = document.querySelector(".chilly-days-input");
      const one = document.querySelector('.chilly-plan-row input[data-one-day="1"]');
      one.checked = true; one.dispatchEvent(new Event("change", { bubbles: true }));
      input.value = "99"; input.dispatchEvent(new Event("change", { bubbles: true }));
      const hi = input.value;
      input.value = "0"; input.dispatchEvent(new Event("change", { bubbles: true }));
      const lo = input.value;
      input.value = "2"; input.dispatchEvent(new Event("change", { bubbles: true }));
      const multi = document.querySelector('.chilly-plan-row input[data-one-day="0"]');
      let multiHidden = null;
      if (multi) { multi.checked = true; multi.dispatchEvent(new Event("change", { bubbles: true }));
        multiHidden = document.querySelector(".chilly-days-selector")?.hidden; }
      one.checked = true; one.dispatchEvent(new Event("change", { bubbles: true }));
      return { hi, lo, multiHidden, hasMulti: !!multi };
    });
    const aedState = await page.evaluate(() => ({
      disabled: !!document.querySelector('.chilly-currency-select option[value="AED"]')?.disabled,
      break: document.querySelector(".chilly-price-breakdown")?.textContent || "" }));
    const aedBreak = aedState.break;
    rec("days-clamp-currency", view.name, clampState.hi === "30" && clampState.lo === "1" &&
      (!clampState.hasMulti || clampState.multiHidden === true)
      && aedState.disabled && /USD/.test(aedBreak) && !/AED/.test(aedBreak),
      `hi=${clampState.hi} lo=${clampState.lo} multiHidden=${clampState.multiHidden} aed=${aedBreak}`);
    // Story 55: Japan proves name-unlimited; United Arab Emirates has
    // no name-unlimited plan, so its unlimited rows can only come from
    // one-day + fair-use plans (DEF-019). Counts must match rows.
    for (const [destName, clause, noNameUnlimited] of [
      ["Japan", "data-type-toggle-unlimited-live", false],
      ["United Arab Emirates", "data-type-toggle-daily-fup-live", true],
    ]) {
      const acRes = await ctx.request.get(BASE
        + "/wp-json/chilly/v1/autocomplete?q=" + encodeURIComponent(destName));
      const destUrl = ((await acRes.json()).results || [])
        .find(d => d.name === destName)?.url || "";
      if (!destUrl) { rec(clause, view.name, false, `${destName} destination missing from live index`); continue; }
      await go(new URL(destUrl, BASE).pathname);
      await page.evaluate(() => {
        const fixed = document.querySelector('.chilly-plan-row[data-plan-type="fixed"] input');
        if (fixed) { fixed.checked = true; fixed.dispatchEvent(new Event("change", { bubbles: true })); }
      });
      await page.click('.chilly-data-toggle-btn[data-filter="unlimited"]'); await page.waitForTimeout(200);
      const st = await page.evaluate(() => {
        const rows = [...document.querySelectorAll(".chilly-plan-row")];
        const btnCounts = [...document.querySelectorAll(".chilly-data-toggle-btn")]
          .map(b => Number((b.textContent.match(/\((\d+)\)/) || [])[1]));
        return {
          visible: rows.filter(r => !r.hidden).length,
          types: [...new Set(rows.filter(r => !r.hidden).map(r => r.dataset.planType))],
          checkedType: document.querySelector(".chilly-plan-row input:checked")?.closest(".chilly-plan-row")?.dataset.planType,
          checkedVisible: !document.querySelector(".chilly-plan-row input:checked")?.closest(".chilly-plan-row")?.hidden,
          rows: rows.length,
          unlimited: rows.filter(r => r.dataset.planType === "unlimited").length,
          fixed: rows.filter(r => r.dataset.planType === "fixed").length,
          nameUnlimited: rows.filter(r => /unlimited/i.test(r.querySelector("input")?.dataset.planTitle || "")).length,
          btnCounts,
          note: document.querySelector(".chilly-unlimited-note")?.textContent || "",
          overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth };
      });
      rec(clause, view.name, st.visible >= 1 && st.visible === st.unlimited &&
        st.types.join() === "unlimited" && st.checkedType === "unlimited" && st.checkedVisible &&
        st.btnCounts[0] === st.rows && st.btnCounts[1] === st.unlimited && st.btnCounts[2] === st.fixed &&
        st.unlimited + st.fixed === st.rows && /fair-use speed/.test(st.note) && st.overflow <= 1 &&
        (!noNameUnlimited || st.nameUnlimited === 0),
        `${destName} unlimited visible=${st.visible} rows=${st.rows} fixed=${st.fixed} nameUnlimited=${st.nameUnlimited} btns=${st.btnCounts.join("/")} checked=${st.checkedType}`);
      await go(catPath);
    }
    // Story 61: travellers 1-10 multiplies the total before cart.
    const travState = await page.evaluate(() => {
      const one = document.querySelector('.chilly-plan-row input[data-one-day="1"]');
      one.checked = true; one.dispatchEvent(new Event("change", { bubbles: true }));
      const days = document.querySelector(".chilly-days-input");
      days.value = "2"; days.dispatchEvent(new Event("change", { bubbles: true }));
      const trav = document.querySelector(".chilly-travellers-input");
      const setTrav = v => { trav.value = v;
        trav.dispatchEvent(new Event("change", { bubbles: true })); return trav.value; };
      const hi = setTrav("99"), lo = setTrav("0"); setTrav("3"); // bounds clamp 10/1
      return { hi, lo, value: trav.value, label: trav.getAttribute("aria-label"),
        btnH: document.querySelector(".chilly-travellers-plus")?.getBoundingClientRect().height || 0,
        total: document.querySelector(".chilly-selected-price")?.textContent || "",
        breakdown: document.querySelector(".chilly-price-breakdown")?.textContent || "",
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth };
    });
    const travExpected = "USD " + (s54.unit * 2 * 3).toFixed(2);
    rec("travellers-quantity", view.name, travState.hi === "10" && travState.lo === "1" &&
      travState.value === "3" && travState.label === "Number of travellers" && travState.btnH >= 44 &&
      travState.total === travExpected && travState.breakdown.includes("× 2 days × 3 travellers") &&
      travState.breakdown.includes(travExpected) && travState.overflow <= 1,
      `hi=${travState.hi} lo=${travState.lo} total=${travState.total} expected=${travExpected} breakdown=${travState.breakdown}`);
    await page.click(".chilly-add-to-cart"); await page.waitForTimeout(200);
    const added = await page.evaluate(() => ({
      note: document.querySelector(".chilly-added-note")?.textContent || "",
      badge: document.querySelector(".chilly-cart-count")?.textContent || "",
      stored: JSON.parse(localStorage.getItem("chilly-dryrun-cart") || "[]") }));
    const cartExpected = travExpected;
    rec("add-to-cart-dryrun", view.name, /Added to cart/.test(added.note) && added.badge === "3" &&
      added.stored.length === 1 && added.stored[0].days === 2 &&
      added.stored[0].travellers === 3 && added.stored[0].oneDay === true,
      `note=${added.note} badge=${added.badge} stored=${JSON.stringify(added.stored).slice(0, 200)}`);
    await page.click(".chilly-view-cart"); await page.waitForLoadState("domcontentloaded"); await page.waitForTimeout(800);
    const cartState = await page.evaluate(() => ({
      panel: !!document.querySelector('[data-dryrun-panel="cart"]'),
      items: document.querySelectorAll(".chilly-cart-item").length,
      text: document.querySelector('[data-dryrun-panel="cart"]')?.innerText || "",
      total: document.querySelector(".chilly-cart-total")?.textContent || "",
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth }));
    await page.click(".chilly-cart-qty-plus"); await page.waitForTimeout(200);
    const qtyUp = await page.evaluate(() => ({
      total: document.querySelector(".chilly-cart-total")?.textContent || "",
      text: document.querySelector('[data-dryrun-panel="cart"]')?.innerText || "" }));
    await page.click(".chilly-cart-qty-minus"); await page.waitForTimeout(200);
    const qtyBack = await page.evaluate(() => document.querySelector(".chilly-cart-total")?.textContent || "");
    rec("cart-clear-total", view.name, cartState.panel && cartState.items === 1 &&
      cartState.total === cartExpected && cartState.text.includes("× 2 days × 3 travellers") &&
      qtyUp.total === "USD " + (s54.unit * 2 * 4).toFixed(2) &&
      qtyUp.text.includes("× 4 travellers") && qtyBack === cartExpected &&
      cartState.overflow <= 1,
      `items=${cartState.items} total=${cartState.total} qtyUp=${qtyUp.total} qtyBack=${qtyBack} expected=${cartExpected}`);
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-cart.png` });
    await page.click(".chilly-go-checkout"); await page.waitForLoadState("domcontentloaded"); await page.waitForTimeout(800);
    const coState = await page.evaluate(() => ({
      panel: !!document.querySelector('[data-dryrun-panel="checkout"]'),
      items: document.querySelectorAll(".chilly-cart-item").length,
      total: document.querySelector(".chilly-cart-total")?.textContent || "",
      pay: (() => { const b = document.querySelector(".chilly-pay-btn"); return b ? { disabled: b.disabled, dry: b.dataset.dryRun, text: b.textContent.trim() } : null; })(),
      text: document.querySelector('[data-dryrun-panel="checkout"]')?.innerText || "",
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth }));
    // Story 30: complete fine print before checkout.
    const fineState = await page.evaluate(() => ({
      cartFine: document.querySelector('[data-dryrun-panel="checkout"] .chilly-cart-fine')?.textContent || "",
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth }));
    rec("fine-print-before-checkout", view.name,
      ["Speed:", "Fair use:", "Hotspot:", "Network:", "Validity:", "Activation:"].every(k => fineState.cartFine.includes(k)) &&
      fineState.overflow <= 1,
      `checkoutFine=${fineState.cartFine.slice(0, 220)}`);
    rec("checkout-dryrun-summary", view.name, coState.panel && coState.items === 1 &&
      coState.total === cartExpected && coState.text.includes("× 2 days × 3 travellers") &&
      coState.pay && coState.pay.disabled && coState.pay.dry === "1" &&
      /no payment is taken/.test(coState.text) && coState.overflow <= 1,
      `items=${coState.items} total=${coState.total} pay=${JSON.stringify(coState.pay)}`);
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-checkout-dryrun.png` });
    await go("/cart/");
    await page.click(".chilly-clear-cart"); await page.waitForTimeout(200);
    const cleared = await page.evaluate(() => ({
      items: document.querySelectorAll(".chilly-cart-item").length,
      emptyVisible: !document.querySelector(".chilly-cart-empty")?.hidden }));
    rec("cart-clear-empties", view.name, cleared.items === 0 && cleared.emptyVisible, JSON.stringify(cleared));
    // Story 61: legacy item without travellers defaults to 1, labelled.
    await page.evaluate(() => localStorage.setItem("chilly-dryrun-cart", JSON.stringify(
      [{ id: "legacy", title: "Legacy plan", destination: "Test", unitUsd: 5, days: 2 }])));
    await go("/cart/");
    const legacy = await page.evaluate(() => ({
      text: document.querySelector('[data-dryrun-panel="cart"]')?.innerText || "",
      total: document.querySelector(".chilly-cart-total")?.textContent || "",
      badge: document.querySelector(".chilly-cart-count")?.textContent || "",
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth }));
    rec("travellers-legacy-cart", view.name, legacy.total === "USD 10.00" && legacy.badge === "1" &&
      legacy.text.includes("× 2 days × 1 traveller") && legacy.overflow <= 1,
      `total=${legacy.total} badge=${legacy.badge} text=${legacy.text.slice(0, 160)}`);
    await page.click(".chilly-clear-cart"); await page.waitForTimeout(200);
    await go(catPath);
    await page.evaluate(() => {
      const one = document.querySelector('.chilly-plan-row input[data-one-day="1"]');
      one.checked = true; one.dispatchEvent(new Event("change", { bubbles: true }));
    });
    await page.click(".chilly-add-to-cart"); await page.waitForTimeout(200);
    await go("/cart/");
    await page.click(".chilly-cart-remove"); await page.waitForTimeout(200);
    const removed = await page.evaluate(() => ({
      items: document.querySelectorAll(".chilly-cart-item").length,
      badgeHidden: !!document.querySelector(".chilly-cart-count")?.hidden }));
    rec("cart-remove-item", view.name, removed.items === 0 && removed.badgeHidden, JSON.stringify(removed));
    await go(catPath);
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-destination.png` });

    // PRODUCT + plan selection / dry-run purchasable state
    if (!firstProduct) {
      const sp = await ctx.request.get(BASE + "/wp-json/wc/store/v1/products?per_page=1");
      firstProduct = ((await sp.json())[0] || {}).permalink || "";
    }
    if (!firstProduct) throw new Error("no live product link on home or store API");
    const prodPath = new URL(firstProduct, BASE).pathname;
    r = await go(prodPath);
    const prod = await page.evaluate(() => ({
      text: document.body.innerText.slice(0, 4000),
      price: !!document.querySelector(".price, .woocommerce-Price-amount"),
      addBtn: (() => { const b = document.querySelector(".single_add_to_cart_button, button[name=add-to-cart], .add_to_cart_button"); return b ? !(b.disabled || b.classList.contains("disabled")) : false; })(),
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    }));
    rec("product-page", view.name, r.status() < 400 && prod.price && prod.overflow <= 1, `${prodPath} status=${r.status()} price=${prod.price}`);
    rec("product-dryrun-not-purchasable", view.name, prod.addBtn === false, `enabledAddBtn=${prod.addBtn}`);
    rec("product-fineprint", view.name, /validity|days|GB|data/i.test(prod.text), prod.text.replace(/\s+/g, " ").slice(0, 160));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-product.png` });
    // Story 67: structured data parses and never lies, in all 4 views.
    const ld = () => page.evaluate(() => {
      const nodes = []; let bad = 0;
      const walk = (x) => { if (Array.isArray(x)) return x.forEach(walk);
        if (x && typeof x === "object") { if (x["@type"]) nodes.push(x); Object.values(x).forEach(walk); } };
      for (const s of document.querySelectorAll('script[type="application/ld+json"]')) {
        try { walk(JSON.parse(s.textContent)); } catch { bad++; } }
      const offers = nodes.filter(n => n["@type"] === "Product")
        .flatMap(p => [].concat(p.offers || []));
      return { bad, types: nodes.map(n => n["@type"]), raw: JSON.stringify(nodes),
        products: nodes.filter(n => n["@type"] === "Product").length, offers,
        org: nodes.filter(n => n["@type"] === "Organization"),
        site: nodes.filter(n => n["@type"] === "WebSite"),
        robots: document.querySelector('meta[name="robots"]')?.content || "" };
    });
    const ldProd = await ld();
    await go(catPath); const ldDest = await ld();
    await go("/"); const ldHome = await ld();
    const honest = (d) => d.bad === 0 && d.products >= 1 && d.offers.length >= 1
      && d.offers.every(o => o.priceCurrency === "USD" && /^\d+\.\d{2}$/.test(o.price)
        && o.availability === "https://schema.org/OutOfStock")
      && !/InStock|aggregateRating|"review"/.test(d.raw);
    rec("structured-data", view.name,
      honest(ldProd) && honest(ldDest)
      && ldDest.types.includes("BreadcrumbList") && ldDest.types.includes("ItemList")
      && ldHome.bad === 0 && ldHome.org.length === 1
      && Object.keys(ldHome.org[0]).sort().join() === "@type,name,url"
      && ldHome.site.some(w => String(w.potentialAction?.target || "")
        .includes("s={search_term_string}") && String(w.potentialAction.target).includes("post_type=product"))
      && /noindex/.test(ldHome.robots) && !/aggregateRating|"review"/.test(ldHome.raw),
      `prod=${ldProd.types.join(",")} dest=${ldDest.types.join(",")} home=${ldHome.types.join(",")} offers=${ldDest.offers.length} robots=${ldHome.robots}`);

    // CART / CHECKOUT / ACCOUNT render (no order, no account creation)
    for (const [label, path, re] of [
      ["cart", "/cart/", /cart|basket|empty/i],
      ["checkout", "/checkout/", /checkout|billing|cart is empty/i],
      ["account", "/my-account/", /login/i],
    ]) {
      r = await go(path);
      const d = await page.evaluate(() => ({
        text: document.body.innerText.slice(0, 4000),
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        userField: !!document.querySelector('input[name="username"], input#username'),
        passField: !!document.querySelector('input[name="password"], input#password, input[type="password"]'),
        marker: document.querySelector("[data-checkout-dry-run]")?.dataset || null, chat: !!document.querySelector(".chilly-chat-btn"),
        url: location.pathname,
      }));
      let ok = r.status() < 400 && re.test(d.text) && d.overflow <= 1;
      if (label === "account") ok = ok && d.userField && d.passField;
      if (label === "checkout" || label === "cart") ok = ok && !d.chat;
      if (label === "checkout") ok = ok && d.marker && d.marker.state === "dry_run_complete" && d.marker.balance === d.marker.ledger && (/cart is empty/i.test(d.text) || /billing/i.test(d.text));
      rec(`${label}-render`, view.name, ok, `status=${r.status()} url=${d.url} user=${d.userField} pass=${d.passField} marker=${JSON.stringify(d.marker)} overflow=${d.overflow}`);
      await page.screenshot({ path: `${OUT}screenshots/${view.name}-${label}.png` });
    }
    // Story 19 parity: footer/support/legal/chatbot/SEO, coming-soon absent.
    r = await go("/");
    const parity = await page.evaluate(() => ({
      text: document.body.innerText,
      footerLinks: [...document.querySelectorAll(".chilly-footer a")].map(a => a.getAttribute("href")),
      marker: document.querySelector("[data-parity]")?.dataset || null,
      desc: document.querySelector('meta[name="description"]')?.content || "",
      robots: document.querySelector('meta[name="robots"]')?.content || "",
      chatBtn: !!document.querySelector(".chilly-chat-btn"),
    }));
    rec("footer-links", view.name, ["/shop/","/support/","/privacy-policy/","/terms/","/refund-policy/","/my-account/"].every(h => parity.footerLinks.includes(h)), parity.footerLinks.join(","));
    rec("coming-soon-absent", view.name, !/Great things are on the horizon|Something big is brewing/.test(parity.text) && parity.marker?.comingSoon === "off", JSON.stringify(parity.marker));
    rec("seo-meta", view.name, parity.desc.length > 20 && /noindex/.test(parity.robots), `desc=${parity.desc.slice(0,60)} robots=${parity.robots}`);
    if (view.width <= 1024) await go("/support/");
    const chatClear134 = await page.evaluate(() => { const c=document.querySelector(".chilly-chat-btn")?.getBoundingClientRect(); const b=document.querySelector(".chilly-bottom-bar")?.getBoundingClientRect(); return !b || getComputedStyle(document.querySelector(".chilly-bottom-bar")).display==="none" || (c && c.bottom <= b.top); });
    rec("chat-clear-134", view.name, chatClear134, `clear=${chatClear134}`);
    await page.click(".chilly-chat-btn");
    await page.fill(".chilly-chat-input", "refund please");
    await page.click(".chilly-chat-form button[type=submit]");
    await page.waitForTimeout(300);
    const chat = await page.evaluate(() => ({ open: !document.querySelector(".chilly-chat-panel")?.hidden, text: document.querySelector(".chilly-chat-log")?.innerText || "" }));
    rec("chatbot", view.name, parity.chatBtn && chat.open && /refund policy/i.test(chat.text), chat.text.slice(0,120));
    // Story 74 (DEF-035): handoff prefilled from the question, consent
    // present and unchecked, not-AI label, no overflow. Never submits.
    await page.click(".chilly-chat-handoff-btn");
    await page.waitForTimeout(200);
    const handoff = await page.evaluate(() => {
      const f = document.querySelector(".chilly-chat-handoff-form");
      const consent = f?.querySelector('input[name="support_consent"]');
      return { present: !!f && !f.hidden,
        topic: f?.querySelector('[name="support_topic"]')?.value || "",
        message: f?.querySelector('[name="support_message"]')?.value || "",
        email: !!f?.querySelector('input[name="support_email"]'),
        consent: !!consent && consent.required && !consent.checked,
        source: f?.querySelector('input[name="support_source"]')?.value || "",
        notAi: /not AI/i.test(document.querySelector(".chilly-chat-panel")?.innerText || ""),
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth };
    });
    rec("chatbot-handoff", view.name, handoff.present && handoff.topic === "Refund" && /refund please/i.test(handoff.message) && handoff.email && handoff.consent && handoff.source === "chatbot" && handoff.notAi && handoff.overflow <= 1, JSON.stringify(handoff).slice(0,200));
    await page.keyboard.press("Escape");
    await page.waitForTimeout(200);
    const chatClosed = await page.evaluate(() => document.querySelector(".chilly-chat-panel")?.hidden === true);
    rec("chatbot-close", view.name, chatClosed, `closed=${chatClosed}`);
    // Story 92 (DEF-053): separate chatbot plugin dry-run preview.
    // Widget opens, consent required, cited guided fallback without
    // a key, honest unknown, ticket confirmation then dry-run with
    // no external send, Escape closes, overflow and theme checked.
    // Story 95 (DEF-056): closed by default must not block clicks,
    // and QA checks the specific visible consent checkbox inside
    // the open panel, never a hidden box by bare class.
    const aiClosedDefault = await page.evaluate(() =>
      document.querySelector(".chilly-ai-panel")?.hidden === true
      && getComputedStyle(document.querySelector(".chilly-ai-panel")).display === "none"
      && document.querySelector(".chilly-ai-btn")?.getAttribute("aria-expanded") === "false");
    await page.click(".chilly-ai-btn");
    await page.waitForSelector(".chilly-ai-panel:not([hidden]) .chilly-ai-consent-box", { state: "visible" });
    const aiOpen = await page.evaluate(() => ({
      open: !document.querySelector(".chilly-ai-panel")?.hidden,
      consent: !!document.querySelector(".chilly-ai-panel:not([hidden]) .chilly-ai-consent-box")?.required,
      consentChecked: !!document.querySelector(".chilly-ai-panel:not([hidden]) .chilly-ai-consent-box")?.checked,
      dryRun: document.querySelector("[data-chilly-chatbot-plugin]")?.dataset.dryRun || "",
      labelled: /Answers only from this website/.test(
        document.querySelector(".chilly-ai-panel")?.innerText || ""),
    }));
    await page.check(".chilly-ai-panel:not([hidden]) .chilly-ai-consent-box");
    await page.fill(".chilly-ai-input", "refund policy");
    await page.click(".chilly-ai-send");
    await page.waitForFunction(() =>
      /Guided fallback|not an AI answer/.test(
        document.querySelector(".chilly-ai-log")?.innerText || ""),
      null, { timeout: 15000 });
    await page.fill(".chilly-ai-input", "zxqwkj blorp nonexistent");
    await page.click(".chilly-ai-send");
    await page.waitForFunction(() =>
      /I do not know/.test(document.querySelector(".chilly-ai-log")?.innerText || ""),
      null, { timeout: 15000 });
    await page.fill(".chilly-ai-input", "I need a human agent");
    await page.click(".chilly-ai-send");
    await page.waitForFunction(() =>
      !document.querySelector(".chilly-ai-confirm")?.hidden,
      null, { timeout: 15000 });
    // Story 100 (DEF-061): Confirm must be visibly rendered in
    // the viewport when it appears, with no QA scrolling to
    // reveal it; the app itself keeps it in view. Rect, panel
    // rect and a centre hit test are recorded either way.
    // Story 104 (DEF-065): a zero rect means not rendered, so
    // QA also records the hidden flag, computed display and
    // button count, and requires the rect inside the panel.
    await page.waitForTimeout(200);
    const aiConfirm = await page.evaluate(() => {
      const c = document.querySelector(".chilly-ai-confirm");
      const p = document.querySelector(".chilly-ai-panel");
      const r = c?.getBoundingClientRect();
      const pr = p?.getBoundingClientRect();
      const hit = r ? document.elementFromPoint(
        r.left + r.width / 2, r.top + r.height / 2) : null;
      return {
        prompt: /create a support ticket/.test(
          document.querySelector(".chilly-ai-log")?.innerText || ""),
        citations: document.querySelectorAll(".chilly-ai-log a").length,
        confirmHidden: !!c?.hidden,
        confirmDisplay: c ? getComputedStyle(c).display : "",
        confirmCount: document.querySelectorAll(
          ".chilly-ai-confirm").length,
        confirmVisible: !!r && !!pr && !c.hidden
          && getComputedStyle(c).display !== "none"
          && document.querySelectorAll(
            ".chilly-ai-confirm").length === 1
          && r.height >= 44 && r.width >= 44 && r.top >= 0
          && r.bottom <= window.innerHeight && r.left >= 0
          && r.right <= window.innerWidth
          && r.top >= pr.top && r.bottom <= pr.bottom
          && r.left >= pr.left && r.right <= pr.right
          && (hit === c || c.contains(hit)),
        confirmRect: r ? [Math.round(r.left), Math.round(r.top),
          Math.round(r.right), Math.round(r.bottom)] : null,
        panelRect: pr ? [Math.round(pr.left), Math.round(pr.top),
          Math.round(pr.right), Math.round(pr.bottom)] : null,
        viewport: [window.innerWidth, window.innerHeight],
      };
    });
    if (aiConfirm.confirmVisible) {
      await page.click(".chilly-ai-confirm");
      await page.waitForFunction(() =>
        /Dry-run: no ticket was created and nothing was sent/.test(
          document.querySelector(".chilly-ai-log")?.innerText || ""),
        null, { timeout: 15000 });
    }
    const aiDone = await page.evaluate(() => ({
      externalSend: document.querySelector("[data-chilly-chatbot-plugin]")
        ?.dataset.externalSend || "",
      overflow: document.documentElement.scrollWidth
        - document.documentElement.clientWidth,
      theme: document.documentElement.getAttribute("data-theme") || "",
    }));
    await page.keyboard.press("Escape");
    await page.waitForTimeout(200);
    const aiClosed = await page.evaluate(() =>
      document.querySelector(".chilly-ai-panel")?.hidden === true
      && document.activeElement?.classList.contains("chilly-ai-btn"));
    rec("chatbot-plugin-92", view.name,
      aiClosedDefault && aiOpen.open && aiOpen.consent && !aiOpen.consentChecked
      && aiOpen.dryRun === "1" && aiOpen.labelled
      && aiConfirm.prompt && aiConfirm.citations >= 1
      && aiConfirm.confirmVisible === true
      && aiDone.externalSend === "0" && aiDone.overflow <= 1
      && aiDone.theme === view.scheme && aiClosed,
      JSON.stringify({ aiClosedDefault, aiOpen, aiConfirm, aiDone, aiClosed }).slice(0, 1200));
    for (const [label,path,re] of [["support-page","/support/",/support/i],["privacy-page","/privacy-policy/",/privacy/i],["terms-page","/terms/",/terms/i],["refund-page","/refund-policy/",/refund/i]]) {
      r = await go(path);
      const d = await page.evaluate(() => ({ text: document.body.innerText, overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth, form: !!document.querySelector("form") }));
      rec(label, view.name, r.status() < 400 && re.test(d.text) && d.overflow <= 1 && (label !== "support-page" || d.form), `status=${r.status()} overflow=${d.overflow} form=${d.form}`);
      await page.screenshot({ path: `${OUT}screenshots/${view.name}-${label}.png` });
    }
    // Story 20 login/social/dashboard.
    r = await go("/login/");
    const login = await page.evaluate(() => ({ text: document.body.innerText, card: !!document.querySelector("[data-login-card]"),
      emails: document.querySelectorAll('[data-login-card] input[type="email"]').length,
      codes: document.querySelectorAll('[data-login-card] input[name="login_code"]').length,
      accountType: !!document.querySelector('[data-login-card] select[name="login_role"]') || /Account type/.test(document.body.innerText),
      getCode: [...document.querySelectorAll("[data-login-card] button")].filter(b => /Get code/.test(b.textContent)).length,
      social: document.querySelectorAll(".chilly-social button").length,
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth }));
    rec("login-card", view.name, r.status() < 400 && login.card && login.emails === 1 && login.codes === 0
      && login.getCode === 1 && !login.accountType && login.overflow <= 1, JSON.stringify(login).slice(0,300));
    rec("login-unified-126", view.name, login.emails === 1 && !login.accountType
      && login.social === 0 && !/coming soon/i.test(login.text), JSON.stringify(login).slice(0,300));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-login.png` });
    r = await go("/wallet/");
    const dash = await page.evaluate(() => ({ text: document.body.innerText, overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth }));
    rec("dashboard-wallet", view.name, r.status() < 400 && /login|wallet/i.test(dash.text) && dash.overflow <= 1, dash.text.slice(0,120));
    for (const [label,path,re] of [["affiliate-surface","/affiliate/",/affiliate|login/i],["reseller-surface","/partner/",/reseller|partner|login/i]]) {
      r = await go(path);
      const d = await page.evaluate(() => ({ text: document.body.innerText, overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth }));
      rec(label, view.name, r.status() < 400 && re.test(d.text) && d.overflow <= 1, `status=${r.status()} overflow=${d.overflow} ` + d.text.slice(0,80));
      await page.screenshot({ path: `${OUT}screenshots/${view.name}-${label}.png` });
    }
    // STORY 57: compatibility check page + header/footer/destination links
    r = await go("/compatibility/");
    const compat = await page.evaluate(() => ({
      text: document.body.innerText,
      marker: document.querySelector("[data-compatibility-check]")?.dataset || null,
      headerLink: [...document.querySelectorAll(".chilly-header a")].some(a => (a.getAttribute("href") || "").includes("/compatibility/")),
      footerLink: [...document.querySelectorAll(".chilly-footer a")].some(a => (a.getAttribute("href") || "").includes("/compatibility/")),
      inputs: document.querySelectorAll("[data-compatibility-check] form, [data-compatibility-check] input").length,
      ctaH: document.querySelector(".chilly-compat-cta")?.getBoundingClientRect().height || 0,
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      theme: document.documentElement.getAttribute("data-theme"),
    }));
    let destCompatLink = false;
    if (firstCategory) {
      await go(new URL(firstCategory, BASE).pathname);
      destCompatLink = await page.evaluate(() => [...document.querySelectorAll(".chilly-destination a")]
        .some(a => (a.getAttribute("href") || "").includes("/compatibility/")));
      await go("/compatibility/");
    }
    rec("data-compatibility-check-live", view.name,
      r.status() < 400 && compat.marker?.compatibilityCheck === "live"
      && /carrier-unlocked/i.test(compat.text) && compat.text.includes("*#06#")
      && /EID/.test(compat.text) && /check the manufacturer/i.test(compat.text)
      && /cannot check your exact phone/i.test(compat.text) && /unknown/i.test(compat.text)
      && !compat.headerLink && compat.footerLink && destCompatLink
      && compat.inputs === 0 && compat.ctaH >= 48 && compat.overflow <= 1 && compat.theme === view.scheme,
      `status=${r.status()} header=${compat.headerLink} footer=${compat.footerLink} dest=${destCompatLink} inputs=${compat.inputs} ctaH=${compat.ctaH} overflow=${compat.overflow} theme=${compat.theme}`);
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-compatibility.png` });
    // STORY 60: cookie page lists real storage, change choice, footer reopen.
    r = await go("/cookies/");
    const cookiePage = await page.evaluate(() => ({ text: document.body.innerText,
      marker: document.querySelector("[data-cookie-page]")?.dataset || null,
      status: document.querySelector("[data-cookie-status]")?.textContent || "",
      footer: [...document.querySelectorAll(".chilly-footer a")].some(a => (a.getAttribute("href") || "").includes("/cookies/")),
      settings: !!document.querySelector("[data-cookie-settings]"),
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      theme: document.documentElement.getAttribute("data-theme") }));
    await page.click('[data-cookie-page] [data-cookie-choice="accepted"]'); await page.waitForTimeout(300);
    const accepted = await page.evaluate(() => ({ choice: window.chillyConsent?.(),
      status: document.querySelector("[data-cookie-status]")?.textContent || "" }));
    await page.click("[data-cookie-settings]"); await page.waitForTimeout(300);
    const reopened = await page.evaluate(() => !document.querySelector("[data-cookie-consent]")?.hidden);
    await page.click('[data-cookie-consent] [data-cookie-choice="rejected"]');
    rec("cookie-page", view.name, r.status() < 400 && cookiePage.marker?.cookiePage === "live"
      && /no analytics or advertising cookies/i.test(cookiePage.text) && cookiePage.text.includes("chilly_ref")
      && cookiePage.text.includes("chilly_cookie_consent") && /rejected/.test(cookiePage.status)
      && cookiePage.footer && cookiePage.settings && cookiePage.overflow <= 1 && cookiePage.theme === view.scheme
      && accepted.choice === "accepted" && /accepted/.test(accepted.status) && reopened,
      JSON.stringify({ cookiePage, accepted, reopened }).slice(0, 380));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-cookies.png` });
    // STORY 63: install guides page + footer/help links.
    r = await go("/install/");
    const install = await page.evaluate(() => ({
      text: document.body.innerText,
      marker: document.querySelector("[data-install-guides]")?.dataset || null,
      h1: document.querySelectorAll("[data-install-guides] h1").length,
      h2: document.querySelectorAll("[data-install-guides] h2").length,
      lists: document.querySelectorAll("[data-install-guides] ol, [data-install-guides] ul").length,
      inputs: document.querySelectorAll("[data-install-guides] form, [data-install-guides] input").length,
      footerLink: [...document.querySelectorAll(".chilly-footer a")].some(a => (a.getAttribute("href") || "").includes("/install/")),
      compatLink: [...document.querySelectorAll("[data-install-guides] a")].some(a => (a.getAttribute("href") || "").includes("/compatibility/")),
      linkH: Math.min(...[...document.querySelectorAll(".chilly-install-link")].map(a => a.getBoundingClientRect().height)),
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      theme: document.documentElement.getAttribute("data-theme") }));
    await go("/support/");
    await page.fill(".chilly-help-input", "install"); await page.waitForTimeout(300);
    const installHelp = await page.evaluate(() => [...document.querySelectorAll("[data-help-topic]")]
      .filter(li => !li.hidden).map(li => li.querySelector("a")?.getAttribute("href") || ""));
    rec("install-guides", view.name, r.status() < 400 && install.marker?.installGuides === "live"
      && install.h1 === 1 && install.h2 >= 5 && install.lists >= 5 && install.inputs === 0
      && /Before you start/.test(install.text) && /Install on iPhone/.test(install.text)
      && /Install on Android/.test(install.text) && /No signal/.test(install.text)
      && /no QR code is delivered yet/.test(install.text)
      && /only if the fine print/.test(install.text)
      && install.footerLink && install.compatLink && install.linkH >= 44
      && installHelp.some(h => h.includes("/install/"))
      && install.overflow <= 1 && install.theme === view.scheme,
      JSON.stringify({ install: { ...install, text: install.text.slice(0, 120) }, installHelp }).slice(0, 380));
    await go("/install/");
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-install.png` });
    // STORY 62: help search on existing /support/ page.
    r = await go("/support/");
    const help0 = await page.evaluate(() => ({
      marker: document.querySelector("[data-help-search]")?.dataset || null,
      topics: [...document.querySelectorAll("[data-help-topic]")].filter(li => !li.hidden).length,
      hrefs: [...document.querySelectorAll("[data-help-topic] a")].map(a => a.getAttribute("href") || ""),
      count: document.querySelector("[data-help-count]")?.textContent || "",
      live: document.querySelector("[data-help-count]")?.getAttribute("aria-live") || "",
      label: !!document.querySelector('label[for="chilly-help-input"]'),
      inputH: document.querySelector(".chilly-help-input")?.getBoundingClientRect().height || 0,
      form: !!document.querySelector("#chilly-support-form form"),
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      theme: document.documentElement.getAttribute("data-theme") }));
    await page.fill(".chilly-help-input", "refund"); await page.waitForTimeout(300);
    const help1 = await page.evaluate(() => ({
      shown: [...document.querySelectorAll("[data-help-topic]")].filter(li => !li.hidden)
        .map(li => li.querySelector("a")?.getAttribute("href") || ""),
      count: document.querySelector("[data-help-count]")?.textContent || "",
      clearVisible: !document.querySelector("[data-help-clear]")?.hidden }));
    await page.fill(".chilly-help-input", "zzzznope"); await page.waitForTimeout(300);
    const help2 = await page.evaluate(() => ({
      shown: [...document.querySelectorAll("[data-help-topic]")].filter(li => !li.hidden).length,
      emptyVisible: !document.querySelector("[data-help-empty]")?.hidden,
      emptyText: document.querySelector("[data-help-empty]")?.innerText || "",
      emptyHref: document.querySelector("[data-help-empty] a")?.getAttribute("href") || "" }));
    await page.click("[data-help-clear]"); await page.waitForTimeout(300);
    const help3 = await page.evaluate(() => ({
      shown: [...document.querySelectorAll("[data-help-topic]")].filter(li => !li.hidden).length,
      value: document.querySelector(".chilly-help-input")?.value ?? "missing",
      focused: document.activeElement?.id || "",
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth }));
    rec("help-search", view.name, r.status() < 400 && help0.marker?.helpSearch === "live"
      && help0.topics >= 9 && help0.hrefs.every(h => { try { return new URL(h, BASE).origin === new URL(BASE).origin; } catch { return false; } })
      && /help topics/.test(help0.count) && help0.live === "polite" && help0.label
      && help0.inputH >= 44 && help0.form && help0.overflow <= 1 && help0.theme === view.scheme
      && help1.shown.length >= 1 && help1.shown.every(h => h.includes("refund"))
      && /1 help topic/.test(help1.count) && help1.clearVisible
      && help2.shown === 0 && help2.emptyVisible && /No help topic matches/.test(help2.emptyText)
      && help2.emptyHref.includes("/support/#chilly-support-form")
      && help3.shown === help0.topics && help3.value === "" && help3.focused === "chilly-help-input"
      && help3.overflow <= 1,
      JSON.stringify({ help0, help1, help2, help3 }).slice(0, 380));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-help-search.png` });
    // STORY 75/77: support ops inbox is admin-only. Logged out, fetch
    // the admin URL with redirects off (DEF-038): WordPress must
    // answer a redirect to the same-origin /wp-login.php path with
    // no inbox marker, no resolve input and no ticket or contact
    // line in the body; a bare 403 or a 200 never passes. The
    // browser never navigates to wp-admin or wp-login, so the host
    // human challenge page never loads. QA never logs in, never
    // resolves, never creates a ticket.
    const supportOps = await adminLockedFetch("/wp-admin/admin.php?page=chilly-support-inbox");
    rec("support-ops-locked", view.name,
      adminLocked(supportOps, ["data-support-ops", /name\s*=\s*["']ticket_id["']/, "Support ticket:", "Contact:"]),
      `status=${supportOps.status} location=${supportOps.location.slice(0, 120)} bytes=${supportOps.body.length}`);
    // STORY 76: backup readiness is admin-only. Logged out, fetch
    // the admin URL with redirects off (DEF-038 pattern): redirect
    // to same-origin /wp-login.php only, no readiness marker, no
    // manifest, no last-backup line; bare 403 or 200 never passes.
    // Never navigates, logs in, downloads or restores.
    const backupReadiness = await adminLockedFetch("/wp-admin/admin.php?page=chilly-backup-readiness");
    rec("backup-readiness-locked", view.name,
      adminLocked(backupReadiness, ["data-backup-readiness", "data-backup-manifest", "data-last-backup", "Last backup:"]),
      `status=${backupReadiness.status} location=${backupReadiness.location.slice(0, 120)} bytes=${backupReadiness.body.length}`);
    // STORY 80: service banner admin page is locked for anonymous
    // visitors (Story 77 fetch pattern) and the home banner state
    // is truthful: off marker, or on with a 44px dismiss that
    // hides it for the session. QA never logs in or saves.
    const serviceBanner = await adminLockedFetch("/wp-admin/admin.php?page=chilly-service-banner");
    rec("service-banner-locked", view.name,
      adminLocked(serviceBanner, ["data-service-banner-admin", "banner_text", "Show the banner"]),
      `status=${serviceBanner.status} location=${serviceBanner.location.slice(0, 120)} bytes=${serviceBanner.body.length}`);
    // STORY 154: Chilly Ops admin page is locked for anonymous
    // visitors (Story 77 fetch pattern): redirect to same-origin
    // /wp-login.php only, no ops marker or ledger line in body.
    const chillyOps = await adminLockedFetch("/wp-admin/admin.php?page=chilly-ops");
    rec("chilly-ops-locked", view.name,
      adminLocked(chillyOps, ["data-chilly-ops", "Ledger reconciliation", "Supplier balance", "Zero-total approvals"]),
      `status=${chillyOps.status} location=${chillyOps.location.slice(0, 120)} bytes=${chillyOps.body.length}`);
    r = await go("/");
    const banner0 = await page.evaluate(() => {
      const b = document.querySelector("[data-service-banner]");
      const d = document.querySelector("[data-service-banner-dismiss]");
      return { state: b?.dataset.serviceBanner || "missing",
        visible: !!b && !b.hidden && b.getBoundingClientRect().height > 0,
        dismissH: d ? d.getBoundingClientRect().height : 0,
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth };
    });
    let bannerOk = banner0.overflow <= 1 && (
      (banner0.state === "off" && !banner0.visible) ||
      (banner0.state === "on" && banner0.visible && banner0.dismissH >= 44));
    if (bannerOk && banner0.state === "on") {
      await page.click("[data-service-banner-dismiss]"); await page.waitForTimeout(300);
      bannerOk = await page.evaluate(() =>
        document.querySelector("[data-service-banner=on]")?.hidden === true);
    }
    rec("service-banner-state", view.name, bannerOk, JSON.stringify(banner0));
    // STORY 81: legal pages show version and truthful date.
    // Terms date is the page record date; cookies date unknown.
    const legalPages = [];
    for (const path of ["/terms/", "/cookies/"]) {
      r = await go(path);
      legalPages.push(await page.evaluate(() => {
        const el = document.querySelector("[data-legal-version]");
        return { version: el?.dataset.legalVersion || "missing",
          updated: el?.dataset.legalUpdated || "missing",
          text: el?.innerText || "",
          count: document.querySelectorAll("[data-legal-version]").length,
          overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth };
      }));
    }
    rec("legal-version", view.name,
      legalPages[0].version === "staging-1" && /^\d{4}-\d{2}-\d{2}$/.test(legalPages[0].updated)
      && legalPages[1].version === "staging-1" && legalPages[1].updated === "unknown"
      && legalPages.every(p => p.count === 1 && p.overflow <= 1 && /Version staging-1\. Last updated:/.test(p.text)),
      JSON.stringify(legalPages));
    // STORY 82: hotspot and dual SIM guide, honest fine print.
    r = await go("/hotspot-guide/");
    const hotspot = await page.evaluate(() => {
      const el = document.querySelector("[data-hotspot-guide]");
      return { marker: el?.dataset.hotspotGuide || "missing",
        text: el?.innerText || "",
        links: [...document.querySelectorAll("[data-hotspot-guide] a")].map(a => a.getAttribute("href") || ""),
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        theme: document.documentElement.getAttribute("data-theme") };
    });
    rec("hotspot-guide", view.name, r.status() < 400 && hotspot.marker === "live"
      && /First check your plan/.test(hotspot.text)
      && /Hotspot sharing depends on your plan/.test(hotspot.text)
      && /Keep your own number with dual SIM/.test(hotspot.text)
      && hotspot.links.some(h => h.includes("/install/"))
      && hotspot.links.some(h => h.includes("/support/"))
      && hotspot.overflow <= 1 && hotspot.theme === view.scheme,
      JSON.stringify({ ...hotspot, text: hotspot.text.slice(0, 160) }));
    // STORY 83: Bug Hunter user enumeration locked. Anonymous
    // REST users and author routes leak no username or Gravatar.
    const usersProbe = await adminLockedFetch("/wp-json/wp/v2/users");
    const usersMeProbe = await adminLockedFetch("/wp-json/wp/v2/users/me");
    const usersOneProbe = await adminLockedFetch("/wp-json/wp/v2/users/1");
    const oembedProbe = await adminLockedFetch("/wp-json/oembed/1.0/embed?url=" + encodeURIComponent(BASE + "/terms/"));
    const usersSitemapProbe = await adminLockedFetch("/wp-sitemap-users-1.xml");
    const authorProbe = await adminLockedFetch("/?author=1");
    r = await go("/");
    const generator = await page.evaluate(() =>
      document.querySelector('meta[name="generator"]')?.getAttribute("content") || "");
    rec("user-enumeration-locked", view.name,
      usersProbe.status === 404 && !/v2admin|gravatar|avatar_urls/i.test(usersProbe.body)
      && [usersMeProbe, usersOneProbe].every(p => p.status === 404 && !/v2admin|gravatar/i.test(p.body))
      && !/author_name|author_url|v2admin|gravatar/i.test(oembedProbe.body)
      && usersSitemapProbe.status === 404 && !/v2admin|author/i.test(usersSitemapProbe.body)
      && authorProbe.status === 404 && !/v2admin|gravatar/i.test(authorProbe.body)
      && generator === "",
      `users=${usersProbe.status} me=${usersMeProbe.status} one=${usersOneProbe.status} oembed=${oembedProbe.status} sitemap=${usersSitemapProbe.status} author=${authorProbe.status} generator=${generator || "none"}`);
    // STORY 84: default WordPress content must not be published.
    const defaultProbes = [];
    for (const path of ["/hello-world/", "/sample-page/", "/category/uncategorized/"])
      defaultProbes.push(await adminLockedFetch(path));
    rec("default-content-404", view.name,
      defaultProbes.every(p => p.status === 404)
      && !/Hello world!|Sample Page/.test(defaultProbes.map(p => p.body).join(" ")),
      `statuses=${defaultProbes.map(p => p.status).join(",")}`);
    // STORY 85: screenshot defects - eyebrow contrast, duplicate
    // fine-print labels, duplicate cart empty block.
    r = await go("/");
    const eyebrow = await page.evaluate(() => {
      const el = document.querySelector(".chilly-eyebrow");
      return el ? getComputedStyle(el).color : "missing";
    });
    r = await go("/product-category/afghanistan/");
    const fineText = await page.evaluate(() =>
      document.querySelector(".chilly-plan-fine")?.innerText || "");
    r = await go("/cart/");
    const cartText = await page.evaluate(() => document.body.innerText);
    rec("visual-defects-85", view.name,
      (eyebrow === "rgb(82, 96, 109)" || eyebrow === "rgb(169, 183, 198)")
      && !/Fair use: Fair use|Network: Network/.test(fineText)
      && (cartText.match(/Your cart is empty/g) || []).length <= 1
      && !/New in store/.test(cartText),
      `eyebrow=${eyebrow} fine=${fineText.slice(0, 120)}`);
    // STORY 86: checkout terms tick-box + refund request form.
    // Never submit either form; ticking must not enable payment.
    r = await go("/checkout/?chilly-dry-run=1");
    const terms86 = await page.evaluate(() => {
      const box = document.querySelector('input[name="chilly_terms_accept"]');
      const pay = document.querySelector(".chilly-pay-btn");
      const before = box ? box.checked : null;
      if (box) { box.click(); }
      const note = document.querySelector(".chilly-terms-note");
      return { before, after: box ? box.checked : null,
        required: box ? box.required : false,
        termsLink: !!document.querySelector('[data-terms-consent] a[href$="/terms/"]'),
        refundLink: !!document.querySelector('[data-terms-consent] a[href$="/refund-policy/"]'),
        payDisabled: pay ? pay.disabled : false,
        state: note ? note.getAttribute("data-terms-state") : "missing",
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        theme: document.documentElement.getAttribute("data-theme") };
    });
    r = await go("/refund-policy/");
    const refund86 = await page.evaluate(() => ({
      form: !!document.querySelector('[data-refund-request="1"] form'),
      email: !!document.querySelector('input[name="support_email"]'),
      orderRef: !!document.querySelector('input[name="refund_order_ref"]'),
      reasons: document.querySelectorAll('select[name="refund_reason"] option').length,
      consent: !!document.querySelector('[data-refund-request="1"] input[name="support_consent"][required]'),
      honest: /does not approve or pay a refund/.test(document.body.innerText),
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      theme: document.documentElement.getAttribute("data-theme") }));
    rec("terms-refund-86", view.name,
      terms86.before === false && terms86.after === true && terms86.required
      && terms86.termsLink && terms86.refundLink && terms86.payDisabled
      && terms86.state === "ticked" && terms86.overflow <= 1
      && refund86.form && refund86.email && refund86.orderRef
      && refund86.reasons === 5 && refund86.consent && refund86.honest
      && refund86.overflow <= 1 && refund86.theme === view.scheme,
      JSON.stringify({ terms86, refund86 }).slice(0, 380));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-terms-refund-86.png` });
    // STORY 94 (DEF-055): coupon dry-run check, Saily 32/55.
    // Invalid format and unknown code on the cart, field and
    // pay button off at checkout; total text identical throughout.
    await page.evaluate(() => localStorage.setItem("chilly-dryrun-cart", JSON.stringify(
      [{ id: "coupon94", title: "Coupon plan", destination: "Test", unitUsd: 5, days: 2, travellers: 1 }])));
    r = await go("/cart/");
    const couponCart = async (code) => {
      await page.fill(".chilly-coupon-code", code);
      await Promise.all([page.waitForLoadState("domcontentloaded"),
        page.click(".chilly-coupon-check")]);
      await page.waitForTimeout(800);
      return page.evaluate(() => ({
        state: document.querySelector(".chilly-coupon-status")?.getAttribute("data-coupon-state") || "missing",
        status: document.querySelector(".chilly-coupon-status")?.textContent || "",
        total: document.querySelector(".chilly-cart-total")?.textContent || "" }));
    };
    const coupon94before = await page.evaluate(() => ({
      field: !!document.querySelector('[data-dryrun-panel="cart"] .chilly-coupon-code'),
      label: !!document.querySelector('[data-dryrun-panel="cart"] label[for="chilly-coupon-code-cart"]'),
      totalBefore: document.querySelector(".chilly-cart-total")?.textContent || "",
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      theme: document.documentElement.getAttribute("data-theme") }));
    const coupon94invalid = await couponCart("x!");
    const coupon94unknown = await couponCart("UNKNOWN94");
    r = await go("/checkout/?chilly-dry-run=1");
    const coupon94checkout = await page.evaluate(() => ({
      field: !!document.querySelector('[data-dryrun-panel="checkout"] .chilly-coupon-code'),
      label: !!document.querySelector('[data-dryrun-panel="checkout"] label[for="chilly-coupon-code-checkout"]'),
      note: /does not change your total/.test(document.querySelector('[data-dryrun-panel="checkout"]')?.innerText || ""),
      payDisabled: !!document.querySelector(".chilly-pay-btn")?.disabled,
      total: document.querySelector(".chilly-cart-total")?.textContent || "",
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      theme: document.documentElement.getAttribute("data-theme") }));
    rec("coupon-94", view.name,
      coupon94before.field && coupon94before.label
      && coupon94before.totalBefore === "USD 10.00"
      && coupon94invalid.state === "invalid-format"
      && /not valid/.test(coupon94invalid.status)
      && coupon94invalid.total === coupon94before.totalBefore
      && coupon94unknown.state === "unknown"
      && /not recognised/.test(coupon94unknown.status)
      && /total is unchanged/.test(coupon94unknown.status)
      && coupon94unknown.total === coupon94before.totalBefore
      && coupon94checkout.field && coupon94checkout.label && coupon94checkout.note
      && coupon94checkout.payDisabled
      && coupon94checkout.total === coupon94before.totalBefore
      && coupon94before.overflow <= 1 && coupon94checkout.overflow <= 1
      && coupon94before.theme === view.scheme && coupon94checkout.theme === view.scheme,
      JSON.stringify({ coupon94before, coupon94invalid, coupon94unknown, coupon94checkout }).slice(0, 1000));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-coupon-94.png` });
    await page.evaluate(() => localStorage.removeItem("chilly-dryrun-cart"));
    // STORY 87: wrong-spelling search suggestion, labelled.
    r = await go("/");
    const fuzzy87 = await page.evaluate(async () => {
      const input = document.querySelector(".chilly-search-input");
      if (!input) return { missing: true };
      input.focus();
      input.value = "Japna";
      input.dispatchEvent(new Event("input", { bubbles: true }));
      for (let i = 0; i < 40 && !/Did you mean/.test(
        document.querySelector(".chilly-autocomplete")?.innerText || ""); i++)
        await new Promise(res => setTimeout(res, 250));
      const box = document.querySelector(".chilly-autocomplete");
      const text = box ? box.innerText : "";
      input.value = "zzzzqq";
      input.dispatchEvent(new Event("input", { bubbles: true }));
      for (let i = 0; i < 40 && !/No destination/.test(
        document.querySelector(".chilly-autocomplete")?.innerText || ""); i++)
        await new Promise(res => setTimeout(res, 250));
      const noneText = box ? box.innerText : "";
      input.value = "Japna";
      input.dispatchEvent(new Event("input", { bubbles: true }));
      const beforeUrl = location.href;
      input.form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true }));
      await new Promise(res => setTimeout(res, 300));
      const submitStayed = location.href === beforeUrl;
      return { text, noneText, submitStayed,
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        theme: document.documentElement.getAttribute("data-theme") };
    });
    rec("search-fuzzy-87", view.name,
      /Did you mean:/.test(fuzzy87.text || "") && /Japan/.test(fuzzy87.text || "")
      && /No destination matches|No destinations match/.test(fuzzy87.noneText || "")
      && fuzzy87.submitStayed === true
      && fuzzy87.overflow <= 1 && fuzzy87.theme === view.scheme,
      JSON.stringify(fuzzy87).slice(0, 300));
    // STORY 88: about + what-is-eSIM pages, honest, linked.
    const about88 = {};
    for (const [key, path] of [["about", "/about/"], ["esim", "/what-is-esim/"]]) {
      r = await go(path);
      about88[key] = await page.evaluate(() => ({
        status: 0,
        headings: [...document.querySelectorAll("h1,h2")].map(h => h.innerText).join(" | "),
        text: document.body.innerText.slice(0, 4000),
        links: [...document.querySelectorAll("[data-about-esim] a")].map(a => a.getAttribute("href") || ""),
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        theme: document.documentElement.getAttribute("data-theme") }));
      about88[key].status = r.status();
    }
    rec("about-esim-88", view.name,
      about88.about.status === 200 && about88.esim.status === 200
      && /About/.test(about88.about.headings)
      && /What is an eSIM/.test(about88.esim.headings)
      && /dry-run/.test(about88.about.text) && /takes no payment/.test(about88.about.text)
      && /no physical card/.test(about88.esim.text)
      && /QR code/.test(about88.esim.text)
      && /fine print decides/.test(about88.esim.text)
      && /Unknown is never promised/.test(about88.esim.text)
      && /takes no payment/.test(about88.esim.text)
      && about88.esim.links.some(h => h.includes("/compatibility/"))
      && about88.esim.links.some(h => h.includes("/shop/"))
      && about88.esim.links.some(h => h.includes("/support/"))
      && about88.esim.links.some(h => h.includes("/install/"))
      && about88.about.links.some(h => h.includes("/what-is-esim/"))
      && about88.about.overflow <= 1 && about88.esim.overflow <= 1
      && about88.about.theme === view.scheme && about88.esim.theme === view.scheme,
      JSON.stringify({ a: about88.about.headings, e: about88.esim.headings,
        links: about88.esim.links }).slice(0, 380));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-about-esim-88.png` });

    // STORY 105: guides index links only existing guides.
    r = await go("/guides/");
    const guides105 = await page.evaluate(() => ({
      status: 0,
      text: document.body.innerText.slice(0, 4000),
      h1: (document.querySelector("[data-guides-index] h1") || {}).innerText || "",
      links: [...document.querySelectorAll("[data-guides-index] a")].map(a => new URL(a.href).pathname),
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      theme: document.documentElement.getAttribute("data-theme") }));
    guides105.status = r.status();
    rec("guides-index-105", view.name,
      guides105.status === 200 && guides105.h1.trim() === "Guides"
      && /dry-run/.test(guides105.text) && /takes no payment/.test(guides105.text)
      && /fine print decides/.test(guides105.text)
      && JSON.stringify(guides105.links) === JSON.stringify(
        ["/what-is-esim/","/compatibility/","/install/","/hotspot-guide/","/support/"])
      && guides105.overflow <= 1 && guides105.theme === view.scheme,
      JSON.stringify({ status: guides105.status, links: guides105.links,
        overflow: guides105.overflow, theme: guides105.theme }).slice(0, 380));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-guides-index-105.png` });

    // STORY 106: country flags cards, search, destination.
    r = await go("/");
    const flags106 = await page.evaluate(() => ({
      status: 0,
      cardFlags: [...document.querySelectorAll("[data-popular-destinations] .chilly-flag")].map(f => ({
        code: f.getAttribute("data-country-code") || "", label: f.getAttribute("aria-label") || "",
        text: f.innerText })),
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      theme: document.documentElement.getAttribute("data-theme") }));
    flags106.status = r.status();
    const search106 = await page.evaluate(async () => {
      const input = document.querySelector(".chilly-search-input");
      if (!input) return { flag: null };
      input.focus(); input.value = "Japan";
      input.dispatchEvent(new Event("input", { bubbles: true }));
      for (let i = 0; i < 40 && !document.querySelector(
        ".chilly-autocomplete .chilly-flag"); i++)
        await new Promise(res => setTimeout(res, 250));
      const f = document.querySelector(".chilly-autocomplete .chilly-flag");
      const a = document.querySelector(".chilly-autocomplete a");
      return { href: a ? new URL(a.href).pathname : "",
        flag: f ? { code: f.getAttribute("data-country-code") || "",
        label: f.getAttribute("aria-label") || "", text: f.innerText } : null };
    });
    r = await go(search106.href || "/destinations/");
    const dest106 = await page.evaluate(() => {
      const f = document.querySelector(".chilly-dest-title .chilly-flag");
      return { status: 0, flag: f ? { code: f.getAttribute("data-country-code") || "",
          label: f.getAttribute("aria-label") || "" } : null,
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        theme: document.documentElement.getAttribute("data-theme") };
    });
    dest106.status = r.status();
    r = await go("/destinations/");
    const all106 = await page.evaluate(() => ({
      status: 0,
      flags: [...document.querySelectorAll("[data-all-destinations] .chilly-flag")].map(f => ({
        code: f.getAttribute("data-country-code") || "", label: f.getAttribute("aria-label") || "" })),
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      theme: document.documentElement.getAttribute("data-theme") }));
    all106.status = r.status();
    rec("flags-106", view.name,
      flags106.status === 200 && flags106.cardFlags.length >= 1
      && flags106.cardFlags.every(f => (/^[A-Z]{2}$/.test(f.code) && /Flag of/.test(f.label) && f.text.includes(f.code))
        || (f.code === "" && /no country flag/.test(f.label)))
      && flags106.cardFlags.some(f => /^[A-Z]{2}$/.test(f.code))
      && search106.flag && search106.flag.code === "JP" && /Flag of Japan/.test(search106.flag.label)
      && all106.status === 200 && all106.flags.length >= 50
      && all106.flags.every(f => (/^[A-Z]{2}$/.test(f.code) && /Flag of/.test(f.label))
        || (f.code === "" && /no country flag/.test(f.label)))
      && all106.flags.some(f => f.code === "US") && all106.flags.some(f => f.code === "GB")
      && all106.overflow <= 1 && all106.theme === view.scheme
      && dest106.status === 200 && dest106.flag && dest106.flag.code === "JP"
      && flags106.overflow <= 1 && dest106.overflow <= 1
      && flags106.theme === view.scheme && dest106.theme === view.scheme,
      JSON.stringify({ cards: flags106.cardFlags.slice(0, 3), search: search106.flag,
        dest: dest106.flag }).slice(0, 380));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-flags-106.png` });

    // STORY 107: destination card contrast and alignment.
    r = await go("/");
    const pop107 = await page.evaluate(() => {
      const a = document.querySelector("[data-popular-destinations] .chilly-dest-list a");
      if (!a) return { ok: false };
      const cs = getComputedStyle(a);
      return { ok: cs.display === "grid" && cs.backgroundColor !== getComputedStyle(document.body).backgroundColor
        && cs.boxShadow !== "none" };
    });
    r = await go("/destinations/");
    const cards107 = await page.evaluate(() => {
      const cards = [...document.querySelectorAll("[data-all-destinations] .chilly-dest-list a")];
      const first = cards.slice(0, 12).map(a => {
        const cs = getComputedStyle(a);
        const name = a.querySelector(".chilly-dest-name");
        const meta = a.querySelector(".chilly-dest-meta");
        const flag = a.querySelector(".chilly-flag");
        return { bg: cs.backgroundColor, border: cs.borderTopColor,
          borderWidth: parseFloat(cs.borderTopWidth), shadow: cs.boxShadow, display: cs.display,
          cols: cs.gridTemplateColumns.split(" ").length,
          nameLeft: name ? Math.round(name.getBoundingClientRect().left) : -1,
          metaLeft: meta ? Math.round(meta.getBoundingClientRect().left) : -1,
          code: flag ? flag.getAttribute("data-country-code") || "" : "missing" };
      });
      const codes = cards.map(a => (a.querySelector(".chilly-flag") || {}).dataset?.countryCode || "");
      return { status: 0, bodyBg: getComputedStyle(document.body).backgroundColor,
        first, codes, unknown: codes.filter(c => c === "").length, total: cards.length,
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        theme: document.documentElement.getAttribute("data-theme") };
    });
    cards107.status = r.status();
    rec("dest-cards-107", view.name,
      cards107.status === 200 && pop107.ok && cards107.total >= 50
      && cards107.first.every(c => c.bg !== cards107.bodyBg && c.border !== c.bg && c.shadow !== "none" && c.borderWidth >= 1
        && c.display === "grid" && c.cols === 3
        && (c.metaLeft === -1 || Math.abs(c.nameLeft - c.metaLeft) <= 1))
      && ["US","GB","BN","CN","CI","CW","CD"].every(c => cards107.codes.includes(c))
      && cards107.unknown === 0
      && cards107.overflow <= 1 && cards107.theme === view.scheme,
      JSON.stringify({ bodyBg: cards107.bodyBg, first: cards107.first.slice(0, 2),
        unknown: cards107.unknown, total: cards107.total }).slice(0, 380));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-dest-cards-107.png` });
    // STORY 138 (DEF-086): compact phone rows, card 56-72px,
    // name font <=17px, radius <=18px; giant pill rows FAIL.
    // STORY 126 (DEF-084): phone destination cards are one
    // full-width column, names never break inside a word, price
    // never stacks one word per line, Ask/Help never cover a
    // destination name or price at tested scroll positions.
    const dest126 = await page.evaluate(async () => {
      const list = document.querySelector("[data-all-destinations] .chilly-dest-list");
      const cards = [...document.querySelectorAll("[data-all-destinations] .chilly-dest-list a")].slice(0, 24);
      const cols = list ? getComputedStyle(list).gridTemplateColumns.split(" ").filter(Boolean).length : 0;
      const rows = cards.map(a => {
        const name = a.querySelector(".chilly-dest-name"), meta = a.querySelector(".chilly-dest-meta");
        const nr = name?.getBoundingClientRect(), mr = meta?.getBoundingClientRect(), ar = a.getBoundingClientRect();
        return { name: name?.textContent.trim() || "", nameW: nr ? Math.round(nr.width) : 0,
          nameH: nr ? Math.round(nr.height) : 0, metaH: mr ? Math.round(mr.height) : 0,
          cardH: Math.round(ar.height), cardW: Math.round(ar.width),
          nameFont: name ? parseFloat(getComputedStyle(name).fontSize) : 0,
          radius: parseFloat(getComputedStyle(a).borderTopLeftRadius),
          wrap: name ? getComputedStyle(name).overflowWrap : "",
          hyphens: name ? getComputedStyle(name).hyphens : "",
          breakMode: name ? getComputedStyle(name).wordBreak : "" };
      });
      let floatOverlap = false; const overlaps = [];
      for (const y of [0, 600, 1400, 2400]) {
        scrollTo(0, y); await new Promise(r => setTimeout(r, 150));
        const btns = [...document.querySelectorAll(".chilly-ai-btn,.chilly-chat-btn")]
          .filter(b => { const r = b.getBoundingClientRect();
            return r.width > 0 && r.height > 0 && getComputedStyle(b).display !== "none"; });
        const texts = [...document.querySelectorAll("[data-all-destinations] .chilly-dest-name, [data-all-destinations] .chilly-dest-meta")]
          .filter(e => { const r = e.getBoundingClientRect(); return r.bottom > 0 && r.top < innerHeight; });
        for (const b of btns) for (const t of texts) {
          const br = b.getBoundingClientRect(), tr = t.getBoundingClientRect();
          if (br.left < tr.right && br.right > tr.left && br.top < tr.bottom && br.bottom > tr.top) {
            floatOverlap = true; overlaps.push(t.textContent.trim().slice(0, 40));
          }
        }
      }
      scrollTo(0, 0);
      return { cols, rows, floatOverlap, overlaps: overlaps.slice(0, 5),
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth };
    });
    rec("dest-cards-126-phone-one-column", view.name,
      dest126.overflow <= 1 && !dest126.floatOverlap
      && dest126.rows.length >= 12
      && dest126.rows.every(r => r.wrap === "normal" && r.breakMode === "normal"
        && r.hyphens === "none" && r.nameH > 0 && r.nameH <= 56)
      && (view.width > 1024 ? dest126.cols === 3 && dest126.rows.every(r => r.cardW < 600)
        : view.width > 640 ? dest126.cols === 3
        : (dest126.cols === 1
          && dest126.rows.every(r => r.nameW >= 180 && r.metaH <= 48 && r.cardH >= 56 && r.cardH <= 72 && r.nameFont <= 17 && r.radius <= 18 && r.cardW >= view.width - 80))),
      JSON.stringify({ cols: dest126.cols, floatOverlap: dest126.floatOverlap,
        overlaps: dest126.overlaps, rows: dest126.rows.slice(0, 3) }).slice(0, 700));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-dest-cards-126.png` });
    // Desktop approved by Sohail 2026-12-23: preserve 3-column
    // destinations, 3-column how-it-works, footer columns.
    r = await go("/");
    const preserve126 = await page.evaluate(() => {
      const cols = sel => { const e = document.querySelector(sel);
        if (!e) return 0;
        const xs = [...e.children].map(c => Math.round(c.getBoundingClientRect().x));
        return new Set(xs).size; };
      const pop = [...document.querySelectorAll("[data-popular-destinations] .chilly-dest-list a")].slice(0, 8);
      const barLinks = [...document.querySelectorAll(".chilly-bottom-bar a")];
      return { dest: cols("[data-popular-destinations] .chilly-dest-list"),
        popH: pop.map(a => Math.round(a.getBoundingClientRect().height)),
        popFont: pop.map(a => parseFloat(getComputedStyle(a.querySelector(".chilly-dest-name")).fontSize)),
        barTops: barLinks.map(a => Math.round(a.getBoundingClientRect().top)),
        steps: cols(".chilly-steps"), footer: cols(".chilly-footer-grid"),
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth };
    });
    const phone130 = await page.evaluate(() => ({ bar: (()=>{const e=document.querySelector(".chilly-bottom-bar"); if(!e) return 0; const r=e.getBoundingClientRect(); const links=[...e.querySelectorAll("a")]; return getComputedStyle(e).display!=="none"&&r.height>=44&&getComputedStyle(e).position==="fixed"&&links.length===5&&links.every(a=>a.getBoundingClientRect().height>=44)?1:0;})(),
      barHiddenDesktop: (()=>{const e=document.querySelector(".chilly-bottom-bar"); return !e||getComputedStyle(e).display==="none";})(),
      langW: document.querySelector(".chilly-language-select")?.getBoundingClientRect().width||0,
      curW: document.querySelector(".chilly-currency-select")?.getBoundingClientRect().width||0 }));
    rec("phone-audit-130", view.name, phone130.langW>=110 && phone130.curW>=90
      && (view.width>640 ? phone130.barHiddenDesktop : phone130.bar===1), JSON.stringify(phone130));
    rec("desktop-preserve-126", view.name, preserve126.overflow <= 1
      && (view.width > 1024
        ? preserve126.dest === 3 && preserve126.steps === 3 && preserve126.footer === 4
        : view.width > 640 ? preserve126.dest === 3 && preserve126.steps === 3
        : preserve126.dest === 1 && preserve126.steps === 1
          && preserve126.popH.length >= 4
          && preserve126.popH.every(h => h >= 56 && h <= 72)
          && preserve126.popFont.every(f => f <= 17)
          && preserve126.barTops.length === 5
          && Math.max(...preserve126.barTops) - Math.min(...preserve126.barTops) <= 1),
      JSON.stringify(preserve126));

    // STORY 110: plan toggle counts, card attachment, no debug.
    r = await go(search106.href || "/destinations/");
    const plan110 = { counts: {}, visible: {}, status: r.status() };
    for (const f of ["all", "unlimited", "fixed"]) {
      await page.click(`.chilly-data-toggle-btn[data-filter="${f}"]`);
      await page.waitForTimeout(250);
      const got = await page.evaluate((filter) => {
        const btn = document.querySelector(`.chilly-data-toggle-btn[data-filter="${filter}"]`);
        const m = btn ? btn.textContent.match(/\((\d+)\)/) : null;
        const rows = [...document.querySelectorAll(".chilly-plan-row")];
        const vis = rows.filter(row => !row.hidden && row.getBoundingClientRect().height > 0);
        return { count: m ? Number(m[1]) : -1, visible: vis.length,
          priceInside: vis.every(row => { const p = row.querySelector(".chilly-plan-price-wrap");
            return p && row.contains(p) && p.getBoundingClientRect().top >= row.getBoundingClientRect().top - 1
              && p.getBoundingClientRect().bottom <= row.getBoundingClientRect().bottom + 1; }),
          detailsInside: vis.every(row => { const d = row.querySelector(".chilly-plan-details");
            return !!d && row.contains(d); }) };
      }, f);
      plan110.counts[f] = got.count; plan110.visible[f] = got.visible;
      plan110[f] = got;
    }
    const misc110 = await page.evaluate(() => ({
      debugVisible: [...document.querySelectorAll(".v2-hello")].some(e => e.getBoundingClientRect().height > 0),
      cartLinks: [...document.querySelectorAll("header a, .chilly-header a")]
        .filter(a => /^Cart\b/.test(a.innerText.trim())).length,
      footerEven: (() => { const navs = [...document.querySelectorAll(".chilly-footer-grid nav")];
        return navs.length >= 3 && navs.every(n => n.getBoundingClientRect().width > 40); })(),
      askHelpClear: (() => { const btns = [...document.querySelectorAll(".chilly-ai-btn,.chilly-chat-btn")]
        .filter(b => b.getBoundingClientRect().height > 0);
        const prices = [...document.querySelectorAll(".chilly-plan-price-wrap")]
          .filter(p => p.getBoundingClientRect().height > 0);
        return btns.every(b => prices.every(p => { const br = b.getBoundingClientRect(), pr = p.getBoundingClientRect();
          return br.bottom < pr.top || br.top > pr.bottom || br.right < pr.left || br.left > pr.right; })); })(),
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      theme: document.documentElement.getAttribute("data-theme"),
      footerDup: (() => { const t=[...document.querySelectorAll("footer a")].filter(a=>!a.closest(".chilly-bottom-bar")).map(a=>a.innerText.trim()).filter(Boolean);
        return t.filter((v,i)=>t.indexOf(v)!==i); })(),
      floatOverlap: (() => { const a=document.querySelector(".chilly-ai-btn");
        const h=document.querySelector(".chilly-chat-btn");
        if(!a||!h||a===h) return true; const x=a.getBoundingClientRect(),y=h.getBoundingClientRect();
        return x.left<y.right&&x.right>y.left&&x.top<y.bottom&&x.bottom>y.top; })() }));
    rec("plan-cards-110", view.name,
      plan110.status === 200
      && ["all","unlimited","fixed"].every(f => plan110.visible[f] === plan110.counts[f]
        && plan110[f].priceInside && plan110[f].detailsInside)
      && !misc110.debugVisible && misc110.cartLinks === 1 && misc110.footerEven && misc110.askHelpClear
      && misc110.overflow <= 1 && misc110.theme === view.scheme && misc110.footerDup.length===0 && !misc110.floatOverlap,
      JSON.stringify({ counts: plan110.counts, visible: plan110.visible,
        debug: misc110.debugVisible, carts: misc110.cartLinks, footerDup: misc110.footerDup, floatOverlap: misc110.floatOverlap, footerEven: misc110.footerEven, askHelpClear: misc110.askHelpClear }).slice(0, 380));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-plan-cards-110.png` });
    // STORY 89: accessibility — skip link, main, focus, labels.
    // Story 91 (DEF-052): detail slice 1000 so logoMarks,
    // logoMarkVisible, footerOutsideMain, overflow and theme
    // are never truncated out of a failing result again.
    r = await go("/");
    await page.keyboard.press("Tab");
    const a11y89 = await page.evaluate(async () => {
      const skip = document.querySelector("a#wp-skip-link");
      const main = document.querySelector("main#chilly-main");
      const out = { status: 0, skipFirst: document.activeElement === skip,
        skipCount: document.querySelectorAll("a#wp-skip-link").length,
        duplicateSkip: document.querySelectorAll(".chilly-skip-link").length,
        skipHref: skip ? skip.getAttribute("href") : "",
        skipVisible: !!skip && skip.getBoundingClientRect().top >= 0
          && skip.getBoundingClientRect().height >= 44,
        skipOutline: skip ? getComputedStyle(skip).outlineStyle
          + "/" + getComputedStyle(skip).outlineWidth : "",
        mainCount: document.querySelectorAll("main").length };
      if (skip) skip.click();
      await new Promise(res => setTimeout(res, 200));
      out.mainFocused = document.activeElement === main;
      out.hash = location.hash;
      const lang = document.querySelector("#chilly-language");
      if (lang) lang.focus();
      out.selectOutline = lang ? getComputedStyle(lang).outlineStyle
        + "/" + getComputedStyle(lang).outlineWidth : "";
      const labelled = id => !!document.querySelector(`label[for="${id}"]`);
      const search = document.querySelector(".chilly-search-input");
      const chatBtn = document.querySelector(".chilly-chat-btn");
      const chatPanel = document.querySelector(".chilly-chat-panel");
      const themeBtn = document.querySelector(".chilly-theme-toggle");
      out.labels = labelled("chilly-language") && labelled("chilly-currency")
        && !!search && labelled(search.id) && labelled("chilly-chat-input");
      out.aria = !!themeBtn && themeBtn.hasAttribute("aria-pressed")
        && !!themeBtn.getAttribute("aria-label") && !!chatBtn
        && chatBtn.getAttribute("aria-controls") === "chilly-chat-panel"
        && !!chatPanel && !!chatPanel.getAttribute("aria-label");
      out.imgsAlt = [...document.images].every(i => i.hasAttribute("alt"));
      const levels = [...document.querySelectorAll("h1,h2,h3")]
        .map(h => Number(h.tagName[1]));
      out.headings = levels[0] === 1 && levels.filter(l => l === 1).length === 1
        && levels.every((l, i) => i === 0 || l - levels[i - 1] <= 1);
      out.levels = levels.join(",");
      const targets = [...document.querySelectorAll(
        ".chilly-header .chilly-login-link,.chilly-theme-toggle,"
        + "#chilly-language,#chilly-currency,.chilly-cart-link")]
        .map(e => e.getBoundingClientRect().height).filter(h => h > 0);
      out.tapMin = targets.length ? Math.min(...targets) : 0;
      if (chatBtn && chatPanel && chatBtn.getBoundingClientRect().width === 0 && window.innerWidth <= 1024 && document.body.classList.contains("home")) {
        out.chatEscape = true;
      } else if (chatBtn && chatPanel) {
        chatBtn.click();
        document.dispatchEvent(new KeyboardEvent("keydown",
          { key: "Escape", bubbles: true }));
        out.chatEscape = chatPanel.hidden && document.activeElement === chatBtn;
      }
      const marks = [...document.querySelectorAll(".chilly-logo-mark")];
      // Story 93 (DEF-054): count mark elements, never distinct
      // colour pairs. Header and footer marks share one identical
      // pair and must still count as two visible marks.
      out.logoMarkCount = marks.length;
      // Story 96 (DEF-057): name which mark is missing. The
      // language script deleted the header mark on load, so the
      // total alone read 1 while curl showed 2 server marks.
      out.headerMarkCount = document.querySelectorAll("header .chilly-logo-mark").length;
      out.footerMarkCount = document.querySelectorAll("footer .chilly-logo-mark").length;
      out.logoMarks = marks.map(m => { const s = getComputedStyle(m);
        return s.color + "/" + s.backgroundColor; });
      out.logoMarkVisible = out.logoMarkCount >= 2 && marks.every(m => {
        const s = getComputedStyle(m);
        return s.color !== s.backgroundColor
          && s.backgroundColor !== "rgba(0, 0, 0, 0)"; });
      const footers = [...document.querySelectorAll("footer")];
      out.footerOutsideMain = footers.length >= 1 && !!main
        && footers.every(f => !main.contains(f));
      out.overflow = document.documentElement.scrollWidth
        - document.documentElement.clientWidth;
      out.theme = document.documentElement.getAttribute("data-theme");
      return out;
    });
    a11y89.status = r.status();
    rec("accessibility-89", view.name,
      a11y89.status === 200 && a11y89.skipFirst && a11y89.skipVisible
      && a11y89.skipCount === 1 && a11y89.duplicateSkip === 0
      && a11y89.skipHref === "#chilly-main"
      && a11y89.skipOutline === "solid/3px" && a11y89.mainCount === 1
      && a11y89.mainFocused && a11y89.hash === "#chilly-main"
      && a11y89.selectOutline === "solid/3px" && a11y89.labels
      && a11y89.aria && a11y89.imgsAlt && a11y89.headings
      && a11y89.tapMin >= 44 && a11y89.chatEscape === true
      && a11y89.headerMarkCount >= 1 && a11y89.footerMarkCount >= 1
      && a11y89.logoMarkVisible === true
      && a11y89.footerOutsideMain === true
      && a11y89.overflow <= 1 && a11y89.theme === view.scheme,
      JSON.stringify(a11y89).slice(0, 1000));
    // STORY 65: delete-account request, logged out only. Never submit
    // with a real account, never create an account; logged-in form
    // markers are asserted in unit tests.
    r = await go("/my-account/");
    const delReq = await page.evaluate(() => ({
      text: document.body.innerText.slice(0, 4000),
      section: !!document.querySelector("[data-delete-request]"),
      form: !!document.querySelector('[data-delete-request="form"]'),
      confirm: document.querySelectorAll('input[name="delete_confirm"], input[name="delete_understand"]').length,
      userField: !!document.querySelector('input[name="username"], input#username'),
      passField: !!document.querySelector('input[type="password"]'),
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      theme: document.documentElement.getAttribute("data-theme") }));
    rec("delete-request-logged-out", view.name, r.status() < 400 && /login/i.test(delReq.text)
      && !delReq.section && !delReq.form && delReq.confirm === 0
      && delReq.userField && delReq.passField
      && delReq.overflow <= 1 && delReq.theme === view.scheme,
      JSON.stringify({ ...delReq, text: delReq.text.slice(0, 120) }).slice(0, 380));
    await page.screenshot({ path: `${OUT}screenshots/${view.name}-delete-request-logged-out.png` });
    const marketing125 = await page.evaluate(() => ({
      section: !!document.querySelector("[data-marketing-email]"),
      radios: document.querySelectorAll('input[name="marketing_email"]').length,
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      theme: document.documentElement.getAttribute("data-theme") }));
    rec("marketing-email-125", view.name, !marketing125.section && marketing125.radios === 0
      && marketing125.overflow <= 1 && marketing125.theme === view.scheme,
      JSON.stringify(marketing125));
    rec("console-errors", view.name, errors.length === 0, errors.slice(0, 3).join(" | ") || "none");
    rec("failed-requests", view.name, failed.length === 0, failed.slice(0, 5).join(" | ") || "none");
  } catch (e) {
    rec("view-exception", view.name, false, e.message);
    try { await page.screenshot({ path: `${OUT}screenshots/${view.name}-exception.png` }); } catch {}
  }
  await ctx.close();
  await new Promise(res => setTimeout(res, 2000)); // respect origin throttle
}

// STORY 152 (DEF-095): destination columns by width, not
// pointer. Phone desktop mode 980 coarse must be 3 columns.
for (const scheme of ["light", "dark"]) {
  for (const w of [390, 768, 980, 1024, 1440]) {
    const name = `w${w}-${scheme}`;
    const ctx152 = await browser.newContext({
      viewport: { width: w, height: 900 }, colorScheme: scheme,
      hasTouch: w <= 1024 });
    const page152 = await ctx152.newPage();
    try {
      const r152 = await page152.goto(BASE + "/destinations/",
        { waitUntil: "domcontentloaded", timeout: 45000 });
      await page152.waitForTimeout(400);
      const reject152 = page152.getByRole("button",
        { name: /Reject optional/i });
      if (await reject152.count()) {
        await reject152.first().click().catch(() => {});
        await page152.waitForTimeout(300);
      }
      const m152 = await page152.evaluate(async () => {
        const cards = [...document.querySelectorAll(
          "[data-all-destinations] .chilly-dest-list a")].slice(0, 12);
        const xs = [...new Set(cards.map(a =>
          Math.round(a.getBoundingClientRect().x)))];
        const first = cards[0]?.getBoundingClientRect();
        const clipped = cards.some(a => [...a.querySelectorAll(
          ".chilly-dest-name,.chilly-dest-meta")].some(e =>
          e.scrollWidth > e.clientWidth + 1));
        const floats = [...document.querySelectorAll(
          ".chilly-ai-btn,.chilly-chat-btn")]
          .filter(e => { const r = e.getBoundingClientRect();
            return r.width > 0 && r.height > 0
              && getComputedStyle(e).display !== "none"
              && getComputedStyle(e).position === "fixed"; });
        const texts = [...document.querySelectorAll(
          "[data-all-destinations] .chilly-dest-name,"
          + "[data-all-destinations] .chilly-dest-meta")]
          .filter(e => { const r = e.getBoundingClientRect();
            return r.bottom > 0 && r.top < innerHeight; });
        const overlap = floats.some(b => texts.some(t => {
          const br = b.getBoundingClientRect();
          const tr = t.getBoundingClientRect();
          return br.left < tr.right && br.right > tr.left
            && br.top < tr.bottom && br.bottom > tr.top; }));
        scrollTo(0, document.documentElement.scrollHeight);
        await new Promise(r => setTimeout(r, 300));
        const bar = document.querySelector(".chilly-bottom-bar");
        const barR = bar?.getBoundingClientRect();
        const allCards = [...document.querySelectorAll(
          "[data-all-destinations] .chilly-dest-list a")];
        const lastR = allCards.at(-1)?.getBoundingClientRect();
        const barClear = !barR || barR.height === 0
          || getComputedStyle(bar).display === "none"
          || (lastR && lastR.bottom <= barR.top + 1);
        scrollTo(0, 0);
        return { cols: xs.length, cardW: first ? Math.round(first.width) : 0,
          barClear,
          cardH: first ? Math.round(first.height) : 0, clipped, overlap,
          coarse: matchMedia("(pointer: coarse)").matches,
          overflow: document.documentElement.scrollWidth
            - document.documentElement.clientWidth,
          theme: document.documentElement.getAttribute("data-theme") };
      });
      await page152.screenshot({
        path: `${OUT}screenshots/${name}-dest-columns-152.png` });
      await page152.goto(BASE + "/",
        { waitUntil: "domcontentloaded", timeout: 45000 });
      await page152.waitForTimeout(400);
      const steps152 = await page152.evaluate(() => {
        const e = document.querySelector(".chilly-steps");
        if (!e) return 0;
        return new Set([...e.children].map(c =>
          Math.round(c.getBoundingClientRect().x))).size;
      });
      const wantCols = w <= 640 ? 1 : w <= 768 ? 2 : 3;
      const wantSteps = w <= 768 ? 1 : 3;
      rec("dest-columns-152", name,
        r152.status() === 200 && m152.cols === wantCols
        && steps152 === wantSteps && !m152.clipped && !m152.overlap && m152.barClear
        && m152.overflow <= 1 && m152.theme === scheme
        && (w !== 980 || m152.coarse)
        && (w !== 390 || (m152.cardW >= 330 && m152.cardH >= 56
          && m152.cardH <= 72))
        && (w !== 1440 || (m152.cardW >= 350 && m152.cardW <= 400
          && m152.cardH >= 80 && m152.cardH <= 104)),
        JSON.stringify({ ...m152, steps: steps152, wantCols }));
    } catch (e) {
      rec("dest-columns-152", name, false, e.message);
    }
    await ctx152.close();
    await new Promise(res => setTimeout(res, 1000));
  }
}

await browser.close();
const fails = results.filter(x => !x.pass);
writeFileSync(OUT + "report.md", "# Story 17 UI/UX functional gate\n\n" +
  results.map(x => `- ${x.pass ? "PASS" : "FAIL"} [${x.view}] ${x.clause} :: ${x.detail}`).join("\n") + "\n");
writeFileSync(OUT + "results.json", JSON.stringify({ at: new Date().toISOString(), base: BASE, total: results.length, pass: results.length - fails.length, fail: fails.length, results }, null, 2));
console.log(`\nTOTAL ${results.length} PASS ${results.length - fails.length} FAIL ${fails.length}`);
process.exit(fails.length ? 1 : 0);
