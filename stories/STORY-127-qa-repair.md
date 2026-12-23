# Story 127 — QA repair after Story 126 post-merge gate

- ASK: Story 126 post-merge QA run 51234236453: 570 pass, 12 fail.
  Logo tap height under 44px; desktop steps counted by grid tracks
  though native columns are flex; phone autocomplete dropdown
  overlaps Ask Chilly; tablet Ask/Help cover destination cards.
- CHECK: logo min-height 44; steps measured by child positions;
  Ask/Help hidden while phone autocomplete open and over
  all-destinations up to tablet width. Full QA rerun.
- DECIDE: merge only green CI plus independent reviewer/security
  exact head; post-merge QA must pass or rollback/repair again.
- SAVE: DEF-084/085 stay; this story records the repair.
- PICK: Story 125 after gate green.
Scope: test2 only, dry-run, live parked, no money/secrets.
Native only: theme.json, block templates/parts/patterns, global
and block styles, WooCommerce native where suitable. No Tailwind,
React, page builder. Custom gaps: locale controls, theme toggle,
cart count, destination derivation, unified login.
