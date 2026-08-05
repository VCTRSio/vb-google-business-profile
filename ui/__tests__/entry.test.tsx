// @vitest-environment jsdom
import { describe, it, expect, vi, beforeEach } from 'vitest';
import * as React from 'react';
import * as ReactDOMClient from 'react-dom/client';

// The vendored kit builds its client with axios.create() and reads the {traceId,data,status}
// envelope off response.data. Mock axios so createApiClient('/api/v1') returns a stub whose
// .get/.post/.delete resolve enveloped payloads — no real network, session-authed shape kept.
const envelope = (data: unknown) => ({ data: { traceId: 't-1', status: 'success', data } });

// Per-test override for the /gbp/reviews payload; null → the default single review.
let reviewsOverride: any[] | null = null;

const get = vi.fn(async (path: string) => {
  if (path === '/gbp/connections')
    return envelope({
      connections: [
        { id: 'cx1', googleAccountId: 'acc-1', googleAccountName: 'Acme Motors', status: 'active', lastLocationsSyncedAt: '2026-07-14T00:00:00Z', lastReviewsSyncedAt: null, lastReportingSyncedAt: null, createdAt: '2026-07-14T00:00:00Z' },
      ],
    });
  if (path === '/gbp/locations')
    return envelope({
      locations: [
        { id: 'lx1', title: 'Acme Downtown', googleLocationId: 'g-1', primaryCategory: 'Car dealer', phoneNumber: null, websiteUrl: null, openInfoStatus: 'OPEN', selectedForSync: true, lastSyncedAt: '2026-07-14T00:00:00Z' },
      ],
    });
  if (path === '/gbp/reviews')
    return envelope({
      reviews: reviewsOverride ?? [
        { id: 'rx1', reviewerDisplayName: 'Jane D', starRating: 5, comment: 'Great service', replyComment: null, reviewCreatedAt: '2026-07-13T00:00:00Z', replyUpdatedAt: null, locationId: 'lx1' },
      ],
    });
  if (path === '/gbp/sync-runs')
    return envelope({ runs: [{ id: 'sr1', sync_type: 'locations', status: 'success', records_fetched: 3, records_upserted: 3, created_at: '2026-07-14T00:00:00Z' }] });
  if (path.startsWith('/gbp/reporting'))
    return envelope({ totals: { IMPRESSIONS: 120 }, topKeywords: [{ keyword: 'acme', impressions: 40 }] });
  return envelope({});
});

const post = vi.fn(async (path: string) => {
  if (path === '/gbp/connect') return envelope({ authorizeUrl: 'https://accounts.google.com/o/oauth2/auth?x=1' });
  return envelope({ ok: true });
});

const del = vi.fn(async () => envelope({ deleted: true }));

vi.mock('axios', () => {
  const client = { get, post, delete: del };
  return { default: { create: () => client } };
});

// Capture window.location.href assignments (the connect flow's top-level navigation).
let navigatedTo = '';
Object.defineProperty(window, 'location', {
  configurable: true,
  value: {
    search: '',
    get href() {
      return navigatedTo;
    },
    set href(v: string) {
      navigatedTo = v;
    },
  },
});

// Import AFTER the mock is registered so the vendored kit picks up the stub.
const plugin = (await import('../entry')).default;

const host = {
  React,
  ReactDOM: ReactDOMClient,
  ui: {
    Card: ({ children }: any) => React.createElement('div', null, children),
    CardHeader: ({ children }: any) => React.createElement('div', null, children),
    CardContent: ({ children }: any) => React.createElement('div', null, children),
    CardTitle: ({ children }: any) => React.createElement('div', null, children),
    Badge: ({ children, ['data-testid']: tid }: any) => React.createElement('span', { 'data-testid': tid }, children),
    Button: ({ children, onClick, disabled, ['data-testid']: tid }: any) =>
      React.createElement('button', { onClick, disabled, 'data-testid': tid }, children),
  },
};

const flush = () => new Promise((r) => setTimeout(r, 0));

async function waitFor<T>(check: () => T | null | undefined, tries = 50): Promise<T> {
  for (let i = 0; i < tries; i++) {
    const v = check();
    if (v) return v;
    await flush();
  }
  throw new Error('waitFor: condition never met');
}

beforeEach(() => {
  get.mockClear();
  post.mockClear();
  del.mockClear();
  navigatedTo = '';
  reviewsOverride = null;
});

describe('gbp esm entry', () => {
  it('exports a mount function that renders and returns cleanup', async () => {
    const el = document.createElement('div');
    expect(typeof plugin.mount).toBe('function');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-google-business-profile', route: '' });
    await flush();
    expect(typeof cleanup).toBe('function');
    cleanup?.();
  });

  it('renders the overview with stats from the mocked reads', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-google-business-profile', route: '' });

    await waitFor(() => (el.textContent?.includes('Average Rating') ? true : null));
    expect(el.querySelector('[data-testid="gbp-overview"]')).not.toBeNull();
    expect(el.textContent).toContain('Google Business Profile');
    expect(el.textContent).toContain('Jane D');
    expect(el.textContent).toContain('Great service');
    cleanup?.();
  });

  it('navigates to the Connections tab and renders a connection row', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-google-business-profile', route: '' });

    const tab = await waitFor(() => el.querySelector('[data-testid="gbp-tab-connections"]'));
    (tab as HTMLButtonElement).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));

    await waitFor(() => el.querySelector('[data-testid="gbp-connection-row"]'));
    expect(el.querySelector('[data-testid="gbp-connections"]')).not.toBeNull();
    expect(el.textContent).toContain('Acme Motors');
    cleanup?.();
  });

  it('Connect posts /gbp/connect and navigates to the returned authorizeUrl', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-google-business-profile', route: '' });

    const btn = await waitFor(() => el.querySelector('[data-testid="gbp-connect"]'));
    (btn as HTMLButtonElement).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));

    await waitFor(() => (post.mock.calls.some((c) => c[0] === '/gbp/connect') ? true : null));
    await waitFor(() => (navigatedTo ? true : null));
    expect(navigatedTo).toBe('https://accounts.google.com/o/oauth2/auth?x=1');
    cleanup?.();
  });

  it('flags low-star unreplied reviews with a Needs attention badge', async () => {
    reviewsOverride = [
      { id: 'low1', reviewerDisplayName: 'Angry Al', starRating: 1, comment: 'Terrible', replyComment: null, reviewCreatedAt: '2026-07-12T00:00:00Z', replyUpdatedAt: null, locationId: 'lx1' },
      { id: 'hi1', reviewerDisplayName: 'Happy Hal', starRating: 5, comment: 'Loved it', replyComment: null, reviewCreatedAt: '2026-07-13T00:00:00Z', replyUpdatedAt: null, locationId: 'lx1' },
    ];

    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-google-business-profile', route: '' });

    const tab = await waitFor(() => el.querySelector('[data-testid="gbp-tab-reviews"]'));
    (tab as HTMLButtonElement).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));

    await waitFor(() => (el.textContent?.includes('Angry Al') ? true : null));
    const badges = el.querySelectorAll('[data-testid="gbp-low-star"]');
    expect(badges.length).toBe(1);
    expect(badges[0].textContent).toContain('Needs attention');
    cleanup?.();
  });

  it('cleanup unmounts the tree', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-google-business-profile', route: '' });
    await waitFor(() => (el.textContent?.includes('Google Business Profile') ? true : null));
    cleanup?.();
    await flush();
    expect(el.textContent).toBe('');
  });
});
