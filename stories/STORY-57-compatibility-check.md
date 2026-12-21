# Story 57 — Phone compatibility check

Approval: Sohail directed proceed on 2026-12-21 (builder lane;
Saily coverage item 42 missing, no decision needed).
Test2 only, dry-run ON, auto-approve OFF, live parked, Version 1
paused. Issue #73.

Gap: nothing on the store tells a visitor, before choosing a
plan, how to check that their phone is carrier-unlocked and
supports eSIM. A locked or eSIM-less phone cannot use any plan,
so this check belongs before purchase, not in support after it.

## Contract (Rattle discipline)
Requires: existing theme header/footer parts, destination page
fine print (Story 18) and light/dark variables; dry-run ON.
Ensures:
1. A clear compatibility page at /compatibility/ (theme-rendered,
   no database page needed) plus a [chilly_compatibility]
   shortcode rendering the same section, explaining in order:
   the phone must be carrier-unlocked (how to check with the
   carrier / another carrier's SIM); how to look for eSIM or
   Add eSIM in settings; and dialling *#06# to look for an EID.
2. Brand/model guidance comes only from general public
   knowledge, is worded as general guidance, notes that region
   and carrier variants differ, and is labelled: check the
   manufacturer or carrier for your exact model. No device list
   is presented as complete or as a guarantee.
3. Honest unknown: the page states plainly that Chilly cannot
   check the visitor's exact phone from the website, that no
   EID or IMEI should be shared, and that if any check is
   unclear the answer is unknown — ask the manufacturer or
   carrier before buying.
4. No personal data collection: no form, no input, no lookup
   service, nothing sent or stored by the page.
5. Linked from the header navigation, the footer Support nav,
   and the destination page fine print ("Check phone
   compatibility" beside the plan facts).
6. Themed by the existing light/dark variables, readable with
   no horizontal overflow on mobile and desktop; tap targets
   at least 48px. Language, currency, cart and dry-run
   behaviour are untouched.
Forbidden: invented or exhaustive device-compatibility claims;
collecting EID, IMEI, model or any personal data; a fake
"check my phone" result; weakening gates; live deploy; payment
or provisioning (dry-run stays on, no order is created).
Failure: if a check cannot be completed the page says the
result is unknown, never compatible; the route serves only the
exact /compatibility/ path and nothing else changes.
Evidence: red test first, local test run, QA clause
data-compatibility-check-live in all four views (mobile/desktop
x light/dark), screenshots, CI.
Risk: low-medium (customer-facing guidance; wrong guidance
could strand a buyer) — independent reviewer verdict bound to
exact head before merge; frontend Done provisional until
Sohail phone check.
