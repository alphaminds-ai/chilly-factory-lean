# Story 73 — Login rate-counter expiry (issue #109, DEF-033)
Risk: high
Approval: builder does not merge or apply the policy label; green
auto-approve stays with the coordinator lane after independent
reviewer and security PASS on the exact head. Dry-run ON, live
chilly.red parked, test2 only. Parked decision items excluded.
Audit (main 9c3426b): the login counters named in Story 66 as the
remaining known gap. chilly_rate_count writes five counters in
wp_options, chilly_rate_{bucket}_{md5(identifier|hour)} with a plain
count as the value: login by IP limit 10 per hour, loginmail by
hashed email limit 5, verify by IP limit 20, verifymail by hashed
email limit 20, codeattempt by hashed email and code hash with over
5 deleting the code. Nothing ever deletes these rows, and neither
the name nor the value says which hour a row belongs to, so old rows
cannot be told from current ones and one row per identifier per hour
accumulates forever (DEF-033, next after DEF-032 verified on main).
Identifiers are already hashed for email and code, and the IP enters
only the hash; no raw IP or email is in the name, and this story
keeps it that way. Storage failure also fails open today: a corrupt
value coerces back to 1 on increment and an unknown read counts as
0, a free pass. The support counters (chilly_support_rate_, Story
66) already expire and are untouched. The single-use code claim
rows (chilly_code_used_) are not counters and stay out of scope,
named here so they are not silently claimed fixed.
Choice: WP-Cron, not cleanup on submit, same as Story 66. An hourly
recurring event is the native mechanism and keeps extra queries off
the public login submit paths, including under a flood. If the site
gets no traffic, WP-Cron waits and rows simply expire on the next
run; nothing breaks.
- requires-1: the counter name carries its hour bucket in readable form first, chilly_rate_{YmdH}_{bucket}_{md5(identifier|YmdH)} in UTC, so expiry can be decided from the name alone for all five buckets with one cutoff. The identifier stays hashed; no raw IP, email or code enters the name, value, log or redirect.
- ensures-1: expired counters are deleted. A counter whose bucket is older than the previous hour is expired: the current and previous hour buckets are always kept, so a request still finishing at an hour boundary is never deleted under itself, and an expired counter never blocks anyone because each hour counts in its own bucket.
- ensures-2: cleanup is bounded. One hourly WP-Cron event (chilly_rate_cleanup_cron, scheduled on init only if not already scheduled) runs one delete limited to 100 rows, oldest name first, scoped to the chilly_rate_ prefix. There is no unbounded delete and no cleanup query on the login submit paths. A large backlog drains 100 rows per hour; that is stated, not hidden.
- ensures-3: old-format rows (name with no readable bucket, written before this story), corrupt rows and rows with an unknown bucket under the prefix are deleted by the same bounded cleanup, while support counters and code claim rows outside the prefix are never touched. Once this code is deployed no old-format row is written or read again, so deleting them cannot change a live limit; the limits restart once at deploy because the bucket name changes, and that one restart is accepted and stated.
- ensures-4: active-window behaviour is unchanged. Same five counters, same limits (login 10, loginmail 5, verify 20, verifymail 20, codeattempt over 5 deletes the code), same atomic create-then-increment, same generic redirects. Rotating email still cannot bypass the IP limits.
- invariants-1: test2 only, dry-run ON, live parked, identifiers hashed with no raw IP or email leak, unknown never PASS, no secret values in code, logs or records, skipped deploy is not Done.
- failure-1: fail closed. If counter storage is unknown (read returns nothing or the database reports an error) the count is treated as over every limit and nothing is created; a corrupt stored value is set over every limit by the same atomic update, so it blocks for the rest of that hour instead of resetting to a free pass, and the next hour starts clean while the corrupt row expires by ensures-1. An unknown bucket name fails closed and writes nothing. Rollback is reverting this story and redeploying previous main; counters written in the new format then simply stop being read.
- forbidden-1: raw IP, email or code in any option name, unbounded deletes, cleanup queries on the public login submit paths, changing any active limit, touching support counters or code claim rows, secrets, live changes, builder self-labelling or merging.
| requires-1 | test:tests/test_story73_login_rate_expiry.py::test_name_bucket_and_hash |
| ensures-1 | test:tests/test_story73_login_rate_expiry.py::test_window_boundary |
| ensures-2 | test:tests/test_story73_login_rate_expiry.py::test_cleanup_bounded_cron |
| ensures-3 | test:tests/test_story73_login_rate_expiry.py::test_old_and_corrupt_rows |
| ensures-4 | test:tests/test_story73_login_rate_expiry.py::test_active_window_unchanged |
| invariants-1 | test:tests/test_story73_login_rate_expiry.py::test_contract_and_defect |
| failure-1 | test:tests/test_story73_login_rate_expiry.py::test_fail_closed |
| forbidden-1 | test:tests/test_story73_login_rate_expiry.py::test_cleanup_bounded_cron |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 73.
Story ask: does Story 73 make the five login rate counters expire in bounded hourly batches while every active limit stays unchanged and storage failure fails closed, with hashed identifiers and no leak, at the exact head?
- ASK: each gate names its question, who is asked, Story 73, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-033 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
QA clause: none added, honestly. This story changes no visible surface: the login form, its messages and redirects are unchanged, and the existing login-card QA clause still covers them in all 4 views. Unit tests only, plus CI, exact-head verdicts and test2 smoke after merge. Unknown never PASS.
Repair (DEF-034, CI 50887909593): Story 71 and Story 72 tests pinned
DEF-032 as the exact last defect, so appending DEF-033 failed CI on
PR 110 head b93df4c. All defect-register tail tests now assert
presence, uniqueness, sorted append order and anchored neighbours
only, never exact last or exact total, and a guard test in
tests/test_story73_login_rate_expiry.py scans every test file so the
brittle pattern cannot return. Policy lesson recorded as DEF-034 in
policy/defects.json with that test.
