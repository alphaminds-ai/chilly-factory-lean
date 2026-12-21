# Story 60 — Cookie consent and cookie page
Approval: green auto-approve; exception money, live, secrets, big
decisions. Dry-run ON, live parked, test2 only.
Audit first (main 5261bb6): no analytics, tag manager, advertising
pixel or consent code exists; analytics IDs are a known open gap.
Footer already links the published privacy page. The only tracking
is the 30-day affiliate cookie chilly_ref, set on ?ref= with no
consent. Theme, currency, language and dry-run cart are functional
localStorage set by the visitor's own action. Fill only these gaps;
invent no tracking and no analytics provider.
Risk: high (cookie read/write, affiliate attribution gate)
- requires-1: choice is accepted or rejected only, stored in the
  strictly necessary chilly_cookie_consent cookie for 180 days,
  SameSite=Lax, Secure on HTTPS, path=/; anything else is no choice.
- ensures-1: with no valid choice a clear banner offers Accept
  optional and Reject optional with equal size and prominence, plus
  a link to /cookies/; choosing either hides it and persists across
  reloads and pages.
- ensures-2: no tracking before consent and none after rejection:
  chilly_ref is set only when consent is already accepted (accepting
  on an affiliate link reloads once so the server can then set it),
  and an existing chilly_ref is cleared server-side on the next
  request after rejection. No analytics or advertising script is
  added; window.chillyConsent() and the chilly:consent event are the
  gate any future optional script must wait for.
- ensures-3: /cookies/ page lists the actual cookies and local
  storage above, states plainly that no analytics or advertising
  cookies are currently used, shows the current choice and lets the
  visitor change it; footer links Cookies and Cookie settings, and
  Cookie settings reopens the banner.
- invariants-1: functional storage and login keep working either
  way; banner never blocks reading the page; dry-run unchanged.
- forbidden-1: pre-ticked or implied consent, reject harder than
  accept, invented tracking, payment, provisioning, live changes.
- failure-1: cookies blocked or script absent leaves the site fully
  usable with no tracking set; rollback is reverting this story.
| requires-1 | test:tests/test_story60_cookie_consent.py::test_choice_persists |
| ensures-1 | test:tests/test_story60_cookie_consent.py::test_banner_equal_choice |
| ensures-2 | test:tests/test_story60_cookie_consent.py::test_no_tracking_before_consent |
| ensures-3 | test:tests/test_story60_cookie_consent.py::test_cookie_page_and_footer |
| invariants-1 | test:tests/test_story60_cookie_consent.py::test_banner_equal_choice |
| forbidden-1 | test:tests/test_story60_cookie_consent.py::test_no_tracking_before_consent |
| failure-1 | test:tests/test_story60_cookie_consent.py::test_choice_persists |
QA clause: cookie-consent + cookie-page (qa-uiux/run.mjs) — fresh
visitor sees banner, no chilly_ref before choice, reject persists
across reload, footer Cookie settings reopens, /cookies/ lists real
storage and changing to accept updates status; mobile/desktop,
light/dark, no overflow. Evidence: red tests, local CI, PR CI,
reviewer and security exact head, smoke, phone check.
