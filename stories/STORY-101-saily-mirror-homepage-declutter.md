# Story 101 — Saily-mirror homepage declutter (DEF-062)
Risk: standard (theme templates, patterns, destination list and
plan-card rendering, floating button placement, QA clauses and
tests only; no endpoint, consent, secret, money or auth change,
dry-run unchanged). Policy deviation: policy/defects.json gains
DEF-062 and old version and placement assertions move, so the
policy-approved label is required before merge.
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. This lane opens a pull request only: no
merge, no policy label, no deploy.
Defect: Sohail checked the site on his phone and found the home
page crowded and hard to scan. The Pick your plan section put
plan cards in cramped columns beside a huge image, every card
carried dense fine print, Popular destinations repeated the
same country in more than one card, the filter and sort
controls were cramped, a raw India plan list rendered below
the footer, the Ask Chilly and Help buttons sat in opposite
bottom corners and covered content, and cards everywhere were
dense. DEF-062. The repair mirrors only the public hierarchy
of a reference travel eSIM home page (clean header, hero card
with pill search, a few popular destinations, simple how, why
and questions sections, tidy footer last) from the lawful
research report workspace/research_notes/saily-mirror-20261222.
No copied assets, text, branding, prices or claims: every word,
colour and price here is Chilly's own or live catalogue data.
First-pass checklist from Story 93 applied: story ask anchor
names Story 101, Ask Check Decide Save Pick section is plain
markdown with no HTML, old tests checked before the version
bumps (theme Version 2.4.2 to 2.5.1 moves the Story 94, 96 and
98 assertions; chatbot Version 0.1.2 to 0.1.4 moves the Story
95 and 100 assertions and the Story 95 fixed-placement
assertion moves to the stacked placement), defect register
tail checked (DEF-062 after DEF-061, ids sorted), the sort and
filter controls and their QA move to the full destinations
page instead of being deleted, the plan-selection QA now
follows a popular destination card to its destination page
instead of a home plan card, QA detail is not truncated (the
mirror-home-101 detail keeps rects, counts and names), and no
security, consent or dry-run surface changes. No QA clause is
weakened: home clauses now also require at most eight unique
popular destinations, no home plan grid, no raw list below
the footer and stacked floating buttons that do not overlap
each other or the search.
- requires-1: the home page is hero card with pill search, at
  most eight popular destinations, how it works, why, and
  questions, in that order. The dense Pick your plan grid,
  its huge image, the regions card row and the second why
  card row no longer render on the home page, and the index
  template carries no query block after the footer, so the
  footer ends every page with no raw plan list below it.
- requires-2: popular destinations are deduplicated by
  country name from the live destination index, keeping the
  least price and the total plan count across duplicates,
  capped at eight, ordered by most plans then name, with a
  Show all destinations button to the full destinations page
  at /destinations/, where every destination appears once
  with the same deduplication plus the filter and sort
  controls, roomy and stacked on mobile.
- requires-3: a destination page shows simple selectable plan
  cards, one column on mobile and two on wider screens, each
  card carrying only the plan name, price and a short details
  tap that opens the full fine print before checkout; the
  full fine print stays in the page, in the cart data and on
  the product page, never hidden from the buying decision.
- requires-4: Ask Chilly and Help form one stacked floating
  pair at the bottom right with a clear gap, above a reserved
  footer safe area, so they never overlap each other, the
  hero search, plan cards or footer links; spacing adapts at
  mobile, tablet and desktop widths in light and dark.
- ensures-1: search, currency, language, theme toggle, data
  toggle, days, travellers, dry-run cart and checkout, help
  search, chatbot consent and ticket flow keep working; the
  sort and filter QA runs on the full destinations page with
  the same assertions as before.
- ensures-2: theme Version bumps to 2.5.1 and chatbot plugin
  Version bumps to 0.1.4, with the old assertions moved, so
  caches and asset versions move with the declutter.
- ensures-3: DEF-062 is recorded in policy/defects.json with
  its clause, test and QA marker, ids sorted, after DEF-061.
- invariants-1: dry-run ON, live parked, test2 only, unknown
  never PASS, no copied reference assets, text, branding,
  prices or claims, no invented destination or price, fine
  print still shown before checkout, and no QA clause
  weakened.
- failure-1: if popular destinations duplicate or exceed
  eight, a plan grid or raw list returns to the home page or
  below the footer, or the floating buttons overlap, the
  mirror-home-101 QA clause fails closed with counts, names
  and rects in the log; rollback is reverting this story, no
  data is written.
- forbidden-1: copying reference assets, wording, prices or
  claims, hardcoding popular destinations or prices, hiding
  fine print from the buying decision, shrinking tap targets
  below 44px, QA scrolling or hiding elements to mask
  overlap, and live deploy or merge from this lane.
| requires-1 | test:tests/test_story101_saily_mirror_homepage.py::test_home_decluttered_footer_last |
| requires-2 | test:tests/test_story101_saily_mirror_homepage.py::test_popular_dedup_max8_show_all |
| requires-3 | test:tests/test_story101_saily_mirror_homepage.py::test_destination_plan_cards_simple |
| requires-4 | test:tests/test_story101_saily_mirror_homepage.py::test_floating_stacked_adaptive_spacing |
| ensures-1 | test:tests/test_story101_saily_mirror_homepage.py::test_qa_mirror_home_101_clauses |
| ensures-2 | test:tests/test_story101_saily_mirror_homepage.py::test_versions_bumped_old_tests_moved |
| ensures-3 | test:tests/test_story101_saily_mirror_homepage.py::test_def062_recorded |
| invariants-1 | test:tests/test_story101_saily_mirror_homepage.py::test_home_decluttered_footer_last |
| failure-1 | test:tests/test_story101_saily_mirror_homepage.py::test_qa_mirror_home_101_clauses |
| forbidden-1 | test:tests/test_story101_saily_mirror_homepage.py::test_popular_dedup_max8_show_all |
Reviewer repair (FAIL 7947660998): the open Ask Chilly panel
anchors right:0 inside its right-edge container and the
mirror-home-101 QA opens it and asserts the panel rect stays
inside the viewport with no overflow; steps-faq is split into
how-it-works and questions patterns so the rendered heading
order is hero, popular, how, why, questions, asserted in the
unit test and QA; the destinations shortcode registers a
no-argument wrapper so WordPress attribute arrays cannot
reach the bool parameter and fatal with a TypeError.
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 101.
Story ask: does Story 101 declutter the home page into the
mirrored hierarchy with deduplicated popular destinations,
simple plan cards, footer last and stacked floating buttons,
at the exact head?
- ASK: each gate names its question, who is asked, Story 101, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-062 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
