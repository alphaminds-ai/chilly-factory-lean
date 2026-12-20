# Story 6 Stitch adaptive block theme
Risk: high (hooks/options theme activation). Dry-run, test2 only, no live/payment/provisioning.
Design source: Google Stitch project 18242224946632186388, desktop+mobile screens generated 2026-12-20. Inspired by general eSIM storefront layout patterns only; original copy/colors, no copied assets/text/logo.
## Contract (Rattle discipline: requires/ensures/invariants/forbidden)
- Requires: Stitch tokens navy #0B1F3A teal #0D9488 coral #FF6B5B surface #F4F7FA border #E2E8F0, Plus Jakarta Sans fallback system.
- WHEN theme deployed test2, system SHALL activate chilly-lean block theme via guarded switch_theme, smoke SHALL assert chilly marker. Evidence: staging run.
- WHEN rendered 390/1440 light/dark, system SHALL show header hero search chips destination cards steps benefits FAQ footer, no horizontal overflow. Evidence: Playwright smoke screenshots.
- WHEN edited in Site Editor, system SHALL expose native core blocks only in templates/parts/patterns, theme.json tokens. Evidence: test_story6_theme.
- IF theme missing, system SHALL NOT switch (invalid state unrepresentable). Evidence: unit test source guard.
- Invariant: destination cards are editable pattern placeholders, no supplier/payment/provisioning code, no hardcoded secrets.
## Rust principles
Strict types functions.php, enum-free typed returns, single writer activation, invalid theme rejected.
## Forbidden
Copied Saily assets/text, page-builder plugins, custom JS framework, live changes, weakening gates.
## Metrics
metrics.csv row story-6, unknown unknown.
