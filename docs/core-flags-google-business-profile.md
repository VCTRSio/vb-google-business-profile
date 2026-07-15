# Core flags & operator provisioning — vb-google-business-profile

This plugin talks to the Google Business Profile APIs over OAuth 2.0 (Authorization
Code + PKCE). Unlike some integrations, it needs **no core code or `config/services.php`
change** — provisioning is two host environment variables plus one Google Cloud console
setting. This document is the operator go-live reference.

## 1. OAuth client credentials (required)

`GoogleOAuthClient::credentials()` resolves the client id/secret as:

```php
$clientId     = config('services.gbp.client_id')     ?? Env::get('GOOGLE_CLIENT_ID');
$clientSecret = config('services.gbp.client_secret') ?? Env::get('GOOGLE_CLIENT_SECRET');
```

Core's `config/services.php` has **no `gbp` key**, so `config('services.gbp.*')` is
`null` on any host (this was already true for the in-tree plugin). **The only live
source is the `Env::get()` fallback.** The operator provisions, in the host `.env`
(or the process environment):

```dotenv
GOOGLE_CLIENT_ID=<your-oauth-client-id>.apps.googleusercontent.com
GOOGLE_CLIENT_SECRET=<your-oauth-client-secret>
```

There is nothing to add to or remove from core config. If either variable is blank,
`credentials()` returns `null` and the connect flow degrades gracefully (see §3).

> Test-only note: the Pest suite sets `config(['services.gbp.client_id' => 'cid', …])`
> so tests never depend on real host env. That config path is a convenience for tests;
> **on a real host the env fallback is authoritative.**

## 2. Google Cloud console — redirect URI

Register **exactly** this redirect URI on the OAuth client in the Google Cloud console
(APIs & Services → Credentials → your OAuth 2.0 Client ID → Authorized redirect URIs):

```
<host>/integrations/google-business-profile/callback
```

For example `https://app.example.com/integrations/google-business-profile/callback`.

This path is **product-stable** — it is unchanged by the package rename from the in-tree
`google-business-profile` to the extracted `vb-google-business-profile`. The connect
endpoint builds the same `url('/integrations/google-business-profile/callback')`, stores
it in `oauth_states.redirect_uri`, and re-sends it at token exchange, so the URI Google
sees is internally consistent.

The OAuth client must have the **Google Business Profile APIs** enabled (Business
Profile Account Management, Business Information, My Business, Business Profile
Performance) and request the `https://www.googleapis.com/auth/business.manage` scope.

## 3. Missing-credentials stub UX

When `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` are not set, the plugin does **not**
attempt live OAuth. In the client-fetch UI the connect action posts to
`POST /api/v1/gbp/connect`, and with absent credentials the controller returns:

```
HTTP 422
{ "status": "error", "error": "OAuth configuration required …" }
```

The ESM UI surfaces this inline (the client-fetch analog of the in-tree
`back()->withErrors(['connect' => …])` flash). No state row is persisted and no request
leaves the host. Once the two env vars are set, the same action returns
`{ "status": "success", "data": { "authorizeUrl": "https://accounts.google.com/o/oauth2/v2/auth?…" } }`
and the UI navigates the browser to `authorizeUrl` to begin the redirect.

## 4. Sanctioned divergences from the in-tree schema

The extracted plugin ships its own migrations (a clean external install is never swept
by core's `enforce_real_rls`). Two deliberate divergences, identical in rationale to the
vb-hrizn extraction template:

- **`tenant_type` native Postgres enum → `string`.** The fail-closed RLS predicate casts
  `(tenant_type)::text`, so it is enum/string agnostic; the behaviour is unchanged.
- **Fail-closed tenant RLS is reproduced by the plugin's own migrations** on **every**
  one of the 6 tables (`ENABLE ROW LEVEL SECURITY` + the verbatim `app.tenant_*`
  isolation policy + `FORCE ROW LEVEL SECURITY` + the `app_user` grant). This is
  **non-negotiable**: on a post-`#6` host, `ALTER DEFAULT PRIVILEGES` auto-grants a newly
  created table to `app_user`; without the plugin re-applying the policy + FORCE, the new
  table would have a grant but no policy → a silent cross-tenant leak. The RLS proofs are
  in `tests/GbpRlsIsolationTest.php` (all tables, both directions, under `app_user`) and
  the `#18` per-tenant cron proof in `tests/GbpCronTest.php`.

## 5. Scheduled sync (informational)

The plugin registers three `perTenant` crons (`gbp-locations-sync` 6-hourly,
`gbp-reviews-sync` hourly, `gbp-performance-sync` nightly). They run only for tenants
with an active connection and require no extra flags; the platform scheduler sets the
per-tenant context before each run.
