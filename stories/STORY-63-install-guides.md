# Story 63 — eSIM install guides (issue #89)
Approval: Sohail approved proceeding with ready no-decision items without asking;
green auto-approve (checks green plus independent reviewer and security PASS on exact
head = policy label, merge, deploy test2; red/FAIL = repair; money, live, secrets and
big decisions still come to him). Dry-run ON, live chilly.red parked, test2 only.
Audit (main 7805030): no install guide or /install/ route exists. Compatibility
(Story 57) mentions Add eSIM while checking support, and the homepage has three short
steps only; help search (Story 62) lists real routes and has no install topic.
Risk: standard (static guidance page from the theme, one help topic, one footer link;
no money, auth, SQL, storage, form, input or personal data).
- requires-1: /install/ is served from the theme like /compatibility/ and /cookies/,
  with header and footer parts rendered before wp_head(), plus a footer link and one
  help-search topic linking to it, with no duplicate guide.
- ensures-1: before-you-start covers carrier-unlocked and eSIM support with a link to
  /compatibility/, keeping EID, IMEI and QR code private, and menu names varying.
- ensures-2: iPhone steps use Settings, Mobile Data or Cellular, Add eSIM, then scan
  a QR code if provided or enter details manually if provided; Android steps use
  Settings, Network or Connections, SIMs or SIM manager, Add eSIM, with the same
  scan-or-manual wording and maker variation stated.
- ensures-3: after-install covers labelling the line, choosing it for mobile data,
  and data roaming only if the plan fine print says so; no-signal checks cover
  restart, data line chosen and turned on, validity and activation fine print,
  compatibility, and contacting support without sending EID, IMEI or QR code.
- ensures-4: clear simple English, one h1, section headings, real lists, 44px+
  link targets, no overflow on mobile/desktop in light/dark, no images needed.
- invariants-1: dry-run honesty stays plain: no payment, no provisioning and no QR
  code delivered yet on this test site, and no delivery method is promised; no
  carrier, price, data, coverage, speed, hotspot, network, validity, activation or
  fair-use fact is invented, and no setting is claimed right for every plan.
- forbidden-1: real order, payment, provisioning or account creation; collecting
  EID, IMEI, QR codes or other personal data; tracking before consent; promising
  delivery by a named channel; changing any gate or baseline.
- failure-1: the page is static guidance with no script of its own, so it stays
  readable if scripts fail; an unclear phone or plan answer stays unknown and points
  to compatibility, fine print or support; rollback is reverting this story, which
  removes /install/, its help topic and its footer link.
| requires-1 | test:tests/test_story63_install_guides.py::test_route_and_wiring |
| ensures-1 | test:tests/test_story63_install_guides.py::test_content_sections |
| ensures-2 | test:tests/test_story63_install_guides.py::test_content_sections |
| ensures-3 | test:tests/test_story63_install_guides.py::test_content_sections |
| ensures-4 | test:tests/test_story63_install_guides.py::test_route_and_wiring |
| invariants-1 | test:tests/test_story63_install_guides.py::test_honesty_no_invented_claims |
| forbidden-1 | test:tests/test_story63_install_guides.py::test_honesty_no_invented_claims |
| failure-1 | test:tests/test_story63_install_guides.py::test_route_and_wiring |
QA clause: install-guides (qa-uiux/run.mjs), four views mobile/desktop light/dark:
marker live, headings and dry-run wording present, footer and help-topic links to
/install/, link target height, overflow 0, theme matches, console errors none
(existing clause). QA runs after merge/deploy against test2. Policy defects: none
found in this audit, none added; last verified DEF-025, policy/defects.json untouched.
Evidence: local checks, PR CI, exact-head verdicts, test2 smoke and QA, phone check.
Unknown never PASS.
