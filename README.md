# Google Business Profile

**Google Business Profile integration for VCTRbase.** Connect a Google Business
Profile account, sync locations, reviews, and performance metrics, reply to
reviews, and surface local-presence reporting — all tenant-scoped.

**Verified · by Carmelo Santana.** First-party, signed, PHP-native plugin.
Slug `vb-google-business-profile` · namespace `Vctrs\Plugins\VbGoogleBusinessProfile`.
Ships from outside the monorepo and is autoloaded by `App\Plugins\RuntimeAutoloader`.
Its release ZIP is signed with the VCTRS Ed25519 key (`keyId vctrs-ed25519-2026`),
so it installs as **Verified** and its server code boots under the
`signed_first_party` trust tier. **Touches no core files.**

## What it does (v1.0)

- **Connections** — OAuth2 (authorization-code) link to a Google account, with an
  encrypted token store and disconnect (`Connection`, `ConnectionController`).
- **Locations** — sync the account's business locations and choose which are
  managed (`Location`, `LocationController`).
- **Reviews** — pull reviews per location, reply, and delete replies through the
  Google Business Profile API (`Review`, `ReviewController`).
- **Reporting** — daily performance metrics and keyword impressions aggregated for
  the overview and reporting screens (`PerformanceMetric`, `ReportingController`).
- **Sync engine** — three per-tenant scheduled jobs (locations 6-hourly, reviews
  hourly, performance nightly) plus on-demand sync, tracked in `SyncRun`
  (`GbpSyncService`).
- **Overview & widgets** — an overview page and four dashboard widgets.

## Install

Google Business Profile is distributed through the VCTRbase marketplace as a
**signed release artifact**. Install it from **Dashboard → Marketplace** (or the
plugin admin at `/dashboard/plugins`): pick Google Business Profile, and the
platform downloads the release ZIP, verifies its Ed25519 signature against the
trusted keyring, and boots the server code under the `signed_first_party` trust
tier.

Manual/offline install of a specific release:

```bash
# download the release assets for the tag you want, e.g. v1.0.0
gh release download v1.0.0 -R carmelosantana/vb-google-business-profile \
  -p 'vb-google-business-profile-1.0.0.zip' -p 'vb-google-business-profile-1.0.0.zip.sig'
# upload the .zip (+ .sig) at /dashboard/plugins — the installer verifies the
# signature against keyId "vctrs-ed25519-2026" before enabling server code.
```

## OAuth configuration (required)

The plugin performs a Google OAuth2 authorization-code flow, so the **host**
process must supply Google Cloud OAuth client credentials via environment
variables:

```env
GOOGLE_CLIENT_ID=your-oauth-client-id.apps.googleusercontent.com
GOOGLE_CLIENT_SECRET=your-oauth-client-secret
```

`GoogleOAuthClient` reads `config('services.gbp.client_id'/'client_secret')` first
and falls back to the `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` env vars; core
ships no `services.gbp` config, so **the env vars are the live source**. Until they
are set, the connect flow surfaces a missing-credentials error.

In the Google Cloud console, register the **authorized redirect URI** as:

```
<your-host>/integrations/google-business-profile/callback
```

This callback path is product-stable and is **not** affected by the `vb-` package
rename.

## Usage

Once enabled, the dashboard UI is tenant-scoped and permission-gated, and the
public OAuth callback (`/integrations/google-business-profile/callback`) completes
the connection. Programmatic endpoints live under `/api/v1/gbp`.

## License

See [LICENSE](LICENSE).
