# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 0.1.9 - 2026-12-17

### Fixed

- trim summaries to app store 128-char XSD limit

### Changed

- resync contract test (architecture-tolerant shell asset check)

## 0.1.8 - 2026-12-17

### Fixed

- emit hidden class as attribute, not escaped text
- honor inclusive site-local civil date ranges
- normalize catalog key order
- catalog conflict retry errors
- render incident metadata truthfully
- converge unique-index write races
- repair ambiguous translations and re-sync transfer pack
- make access-door revocation immediate
- close validation and settings-surface gaps
- reject malformed companion alarm input
- reject malformed companion position payload types
- reject non-string task completion notes
- durable outbound-mail abuse guard for entry customer mail
- catalog transfer dropzone strings
- catalog final residual service msgids for wire retranslation
- translate report rate license errors
- translate TSA claim geofence errors
- translate site access validation messages
- translate incident task media errors
- translate round capture validation messages
- translate setup validation messages
- translate success wire messages
- retranslate controller error messages
- warn before links open a new tab
- restore plural metadata and catalog parity
- resync self-contained dropzone focus ring
- complete and fix Chinese (zh_CN/zh_TW) translations
- allow occ app:remove in UninstallRepairFlow (pack sync)
- sync license companion-device Polish copy
- add missing app-side ApiTrait contract for synced TransferApiController
- accept ISO-8601 fractional seconds in client_ts + cp_kind default
- drop stale *TableCatalog import in UpgradeBackupIntegrityTest
- harden snapshot/restore deletes; test guard raises rotation clamp
- keep 'Check Partner' brand literal in all locales
- wrong-sense + label-in-name cells on rendered surfaces
- es usted-sweep — grammar and agreement typos
- neutral pan-Spanish + usted register in es catalog
- heal copy-sweep grammar corruption in docblocks and defaults
- give 25 unstyled emitted tck-* classes an honest home
- collapse %% in JS tf() helpers + heal de license cell to Sie
- reorder 14 catalogs to en key order (regen drift heal)
- heal truncated alert copy + wrong-sense/convention defects
- re-sync config-transfer pack to current donor
- heal ru wrong-sense labels on CTA and status surfaces
- restore canonical .js mirrors (unescaped slashes)
- prefer single active round before ambiguous_round in attach()
- match plural array arity to runtime nplurals; drop dead import msgids
- re-sync config-transfer pack; register n() plural msgids in l10n catalogs
- resync license-page + config-transfer donors; normalize l10n order
- heal de/en catalogs; field-errors pack resync; test(repair) setAccessible
- resync license-page l10n pack to current donor canonical
- retire remaining '(s)'-hack msgids — plural pairs + composed digest
- resync pack — n() plural pairs replace '(s)'-hack msgids
- user picker — merge display-name search + filter disabled accounts
- accept mp42 voice notes probed as video/mp4
- resync shared license-page pack + catalogue license params
- dark-icon family + transfer/view-components re-sync
- mint file ids inside JS safe-integer range
- geo photo fallback attests with bound site photo
- digest manifest keys, feature l10n wave, transfer css resync
- rounds feed carries finished-24h tail

### Added

- transcreate store descriptions + summaries into 13 locales
- FM-02 attention teacher-dismiss endpoint + S3 banner adoption
- outbox service, azc stamp push + deployed-tree gate
- store offlineResolved flag verbatim on ingest
- declare agentExposure none (suite MCP readiness)
- add Russian (ru) catalog
- converge on shared family license page (_shared/license-page)

### Changed

