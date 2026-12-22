# Story 98 — Mobile header repair (DEF-059)
Risk: standard (theme mobile header CSS order and tap targets,
QA menu-open language proof, theme version and tests only, no
redesign, no markup change, no endpoint, secret, money or auth
change).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. This lane opens a pull request only: no
merge, no policy label, no deploy. The policy-approved label
is still required before merge because policy/defects.json
and old version assertion lines change in this pull request.
Defect: QA run 51022896429 on main b60d1cb reported TOTAL
348 PASS 344 FAIL 4. Only mobile-light and mobile-dark
failed, each on get-esim-aligned with getCentred false
(getIn true, overflow 0, language and currency present) and
on language-switch with Obtener eSIM present in the header
text but Destinos missing, before and after reload. Desktop
light and dark passed both clauses with Destinos, Como
funciona, Ayuda and Obtener eSIM all visible. The mobile
screenshots from that run show why: the live header also
carries WooCommerce customer-account and mini-cart blocks
that the theme template part alone does not name, so with
the old mobile order the logo, account icon, cart icon and
theme toggle filled row one, Get eSIM wrapped to row two
with the menu button, and language, currency and Cart sat
on row three. Get eSIM was therefore below the logo line,
not centred on it. Separately, the navigation is the native
WordPress overlayMenu mobile block: on mobile its links are
collapsed behind the Open menu button, so the translated
Destinos label exists in the DOM but is not visible, and
header innerText rightly excludes it. Story 96 correctly
required Destinos beside Obtener; QA simply never opened
the menu the way a user does. DEF-059. Note on overlap:
Story 97 may land first and may also touch policy or QA
files (and DEF-058); this story was built on main b60d1cb
where the defect tail is DEF-057, its test accepts DEF-057
or DEF-058 immediately before DEF-059, and any conflict on
the defects tail, QA file or theme version must be resolved
by keeping both stories, never by dropping either clause.
First-pass checklist from Story 93 applied: story ask anchor
names Story 98, Ask Check Decide Save Pick section is plain
markdown with no HTML, old tests checked before the version
bump (tests/test_story94_coupon_dry_run.py and
tests/test_story96_footer_logo_dom.py asserted theme Version
2.4.1 and both move to 2.4.2 with the bump), defect register
tail checked (DEF-059 after DEF-057 on this base, DEF-058
reserved for Story 97, ids sorted), no PHP change so PHPStan
surface is unchanged, QA detail not truncated (get-esim
detail slice rises 300 to 600 with the alignment rects, and
language-switch detail is 1000 with navVisible and menuOpen
fields before the text samples), and no security, SSRF,
visibility or consent surface changes. The language clause
is strengthened, not weakened: Obtener alone still fails.
- requires-1: on mobile the header first row is the logo,
  Get eSIM and the native WordPress menu button, vertically
  centred together, with no horizontal overflow. The theme
  mobile CSS orders logo first, the Get eSIM buttons second
  with margin-left auto, and the navigation third; language,
  currency and Cart controls, the WooCommerce account and
  mini-cart blocks and the theme toggle share the second
  row. Desktop order and layout are unchanged.
- requires-2: the collapsed mobile navigation is reachable
  and accessible. The WordPress Open menu and Close menu
  buttons keep their native aria-labels and gain a 44px
  minimum tap target in the mobile header CSS, and the
  account and mini-cart controls gain 44px targets too.
- requires-3: QA language-switch proves the nav translation
  the way a user sees it. After switching to Spanish, and
  again after reload, QA opens the collapsed menu with the
  Open menu button when that button is visible, requires
  the Destinos label visibly rendered inside the viewport
  (navVisible) with the menu open on mobile (menuOpen),
  requires Obtener in the header text, then closes the menu
  before continuing. Hidden text never counts, and Obtener
  alone never passes in any view.
- ensures-1: QA get-esim-aligned keeps every existing
  assertion (getIn, getCentred, overflow, language and
  currency present) and adds logoAligned, the Get eSIM
  centre within 6px of the logo centre, plus the recorded
  getCentre, logoCentre, headerTop, headerHeight and menu
  button visibility and label, required 44px and Open menu
  on mobile, so a future failure names the offset.
- ensures-2: theme Version bumps to 2.4.2 in style.css and
  the Story 94 and Story 96 version assertions move with
  it, so caches and the asset version move with the repair.
- ensures-3: DEF-059 is recorded in policy/defects.json
  with its clause, test and QA marker, ids sorted, after
  DEF-057 on this base or DEF-058 if Story 97 lands first.
- invariants-1: dry-run ON, live parked, test2 only,
  unknown never PASS, no redesign, no invented claim, no
  content or price change, no QA clause weakened, no
  translation removed, and the Story 96 logo-mark and
  Destinos requirements stay exactly as strong.
- failure-1: if Get eSIM still wraps below the logo line or
  Destinos is not visibly rendered after opening the menu,
  the QA clauses fail closed with the alignment rects,
  navVisible and menuOpen visible in the log and
  results.json; rollback is reverting this story, no data
  is written.
- forbidden-1: weakening language-switch to Obtener only,
  counting hidden nav text as visible, removing the menu
  button or its aria-label, hiding account, cart, language
  or currency controls to make the row fit, shrinking tap
  targets below 44px, invented facts, and live deploy or
  merge from this lane.
| requires-1 | test:tests/test_story98_mobile_header.py::test_mobile_row_one_logo_get_menu |
| requires-2 | test:tests/test_story98_mobile_header.py::test_menu_button_accessible_tap_target |
| requires-3 | test:tests/test_story98_mobile_header.py::test_qa_opens_menu_requires_destinos_visible |
| ensures-1 | test:tests/test_story98_mobile_header.py::test_qa_get_esim_logo_aligned_rects |
| ensures-2 | test:tests/test_story98_mobile_header.py::test_theme_version_bumped_old_tests_moved |
| ensures-3 | test:tests/test_story98_mobile_header.py::test_def059_recorded |
| invariants-1 | test:tests/test_story98_mobile_header.py::test_qa_opens_menu_requires_destinos_visible |
| failure-1 | test:tests/test_story98_mobile_header.py::test_qa_get_esim_logo_aligned_rects |
| forbidden-1 | test:tests/test_story98_mobile_header.py::test_qa_opens_menu_requires_destinos_visible |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 98.
Story ask: does Story 98 repair the QA 51022896429 mobile
get-esim-aligned and language-switch failures by aligning
Get eSIM with the logo and proving Destinos visible in the
opened mobile menu, at the exact head?
- ASK: each gate names its question, who is asked, Story 98, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-059 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
