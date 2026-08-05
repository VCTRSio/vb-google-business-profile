// ESM single-bundle UI for the extracted vb-google-business-profile plugin.
//
// Runtime model: React / ReactDOM / the host UI kit are injected via `host` at mount —
// this file NEVER `import`s react. The only things bundled into dist/entry.js are this
// code, the vendored @vctrs/plugin-ui client kit, and axios (pulled in by the kit).
// All chrome (DashboardLayout / PageContainer / Head) is dropped; the host provides it.
//
// Data layer: the vendored kit at ./plugin-ui/client.ts. `apiGet`/`apiPost`/`apiDelete`
// unwrap the canonical {traceId,data,status} envelope; the shared axios instance
// auto-attaches X-XSRF-TOKEN from the session cookie for mutations.
import { apiGet, apiPost, apiDelete, createApiClient, ApiClientError } from './plugin-ui/client';

// PluginModule / Host are defined locally: the vendored client.ts does not export them
// (they lived in the kit's index, which was not vendored), and React must come from the
// host, so the Host type describes exactly what the loader passes to mount().
type Host = {
  React: typeof import('react');
  ReactDOM: typeof import('react-dom/client');
  ui: Record<string, any>;
};

type PluginModule = {
  mount(el: HTMLElement, host: Host, props: any): (() => void) | void;
};

// Internal navigation state (no URL router — view switching is component state).
type ViewName = 'overview' | 'locations' | 'reviews' | 'reporting' | 'connections';

// One session-cookie-authed client for the whole plugin surface (baseURL prepends
// /api/v1 → these paths resolve to /api/v1/gbp/*).
const api = createApiClient('/api/v1');

// ── Row shapes returned by the controllers (camelCase reads; sync-runs are raw
// models so snake_case). Loose `any` maps keep this 1:1 with the JSON. ──────────
type Connection = {
  id: string;
  googleAccountId: string;
  googleAccountName: string | null;
  status: string;
  lastLocationsSyncedAt: string | null;
  lastReviewsSyncedAt: string | null;
  lastReportingSyncedAt: string | null;
  createdAt: string | null;
};

type Location = {
  id: string;
  title: string;
  googleLocationId: string;
  primaryCategory: string | null;
  phoneNumber: string | null;
  websiteUrl: string | null;
  openInfoStatus: string | null;
  selectedForSync: boolean;
  lastSyncedAt: string | null;
};

type Review = {
  id: string;
  reviewerDisplayName: string | null;
  starRating: number;
  comment: string | null;
  replyComment: string | null;
  reviewCreatedAt: string | null;
  replyUpdatedAt: string | null;
  locationId: string;
};

type SyncRun = {
  id: string;
  sync_type: string;
  status: string;
  records_fetched: number;
  records_upserted: number;
  created_at: string | null;
};

function fmtDate(v?: string | null): string {
  if (!v) return 'Never';
  const d = new Date(v);
  return Number.isNaN(d.getTime()) ? 'Never' : d.toLocaleString();
}

function metricLabel(key: string): string {
  return key
    .toLowerCase()
    .replace(/_/g, ' ')
    .replace(/\b\w/g, (c) => c.toUpperCase());
}

// Read the post-callback query flags the OAuth callback redirects here with.
function readCallbackToast(): { kind: 'success' | 'error'; message: string } | null {
  if (typeof window === 'undefined' || !window.location?.search) return null;
  const q = new URLSearchParams(window.location.search);
  const error = q.get('error');
  if (error) {
    return { kind: 'error', message: `Google connection error: ${error.replace(/_/g, ' ')}` };
  }
  if (q.get('connected')) {
    const connections = q.get('connections') ?? '0';
    const ok = q.get('locationSyncsSucceeded') ?? '0';
    const failed = q.get('locationSyncsFailed') ?? '0';
    return {
      kind: 'success',
      message: `Connected ${connections} account(s). Initial location sync: ${ok} succeeded, ${failed} failed.`,
    };
  }
  return null;
}

