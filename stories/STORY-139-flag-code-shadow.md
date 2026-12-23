# Story 139: restore flag code and card shadow on phone rows

DEF-087. Full QA run 51291584434 after Story 138 deploy:
590 passed, 4 failed. Mobile light and dark failed flags-106
and dest-cards-107 because Story 138 hid the two-letter flag
code and removed the card shadow. Do not weaken those gates.

Fix: phone flag code visible again at 0.5625rem, subtle card
shadow restored. Compact rows stay 56-72px, one column,
desktop three columns untouched. Test2 only, dry-run ON,
live parked, Version 1 paused.
