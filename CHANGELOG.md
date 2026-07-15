# Changelog

All notable changes to Google Business Profile are documented here.

## [1.0.0] - 2026-07-14

### Added
- First-party PHP-native plugin scaffold extracted from the VCTRbase monorepo
  (`plugins/google-business-profile`), reshaped as a standalone signed release repo
  in the `Vctrs\Plugins\VbGoogleBusinessProfile` namespace (kebab-cases to the
  install slug `vb-google-business-profile`, which the host's `RuntimeAutoloader`
  maps for autoloading).
- Connections — OAuth2 authorization-code link to a Google account with an
  encrypted token store and disconnect (`Connection`, `ConnectionController`,
  `OauthController`).
- Locations — sync business locations and select which are managed (`Location`,
  `LocationController`).
- Reviews — pull, reply to, and delete replies for location reviews (`Review`,
  `ReviewController`).
- Reporting — daily performance metrics and keyword impressions for the overview
  and reporting screens (`PerformanceMetric`, `ReportingController`).
- Sync engine — three per-tenant scheduled jobs (locations 6-hourly, reviews
  hourly, performance nightly) plus on-demand sync, tracked in `SyncRun`
  (`GbpSyncService`).
- Overview page and four dashboard widgets.
- Release tooling copied from the vb-prana-buzz skeleton: signed release artifact
  via `tools/sign.php` + `tools/verify.php`.
