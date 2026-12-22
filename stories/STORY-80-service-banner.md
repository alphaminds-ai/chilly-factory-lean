# Story 80 — Service problem banner (DEF-041, issue #124)
Risk: high (options write, admin_post handler, visitor output).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
chilly.red parked, test2 only. Parked decision items excluded.
Audit: Saily coverage item 103 (incident banner) had no story
built; the site had no honest way to tell visitors about a real
service problem, and no banner state at all. That gap is
DEF-041, next after DEF-040 verified on main. Sohail approved
processing the cloned repository on 2026-12-22.
- requires-1: banner is off by default; visitors see only a
  truthful hidden off marker, and no incident text is invented.
- requires-2: only a manage_options admin on the test2 host
  can view or save the banner, through a nonce-protected
  admin_post handler that re-checks capability and host and
  fails closed with 403; text is sanitised plain text, capped
  at 280 characters, and empty text forces the banner off.
- ensures-1: when on, the banner shows the exact admin text
  escaped, with role status, a dismiss button at least 44px,
  no horizontal overflow, readable in light and dark, and
  dismissal lasts only for the session and only for that
  exact text, so a new message shows again.
- ensures-2: QA proves the admin page is locked for anonymous
  visitors with the Story 77 fetch pattern (redirect to
  same-origin wp-login only, bare 403 or 200 never passes)
  and the home banner state is off, or on with a working
  dismiss, in mobile/desktop light/dark.
- invariants-1: dry-run ON, live parked, test2 only, no
  money, secrets, payment, provisioning, cookie or tracking;
  dismissal uses session storage only.
- failure-1: malformed stored state normalises to off; a
  failed capability, host or nonce check writes nothing.
  Rollback is reverting this story; the stored option is then
  ignored by older code.
- forbidden-1: invented incidents, HTML in banner text,
  nopriv or AJAX or REST write paths, weakening any gate.
| requires-1 | test:tests/test_story80_service_banner.py::test_off_by_default_no_invented_incident |
| requires-2 | test:tests/test_story80_service_banner.py::test_admin_only_nonce_save_fail_closed |
| ensures-1 | test:tests/test_story80_service_banner.py::test_banner_dismissible_session_only |
| ensures-2 | test:tests/test_story80_service_banner.py::test_qa_locked_and_banner_clause |
| invariants-1 | test:tests/test_story80_service_banner.py::test_no_cookie_or_money_path |
| failure-1 | test:tests/test_story80_service_banner.py::test_malformed_state_normalises_off |
| forbidden-1 | test:tests/test_story80_service_banner.py::test_admin_only_nonce_save_fail_closed |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 80.
Story ask: does Story 80 give test2 an honest admin-set
service banner, off by default, at the exact head?
- ASK: each gate names its question, who is asked, Story 80, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-041 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
