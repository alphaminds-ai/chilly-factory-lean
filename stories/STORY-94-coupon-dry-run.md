# Story 94 — Coupon dry-run check (DEF-055)
Risk: high
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. This lane opens a pull request only: no
merge, no policy label, no deploy, no refactor.
Coverage: Saily items 32 and 55 are the same coupon system,
counted once. Item 32 is sale and coupon price display and
item 55 is coupon code at checkout. This story builds the
dry-run check only. It claims no sale price and no discount.
Defect: the dry-run cart and checkout panels had no coupon
code field at all, so a visitor could not check a code and
the store could not answer honestly. Native WooCommerce
coupons need a real WooCommerce cart and change totals,
which this dry-run staging site must never do: the cart
lives in the browser, products are not purchasable and no
payment is taken. DEF-055.
- requires-1: one coupon code field with a plain label and
  a check button renders in both the cart panel and the
  checkout panel, inside the existing single dry-run panel.
  The field is at least 44 pixels tall, labelled for screen
  readers, and the answer is announced politely.
- requires-2: the server validates format first. A code is
  3 to 32 characters of letters, numbers, hyphens or
  underscores, starting with a letter or number, after
  trimming and upper-casing. Anything else, including an
  empty code, answers invalid format and changes nothing.
- requires-3: recognised codes come only from the admin
  option chilly_coupon_dry_run_codes, set by a manage_options
  admin on test2, or from the chilly_coupon_dry_run_codes
  filter. No code and no discount amount or percent is
  hardcoded anywhere. With no codes configured, every
  well-formed code answers not recognised, honestly.
- requires-4: a well-formed code that is not configured
  answers not recognised. A configured code answers
  recognised for dry-run checking only. Both answers state
  plainly that no discount has been applied, there is no
  payment change, and the total is unchanged. No answer
  echoes the submitted code back.
- requires-5: totals never change in dry-run. The check
  writes no cart, order, coupon, wallet or ledger record,
  creates no WooCommerce coupon, and no browser script
  rewrites the total: the form posts and redirects back
  with only a fixed state word. The pay button stays
  disabled.
- requires-6: the check handler requires the
  chilly_coupon_dry_run nonce, runs on test2 only, and is
  rate limited to 20 checks per hour per address through
  its own atomic counter with hourly cleanup, leaving the
  login and support counters exactly as they were. Over
  the limit answers try again later with the total
  unchanged. Unknown storage fails closed.
- requires-7: QA coupon-94 runs in all 4 views, mobile and
  desktop in light and dark. It seeds a cart, records the
  total, checks an invalid-format code and an unknown code
  on the cart, confirms the checkout field and disabled pay
  button, and asserts the total text is identical after
  every check, with no overflow and the right theme. QA
  detail is not truncated for the fields the clause asserts.
- ensures-1: the admin page is manage_options and test2
  only, saves through its own nonce, stores only
  well-formed codes, caps the list at 50, and states that
  checking a code gives no discount in dry-run. Configured
  codes are never rendered to visitors.
- ensures-2: first-pass checklist from Story 93 is applied:
  the story ask below names Story 94, the Ask Check Decide
  Save Pick section is plain naming with no HTML, old tests
  are checked for exact version and defect tail assertions
  before any version bump, PHPStan runs on changed PHP in
  CI, QA detail keeps every asserted field, and security
  checks the new handler for nonce, rate limit, host gate,
  code guessing and reflection. There is no server-side
  request to another site, no retrieval and no consent
  surface in this story: the form collects only the code
  the visitor typed, stores nothing and sends nothing out.
- invariants-1: dry-run ON, live parked, test2 only,
  unknown never PASS, no secret values in any record,
  tokens unknown, human minutes unknown.
- failure-1: failure answers honestly, rollback reverts
  this story. The
  visitor sees a not-recognised answer, the total stays
  unchanged, and the only stored state is the admin code
  list option and expiring rate counter rows.
- forbidden-1: hardcoded coupon codes, hardcoded discount
  claims, applying any discount, changing any total,
  payment or provisioning change, WooCommerce coupon or
  order creation, storing or echoing submitted codes,
  rendering configured codes to visitors, weakening any QA
  assertion, and live deploy or merge from this lane.
| requires-1 | test:tests/test_story94_coupon_dry_run.py::test_field_in_cart_and_checkout |
| requires-2 | test:tests/test_story94_coupon_dry_run.py::test_format_validation |
| requires-3 | test:tests/test_story94_coupon_dry_run.py::test_codes_only_from_admin_option_or_filter |
| requires-4 | test:tests/test_story94_coupon_dry_run.py::test_honest_unknown_and_recognised |
| requires-5 | test:tests/test_story94_coupon_dry_run.py::test_totals_and_payment_unchanged |
| requires-6 | test:tests/test_story94_coupon_dry_run.py::test_nonce_rate_limit_host_gate |
| requires-7 | test:tests/test_story94_coupon_dry_run.py::test_qa_coupon_94_all_views |
| ensures-1 | test:tests/test_story94_coupon_dry_run.py::test_admin_page_locked |
| ensures-2 | test:tests/test_story94_coupon_dry_run.py::test_first_pass_checklist_applied |
| invariants-1 | test:tests/test_story94_coupon_dry_run.py::test_honest_unknown_and_recognised |
| failure-1 | test:tests/test_story94_coupon_dry_run.py::test_totals_and_payment_unchanged |
| forbidden-1 | test:tests/test_story94_coupon_dry_run.py::test_codes_only_from_admin_option_or_filter |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 94.
Story ask: does Story 94 add the coupon dry-run check for
Saily items 32 and 55, field in cart and checkout, honest
unknown and invalid answers, totals unchanged, at the
exact head?
- ASK: each gate names its question, who is asked, Story 94, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-055 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
