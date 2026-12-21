# Story 56 — Destination filter and sort

Approval: Sohail directed proceed on 2026-12-21 (builder lane).
Test2 only, dry-run ON, auto-approve OFF, live parked, Version 1
paused. Issue #71.

Gap: the home destination list (226 live destinations) is name-only
and fixed A-Z. There is no way to order it by lowest price or by
most plans, and no in-list filter; the hero search (Story 53) is a
dropdown that navigates away, not a list filter, so this story does
not duplicate it.

## Contract (Rattle discipline)
Requires: published WooCommerce product categories and the Story 53
live destination index (plan count and least published price per
destination, derived from published products); dry-run ON.
Ensures:
1. Each destination row carries its live plan count and least
   price from that same index, shown as "N plans · from USD X"
   with the price on data-chilly-price-usd so the existing
   currency switch converts it. A destination missing from the
   index shows no invented meta and sorts last by price.
2. A labelled Sort destinations select offers Name A-Z (default,
   matching today's order), Lowest price first and Most plans
   first; ties break by name A-Z. Sorting only reorders the
   existing rows; links, counts and prices do not change.
3. A labelled Filter destinations text input narrows the list by
   destination name as the visitor types, with a polite live
   status ("X of Y destinations") and an honest empty message
   when nothing matches. Clearing the filter restores every row.
4. Controls are at least 48px, labelled, keyboard usable and
   themed by the existing light/dark variables on mobile and
   desktop with no horizontal overflow. Language, currency,
   unlimited toggle and cart behaviour are untouched.
Forbidden: hardcoded destinations, prices, counts or order;
a second search form or navigation on filter; inventing supplier
facts; weakening gates; live deploy; payment or provisioning
(dry-run stays on, no order is created).
Failure: empty catalogue keeps today's honest placeholder with no
controls; missing index data means name-only rows that still sort
by name and filter; no match shows the empty message, never a
blank section.
Evidence: red test first, local test run, QA clause
data-destination-sort-filter-live in all four views
(mobile/desktop x light/dark), screenshots, CI.
Risk: medium (customer-facing ordering and price display) —
independent reviewer and security verdicts bound to exact head
before merge; frontend Done provisional until Sohail phone check.
