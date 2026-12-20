// Post-deploy smoke for test2 staging only. Asserts HTTP success,
// noindex (meta robots or X-Robots-Tag), and a hello marker, on
// mobile and desktop in light and dark, after a hard refresh.
import { mkdirSync } from "node:fs";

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
const { chromium } = await import("playwright");
const browser = await chromium.launch();
mkdirSync("test-results", { recursive: true });
try {
  for (const view of views) {
    const context = await browser.newContext({
      viewport: { width: view.width, height: view.height },
      colorScheme: view.scheme,
      bypassCSP: false,
    });
    const page = await context.newPage();
    let response = await page.goto(target, {
      waitUntil: "domcontentloaded", timeout: 30000,
    });
    // Hard refresh: bypass cache so a stale page cannot pass.
    response = await page.reload({
      waitUntil: "domcontentloaded", timeout: 30000,
    });
    if (!response || response.status() >= 400) {
      throw new Error(`Smoke ${view.name}: status ${response?.status()}`);
    }
    const header = response.headers()["x-robots-tag"] || "";
    const meta = await page.evaluate(() =>
      document.querySelector('meta[name="robots"]')?.content || "");
    if (!/noindex/i.test(header) && !/noindex/i.test(meta)) {
      throw new Error(`Smoke ${view.name}: noindex missing (staging must not be indexed)`);
    }
    const text = await page.evaluate(() => document.body?.innerText || "");
    if (!/hello/i.test(text)) {
      throw new Error(`Smoke ${view.name}: hello marker missing`);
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
    const theme = await page.evaluate(() => document.querySelector("[data-chilly-theme]")?.dataset.chillyTheme || "");
    if (theme !== "chilly-lean") throw new Error(`Smoke ${view.name}: theme ${theme}`);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    if (overflow > 1) throw new Error(`Smoke ${view.name}: horizontal overflow ${overflow}`);
    if (!/Land connected/.test(text)) throw new Error(`Smoke ${view.name}: approved hero missing`);
    if (!/Plans updating/.test(text)) throw new Error(`Smoke ${view.name}: honest placeholder missing (shortcode not rendered?)`);
    if (/190\+|SoftBank|KDDI|5G Ready/.test(text)) throw new Error(`Smoke ${view.name}: invented claim present`);
    const logos = await page.evaluate(() => document.querySelectorAll(".chilly-logo").length);
    if (logos < 2) throw new Error(`Smoke ${view.name}: logo count ${logos}`);
    if (view.width <= 640) {
      const heroH = await page.evaluate(() => document.querySelector(".chilly-hero")?.getBoundingClientRect().height || 0);
      if (!heroH || heroH > 560) throw new Error(`Smoke ${view.name}: mobile hero height ${heroH}`);
      console.log(`Mobile hero height: ${Math.round(heroH)}`);
    }
    console.log(`Theme smoke: ${theme} overflow=${overflow}`);
    console.log(`Schema smoke: code=${schema.code} stored=${schema.stored} marker=${schema.marker}`);
    await page.screenshot({ path: `test-results/staging-${view.name}.png` });
    await context.close();
    console.log(`Staging smoke passed: ${view.name}`);
  }
} finally {
  await browser.close();
}