const plugin: PluginModule = {
  mount(el, host, _props) {
    const R = host.React;
    const { Card, CardHeader, CardContent, CardTitle, Badge, Button } = host.ui;
    const root = host.ReactDOM.createRoot(el);

    // ── Inline SVG icons (self-bundled; no icon package) ─────────────────────────
    function Svg(props: any, ...children: any[]) {
      return R.createElement(
        'svg',
        {
          width: props.size ?? 16,
          height: props.size ?? 16,
          viewBox: '0 0 24 24',
          fill: 'none',
          stroke: 'currentColor',
          strokeWidth: 2,
          strokeLinecap: 'round',
          strokeLinejoin: 'round',
          ...props,
        },
        ...children,
      );
    }
    const IconMapPin = (p: any = {}) => Svg(p, R.createElement('path', { d: 'M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0116 0z' }), R.createElement('circle', { cx: 12, cy: 10, r: 3 }));
    const IconStar = (p: any = {}) => Svg({ ...p, fill: p.fill ?? 'currentColor' }, R.createElement('path', { d: 'M12 2l3 6.3 6.9 1-5 4.8 1.2 6.9L12 17.8 5.9 21l1.2-6.9-5-4.8 6.9-1z' }));
    const IconLink = (p: any = {}) => Svg(p, R.createElement('path', { d: 'M10 13a5 5 0 007.5.5l3-3a5 5 0 00-7-7l-1.5 1.5' }), R.createElement('path', { d: 'M14 11a5 5 0 00-7.5-.5l-3 3a5 5 0 007 7l1.5-1.5' }));
    const IconRefresh = (p: any = {}) => Svg(p, R.createElement('path', { d: 'M21 12a9 9 0 11-3-6.7L21 8' }), R.createElement('path', { d: 'M21 3v5h-5' }));
    const IconMessage = (p: any = {}) => Svg(p, R.createElement('path', { d: 'M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z' }));
    const IconBarChart = (p: any = {}) => Svg(p, R.createElement('path', { d: 'M12 20V10M18 20V4M6 20v-6' }));
    const IconArrowLeft = (p: any = {}) => Svg(p, R.createElement('path', { d: 'M19 12H5M12 19l-7-7 7-7' }));

    // ── Tiny query hook: apiGet over host.React ──────────────────────────────────
    function useQuery<T>(path: string | null, deps: any[] = []) {
      const [data, setData] = R.useState<T | null>(null);
      const [error, setError] = R.useState<string | null>(null);
      const [loading, setLoading] = R.useState<boolean>(path !== null);

      R.useEffect(() => {
        if (path === null) {
          setLoading(false);
          return;
        }
        let alive = true;
        setLoading(true);
        apiGet<T>(path, api)
          .then((d) => {
            if (alive) {
              setData(d);
              setError(null);
            }
          })
          .catch((e) => alive && setError(e instanceof ApiClientError ? e.message : String(e)))
          .finally(() => alive && setLoading(false));
        return () => {
          alive = false;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
      }, [path, ...deps]);

      return { data, error, loading };
    }

    // ── Shared presentational bits ───────────────────────────────────────────────
    function PageHeader({ title, description, actions }: { title: string; description?: string; actions?: any }) {
      return R.createElement(
        'div',
        { style: { display: 'flex', alignItems: 'flex-start', justifyContent: 'space-between', gap: 16, flexWrap: 'wrap' } },
        R.createElement(
          'div',
          null,
          R.createElement('h1', { style: { fontSize: 24, fontWeight: 600, letterSpacing: '-0.01em' } }, title),
          description && R.createElement('p', { style: { fontSize: 14, opacity: 0.7, marginTop: 4, maxWidth: 640 } }, description),
        ),
        actions && R.createElement('div', { style: { display: 'flex', gap: 8, flexWrap: 'wrap' } }, actions),
      );
    }

    function ErrorBanner({ error }: { error: string | null }) {
      if (!error) return null;
      return R.createElement(
        'div',
        { 'data-testid': 'gbp-error', style: { color: 'crimson', fontSize: 14, border: '1px solid rgba(220,20,60,0.4)', borderRadius: 8, padding: '10px 12px' } },
        error,
      );
    }

    function Loading() {
      return R.createElement('div', { style: { padding: 32, textAlign: 'center', fontSize: 14, opacity: 0.7 } }, 'Loading…');
    }

    function Empty({ text }: { text: string }) {
      return R.createElement('div', { style: { padding: 24, textAlign: 'center', fontSize: 14, opacity: 0.7 } }, text);
    }

    function RatingStars({ rating }: { rating: number }) {
      return R.createElement(
        'span',
        { style: { whiteSpace: 'nowrap', display: 'inline-flex', alignItems: 'center', gap: 1 } },
        Array.from({ length: 5 }).map((_, i) =>
          R.createElement(IconStar, { key: i, size: 14, fill: i < rating ? '#f59e0b' : 'none', stroke: i < rating ? '#f59e0b' : 'rgba(128,128,128,0.5)' }),
        ),
      );
    }

    function StatCard({ label, value, accent }: { label: string; value: any; accent?: boolean }) {
      return R.createElement(
        Card,
        null,
        R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 14, fontWeight: 500, opacity: 0.7 } }, label)),
        R.createElement(CardContent, null, R.createElement('div', { style: { fontSize: 24, fontWeight: 700, color: accent ? '#f59e0b' : undefined } }, value)),
      );
    }

    function NavTabs({ view, setView }: { view: ViewName; setView: (v: ViewName) => void }) {
      const tabs: [ViewName, string, any][] = [
        ['overview', 'Overview', IconBarChart],
        ['locations', 'Locations', IconMapPin],
        ['reviews', 'Reviews', IconMessage],
        ['reporting', 'Reporting', IconBarChart],
        ['connections', 'Connections', IconLink],
      ];
      return R.createElement(
        'div',
        { style: { display: 'flex', gap: 8, flexWrap: 'wrap' } },
        tabs.map(([name, label, Icon]) =>
          R.createElement(
            Button,
            { key: name, size: 'sm', variant: view === name ? 'default' : 'outline', onClick: () => setView(name), 'data-testid': `gbp-tab-${name}` },
            R.createElement('span', { style: { display: 'inline-flex', alignItems: 'center', gap: 6 } }, R.createElement(Icon, { size: 14 }), label),
          ),
        ),
      );
    }

    // ── Connect button — POST /gbp/connect → window.location.href = authorizeUrl ──
    function ConnectButton({ onError }: { onError: (msg: string | null) => void }) {
      const [busy, setBusy] = R.useState(false);
      async function connect() {
        if (busy) return;
        setBusy(true);
        onError(null);
        try {
          const res = await apiPost<{ authorizeUrl: string }>('/gbp/connect', undefined, api);
          if (res?.authorizeUrl) {
            window.location.href = res.authorizeUrl;
          } else {
            onError('Connect did not return an authorize URL.');
            setBusy(false);
          }
        } catch (e) {
          onError(e instanceof ApiClientError ? e.message : String(e));
          setBusy(false);
        }
      }
      return R.createElement(Button, { onClick: connect, disabled: busy, 'data-testid': 'gbp-connect' }, busy ? 'Connecting…' : 'Connect Google');
    }

    // ── Reporting totals for one location (GET /gbp/reporting?locationId&days) ────
    function PerformanceTotals({ locationId, compact }: { locationId: string | null; compact?: boolean }) {
      const { data, error, loading } = useQuery<{ totals: Record<string, number>; topKeywords: { keyword: string; impressions: number }[] }>(
        locationId ? `/gbp/reporting?locationId=${encodeURIComponent(locationId)}&days=30` : null,
      );
      if (!locationId) return R.createElement(Empty, { text: 'Select a location to view performance.' });
      if (loading) return R.createElement(Loading, null);
      if (error) return R.createElement(ErrorBanner, { error });
      const totals = Object.entries(data?.totals ?? {});
      const keywords = data?.topKeywords ?? [];
      if (totals.length === 0 && keywords.length === 0) {
        return R.createElement(Empty, { text: 'No performance data synced yet.' });
      }
      return R.createElement(
        'div',
        { style: { display: 'grid', gap: 16 } },
        totals.length > 0 &&
          R.createElement(
            'div',
            { style: { display: 'grid', gap: 12, gridTemplateColumns: 'repeat(auto-fit,minmax(160px,1fr))' } },
            totals.slice(0, compact ? 8 : 24).map(([key, total]) =>
              R.createElement(
                'div',
                { key, style: { border: '1px solid rgba(128,128,128,0.25)', borderRadius: 8, padding: 12 } },
                R.createElement('div', { style: { fontSize: 12, opacity: 0.6 } }, metricLabel(key)),
                R.createElement('div', { style: { marginTop: 4, fontSize: 18, fontWeight: 600 } }, Number(total).toLocaleString()),
              ),
            ),
          ),
        !compact && keywords.length > 0 &&
          R.createElement(
            Card,
            null,
            R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 14, fontWeight: 500 } }, 'Top Search Keywords')),
            R.createElement(
              CardContent,
              { style: { display: 'grid', gap: 6 } },
              keywords.slice(0, 20).map((kw, i) =>
                R.createElement(
                  'div',
                  { key: `${kw.keyword}-${i}`, style: { display: 'flex', justifyContent: 'space-between', fontSize: 14, borderTop: i ? '1px solid rgba(128,128,128,0.15)' : undefined, paddingTop: i ? 6 : 0 } },
                  R.createElement('span', null, kw.keyword),
                  R.createElement('span', { style: { opacity: 0.7 } }, Number(kw.impressions).toLocaleString()),
                ),
              ),
            ),
          ),
      );
    }

    // ── Root app: fetches the four lists once, refreshes them after mutations ────
    function App() {
      const [view, setView] = R.useState<ViewName>('overview');
      const [reload, setReload] = R.useState(0);
      const refresh = () => setReload((n) => n + 1);

      const conn = useQuery<{ connections: Connection[] }>('/gbp/connections', [reload]);
      const loc = useQuery<{ locations: Location[] }>('/gbp/locations', [reload]);
      const rev = useQuery<{ reviews: Review[] }>('/gbp/reviews', [reload]);
      const runsQ = useQuery<{ runs: SyncRun[] }>('/gbp/sync-runs', [reload]);

      const connections = conn.data?.connections ?? [];
      const locations = loc.data?.locations ?? [];
      const reviews = rev.data?.reviews ?? [];
      const runs = runsQ.data?.runs ?? [];

      const loading = conn.loading || loc.loading || rev.loading || runsQ.loading;
      const loadError = conn.error || loc.error || rev.error || runsQ.error;

      const [toast] = R.useState(() => readCallbackToast());
      const [dismissedToast, setDismissedToast] = R.useState(false);
      const [connectError, setConnectError] = R.useState<string | null>(null);
      const [actionError, setActionError] = R.useState<string | null>(null);
      const [busy, setBusy] = R.useState<string | null>(null);

      // Run a mutation, surface errors inline, then refresh all lists.
      async function run(key: string, op: () => Promise<unknown>) {
        if (busy) return;
        setBusy(key);
        setActionError(null);
        try {
          await op();
          refresh();
        } catch (e) {
          setActionError(e instanceof ApiClientError ? e.message : String(e));
        } finally {
          setBusy(null);
        }
      }

      const stats = {
        connections: connections.length,
        locations: locations.length,
        reviews: reviews.length,
        averageRating: reviews.length
          ? Math.round((reviews.reduce((s, r) => s + (r.starRating || 0), 0) / reviews.length) * 10) / 10
          : null,
      };

      // ── Overview ───────────────────────────────────────────────────────────────
      function Overview() {
        return R.createElement(
          'div',
          { 'data-testid': 'gbp-overview', style: { display: 'grid', gap: 16 } },
          R.createElement(
            'div',
            { style: { display: 'grid', gap: 16, gridTemplateColumns: 'repeat(auto-fit,minmax(160px,1fr))' } },
            R.createElement(StatCard, { label: 'Connections', value: String(stats.connections) }),
            R.createElement(StatCard, { label: 'Locations', value: String(stats.locations) }),
            R.createElement(StatCard, { label: 'Reviews', value: String(stats.reviews) }),
            R.createElement(StatCard, {
              label: 'Average Rating',
              accent: stats.averageRating !== null,
              value: stats.averageRating !== null ? `${stats.averageRating} ★` : '—',
            }),
          ),
          R.createElement(
            'div',
            { style: { display: 'grid', gap: 16, gridTemplateColumns: 'repeat(auto-fit,minmax(300px,1fr))' } },
            // Recent reviews
            R.createElement(
              Card,
              null,
              R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 14, fontWeight: 500 } }, 'Recent Reviews')),
              R.createElement(
                CardContent,
                null,
                reviews.length === 0
                  ? R.createElement(Empty, { text: 'No reviews synced yet.' })
                  : R.createElement(
                      'div',
                      { style: { display: 'grid', gap: 10 } },
                      reviews.slice(0, 5).map((review) =>
                        R.createElement(
                          'div',
                          { key: review.id, style: { border: '1px solid rgba(128,128,128,0.2)', borderRadius: 8, padding: '8px 10px', display: 'grid', gap: 4 } },
                          R.createElement(
                            'div',
                            { style: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 8 } },
                            R.createElement('span', { style: { fontSize: 14, fontWeight: 500 } }, review.reviewerDisplayName ?? 'Google User'),
                            R.createElement(RatingStars, { rating: review.starRating }),
                          ),
                          R.createElement('p', { style: { fontSize: 13, opacity: 0.75, margin: 0 } }, review.comment ?? 'No written review'),
                          R.createElement(
                            'div',
                            { style: { display: 'flex', justifyContent: 'space-between', fontSize: 12, opacity: 0.6 } },
                            R.createElement('span', null, review.replyComment ? 'Replied' : 'Needs reply'),
                            R.createElement('span', null, fmtDate(review.reviewCreatedAt)),
                          ),
                        ),
                      ),
                    ),
              ),
            ),
            // Performance snapshot for the first location
            R.createElement(
              Card,
              null,
              R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 14, fontWeight: 500 } }, 'Performance (30 days)')),
              R.createElement(CardContent, null, R.createElement(PerformanceTotals, { locationId: locations[0]?.id ?? null, compact: true })),
            ),
          ),
          // Sync-run history
          R.createElement(
            Card,
            null,
            R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 14, fontWeight: 500 } }, 'Recent Sync Activity')),
            R.createElement(
              CardContent,
              null,
              runs.length === 0
                ? R.createElement(Empty, { text: 'No sync runs yet.' })
                : R.createElement(
                    'div',
                    { style: { display: 'grid', gap: 8 } },
                    runs.map((runRow) =>
                      R.createElement(
                        'div',
                        { key: runRow.id, style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center', border: '1px solid rgba(128,128,128,0.2)', borderRadius: 8, padding: '8px 10px', fontSize: 13 } },
                        R.createElement(
                          'div',
                          null,
                          R.createElement('div', { style: { fontWeight: 500 } }, runRow.sync_type),
                          R.createElement('div', { style: { fontSize: 12, opacity: 0.65 } }, `${runRow.status} · fetched ${runRow.records_fetched} · upserted ${runRow.records_upserted}`),
                        ),
                        R.createElement('div', { style: { fontSize: 12, opacity: 0.6 } }, fmtDate(runRow.created_at)),
                      ),
                    ),
                  ),
            ),
          ),
        );
      }

      // ── Connections view (sync-locations + disconnect) ───────────────────────────
      function Connections() {
        return R.createElement(
          'div',
          { 'data-testid': 'gbp-connections', style: { display: 'grid', gap: 16 } },
          R.createElement(
            Card,
            null,
            R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 16 } }, 'Connected Accounts')),
            R.createElement(
              CardContent,
              null,
              connections.length === 0
                ? R.createElement(
                    'div',
                    { style: { display: 'grid', gap: 10, justifyItems: 'center', padding: 24, textAlign: 'center' } },
                    R.createElement(Badge, { variant: 'secondary' }, 'Not connected'),
                    R.createElement('p', { style: { fontSize: 14, opacity: 0.7, maxWidth: 420 } }, 'No Google Business Profile account is connected to this rooftop yet. Connect one to mirror locations, reviews and performance data.'),
                    R.createElement(ConnectButton, { onError: setConnectError }),
                  )
                : R.createElement(
                    'div',
                    { style: { display: 'grid', gap: 10 } },
                    connections.map((c) =>
                      R.createElement(
                        'div',
                        { key: c.id, 'data-testid': 'gbp-connection-row', style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 12, flexWrap: 'wrap', border: '1px solid rgba(128,128,128,0.2)', borderRadius: 8, padding: '10px 12px' } },
                        R.createElement(
                          'div',
                          null,
                          R.createElement('div', { style: { fontWeight: 500 } }, c.googleAccountName ?? c.googleAccountId),
                          R.createElement('div', { style: { fontSize: 12, opacity: 0.65 } }, `Locations synced: ${fmtDate(c.lastLocationsSyncedAt)} · Reviews: ${fmtDate(c.lastReviewsSyncedAt)}`),
                        ),
                        R.createElement(
                          'div',
                          { style: { display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' } },
                          R.createElement(Badge, { variant: c.status === 'active' ? 'default' : 'secondary', style: { textTransform: 'capitalize' } }, c.status),
                          R.createElement(
                            Button,
                            { size: 'sm', variant: 'outline', disabled: busy !== null, onClick: () => run('sync-loc-' + c.id, () => apiPost(`/gbp/connections/${c.id}/sync-locations`, undefined, api)) },
                            busy === 'sync-loc-' + c.id ? 'Syncing…' : 'Sync Locations',
                          ),
                          R.createElement(
                            Button,
                            { size: 'sm', variant: 'destructive', disabled: busy !== null, onClick: () => run('disc-' + c.id, () => apiPost(`/gbp/connections/${c.id}/disconnect`, undefined, api)) },
                            busy === 'disc-' + c.id ? 'Disconnecting…' : 'Disconnect',
                          ),
                        ),
                      ),
                    ),
                  ),
            ),
          ),
        );
      }

      // ── Locations view (selection toggle) ────────────────────────────────────────
      function Locations() {
        return R.createElement(
          'div',
          { 'data-testid': 'gbp-locations', style: { display: 'grid', gap: 16 } },
          R.createElement(
            Card,
            null,
            R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 16 } }, 'Locations')),
            R.createElement(
              CardContent,
              { style: { padding: 0 } },
              locations.length === 0
                ? R.createElement(Empty, { text: 'No locations synced yet.' })
                : R.createElement(
                    'table',
                    { style: { width: '100%', borderCollapse: 'collapse', fontSize: 14 } },
                    R.createElement(
                      'thead',
                      null,
                      R.createElement(
                        'tr',
                        { style: { textAlign: 'left', opacity: 0.7 } },
                        ['Location', 'Category', 'Status', 'Scheduled Sync', 'Last Sync'].map((h) => R.createElement('th', { key: h, style: { padding: 12, fontWeight: 500 } }, h)),
                      ),
                    ),
                    R.createElement(
                      'tbody',
                      null,
                      locations.map((l) =>
                        R.createElement(
                          'tr',
                          { key: l.id, 'data-testid': 'gbp-location-row', style: { borderTop: '1px solid rgba(128,128,128,0.2)' } },
                          R.createElement('td', { style: { padding: 12, fontWeight: 500 } }, l.title),
                          R.createElement('td', { style: { padding: 12, opacity: 0.7 } }, l.primaryCategory ?? '—'),
                          R.createElement('td', { style: { padding: 12 } }, l.openInfoStatus ? R.createElement(Badge, { variant: 'outline', style: { textTransform: 'capitalize' } }, l.openInfoStatus.toLowerCase()) : '—'),
                          R.createElement(
                            'td',
                            { style: { padding: 12 } },
                            R.createElement(
                              Button,
                              { size: 'sm', variant: l.selectedForSync ? 'default' : 'outline', disabled: busy !== null, onClick: () => run('sel-' + l.id, () => apiPost(`/gbp/locations/${l.id}/selection`, { selectedForSync: !l.selectedForSync }, api)) },
                              l.selectedForSync ? 'On' : 'Off',
                            ),
                          ),
                          R.createElement('td', { style: { padding: 12, opacity: 0.7, whiteSpace: 'nowrap' } }, fmtDate(l.lastSyncedAt)),
                        ),
                      ),
                    ),
                  ),
            ),
          ),
        );
      }

      // ── Reviews view (sync per location + reply / delete reply) ──────────────────
      function Reviews() {
        const [selLoc, setSelLoc] = R.useState<string>(locations[0]?.id ?? '');
        const [replyFor, setReplyFor] = R.useState<string | null>(null);
        const [replyText, setReplyText] = R.useState('');

        return R.createElement(
          'div',
          { 'data-testid': 'gbp-reviews', style: { display: 'grid', gap: 16 } },
          R.createElement(
            Card,
            null,
            R.createElement(
              CardHeader,
              null,
              R.createElement(CardTitle, { style: { fontSize: 16 } }, 'Reviews'),
            ),
            R.createElement(
              CardContent,
              { style: { display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' } },
              R.createElement(
                'select',
                { value: selLoc, onChange: (e: any) => setSelLoc(e.target.value), style: { padding: '6px 8px', border: '1px solid rgba(128,128,128,0.4)', borderRadius: 6, fontSize: 14 } },
                R.createElement('option', { value: '' }, 'Select location to sync…'),
                locations.map((l) => R.createElement('option', { key: l.id, value: l.id }, l.title)),
              ),
              R.createElement(
                Button,
                { size: 'sm', disabled: busy !== null || !selLoc, onClick: () => run('sync-rev', () => apiPost(`/gbp/locations/${selLoc}/sync-reviews`, undefined, api)) },
                busy === 'sync-rev' ? 'Syncing…' : 'Sync Reviews',
              ),
            ),
          ),
          reviews.length === 0
            ? R.createElement(Card, null, R.createElement(CardContent, null, R.createElement(Empty, { text: 'No reviews synced yet.' })))
            : R.createElement(
                'div',
                { style: { display: 'grid', gap: 10 } },
                reviews.map((review) =>
                  R.createElement(
                    Card,
                    { key: review.id, 'data-testid': 'gbp-review-row' },
                    R.createElement(
                      CardContent,
                      { style: { display: 'grid', gap: 8 } },
                      R.createElement(
                        'div',
                        { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 8 } },
                        R.createElement(
                          'span',
                          { style: { display: 'inline-flex', alignItems: 'center', gap: 8 } },
                          R.createElement('span', { style: { fontSize: 14, fontWeight: 500 } }, review.reviewerDisplayName ?? 'Google User'),
                          (review.starRating >= 1 && review.starRating <= 2 && !review.replyComment) &&
                            R.createElement(Badge, { variant: 'destructive', 'data-testid': 'gbp-low-star' }, 'Needs attention'),
                        ),
                        R.createElement(RatingStars, { rating: review.starRating }),
                      ),
                      R.createElement('p', { style: { fontSize: 14, opacity: 0.8, margin: 0 } }, review.comment ?? 'No written review'),
                      review.replyComment &&
                        R.createElement(
                          'div',
                          { style: { fontSize: 13, borderLeft: '3px solid rgba(128,128,128,0.4)', paddingLeft: 8, opacity: 0.85 } },
                          R.createElement('strong', null, 'Owner reply: '),
                          review.replyComment,
                        ),
                      replyFor === review.id
                        ? R.createElement(
                            'div',
                            { style: { display: 'grid', gap: 6 } },
                            R.createElement('textarea', {
                              value: replyText,
                              onChange: (e: any) => setReplyText(e.target.value),
                              rows: 3,
                              placeholder: 'Write a reply…',
                              style: { padding: '8px 10px', border: '1px solid rgba(128,128,128,0.4)', borderRadius: 6, fontSize: 14, fontFamily: 'inherit' },
                            }),
                            R.createElement(
                              'div',
                              { style: { display: 'flex', gap: 8 } },
                              R.createElement(
                                Button,
                                {
                                  size: 'sm',
                                  disabled: busy !== null || !replyText.trim(),
                                  onClick: () =>
                                    run('reply-' + review.id, () => apiPost(`/gbp/reviews/${review.id}/reply`, { comment: replyText.trim() }, api)).then(() => {
                                      setReplyFor(null);
                                      setReplyText('');
                                    }),
                                },
                                busy === 'reply-' + review.id ? 'Saving…' : 'Submit Reply',
                              ),
                              R.createElement(Button, { size: 'sm', variant: 'ghost', onClick: () => { setReplyFor(null); setReplyText(''); } }, 'Cancel'),
                            ),
                          )
                        : R.createElement(
                            'div',
                            { style: { display: 'flex', gap: 8, alignItems: 'center' } },
                            R.createElement(Button, { size: 'sm', variant: 'outline', onClick: () => { setReplyFor(review.id); setReplyText(review.replyComment ?? ''); } }, review.replyComment ? 'Edit Reply' : 'Reply'),
                            review.replyComment &&
                              R.createElement(Button, { size: 'sm', variant: 'destructive', disabled: busy !== null, onClick: () => run('delrep-' + review.id, () => apiDelete(`/gbp/reviews/${review.id}/reply`, api)) }, busy === 'delrep-' + review.id ? 'Deleting…' : 'Delete Reply'),
                            R.createElement('span', { style: { fontSize: 12, opacity: 0.6, marginLeft: 'auto' } }, fmtDate(review.reviewCreatedAt)),
                          ),
                    ),
                  ),
                ),
              ),
        );
      }

      // ── Reporting view (per-location totals + performance sync) ──────────────────
      function Reporting() {
        const [selLoc, setSelLoc] = R.useState<string>(locations[0]?.id ?? '');

        function syncPerformance() {
          if (!selLoc) return;
          const now = new Date();
          const start = new Date(now.getTime() - 30 * 24 * 60 * 60 * 1000);
          const asParts = (d: Date) => ({ year: d.getUTCFullYear(), month: d.getUTCMonth() + 1, day: d.getUTCDate() });
          run('sync-perf', () => apiPost(`/gbp/locations/${selLoc}/sync-performance`, { startDate: asParts(start), endDate: asParts(now) }, api));
        }

        return R.createElement(
          'div',
          { 'data-testid': 'gbp-reporting', style: { display: 'grid', gap: 16 } },
          R.createElement(
            Card,
            null,
            R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 16 } }, 'Performance Reporting')),
            R.createElement(
              CardContent,
              { style: { display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' } },
              R.createElement(
                'select',
                { value: selLoc, onChange: (e: any) => setSelLoc(e.target.value), style: { padding: '6px 8px', border: '1px solid rgba(128,128,128,0.4)', borderRadius: 6, fontSize: 14 } },
                R.createElement('option', { value: '' }, 'Select a location…'),
                locations.map((l) => R.createElement('option', { key: l.id, value: l.id }, l.title)),
              ),
              R.createElement(Button, { size: 'sm', variant: 'outline', disabled: busy !== null || !selLoc, onClick: syncPerformance }, busy === 'sync-perf' ? 'Syncing…' : 'Sync Performance'),
            ),
          ),
          R.createElement(PerformanceTotals, { locationId: selLoc || null, key: selLoc + ':' + reload }),
        );
      }

      const description = 'Connect your rooftop to Google, mirror profile data locally, reply to reviews, and track performance.';

      return R.createElement(
        'div',
        { 'data-testid': 'gbp-app', style: { display: 'grid', gap: 16 } },
        R.createElement(PageHeader, {
          title: 'Google Business Profile',
          description,
          actions: R.createElement(ConnectButton, { onError: setConnectError }),
        }),
        toast && !dismissedToast &&
          R.createElement(
            'div',
            {
              'data-testid': 'gbp-toast',
              style: {
                display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 12,
                fontSize: 14, borderRadius: 8, padding: '10px 12px',
                border: `1px solid ${toast.kind === 'success' ? 'rgba(34,139,34,0.4)' : 'rgba(220,20,60,0.4)'}`,
                color: toast.kind === 'success' ? 'seagreen' : 'crimson',
              },
            },
            R.createElement('span', null, toast.message),
            R.createElement(Button, { size: 'sm', variant: 'ghost', onClick: () => setDismissedToast(true) }, 'Dismiss'),
          ),
        connectError && R.createElement(ErrorBanner, { error: connectError }),
        actionError && R.createElement(ErrorBanner, { error: actionError }),
        R.createElement(NavTabs, { view, setView }),
        loadError && R.createElement(ErrorBanner, { error: loadError }),
        loading
          ? R.createElement(Loading, null)
          : view === 'overview'
            ? R.createElement(Overview, null)
            : view === 'locations'
              ? R.createElement(Locations, null)
              : view === 'reviews'
                ? R.createElement(Reviews, null)
                : view === 'reporting'
                  ? R.createElement(Reporting, null)
                  : R.createElement(Connections, null),
      );
    }

    root.render(R.createElement(App));
    return () => root.unmount();
  },
};

export default plugin;
