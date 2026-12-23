# Story 126 — Header without menu, phone destination cards one column

- ASK: Sohail 2026-12-23 06:49 Asia/Dubai: remove menus from headers including hamburger, keep login, card (read as cart), dark/light, language, currency. Header is logo plus only Login, Cart, dark/light, language, currency; no navigation, no hamburger, no Get eSIM in header. Sohail 06:50: mobile country cards one after the other, one full-width column. Destination names never break inside a word, price never stacks one word per line, Ask Chilly never covers destination name or price.
- Login (Sohail 06:56): unified login only, one email field, one Get code button, then code entry only. No account type selection ever; server-side RBAC decides dashboard scope (customer/reseller/travel agency/corporate/affiliate/admin). New user auto-register customer, existing roles preserved, upgrade/approval separate after login. No social coming-soon clutter until provider configured. DEF-085.
- CHECK: CI, reviewer, security, Playwright CLI screenshots and clicks mobile tablet desktop light dark, exact head; QA header-126-no-menu, header-controls-126, dest-cards-126-phone-one-column; smoke header-126; unknown stays unknown.
- DECIDE: merge only green checks plus reviewer and security PASS exact head; post-merge QA fail means rollback test2 or repair forward, never Done.
- SAVE: DEF-084, DESIGN.md, contract, regression test, QA clauses same cycle. Story 125 paused until this gate is repaired.
- PICK: after Story 126 passes, finish Story 125 under repaired gate if scope allows.
- Native only: WordPress theme.json, block templates, parts, patterns, global and block styles; WooCommerce native products, categories, cart and checkout where suitable. No Tailwind, React or page builder. Custom code only for proven gaps: language/currency controls (no native verified-currency control), dark/light toggle (no native visitor toggle), cart count link (Woo mini-cart duplicates), destination derivation from WooCommerce categories (no native least-price destination card).
- Scope: test2 only, dry-run on, live parked, Version 1 paused, no money, secrets, payment, provisioning, payout. Frontend not Done until Sohail phone check.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 126.
Story ask: does Story 126 remove the header menu and hamburger and make phone destination cards one full-width column on vanilla test2, at exact head?
- ASK: each gate names question, who, Story 126, head.
- Login (Sohail 06:56): unified login only, one email field, one Get code button, then code entry only. No account type selection ever; server-side RBAC decides dashboard scope (customer/reseller/travel agency/corporate/affiliate/admin). New user auto-register customer, existing roles preserved, upgrade/approval separate after login. No social coming-soon clutter until provider configured. DEF-085.
- CHECK: CI, reviewer, security, Playwright screenshots and clicks evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: DEF-084, verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
