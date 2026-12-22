# Story 83 — Bug Hunter user enumeration (DEF-044, issue #130)
Risk: high (security surface, REST routes, author archive).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
chilly.red parked, test2 only. Parked decision items excluded.
Audit: Bug Hunter 2026-12-22 on test2. Anonymous
/wp-json/wp/v2/users returned 200 with admin username, slug
and Gravatar hash. /?author=1 redirected to the author
archive. Generator meta named exact WordPress and
WooCommerce versions. That is DEF-044, after DEF-043.
- requires-1: anonymous REST user routes are removed, so the
  user list and single-user routes answer not found and leak
  no username, slug or avatar hash.
- requires-2: author archives answer 404 for every visitor
  and avatars render nothing, so Gravatar stays off.
- ensures-1: signed-in users keep normal REST access, no
  account or content is deleted, generator meta is removed.
- ensures-2: QA proves anonymous user routes, users/me,
  users/1, oEmbed author fields, users sitemap and author
  route locked with no slug or Gravatar, and no generator
  meta, mobile/desktop light/dark. oEmbed author fields are
  stripped, the users sitemap provider is disabled, feed
  generator is blank and avatar data carries no URL.
- invariants-1: dry-run ON, live parked, test2 only, no
  money, secrets, payment or provisioning.
- failure-1: readme.html and license.txt are static hosting
  files outside the wp-content deploy and cannot be blocked
  by this story; that stays a named hosting follow-up,
  unknown until the host route is checked. Rollback is
  reverting this story.
- forbidden-1: weakening any gate, hiding the finding,
  deleting users to pass.
| requires-1 | test:tests/test_story83_user_enumeration.py::test_anonymous_rest_users_removed |
| requires-2 | test:tests/test_story83_user_enumeration.py::test_author_404_avatar_off |
| ensures-1 | test:tests/test_story83_user_enumeration.py::test_signed_in_kept_generator_removed |
| ensures-2 | test:tests/test_story83_user_enumeration.py::test_qa_user_enumeration_clause |
| invariants-1 | test:tests/test_story83_user_enumeration.py::test_no_deletes_or_secrets |
| failure-1 | test:tests/test_story83_user_enumeration.py::test_hosting_files_named_unknown |
| forbidden-1 | test:tests/test_story83_user_enumeration.py::test_no_deletes_or_secrets |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 83.
Story ask: does Story 83 stop anonymous user enumeration on
test2 without breaking signed-in access, at the exact head?
- ASK: each gate names its question, who is asked, Story 83, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-044 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
