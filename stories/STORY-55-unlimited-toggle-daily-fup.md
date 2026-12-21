# Story 55 — Unlimited toggle shows daily fair-use plans

Approval: Sohail directed in chat on 2026-12-21: fix the unlimited
toggle bug first, and proceed. Test2 only, dry-run ON, auto-approve
OFF, live parked, Version 1 paused. Issue #67.

Bug: the Unlimited toggle showed no unlimited plans on most
destinations. Root cause verified: `chilly_lean_destination()`
classified unlimited only when the title contains "unlimited".
Catalogue: 3,288 packages, only 8 named Unlimited (all Japan),
1,434 one-day plans, 1,433 with fupPolicy (daily allowance then
throttled continuation). 214 of 226 destinations showed
Unlimited (0). United Arab Emirates 20 plans, 0 name-unlimited,
9 daily with fair use; India 28/0/12; United States 38/0/17;
Japan 55/8/20.

## Contract (Rattle discipline)
Requires: published WooCommerce products on test2 with title,
validity meta and fair-use meta derived from the supplier
catalogue; dry-run ON.
Ensures:
1. One single classification drives the toggle counts and each
   row's data-plan-type, so counts always match rows and add up
   to All plans. Unlimited means the published title contains
   "unlimited", or the plan is one-day by validity meta and its
   _chilly_fup meta is non-empty. Fixed is everything else.
2. A name-unlimited multi-day plan stays unlimited. A daily plan
   with fair-use meta is unlimited. A daily plan with no
   fair-use meta stays fixed (Turkey 500MB 1Day). A fixed
   multi-day plan stays fixed even with fair-use meta.
3. A plain note near the toggle says: Unlimited includes daily
   plans that continue at the fair-use speed shown on each plan
   after the daily allowance. Each plan still shows its own
   fair-use fine print before checkout.
4. Mobile/desktop x light/dark Playwright QA keeps the Japan
   name-unlimited proof and adds a destination with daily
   fair-use plans and no name-unlimited plan (United Arab
   Emirates): choosing Unlimited shows at least one visible
   unlimited row, only unlimited rows, and counts match rows.
Forbidden: hardcoded destinations, prices, counts or plan types;
presenting a plan with no fair-use meta as unlimited; inventing
supplier facts; weakening gates; live deploy; payment or
provisioning (dry-run stays on, no order is created).
Failure: missing or empty validity or fair-use meta means the
plan is fixed unless the name says Unlimited, and counts still
add up to All; a destination with no unlimited plan keeps the
honest zero state from Story 54.
Evidence: red test first (3 failures before the fix), local CI,
QA clauses data-type-toggle-unlimited-live and
data-type-toggle-daily-fup-live, screenshots, smoke.
Risk: high (plan-type truth shown to customers, policy register)
— independent reviewer and security verdicts and Sohail policy
approval bound to exact head before merge; frontend Done
provisional until Sohail phone check.
Policy: DEF-019 unlimited toggle classified by plan name only, so
daily fair-use plans were hidden as fixed. It gets a contract
clause, regression test and QA marker in this cycle.
