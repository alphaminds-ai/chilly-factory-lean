# Story 96 — Footer logo DOM repair (DEF-057)
Risk: standard (theme script selector and guard, QA logo
counts, theme version and tests only, no redesign, no markup
change, no endpoint, secret, money or auth change).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. This lane opens a pull request only: no
merge, no policy label, no deploy. The policy-approved label
is still required before merge because policy/defects.json
and one old version assertion change in this pull request.
Defect: QA run 51016674186 on main 954a160 reported TOTAL
344 PASS 340 FAIL 4. Every view (desktop-light, desktop-dark,
mobile-light, mobile-dark) failed accessibility-89 with
logoMarkCount 1, one logoMarks pair rgb(16, 20, 24) on
rgb(255, 208, 46), logoMarkVisible false, while skip link,
main landmark, labels, aria, headings, tapMin 44,
chatEscape, footerOutsideMain, overflow 0 and theme were all
correct. Curl of the test2 home page, plain, HeadlessChrome
and iPhone user agents, with and without a query string,
returns 2 chilly-logo-mark elements every time, one in the
header template part and one in the footer template part,
with x-litespeed-cache miss and cf-cache-status DYNAMIC, so
this is not the footer template, not lazy rendering and not
a stale cache variant. The chatbot scripts are scoped to
.chilly-chat and .chilly-ai and never touch the logo. The
real cause is in the browser: assets/search-header.js runs
applyLanguage() on load, its selector .chilly-header
a:not(.chilly-cart-link) also matches the header logo anchor
a.chilly-logo, and el.textContent assignment replaces every
child of that anchor, destroying the header
span.chilly-logo-mark and the dot span and leaving plain
text. The one mark QA counts is the footer mark, which is
why its colours are correct and footerOutsideMain is true.
Stories 91 and 93 repaired CSS visibility and element
counting, but neither stopped the script deleting the
header mark element itself. DEF-057.
First-pass checklist from Story 93 applied: story ask anchor
names Story 96, Ask Check Decide Save Pick section is plain
markdown with no HTML, old tests checked before the version
bump (tests/test_story94_coupon_dry_run.py asserted theme
Version 2.4.0 and moves to 2.4.1 with the bump), defect
register tail checked (DEF-057 after DEF-056, ids sorted),
no PHP change so PHPStan surface is unchanged, QA detail
not truncated (accessibility-89 detail slice stays 1000 and
the console record slice rises from 200 to 1200 so the logo
fields show in the run log, not only in results.json), and
no security, SSRF, visibility or consent surface changes.
- requires-1: the header logo mark survives page load in
  the browser DOM. applyLanguage in search-header.js
  excludes a.chilly-logo from its header anchor selector,
  and the translation rewrite skips any matched element
  that has child elements, because textContent assignment
  would destroy child markup such as the logo mark and dot
  spans. Header and footer marks are both server rendered
  in their template parts and both stay in the DOM on load,
  with no QA wait, scroll or lazy-load workaround.
- requires-2: language translation keeps working for the
  text-only header links and hero strings it covered before
  (Destinations, How it works, Help centre, Get eSIM and
  the hero, eyebrow, chip and call-to-action strings), and
  currency behaviour is unchanged.
- ensures-1: QA accessibility-89 keeps every existing
  assertion and adds headerMarkCount and footerMarkCount,
  each at least 1, beside logoMarkCount at least 2 and
  logoMarkVisible, so a future failure shows which mark is
  missing instead of only a total. The detail slice stays
  1000 and the console record slice is 1200.
- ensures-2: theme Version bumps to 2.4.1 in style.css and
  the Story 94 version assertion moves with it, so caches
  and the asset version move with the repair; the filemtime
  asset version from Story 53 stays.
- ensures-3: DEF-057 is recorded in policy/defects.json
  after DEF-056 with its clause, test and QA marker.
- invariants-1: dry-run ON, live parked, test2 only,
  unknown never PASS, no redesign, no invented claim, no
  content or price change, no QA clause weakened, no QA
  wait or scroll added for the logo because both marks are
  server rendered and present on load once the script stops
  deleting the header mark.
- failure-1: if a mark is still missing in the browser the
  QA clause fails closed with headerMarkCount,
  footerMarkCount, logoMarkCount and logoMarks visible in
  the log and results.json; rollback is reverting this
  story, no data is written.
- forbidden-1: weakening or removing the logoMarkVisible,
  logoMarkCount or footerOutsideMain assertions, hiding a
  mark, adding a QA wait or scroll to mask a missing mark,
  a second skip link, removing focus outlines, invented
  facts, and live deploy or merge from this lane.
| requires-1 | test:tests/test_story96_footer_logo_dom.py::test_language_rewrite_cannot_destroy_logo_mark |
| requires-2 | test:tests/test_story96_footer_logo_dom.py::test_translation_still_covers_text_links |
| ensures-1 | test:tests/test_story96_footer_logo_dom.py::test_qa_counts_header_and_footer_marks |
| ensures-2 | test:tests/test_story96_footer_logo_dom.py::test_theme_version_bumped_old_test_moved |
| ensures-3 | test:tests/test_story96_footer_logo_dom.py::test_def057_recorded |
| invariants-1 | test:tests/test_story96_footer_logo_dom.py::test_qa_counts_header_and_footer_marks |
| failure-1 | test:tests/test_story96_footer_logo_dom.py::test_qa_counts_header_and_footer_marks |
| forbidden-1 | test:tests/test_story96_footer_logo_dom.py::test_language_rewrite_cannot_destroy_logo_mark |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 96.
Story ask: does Story 96 repair the QA 51016674186
accessibility-89 logoMarkCount 1 failure in all 4 views by
stopping the language script deleting the header logo mark,
at the exact head?
- ASK: each gate names its question, who is asked, Story 96, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-057 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
