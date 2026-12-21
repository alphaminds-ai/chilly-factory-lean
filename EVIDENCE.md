# Clean rebuild evidence 2026-12-20
- New repo: https://github.com/alphaminds-ai/chilly-factory-lean (public, main)
- Legacy sohail-adnan/chilly-factory-v2 archived; legacy dispatcher cron disabled; no legacy merges.
- Five TEST2 secrets set sealed by name only; scoped FTP account home = test2 docroot only; values never printed/logged.
- Lean tree local_ci PASS (44 tests) before push. Five sync stages + async remediation, proven gates only, auto-approve OFF, dry-run, test2 only, V1 paused, live parked.
- Stories 1-5 in stories/ built through lean process; metrics in metrics.csv (unknown = unknown).
- CI fix PR #2 merged d0050c1 (gitleaks binary pinned; org action license blocker), main CI+staging success.
- Story1 PR #4 merge 6726952 CI 50645888224 staging 50645888126 success.
- Story2 PR #6 merge 3abbc2b CI 50646231552 staging 50646231500 success.
- Story3 PR #8 merge 5dbf941 CI 50646642469 staging 50646642473 success.
- Story4 PR #10 merge 10b8ff4 CI 50647046598 staging 50647046731 success.
- Story5 PR #12 merge 07dbf1d CI 50647508109 staging 50647508247 success, test2 home 200.
- All five first-pass CI yes, rework 0, escapes 0 known; lead/tokens/human unknown (not invented). Financial code dry-run core only; WP DB tables not yet migrated on test2.
- Story6 Stitch theme PR #15 merge b4f39ed CI 50650190748 staging 50650190699 success; smoke asserts chilly-lean theme + no overflow mobile/desktop light/dark. Stitch project 18242224946632186388 desktop+mobile.
- Story8 theme mismatch fix: root cause style.css never enqueued frontend. PR #27 merge f00a77f, staging smoke FAIL mobile hero 570>560 (desktop light/dark computed compare passed). PR #29 merge c503bfa, CI 50657793951 + staging 50657793990 success, smoke computed-style compare + toggle persist mobile/desktop light/dark. Rework 1.
- Stories 9-11 contracts written 2026-12-20: independent visual gate (baseline+visual_gate), DB concurrency proof schema3, real product derivation. Red tests first (6 failures+1 error), local 78 tests PASS.
- Stories 9-11 Done: issue #30 PR #31 merge 975848f, CI 50659835570 success, staging 50659835588 success (smoke+visual gate). Independent visual reviewer FAIL head 96dec29 (CI PHPStan), PASS fresh head e571837 comment 7891654429. Live probe test2: data-debits-ok=10 balance=0 orders=1 ledger=0, Test plan derived. First-pass no, rework 1, gate catches 1.
- Stories 12-15 contracts written 2026-12-20: supplier catalogue staging import dry-run (drafts only, idempotent sku, invalid/duplicate rejected), independent verdict gate (distinct lanes exact head fail-closed), metering (measured lead, tokens unknown), checkout dry-run (idempotent order, conditional debit, ledger reconcile, no payment/provisioning). Red tests first (2 failures+2 errors), local 82 tests PASS.
- Metering segment measured: contract+build+local CI 0.8 min wall-clock (start epoch 1797789686); full ready->smoke lead and tokens unknown until smoke, not invented.
- Independent reviewer FAIL head 2ce3ccd comment 7891919568 (verdict gate unknown builder, meter persistence, checkout transaction, draft/replay smoke, import guard); security PASS same head comment 7891932596. Bounded revision fixes all five; fresh verdicts required new head. Rework 1, gate catches 1.
- Stories 12-15 Done: issue #32 PR #33 merge 982ac6c, main CI 50662275873 success, staging deploy+smoke 50662275829 success (supplier draft import + checkout dry-run markers asserted mobile/desktop light/dark). Independent reviewer PASS head 7c73e1c comment 7892008773, independent security PASS same head comment 7892000716, verdict_gate check True. First-pass no (PHPStan + reviewer FAIL), rework 1 bounded revision, gate catches 2, escapes 0 known, tokens/human unknown.

- Story16 eSIMAccess catalogue Done: 3288 published, 226 destinations, dry-run, PR #37 merge 304a647, CI 50668943518, staging 50670424878. Daily live refresh unproven (supplier constants not configured test2).
- Story17 UIUX gate Done then: 88/88 PASS, QA 50677156246, PR #39 merge 107e539. Later QA expansion found coming-soon defect.
- Story18 destination page Done: PR #41 merge 6e6a69e, fix PR #42 merge 8a45f39, staging 50726837860. Frontend provisional pending Sohail phone check.
- Story19 parity footer/support/legal/SEO/chatbot Done after hotfix: PR #45 merge 7e05bb1, DEF-007 contamination hotfix PR #50 merge 3a1199b, staging smoke 50730738106 success.
- Story20 email-code/social-disabled/reseller/affiliate/wallet Done: PR #53 merge 54b85bd, reviewer PASS 7902265818, security PASS 7902270175 exact head 5a0dac9, main CI 50733275335, staging re-dispatch 50733555822 deploy+smoke success (first smoke login marker null from stale cache).
- Story21 QA run 50733958483: TOTAL 156 PASS 112 FAIL 44. Root causes DEF-008 draft privacy page 404, DEF-009 stale LiteSpeed coming-soon cache on shop/destination. Fix in this story; unknown never PASS.
- Remaining parity gaps plainly: social provider credentials/OAuth, AI chatbot key (guided links only now), payment/provisioning dry-run, multisite reseller storefronts, daily catalogue live refresh, analytics IDs, controlled paid order. Tokens/human minutes unknown, never invented.

- Story21 PR #54 policy-approved label applied; CI rerun after label.

- Story21 Done blocked until merged staging smoke plus full QA rerun pass; DEF-009 not closed on header emission alone. Reviewer FAIL 7902583414 bounded fixes: chatbot-close, affiliate/reseller QA clauses, repeatable purge, metrics escapes=1.

- Story21 QA rerun 50736886762: TOTAL 168 PASS 164 FAIL 4, all destination-page links=0 priced=true. DEF-011 QA clause counted product links while Story18 plan rows are radios; fix counts rows. Privacy/shop/chatbot-close/affiliate/reseller clauses PASS. Staging smoke still pending: first deploy success smoke stale-cache fail, two re-dispatch FTPS timeout deploy fail smoke skipped (unknown, not Done).

- DEF-011 PR #56 policy-approved label applied.
- Story23 clean-code gates: contract completeness, behavioural/property tests red-first, screenshot manifest gate, defect registry DEF-012, first-pass reported in CI. Issue #51 PR #52.
- Story23 PR #55 supersedes #52 (conflict vs main); fresh verdicts required exact head.
- Story23 PR #57 supersedes #55/#52; fresh verdicts exact head.
