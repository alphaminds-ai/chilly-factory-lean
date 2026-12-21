# Story 30 — Complete fine print before checkout
Approval: Batch A/B backlog; green auto-approve, exception money,
live, secrets, big decisions. Dry-run ON, live parked.
Audit first: destination rows already show all fields labelled;
home plan cards, product page, cart and checkout do not. Fill only
those gaps, one shared renderer, no duplicate fine print.
Risk: high
- requires-1: live published WooCommerce product meta only; absent
  speed, fair use, hotspot, network, validity or activation reads
  "not provided by supplier", never invented.
- ensures-1: destination, home plan card and product page show
  data, validity, speed, fair use, network, hotspot, activation
  from that meta before checkout.
- ensures-2: unlimited plans state the daily limit plainly: daily
  allowance then fair-use speed from fair-use meta, or daily limit
  not provided by supplier; never unlimited full-speed implied.
- ensures-3: cart and checkout repeat the selected plan fine print
  carried from its row; legacy cart items say it was not saved.
- invariants-1: no most-popular marking without real sales or a
  supplier flag (none exists, so absent); dry-run unchanged.
- forbidden-1: invented claims, hardcoded plan facts, hiding
  throttle below checkout, payment, provisioning, live changes.
- failure-1: missing meta degrades to the plain not-provided text;
  rollback is reverting this story, no data migration.
| requires-1 | test:tests/test_story30_fine_print.py::test_shared_renderer_meta_only |
| ensures-1 | test:tests/test_story30_fine_print.py::test_all_surfaces_before_checkout |
| ensures-2 | test:tests/test_story30_fine_print.py::test_unlimited_daily_limit_clear |
| ensures-3 | test:tests/test_story30_fine_print.py::test_cart_checkout_carry_fine_print |
| invariants-1 | test:tests/test_story30_fine_print.py::test_no_popular_no_purchase_path |
| forbidden-1 | test:tests/test_story30_fine_print.py::test_no_popular_no_purchase_path |
| failure-1 | test:tests/test_story30_fine_print.py::test_shared_renderer_meta_only |
QA clause: fine-print-before-checkout (qa-uiux/run.mjs) — every
destination row labelled, cart and checkout item repeat fine print,
mobile/desktop light/dark, no overflow. Evidence: red tests, local
CI, PR CI, reviewer and security exact head, smoke, phone check.