- sync pending worktree changes
- resync config-transfer
- commit pending worktree changes
- cover transfer/connected-apps settings and portal visibility
- resync support-us l10n
- harden screenshot matrix fixtures
- resync app-feedback consumer copies
- resync support-us/license l10n outputs
- refresh localized app metadata
- resync config-transfer hidden-input pin
- resync config-transfer disclosure affordance
- resync shared engine (apply locks released post-commit, REPLACE wipe in locked window)
- rewrite ZH-Hant app-store texts (summary/description)
- rewrite ZH app-store texts (summary/description)
- rewrite RU app-store texts (summary/description)
- rewrite TR app-store texts (summary/description)
- rewrite NB app-store texts (summary/description)
- rewrite DA app-store texts (summary/description)
- rewrite SV app-store texts (summary/description)
- rewrite PT app-store texts (summary/description)
- rewrite PL app-store texts (summary/description)
- rewrite IT app-store texts (summary/description)
- rewrite NL app-store texts (summary/description)
- rewrite ES app-store texts (summary/description)
- rewrite FR app-store texts (summary/description)
- rewrite DE+EN app-store texts (summary/description)
- prove uninstall drops push-outbox table on throwaway SQLite schema
- resync config-transfer dropzone
- register harmonization — cohort-aligned address forms, key-order sync
- re-sync pack drift (config-transfer/license-page/support-us)
- update js files
- commit pending workspace changes (bulk sync)
- Heal weekday-abbrev catalogs to companion canon (l10n_weekday_contract)
- resync shared packs + l10n regeneration
- preserve pending workspace changes
- commit pending workspace changes (bulk sync)
- repoint competitive-parity spec path after planning move
- use generic phrasing for suite sibling references
- drop deprecated no-op setAccessible() on PHP >= 8.1
- rewrite store description and refresh screenshots
- re-sync shared packs (config-transfer, view-components) + l10n catalog regen
- l10n: formal register + identical-gap cleanup, zh_TW vocabulary flip
- portalcheck → kanzleicheck cross-reference in comment

## Unreleased

### Fixed

- App-access user search now also matches display names and no longer offers deactivated accounts.

## 0.1.7 - 2026-11-13

### Added
- Important flags, morning digest + customer mail, ad-hoc rounds
- Config & data transfer — encrypted test→prod pack with settings page + bridge
- Widget-snapshot endpoint
- Turkish locale; zh_CN and zh-Hant/zh_TW catalogs — complete translations
  across the language set
- Refreshed App Store screenshots

### Fixed
- Photos mint file ids inside the JS safe-integer range
- Companion: geo photo fallback attests with the bound site photo; rounds
  feed carries the finished-24h tail
- Webhooks: local-address SSRF guard enabled, redirects forbidden
- CSRF: NoCSRFRequired on nav-sink download routes
- Real attest form wired on round detail — dead end removed
- Upgrade-backup: closed swallowed-write catches in snapshot cleanup
- Native select chevron kept (background-color, not shorthand)
- Toast close armored against the NC core button repaint
- Transfer pack re-sync: schema cache, file-input specificity, positional t()
- l10n: label-in-name stale dependents across six catalogs

## 0.1.6 - 2026-10-14

### Added
- First release candidate: sites, checkpoints (QR `tckt://` + signed NFC `tcks://`),
  scheduled rounds with RRULE recurrence and missed-round detection.
- Append-only hash-chained journal (Wachbuch) with `occ tourcheck:verify-chain`
  and optional RFC 3161 TSA anchoring.
- Incident reporting with photos, voice notes, thresholds, signatures, and
  corrective tracking; supervisor attestation.
- Kiosk station mode: per-member PIN sign-off, atomic lockout, offline queue.
- TourCheck Mobile companion (worker + station modes) under `TCK2` seat/device
  licensing — the web app is never gated.
- Evidence-grade exports: PDF/CSV/ODS reports, scheduled report mail, claim
  bundles, revocable public live-status links.
- Privacy controls: disclosed opt-in live position per site, GDPR erasure,
  retention purge, key register.
- 12 locales, WCAG 2.1 AA verified (axe across light/dark/high-contrast).

### Security
- Uniform 404 on every ID-bearing route (no existence oracles), role +
  membership gates, rate limiting, fail-closed optimistic locking,
  idempotent event ingest.
