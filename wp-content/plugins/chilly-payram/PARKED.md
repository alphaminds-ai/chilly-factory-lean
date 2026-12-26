# PayRam gateway: parked, not deleted

This gateway is parked as of 2026-12-27. It is not deleted, because
the SweepRoute operator payment proof on test2 has not passed yet,
and deleting the fallback before that proof would destroy evidence
that may still be needed. The gateway stays disabled by default,
dry-run guarded, and live calls still need every existing switch.

Remove this plugin only after the SweepRoute operator proof passes
on test2, in its own reviewed pull request that records the proof
and the removal decision. Until then, do not add features here.
