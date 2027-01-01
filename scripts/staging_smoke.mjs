// Post-deploy smoke for test2 staging only. Asserts HTTP success,
// noindex (meta robots or X-Robots-Tag), and a hello marker, on
// mobile and desktop in light and dark, after a hard refresh.
import { mkdirSync, writeFileSync } from "node:fs";
const computedStyles = {};

const target = process.env.TEST2_URL || "";
const url = new URL(target);
if (url.protocol !== "https:" || url.hostname !== "test2.blackbyte.net") {
  throw new Error(`Refusing smoke target: ${url.hostname}`);
}
const views = [
  { name: "desktop-light", width: 1440, height: 900, scheme: "light" },
  { name: "desktop-dark", width: 1440, height: 900, scheme: "dark" },
  { name: "mobile-light", width: 390, height: 844, scheme: "light" },
  { name: "mobile-dark", width: 390, height: 844, scheme: "dark" },
];
// Story 69: bounded smoke; deadline fails named before job timeout can
// cancel into unknown. Retry transient 429/5xx/timeout only, bounded
// backoff, never assertions. Console/page errors fail, no exceptions.
const SMOKE_DEADLINE_MS = 7 * 60_000;
// Story 71: wait once, bounded, inside the 7-minute deadline. The
// stale-heartbeat window alone is 180s, and a genuinely running
// import (recent heartbeat, honest importing) needs time to finish
// its verifying pass; 120s failed both cases (smoke 50870083685).
const CATALOGUE_WAIT_MS = 300_000;
const TRANSIENT = new Set([429, 500, 502, 503, 504]);
const started = Date.now();
const elapsed = () => Math.round((Date.now() - started) / 1000);
const checkDeadline = (where) => {
  if (Date.now() - started > SMOKE_DEADLINE_MS)
    throw new Error(`Smoke deadline exceeded at ${where} after ${elapsed()}s`);
};
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
// Errors from a transient host error page are discarded with that
// retried response; errors on asserted pages always fail the view.
const navRetry = async (label, errors, navigate) => {
  for (let attempt = 1; ; attempt++) {
    checkDeadline(label);
    const mark = errors.length;
    try {
      const response = await navigate();
      if (!TRANSIENT.has(response?.status())) return response;
      if (attempt >= 3) return response;  // status assertion fails it
      console.log(`Smoke transient ${label} status=${response.status()} attempt=${attempt} elapsed=${elapsed()}s`);
    } catch (e) {
      if (attempt >= 3 || !/timeout|net::|ECONN|socket/i.test(e.message)) throw e;
      console.log(`Smoke transient ${label} ${e.message.split("\n")[0]} attempt=${attempt} elapsed=${elapsed()}s`);
    }
    errors.length = mark;
    await sleep(attempt === 1 ? 5000 : 15000);
  }
};
const { chromium } = await import("playwright");
const browser = await chromium.launch();
mkdirSync("test-results", { recursive: true });
let catalogueWaited = false;
try {
  for (const view of views) {
    checkDeadline(view.name);
    console.log(`Staging smoke start: ${view.name} elapsed=${elapsed()}s`);
    const context = await browser.newContext({
      viewport: { width: view.width, height: view.height },
      colorScheme: view.scheme,
      bypassCSP: false,
    });
    const page = await context.newPage();
    const errors = [];
    page.on("console", (m) => { if (m.type() === "error") errors.push(m.text()); });
    page.on("pageerror", (e) => errors.push(String(e)));
    let response = await navRetry(`${view.name} goto`, errors, () =>
      page.goto(target, { waitUntil: "domcontentloaded", timeout: 30000 }));
    const firstResponse = response; // guest, no cookies yet
    // Hard refresh: bypass cache so a stale page cannot pass.
    response = await navRetry(`${view.name} reload`, errors, () =>
      page.reload({ waitUntil: "domcontentloaded", timeout: 30000 }));
    if (!response || response.status() >= 400) {
      throw new Error(`Smoke ${view.name}: status ${response?.status()}`);
    }
    // Story 141/142 cache-141: first guest response for home
    // must carry public cache headers, never no-store.
    const cache141 = firstResponse.headers()["cache-control"] || "";
    if (!/public/.test(cache141) || /no-store/.test(cache141)
        || !/s-maxage=300/.test(cache141))
      throw new Error(`Smoke ${view.name}: cache-141 ${cache141}`);
    const header = response.headers()["x-robots-tag"] || "";
    const meta = await page.evaluate(() =>
      document.querySelector('meta[name="robots"]')?.content || "");
    if (!/noindex/i.test(header) && !/noindex/i.test(meta)) {
      throw new Error(`Smoke ${view.name}: noindex missing (staging must not be indexed)`);
    }
    const helloHidden = await page.evaluate(() => {
      const el = document.querySelector("[data-v2-hello]");
      return !!el && el.hidden && el.getBoundingClientRect().height === 0;
    });
    if (!helloHidden) {
      throw new Error(`Smoke ${view.name}: hello marker missing or visible`);
    }
    const schema = await page.evaluate(() => {
      const el = document.querySelector("[data-v2-hello]");
      return el ? { code: el.dataset.codeVersion, stored: el.dataset.storedVersion, marker: el.dataset.marker } : null;
    });
    if (!schema || !schema.code || schema.code !== schema.stored) {
      throw new Error(`Smoke ${view.name}: schema mismatch/unknown ${JSON.stringify(schema)}`);
    }
    const wantMarker = Number(schema.code) >= 2 ? "present" : "absent";
    if (schema.marker !== wantMarker) {
      throw new Error(`Smoke ${view.name}: marker ${schema.marker} want ${wantMarker}`);
    }
    const dbProof = await page.evaluate(() => document.querySelector("[data-db-proof]")?.dataset || null);
    if (!dbProof || dbProof.debitsOk !== "10" || dbProof.balance !== "0" || dbProof.orders !== "1" || dbProof.ledger !== "0")
      throw new Error(`Smoke ${view.name}: dbProof ${JSON.stringify(dbProof)}`);
    const supplier = await page.evaluate(() => document.querySelector("[data-supplier-import]")?.dataset || null);
    if (!supplier || Number(supplier.imported) < 1 || supplier.rejected !== "2" || supplier.dryRun !== "1" || Number(supplier.drafts) < 1)
      throw new Error(`Smoke ${view.name}: supplierImport ${JSON.stringify(supplier)}`);
    const checkout = await page.evaluate(() => document.querySelector("[data-checkout-dry-run]")?.dataset || null);
    if (!checkout || checkout.orders !== "1" || checkout.replayOrders !== "1" || checkout.balance !== "7500" || checkout.ledger !== "7500" || checkout.state !== "dry_run_complete" || checkout.dryRun !== "1")
      throw new Error(`Smoke ${view.name}: checkoutDryRun ${JSON.stringify(checkout)}`);
    const journal = await page.evaluate(() => document.querySelector("[data-ledger-journal-proof]")?.dataset || null);
    if (!journal || journal.balanced !== "1" || journal.replay !== "1" || journal.mismatches !== "4" || journal.unbalanced !== "1" || journal.rollback !== "1" || journal.correction !== "1" || journal.types !== "1" || journal.rejects !== "5" || journal.migration !== "1" || journal.downgrade !== "1" || journal.parallel !== "1" || journal.schema !== "1" || journal.dryRun !== "1")
      throw new Error(`Smoke ${view.name}: ledgerJournalProof ${JSON.stringify(journal)}`);
    const wallet = await page.evaluate(() => document.querySelector("[data-wallet-service-proof]")?.dataset || null);
    if (!wallet || wallet.applied !== "6" || wallet.duplicate !== "1" || wallet.mismatch !== "1" || wallet.insufficient !== "1" || wallet.forbidden !== "3" || wallet.invalid !== "5" || wallet.overflow !== "2" || wallet.race !== "1" || wallet.audit !== "6" || wallet.migration !== "1" || wallet.downgrade !== "1" || wallet.balance !== "0" || wallet.held !== "0" || wallet.schema !== "1" || wallet.dryRun !== "1")
      throw new Error(`Smoke ${view.name}: walletServiceProof ${JSON.stringify(wallet)}`);
    const booking = await page.evaluate(() => document.querySelector("[data-order-booking-proof]")?.dataset || null);
    if (!booking || booking.applied !== "5" || booking.duplicate !== "4" || booking.mismatch !== "2" || booking.oversell !== "1" || booking.insufficient !== "1" || booking.transitions !== "4" || booking.forbidden !== "3" || booking.invalid !== "6" || booking.overflow !== "2" || booking.race !== "1" || booking.audit !== "5" || booking.migration !== "1" || booking.downgrade !== "1" || booking.balance !== "7000" || booking.held !== "0" || booking.available !== "1" || booking.reserved !== "0" || booking.sold !== "2" || booking.schema !== "1" || booking.dryRun !== "1")
      throw new Error(`Smoke ${view.name}: orderBookingProof ${JSON.stringify(booking)}`);
    const worker = await page.evaluate(() => document.querySelector("[data-provisioning-worker-proof]")?.dataset || null);
    if (!worker || worker.succeeded !== "3" || worker.duplicate !== "4" || worker.retryable !== "3" || worker.deadletter !== "1" || worker.failed !== "1" || worker.refused !== "2" || worker.forbidden !== "1" || worker.recovered !== "1" || worker.race !== "1" || worker.redacted !== "1" || worker.nodebit !== "1" || worker.audit !== "1" || worker.migration !== "1" || worker.downgrade !== "1" || worker.schema !== "1" || worker.dryRun !== "1")
      throw new Error(`Smoke ${view.name}: provisioningWorkerProof ${JSON.stringify(worker)}`);
    const refundCancel = await page.evaluate(() => document.querySelector("[data-refund-cancel-proof]")?.dataset || null);
    if (!refundCancel || refundCancel.cancelled !== "1" || refundCancel.refunded !== "1" || refundCancel.revoked !== "1" || refundCancel.duplicate !== "4" || refundCancel.refused !== "6" || refundCancel.forbidden !== "1" || refundCancel.invalid !== "3" || refundCancel.mismatch !== "2" || refundCancel.conservation !== "1" || refundCancel.race !== "1" || refundCancel.redacted !== "1" || refundCancel.recovered !== "1" || refundCancel.audit !== "3" || refundCancel.migration !== "1" || refundCancel.downgrade !== "1" || refundCancel.schema !== "1" || refundCancel.dryRun !== "1")
      throw new Error(`Smoke ${view.name}: refundCancelProof ${JSON.stringify(refundCancel)}`);
    // Story 166 proof dead-lettered by Sohail decision 2026-12-29, issue 259:
    // its checkout bridge proof assertions are removed from smoke; the
    // plugin proof marker output itself is unchanged.
    // Failed-queue proof values are scoped to the proof's own seeded
    // fixture booking ids (9101-9105 / 9201-9203), not global table
    // totals: earlier stories' proofs left queue rows in the same
    // tables, so global totals can never match on test2.
    const failedQueue = await page.evaluate(() => document.querySelector("[data-failed-queue-proof]")?.dataset || null);
    if (!failedQueue || failedQueue.complete !== "1" || failedQueue.total !== "6" || failedQueue.provisioning !== "4" || failedQueue.refund !== "2" || failedQueue.filtered !== "2" || failedQueue.page !== "3" || failedQueue.forbidden !== "2" || failedQueue.redacted !== "1" || failedQueue.unchanged !== "1" || failedQueue.audit !== "5" || failedQueue.reconciliation !== "1" || failedQueue.migration !== "1" || failedQueue.downgrade !== "1" || failedQueue.schema !== "1" || failedQueue.dryRun !== "1")
      throw new Error(`Smoke ${view.name}: failedQueueProof ${JSON.stringify(failedQueue)}`);
    const topup = await page.evaluate(() => document.querySelector("[data-topup-proof]")?.dataset || null);
    if (!topup || topup.complete !== "1" || topup.summary !== "1" || topup.balance !== "8000" || topup.held !== "2000" || topup.capturedCount !== "2" || topup.capturedCents !== "4500" || topup.created !== "1" || topup.duplicate !== "1" || topup.mismatch !== "1" || topup.invalid !== "4" || topup.forbidden !== "4" || topup.approvedBalance !== "13000" || topup.approveDuplicate !== "1" || topup.cancelled !== "1" || topup.refused !== "2" || topup.expired !== "1" || topup.redacted !== "1" || topup.audit !== "16" || topup.migration !== "1" || topup.downgrade !== "1" || topup.schema !== "1" || topup.dryRun !== "1")
      throw new Error(`Smoke ${view.name}: topupProof ${JSON.stringify(topup)}`);
    const partnerKeys = await page.evaluate(() => document.querySelector("[data-partner-keys-proof]")?.dataset || null);
    if (!partnerKeys || partnerKeys.complete !== "1" || partnerKeys.created !== "1" || partnerKeys.secretOnce !== "1" || partnerKeys.duplicate !== "1" || partnerKeys.mismatch !== "1" || partnerKeys.invalid !== "1" || partnerKeys.forbidden !== "8" || partnerKeys.reveal !== "1" || partnerKeys.list !== "1" || partnerKeys.verify !== "1" || partnerKeys.revoked !== "1" || partnerKeys.csvRows !== "2" || partnerKeys.preview !== "1" || partnerKeys.consentRequired !== "1" || partnerKeys.download !== "1" || partnerKeys.replay !== "1" || partnerKeys.fingerprint !== "1" || partnerKeys.redacted !== "1" || partnerKeys.audit !== "24" || partnerKeys.migration !== "1" || partnerKeys.downgrade !== "1" || partnerKeys.schema !== "1" || partnerKeys.dryRun !== "1")
      throw new Error(`Smoke ${view.name}: partnerKeysProof ${JSON.stringify(partnerKeys)}`);
    const theme = await page.evaluate(() => document.querySelector("[data-chilly-theme]")?.dataset.chillyTheme || "");
    if (theme !== "chilly-vanilla") throw new Error(`Smoke ${view.name}: theme ${theme}`);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    if (overflow > 1) throw new Error(`Smoke ${view.name}: horizontal overflow ${overflow}`);
    let text = await page.evaluate(() => document.body?.innerText || "");
    if (!/Land connected/.test(text)) throw new Error(`Smoke ${view.name}: approved hero missing`);
    let catalogue = await page.evaluate(() => document.querySelector("[data-catalogue]")?.dataset || null);
    if (!catalogueWaited) {
      catalogueWaited = true;
      const waitStart = Date.now();
      let backoff = 5000;
      while (catalogue?.state !== "complete"
             && Date.now() - waitStart < CATALOGUE_WAIT_MS) {
        checkDeadline(`${view.name} catalogue`);
        console.log(`Smoke catalogue poll state=${catalogue?.state} reason=${catalogue?.reason} finished=${catalogue?.finished} lockActive=${catalogue?.lockActive} lockAge=${catalogue?.lockAge} published=${catalogue?.published}/${catalogue?.total} destinations=${catalogue?.destinations} categories=${catalogue?.categories} elapsed=${elapsed()}s`);
        await sleep(backoff);
        backoff = Math.min(backoff * 2, 30000);
        await navRetry(`${view.name} catalogue reload`, errors, () =>
          page.reload({ waitUntil: "domcontentloaded", timeout: 30000 }));
        catalogue = await page.evaluate(() => document.querySelector("[data-catalogue]")?.dataset || null);
      }
    }
    // Story 70: stricter, never weaker. Complete requires the import
    // finished flag and reason ok, published equals total (a
    // legitimate catalogue change updates total through a finished
    // sync; no exact product count is hardcoded), destinations are
    // live categories with published products, categories cover them.
    if (!catalogue || catalogue.state !== "complete" || catalogue.finished !== "1" || catalogue.reason !== "ok" || Number(catalogue.total) < 3000 || Number(catalogue.published) !== Number(catalogue.total) || Number(catalogue.destinations) < 200 || Number(catalogue.categories) < Number(catalogue.destinations) || catalogue.dryRun !== "1" || catalogue.woo !== "1" || !/^esimaccess/.test(catalogue.source || ""))
      throw new Error(`Smoke ${view.name}: catalogue ${JSON.stringify(catalogue)}`);
    text = await page.evaluate(() => document.body?.innerText || "");
    const overflowAfter = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    if (overflowAfter > 1) throw new Error(`Smoke ${view.name}: catalogue overflow ${overflowAfter}`);
    if (/Test plan \(staging proof\)/.test(text)) throw new Error(`Smoke ${view.name}: staging test product still rendering`);
    if (!/USD \d+\.\d{2}/.test(text)) throw new Error(`Smoke ${view.name}: derived plan price missing`);
    if (!/validity/.test(text)) throw new Error(`Smoke ${view.name}: derived fine print missing`);
    // Story 102 (DEF-063): mirror Story 101 in smoke. Home shows
    // 1-8 unique popular destinations plus Show all; the full
    // >=50 unique list is fetched from /destinations/ below, and
    // the footer ends the page with no product links after it.
    // The old home assertion (destination list >= 50, plan cards
    // >= 3) failed deploy 51040782852 with destination list 8.
    const mirror = await page.evaluate(() => {
      const names = [...document.querySelectorAll(
        "[data-popular-destinations] .chilly-dest-list li")]
        .map(li => (li.dataset.destName || "").trim().toLowerCase());
      const showAll = document.querySelector(".chilly-show-all");
      const footer = document.querySelector("footer .chilly-footer, footer");
      let afterFooterProductLinks = 0, seenFooter = false;
      for (const el of document.body.querySelectorAll("*")) {
        if (footer && (el === footer || footer.contains(el))) seenFooter = true;
        else if (seenFooter && el.tagName === "A"
          && /\/product\//.test(el.getAttribute("href") || ""))
          afterFooterProductLinks++;
      }
      return { names, popularCount: names.length,
        popularUnique: names.every(Boolean)
          && new Set(names).size === names.length,
        showAllHref: showAll?.getAttribute("href") || "",
        showAllText: showAll?.textContent.trim() || "",
        planGrid: document.querySelectorAll(".chilly-plan-grid li").length,
        tabs: document.querySelectorAll(".chilly-tabs").length,
        footerFound: !!footer, afterFooterProductLinks,
        footerLast: !!footer && afterFooterProductLinks === 0 };
    });
    if (mirror.popularCount < 1 || mirror.popularCount > 8
        || !mirror.popularUnique
        || !/\/destinations\/$/.test(mirror.showAllHref)
        || !/Show all destinations/.test(mirror.showAllText)
        || mirror.planGrid !== 0 || mirror.tabs !== 0 || !mirror.footerLast)
      throw new Error(`Smoke ${view.name}: mirror-home ${JSON.stringify(mirror)}`);
    console.log(`Mirror smoke ${view.name}: popular=${mirror.popularCount} unique=${mirror.popularUnique} showAll=${mirror.showAllHref} planGrid=${mirror.planGrid} tabs=${mirror.tabs} footerLast=${mirror.footerLast}`);
    if (/190\+|SoftBank|KDDI|5G Ready/.test(text)) throw new Error(`Smoke ${view.name}: invented claim present`);
    const logos = await page.evaluate(() => document.querySelectorAll(".chilly-logo").length);
    if (logos < 2) throw new Error(`Smoke ${view.name}: logo count ${logos}`);
    if (view.width <= 640) {
      const heroH = await page.evaluate(() => document.querySelector(".chilly-hero")?.getBoundingClientRect().height || 0);
      if (!heroH || heroH > 560) throw new Error(`Smoke ${view.name}: mobile hero height ${heroH}`);
      console.log(`Mobile hero height: ${Math.round(heroH)}`);
    }

    // Story 8: computed-style compare vs approved Stitch design.
    // Story 103 (DEF-064): Story 101 declutter removed the home
    // tabs, so the active-tab bg read empty and deploy
    // 51042804644 smoke failed. The computed ink-colour clause
    // moves to the hero search button that the mirror home
    // actually renders, same exact rgb(16, 20, 24), and the
    // mirror block above now also requires zero home tabs.
    // Story 19 coming-soon defect regression + parity marker.
    if (/Great things are on the horizon|Something big is brewing/.test(text)) throw new Error(`Smoke ${view.name}: coming-soon page rendered`);
    const parity = await page.evaluate(() => document.querySelector("[data-parity]")?.dataset || null);
    const loginMarker = await page.evaluate(() => document.querySelector("[data-login]")?.dataset || null);
    if (!loginMarker || loginMarker.social !== "none-configured") throw new Error(`Smoke ${view.name}: login ${JSON.stringify(loginMarker)}`);
    if (!parity || parity.comingSoon !== "off" || parity.privacy !== "publish" || Number(parity.pages) < 4 || parity.chatbot !== "1" || parity.seo !== "1")
      throw new Error(`Smoke ${view.name}: parity ${JSON.stringify(parity)}`);
    if (/Sample Page|V2 Hello/.test(text)) throw new Error(`Smoke ${view.name}: auto page nav present`);
    const cs = await page.evaluate(() => {
      const g = (sel) => { const el = document.querySelector(sel);
        return el ? getComputedStyle(el) : null; };
      const hero = g(".chilly-hero"), card = g(".chilly-hero-card"),
        wrap = g(".chilly-search-pill"),
        searchBtn = g(".chilly-search-btn"), body = getComputedStyle(document.body);
      return {
        heroBg: hero?.backgroundImage || "none",
        cardBg: card?.backgroundColor || "", cardRadius: parseFloat(card?.borderRadius || "0"),
        wrapRadius: parseFloat(wrap?.borderRadius || "0"),
        searchBtnBg: searchBtn?.backgroundColor || "", bodyBg: body.backgroundColor,
        theme: document.documentElement.getAttribute("data-theme") || "",
        toggle: !!document.querySelector(".chilly-theme-toggle"),
      };
    });
    console.log(`Computed ${view.name}:`, JSON.stringify(cs));
    computedStyles[view.name] = cs;
    if (!/hero\.svg/.test(cs.heroBg)) throw new Error(`Smoke ${view.name}: hero artwork missing ${cs.heroBg}`);
    if (cs.cardRadius < 20) throw new Error(`Smoke ${view.name}: hero card radius ${cs.cardRadius}`);
    if (cs.wrapRadius < 28) throw new Error(`Smoke ${view.name}: pill search radius ${cs.wrapRadius}`);
    if (cs.searchBtnBg !== "rgb(16, 20, 24)") throw new Error(`Smoke ${view.name}: search button bg ${cs.searchBtnBg}`);
    if (!cs.toggle) throw new Error(`Smoke ${view.name}: theme toggle missing`);
    const wantTheme = view.scheme;
    if (cs.theme !== wantTheme) throw new Error(`Smoke ${view.name}: data-theme ${cs.theme} want ${wantTheme}`);
    const wantBody = wantTheme === "dark" ? "rgb(11, 15, 20)" : "rgb(241, 245, 249)";
    if (cs.bodyBg !== wantBody) throw new Error(`Smoke ${view.name}: body bg ${cs.bodyBg} want ${wantBody}`);
    const wantCard = wantTheme === "dark" ? "rgb(28, 37, 49)" : "rgb(255, 255, 255)";
    if (cs.cardBg !== wantCard) throw new Error(`Smoke ${view.name}: hero card bg ${cs.cardBg} want ${wantCard}`);
    await page.screenshot({ path: `test-results/staging-${view.name}.png` });
    // Toggle flips, persists in localStorage, survives reload.
    // Story 126: no header menu or hamburger; toggle is direct.
    const header126 = await page.evaluate(() => {
      const vis = sel => [...document.querySelectorAll(sel)].filter(e => {
        const r = e.getBoundingClientRect();
        return r.width > 0 && r.height > 0 && getComputedStyle(e).display !== "none"; }).length;
      return { nav: vis(".chilly-header .wp-block-navigation, .chilly-header nav"),
        hamburger: vis(".chilly-header .wp-block-navigation__responsive-container-open"),
        get: vis(".chilly-header .chilly-get-esim"),
        login: vis(".chilly-header .chilly-login-link"), cart: vis(".chilly-header .chilly-cart-link"),
        theme: vis(".chilly-header .chilly-theme-toggle"),
        lang: vis(".chilly-header .chilly-language-select"), cur: vis(".chilly-header .chilly-currency-select") };
    });
    if (header126.nav || header126.hamburger || header126.get
      || header126.login !== 1 || header126.cart !== 1 || header126.theme !== 1
      || header126.lang !== 1 || header126.cur !== 1)
      throw new Error(`Smoke ${view.name}: header-126 ${JSON.stringify(header126)}`);
    await page.click(".chilly-theme-toggle");
    const flipped = await page.evaluate(() => ({
      theme: document.documentElement.getAttribute("data-theme"),
      stored: localStorage.getItem("chilly-theme"),
      pressed: document.querySelector(".chilly-theme-toggle")?.getAttribute("aria-pressed"),
    }));
    const other = wantTheme === "dark" ? "light" : "dark";
    if (flipped.theme !== other || flipped.stored !== other)
      throw new Error(`Smoke ${view.name}: toggle flip ${JSON.stringify(flipped)}`);
    await navRetry(`${view.name} toggle reload`, errors, () =>
      page.reload({ waitUntil: "domcontentloaded", timeout: 30000 }));
    const persisted = await page.evaluate(() =>
      document.documentElement.getAttribute("data-theme"));
    if (persisted !== other) throw new Error(`Smoke ${view.name}: toggle not persisted ${persisted}`);
    await page.evaluate(() => localStorage.removeItem("chilly-theme"));
    console.log(`Theme smoke: ${theme} overflow=${overflow}`);
    console.log(`Schema smoke: code=${schema.code} stored=${schema.stored} marker=${schema.marker}`);
    if (errors.length)
      throw new Error(`Smoke ${view.name}: console/page errors ${errors.slice(0, 3).join(" | ")}`);
    await context.close();
    console.log(`Staging smoke passed: ${view.name} elapsed=${elapsed()}s`);
  }
  // Story 102 (DEF-063): the full destination list moved off the
  // home page in Story 101, so fetch /destinations/ and require
  // at least 50 destinations, every name unique. Transient
  // 429/5xx/timeout retries only, bounded, never assertions.
  let destBody = "", destStatus = 0;
  for (let attempt = 1; ; attempt++) {
    checkDeadline("destinations fetch");
    try {
      const r = await fetch(new URL("/destinations/", target),
        { signal: AbortSignal.timeout(15000) });
      destStatus = r.status;
      destBody = await r.text();
      if (!TRANSIENT.has(r.status) || attempt >= 3) break;
      console.log(`Smoke transient destinations fetch status=${r.status} attempt=${attempt}`);
    } catch (e) {
      if (attempt >= 3) throw e;
      console.log(`Smoke transient destinations fetch ${e.message} attempt=${attempt}`);
    }
    await sleep(attempt === 1 ? 5000 : 15000);
  }
  const destNames = [...destBody.matchAll(/data-dest-name="([^"]+)"/g)]
    .map(m => m[1].trim().toLowerCase());
  const destUnique = new Set(destNames).size;
  if (destStatus !== 200 || !/data-all-destinations="live"/.test(destBody)
      || destNames.length < 50 || destUnique !== destNames.length)
    throw new Error(`Smoke destinations list status=${destStatus} count=${destNames.length} unique=${destUnique}`);
  console.log(`Destinations smoke: status=${destStatus} count=${destNames.length} unique=${destUnique}`);
  // Story 116: India plans page must render published plan cards
  // with a truthful toggle under the vanilla theme.
  const india = await fetch(new URL("/product-category/india/", target),
    { signal: AbortSignal.timeout(15000) });
  const indiaBody = await india.text();
  const indiaCards = (indiaBody.match(/class="[^"]*\bchilly-plan-card\b[^"]*"/g) || []).length;
  const indiaAll = indiaBody.match(/All plans \((\d+)\)/);
  if (india.status !== 200 || !/data-chilly-theme="chilly-vanilla"/.test(indiaBody)
      || !/data-destination-page="live"/.test(indiaBody)
      || indiaCards < 1 || !indiaAll || Number(indiaAll[1]) !== indiaCards)
    throw new Error(`Smoke India plans status=${india.status} cards=${indiaCards} all=${indiaAll?.[1]}`);
  console.log(`India smoke: status=${india.status} planCards=${indiaCards}`);
  // Story 116 repair: purchase flow restored in vanilla (days,
  // travellers, selected price, add to cart, dry-run checkout),
  // destination card count matches the linked India page, and a
  // single product page carries the same purchase bar.
  const indiaDest = destBody.match(/data-dest-name="India" data-dest-plans="(\d+)"/i);
  const purchaseHooks = ["chilly-plan-form", "chilly-days-input",
    "chilly-travellers-input", "chilly-selected-price",
    "chilly-add-to-cart", "chilly-view-cart", "chilly-checkout-btn",
    'data-dry-run="1"'];
  const missingHooks = purchaseHooks.filter((h) => !indiaBody.includes(h));
  if (!indiaDest || Number(indiaDest[1]) !== indiaCards || missingHooks.length)
    throw new Error(`Smoke India purchase/count card=${indiaDest?.[1]} cards=${indiaCards} missing=${missingHooks.join(",")}`);
  console.log(`India purchase smoke: cardCount=${indiaDest[1]} cards=${indiaCards} hooks=ok`);
  const productHref = indiaBody.match(/class="chilly-plan-view" href="([^"]+)"/)?.[1] || "";
  const productUrl = new URL(productHref, target);
  if (productUrl.hostname !== "test2.blackbyte.net")
    throw new Error(`Smoke product link host ${productUrl.hostname}`);
  const product = await fetch(productUrl, { signal: AbortSignal.timeout(15000) });
  const productBody = await product.text();
  const missingSingle = purchaseHooks.filter((h) => !productBody.includes(h));
  if (product.status !== 200 || !productBody.includes("chilly-single-purchase")
      || missingSingle.length)
    throw new Error(`Smoke single purchase status=${product.status} missing=${missingSingle.join(",")}`);
  console.log(`Single purchase smoke: status=${product.status} hooks=ok`);
  // Story 22: dashboard snapshot must not be web-readable; private
  // dashboard page must leak no pipeline data to anonymous visitors.
  for (const path of ["/wp-content/plugins/example-hello-v2/data/factory-status.json",
                      "/wp-content/plugins/example-hello-v2/data/deployed-head.txt",
                      "/wp-content/plugins/example-hello-v2/data/deploy-ensure-token.txt"]) {
    const r = await fetch(new URL(path, target),
      { signal: AbortSignal.timeout(15000) });
    const body = await r.text();
    if (r.status < 400 || /generated_at|source_head/.test(body))
      throw new Error(`Smoke dashboard data leak ${path}: status ${r.status}`);
    console.log(`Dashboard data protected: ${path} status=${r.status}`);
  }
  // Story 24: marker proves private page + shortcode exist (ready),
  // without pipeline data; missing/invalid fails, never passes on 404.
  let home = "";
  for (let attempt = 1; ; attempt++) {
    checkDeadline("dashboard marker fetch");
    try {
      const r = await fetch(target, { signal: AbortSignal.timeout(15000) });
      home = await r.text();
      if (!TRANSIENT.has(r.status) || attempt >= 3) break;
      console.log(`Smoke transient marker fetch status=${r.status} attempt=${attempt}`);
    } catch (e) {
      if (attempt >= 3) throw e;
      console.log(`Smoke transient marker fetch ${e.message} attempt=${attempt}`);
    }
    await sleep(attempt === 1 ? 5000 : 15000);
  }
  if (!/data-factory-dashboard-page="ready"/.test(home)
      || !/data-factory-dashboard-shortcode="1"/.test(home))
    throw new Error("Smoke factory dashboard page not ready (missing/invalid/unknown)");
  console.log("Dashboard page ready: private + shortcode marker");
  const dash = await fetch(new URL("/factory-dashboard/", target),
    { signal: AbortSignal.timeout(15000) });
  const dashBody = await dash.text();
  if (/data-factory-dashboard="1"|Factory staging dashboard|data-factory-panel="approval"|Awaiting approval|data-gates-acdsp/.test(dashBody))
    throw new Error("Smoke dashboard page leaks pipeline data to anonymous");
  // Story 72 (DEF-032): ready private page answers anonymous
  // visitors 200 locked/login, never a console-error 404.
  if (dash.status !== 200 || !/data-factory-dashboard="locked"/.test(dashBody)
      || !/wp-login\.php/.test(dashBody))
    throw new Error(`Smoke dashboard anonymous not 200 locked: status=${dash.status}`);
  console.log(`Dashboard page anonymous: status=${dash.status} locked, no pipeline data`);
writeFileSync("test-results/computed-styles.json", JSON.stringify(computedStyles, null, 2));
} finally {
  await browser.close();
}
