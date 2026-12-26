# Story 162: Modular feature flags for the SweepRoute plugin

Sohail 2026-12-27 direction: every module of the test2 SweepRoute
plugin must have a feature flag to turn it on or off, with every
module off by default. This story adds those flags to the plugin
that Story 160 built and Story 161 made operator-only. No Story
160 or Story 161 clause is weakened. Flags only ever remove
capability, never add it.

## Modules, flags and safe defaults

Four modules, each controlled by one wp-config constant. A module
is on only when its constant is exactly boolean true. An absent
constant, false, a string, a number or any other value means off.
Flags come only from wp-config constants, never from a database
option, a request value or a WordPress filter, so no other
plugin, admin screen or request can turn a module on.

- operator_client, constant CHILLY_SWEEPROUTE_MODULE_OPERATOR_CLIENT,
  default off. Off means no outbound call to the operator node is
  made, and the gateway and blocks modules fail closed.
- gateway, constant CHILLY_SWEEPROUTE_MODULE_GATEWAY, default off.
  Off means the gateway class file is not loaded and the gateway
  is not registered with WooCommerce.
- webhook, constant CHILLY_SWEEPROUTE_MODULE_WEBHOOK, default off.
  Off means the webhook class file is not loaded, the REST route
  is not registered, and no completion endpoint exists.
- blocks, constant CHILLY_SWEEPROUTE_MODULE_BLOCKS, default off.
  Off means the blocks class is not loaded or registered and no
  blocks checkout compatibility is declared.

## Dependencies, enforced in code

Dependencies cannot be overridden by flags. The gateway module
requires the operator_client module. The blocks module requires
the gateway module and the operator_client module. A dependent
flag set without its dependency stays off. The webhook module may
run alone, with the gateway off, so an order that was already
bound and already paid can still complete while new checkout is
disabled. That is the drain mode, and the exactly-once completion
rules from Story 160 are unchanged in drain mode.

The test2 host gate stays first. On any host other than
test2.blackbyte.net nothing registers, whatever the flags say.
Off means not loaded where safe: the gateway, webhook and blocks
files are not required, their routes and hooks are not
registered, no migrations run because the plugin has none, and
the operator client makes no network call. Removing the constants
from wp-config is an instant kill switch that needs no deploy.

## Profiles that must be proven

- Off profile: no flags set, nothing registers. This is the
  shipped default after deploy.
- Minimal profile: operator_client, gateway and webhook on,
  blocks off. Classic checkout only, the smallest complete
  payment path.
- All profile: all four modules on. Minimal plus blocks checkout.
- One module off at a time, with the rest on, removes exactly
  that module and its dependents and nothing else.
- Dependency violations stay off: blocks without gateway, blocks
  without operator_client, gateway without operator_client.
- Non-boolean flag values stay off, and an unknown module name
  is always off.

## Scope limits

Operator-only rules from Story 161 are unchanged: the operator
host allowlist, cloud hosts refused even if allowlisted, the
X-API-Key header, and the signed payment.complete webhook.
Test2 only, dry-run provisioning on, Base Sepolia test USDC, no
live chilly.red, no real money, no mainnet, no secret values in
code, tests, reports or logs. Constant names only.

## Evidence required

Clause-first failing tests, then implementation; the resolver
matrix proven by executed PHP fixtures in continuous integration;
independent reviewer and security verdicts on the exact head;
green continuous integration on the exact head; no blind merge;
test2 deploy only, with smoke proving the shipped default is all
modules off, and rollback by removing the constants, deactivating
the plugin, or redeploying the previous main. Unknown is not a
pass.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 162.
Story ask: does Story 162 give every SweepRoute plugin module a
wp-config feature flag that is off by default, with dependencies
enforced in code and a webhook drain mode, on test2 only and
without live or real money?
- ASK: each gate names the question, who is asked, Story 162 and the exact head.
- CHECK: continuous integration, reviewer and security evidence at the exact head, stale or unknown evidence never passes.
- DECIDE: PASS only on green evidence, otherwise FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json.
- SAVE: verdicts, run identifiers and proof values in the record, with no secret values anywhere.
- PICK: the owner merges and deploys test2 only after green checks and fresh verdicts, else repair, park or discard next.
