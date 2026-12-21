# Story 66 — Support rate-counter expiry (issue #95, DEF-026)
Approval: green auto-approve (checks green plus independent reviewer and
security PASS on exact head = policy label, merge, deploy test2; red/FAIL =
repair; money, live, secrets and big decisions still come to Sohail).
Dry-run ON, live chilly.red parked, test2 only. Parked decision items excluded.
Audit (main 717bff3): the support form (Story 19) and the delete-account
request (Story 65) share one rate counter. Its row in wp_options is named
chilly_support_rate_{md5(ip|hour)} with a plain count as the value, limit 5
per hour per IP. Nothing ever deletes these rows, and neither the name nor
the value says which hour a row belongs to, so old rows cannot be told from
current ones. One row per IP per hour accumulates forever (DEF-026, next
after DEF-025 verified on main). No raw email or IP is in the name; the IP
is already hashed, and this story keeps it that way. The login counters
(chilly_rate_*) have the same shape; they are out of scope here and remain
a known gap, not silently claimed fixed.
Choice: WP-Cron, not cleanup on submit. WordPress already runs scheduled
events on this site (catalogue sync, Woo install), an hourly recurring event
is the native mechanism, and it keeps extra queries off the public submit
path, including under a flood. If the site gets no traffic, WP-Cron waits
and rows simply expire on the next run; nothing breaks. Opportunistic
cleanup on submit was rejected for that submit-path cost.
- requires-1: the counter name carries its hour bucket in readable form,
  chilly_support_rate_{YmdH}_{md5(ip|YmdH)} in UTC, so expiry can be decided
  from the name alone. The IP stays hashed; no raw IP or email enters the
  name, value, log or redirect.
- ensures-1: expired counters are deleted. A counter whose bucket is older
  than the previous hour is expired: the current and previous hour buckets
  are always kept, so a request still finishing at an hour boundary is
  never deleted under itself, and an expired counter never blocks anyone
  because each hour counts in its own bucket.
- ensures-2: cleanup is bounded. One hourly WP-Cron event
  (chilly_support_rate_cleanup_cron, scheduled on init only if not already
  scheduled) runs one delete limited to 100 rows, oldest name first, scoped
  to the chilly_support_rate_ prefix. There is no unbounded delete. A large
  backlog drains 100 rows per hour; that is stated, not hidden.
- ensures-3: old-format rows (name with no readable bucket, written before
  this story) and corrupt rows under the prefix are deleted by the same
  bounded cleanup. Once this code is deployed no old-format row is written
  or read again, so deleting them cannot change a live limit; the limit
  restarts once at deploy because the bucket name changes, and that one
  restart is accepted and stated.
- ensures-4: active-window behaviour is unchanged. Same shared counter for
  the support form and delete-account request, same 5 per hour per IP,
  same atomic create-then-increment. Rotating email still cannot bypass
  the IP limit.
- failure-1: fail closed. If counter storage is unknown (read returns
  nothing or the database reports an error) the count is treated as over
  the limit and nothing is created. A corrupt stored value is set over the
  limit by the same atomic update, so it blocks for the rest of that hour
  instead of resetting to a free pass; the next hour starts clean and the
  corrupt row expires by ensures-1. Rollback is reverting this story;
  counters written in the new format then simply stop being read.
- forbidden-1: raw IP or email in any option name, unbounded deletes,
  cleanup queries on the public submit path, changing the 5-per-hour
  limit, secrets, live changes.
| requires-1 | test:tests/test_story66_support_rate_expiry.py::test_name_bucket_and_hash |
| ensures-1 | test:tests/test_story66_support_rate_expiry.py::test_window_boundary |
| ensures-2 | test:tests/test_story66_support_rate_expiry.py::test_cleanup_bounded_cron |
| ensures-3 | test:tests/test_story66_support_rate_expiry.py::test_old_and_corrupt_rows |
| ensures-4 | test:tests/test_story66_support_rate_expiry.py::test_active_window_unchanged |
| failure-1 | test:tests/test_story66_support_rate_expiry.py::test_fail_closed |
| forbidden-1 | test:tests/test_story66_support_rate_expiry.py::test_cleanup_bounded_cron |
QA clause: none added, honestly. This story changes no visible surface:
the support form, its messages and redirects are unchanged, and the
existing support QA clause still covers them. Unit tests only, plus CI,
exact-head verdicts and test2 smoke after merge. Unknown never PASS.
