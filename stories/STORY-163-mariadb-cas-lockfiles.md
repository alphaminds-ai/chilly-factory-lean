# Story 163: MariaDB compare-and-swap proof, lock files, and parked PayRam gateway

Sohail 2026-12-27 direction: close the safely doable quality and
bloat slices without touching live chilly.red, without real money,
and without deleting the PayRam gateway before the SweepRoute
operator payment proof passes. Test2 only. Provisioning stays
dry-run. The plugin gateway stays disabled until the operator
project is configured and checked.

## What must be proven

- The exact production compare-and-swap SQL in the SweepRoute
  plugin runs against a real MariaDB server in continuous
  integration, with no SQLite dialect shim, through the existing
  CHILLY_SR_CAS_MYSQL_DSN, CHILLY_SR_CAS_MYSQL_USER, and
  CHILLY_SR_CAS_MYSQL_PASS environment names. The database
  credentials in continuous integration are throwaway values for
  an empty service container and are never a real secret.
- Composer and Node lock files are committed, so continuous
  integration installs the same dependency versions every run
  instead of resolving fresh ranges.
- The PHP plugin contains no independent fee-split arithmetic.
  The operator-returned platformFee, operatorFee, and netAmount
  split is the truth, and PHP only checks that the three parts
  sum to the order amount exactly. No ceiling, basis-point, or
  percentage fee formula may exist in the plugin.
- The PayRam gateway is parked and labelled, not deleted. It
  stays disabled by default and dry-run guarded, and it is
  removed only after the SweepRoute operator payment proof
  passes on test2.
- The example plugins and design-review material are not
  archived in this story, because example-hello-v2 carries the
  factory status and deployed-head files that staging smoke and
  the dashboard snapshot read, so moving it would break the
  deploy proof for a cosmetic saving.

## Scope limits

No plugin behaviour change, no gateway activation, no operator
secret, no live chilly.red, no real money, no mainnet, and no
secret values in code, tests, reports, or logs. The continuous
integration workflow change needs the policy-approved label,
which Sohail authorised for this MariaDB proof slice tonight.

## Evidence required

Clause-first failing tests, then implementation; green
continuous integration on the exact head with the MariaDB
compare-and-swap fixtures printing the exact-SQL engine line;
independent reviewer and security verdicts on the exact head;
no blind merge; rollback by reverting the merge commit, which
restores the SQLite-only proof and the previous workflow.
Unknown is not a pass.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 163.
Story ask: does Story 163 prove the plugin compare-and-swap SQL
on real MariaDB in continuous integration, pin dependencies
with lock files, keep fee arithmetic out of PHP, and park the
PayRam gateway without deleting it, on test2 only and without
live or real money?
- ASK: each gate names the question, who is asked, Story 163 and the exact head.
- CHECK: continuous integration, reviewer and security evidence at the exact head, stale or unknown evidence never passes.
- DECIDE: PASS only on green evidence, otherwise FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json.
- SAVE: verdicts, run identifiers and proof values in the record, with no secret values anywhere.
- PICK: the owner merges and deploys test2 only after green checks and fresh verdicts, else repair, park or discard next.
