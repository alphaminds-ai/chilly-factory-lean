# Story 59 — Compatibility page console error

Dead-letter remediation. QA run 50824391725 on main 9cfebfd:
TOTAL 240 PASS 236 FAIL 4. Every view (desktop/mobile x
light/dark) failed only console-errors with: TypeError Failed
to resolve module specifier "@wordpress/interactivity".
The previous QA run at 82c822c had no such error; it arrived
with the merges after it. Issue #78.
Test2 only, dry-run ON, live parked, Version 1 paused.

Root cause: /compatibility/ (Story 57) is the only hand-rolled
document in the theme. It printed wp_head() first and only
then rendered the header/footer template parts with do_blocks.
The header contains a wp:navigation block, whose view script
is a script module importing the bare specifier
@wordpress/interactivity. WordPress prints the script-module
import map during wp_head, covering modules enqueued by then.
Rendering the navigation block after wp_head enqueued its
module too late: the module script was printed in wp_footer
with no import map entry, so the browser could not resolve
the bare specifier. Normal block-template pages are unaffected
because WordPress renders the template (and enqueues block
modules) before printing the head. The factory dashboard is
not involved: it is a normal page and enqueues a plain script.

## Contract (Rattle discipline)
Requires: Story 57 compatibility route and header/footer
parts; QA console-errors clause; dry-run ON.
Ensures:
1. The compatibility route renders the header and footer
   template parts into buffers BEFORE wp_head() runs, so every
   block script module (navigation included) is enqueued in
   time for the import map WordPress prints in the head. The
   buffered parts are then printed in the body in the same
   order and markup as before.
2. Page content, title, status, links and behaviour are
   unchanged; the route still serves only the exact
   /compatibility/ path.
3. QA console and page errors record the page URL they came
   from, so a future console-errors failure names its page
   instead of aggregating anonymously across the whole view.
   The clause itself is unchanged: zero console errors.
Forbidden: whitelisting or filtering this or any console
error; weakening the QA gate; removing the navigation block
or its interactivity; live deploy; payment or provisioning.
Failure: if a template part cannot render, the page must not
silently lose its header or footer; unknown never PASS.
Evidence: red test first proving render-before-head order and
QA error attribution, local test run, CI on exact head, QA
console-errors PASS in all four views after test2 deploy.
Risk: low (render order only, no content change) —
independent reviewer and security verdicts bound to exact
head before merge; frontend Done provisional until Sohail
phone check.
Policy note: DEF-023 entry in policy/defects.json is the
mandated same-cycle defect record; policy-approved label
unlocks that path only and is not a reviewer verdict.
