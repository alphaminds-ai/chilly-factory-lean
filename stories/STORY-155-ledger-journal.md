# Story 155: double-entry ledger journal migration

Backend audit 2026-12-24 risk order 1 (money truth first), next
story 1. Sohail said Proceed 2026-12-24. Test2 only, live parked,
dry-run ON. No live money, no supplier, payment or provisioning
call. Admin operations lane (Story 154) is separate; this story
touches no admin UI file.

Current truth: single-entry chilly_ledger (user_id, cents, kind),
chilly_wallets balance_cents, store simulation debits once. This
story adds the double-entry foundation beside it. The old ledger
stays readable for dashboard and simulation, unchanged. No
backfill and no bridge writes, so nothing can double count.
Wallet service and order booking are later stories.

## Contract
- Versioned migration (ledger schema 1) creates journals and
  legs tables with dbDelta, idempotent on repeat load, test2
  host only. Downgrade proof drops shadow tables built from the
  same DDL; deploy rollback is a revert and old code ignores the
  new tables, old ledger untouched.
- Integer cents only. A journal needs at least two legs, every
  leg non-zero, allowlisted account and kind, three-letter
  currency, and legs summing to exactly zero, or nothing writes.
  Leg field presence and exact types (string account, integer
  user, organisation and cents) are checked before any
  arithmetic, so float or missing cents writes nothing.
- Idempotency key is unique in the database. Replay with the
  same payload returns the first journal as duplicate. Replay
  with a different amount, user, organisation or currency (any
  payload difference, by canonical hash) fails as mismatch and
  writes nothing.
- Journal and legs write in one transaction. A failed leg rolls
  back the whole journal.
- Append-only: no update or delete path for journals or legs.
  Correction is a new reversal journal naming the journal it
  reverses; the original stays unchanged. Enforcement sits
  inside the posting transaction with the original row locked
  FOR UPDATE: kind correction exactly when a journal is
  reversed, the original must exist, legs must exactly negate
  it in its currency, and it must not already be reversed.
  An exact replay of the same correction returns duplicate.
- No public trigger: no REST route, no AJAX, no form. Posting is
  internal code only and refuses any host except test2.

## Evidence
- Unit: tests/test_story155_ledger_journal.py in tests/run.py.
- Test2 proof marker data-ledger-journal-proof asserted by
  staging smoke: balanced post, replay duplicate, four mismatch
  replays, unbalanced rejected, rollback leaves no journal,
  correction nets to zero, float and missing-field legs write
  nothing, five correction rejections (nonexistent original,
  double reversal, non-negating legs, kind inconsistency both
  ways) write nothing, migration idempotent, downgrade
  shadow drop, parallel claim blocked by unique key lock.
- Independent reviewer and security verdicts on the exact head
  (money and SQL, high risk), green checks, policy-approved
  label by coordinator only after those pass.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 155.
Story ask: does Story 155 add a balanced, replay-safe,
append-only double-entry journal on test2 at exact head without
changing old ledger, wallet or simulation behaviour?
- ASK: each gate names question, who, Story 155, head.
- CHECK: CI, reviewer, security, smoke proof exact head, stale
  or unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, proof marker values, no secrets.
- PICK: merge and deploy test2, repair, next, park or discard, owner.
