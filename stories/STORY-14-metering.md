# Story 14 Metered lead time and tokens
Risk: standard.
## Contract
- WHEN a story run starts/ends, meter SHALL record wall-clock timestamps
  and compute lead_min from measured values only.
- Tokens/human minutes SHALL be recorded only when actually metered;
  otherwise unknown, never invented or estimated as measured.
- metrics.csv rows for stories 12-15 SHALL carry measured lead where
  available and unknown tokens/human.
## Forbidden
Invented token counts, backfilled estimates presented as measurement.
## Metrics
This story is the metering mechanism.
