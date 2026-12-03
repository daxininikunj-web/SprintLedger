import assert from 'node:assert/strict';
import test from 'node:test';
import { api, ApiError, bindSessionAccessor, restoreSession } from './client';
import type { AuthSession } from '../types';

test('cookie refresh is shared, restores the live role, and preserves state on outages', async () => {
  const originalFetch = globalThis.fetch;
  let session: AuthSession | null = {
    user: { id: 7, name: 'Test Member', email: 'member@example.test', role: 'user' },
    accessToken: 'expired-access-token',
    expiresIn: 900,
    expiresAt: '2026-12-03T00:00:00Z',
  };
  let refreshCount = 0;
  let currentUserCount = 0;
  let taskRequestCount = 0;
  let failingRefresh = false;
  let invalidRefresh = false;
  let logoutOptions: RequestInit | undefined;
  const refreshBodies: Array<BodyInit | null | undefined> = [];

  bindSessionAccessor({
    getSession: () => session,
    onSessionUpdated: (next) => { session = next; },
  });

  globalThis.fetch = (async (input: RequestInfo | URL, init?: RequestInit) => {
    const path = String(input);
    if (path === '/api/auth/refresh') {
      refreshCount++;
      refreshBodies.push(init?.body);
      assert.equal(init?.credentials, 'same-origin');
      assert.equal(new Headers(init?.headers).get('X-SprintLedger-CSRF'), '1');
      await new Promise((resolve) => setTimeout(resolve, 15));
      if (invalidRefresh) {
        return new Response(JSON.stringify({ error: 'Refresh token is invalid.' }), { status: 401 });
      }
      if (failingRefresh) {
        return new Response(JSON.stringify({ error: 'Service unavailable.' }), { status: 503 });
      }
      return new Response(JSON.stringify({
        user: { id: 7, name: 'Test Member', email: 'member@example.test', role: 'user' },
        accessToken: `access-${refreshCount}`,
        expiresIn: 900,
        expiresAt: '2026-12-03T00:15:00Z',
      }), { status: 200, headers: { 'Content-Type': 'application/json' } });
    }
    if (path === '/api/auth/me') {
      currentUserCount++;
      assert.match(new Headers(init?.headers).get('Authorization') ?? '', /^Bearer access-/);
      return new Response(JSON.stringify({
        user: { id: 7, name: 'Test Member', email: 'member@example.test', role: 'admin' },
      }), { status: 200, headers: { 'Content-Type': 'application/json' } });
    }
    if (path === '/api/auth/logout') {
      logoutOptions = init;
      return new Response(JSON.stringify({ ok: true, revoked: true }), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
      });
    }
    if (path.startsWith('/api/tasks?')) {
      taskRequestCount++;
      const bearer = new Headers(init?.headers).get('Authorization');
      if (bearer === 'Bearer expired-access-token') {
        return new Response(JSON.stringify({ error: 'Expired.' }), { status: 401 });
      }
      if (failingRefresh && bearer === 'Bearer expired-after-outage') {
        return new Response(JSON.stringify({ error: 'Expired.' }), { status: 401 });
      }
      return new Response(JSON.stringify({ tasks: [], pagination: {}, summary: {} }), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
      });
    }
    throw new Error('Unexpected API request in client test.');
  }) as typeof fetch;

  try {
    const [first, second] = await Promise.all([api.listTasks({}), api.listTasks({})]);
    assert.equal(first.tasks.length, 0);
    assert.equal(second.tasks.length, 0);
    assert.equal(refreshCount, 1, 'concurrent 401 requests must share one refresh');
    assert.equal(currentUserCount, 1, 'refresh must verify the live user with /me');
    assert.equal(taskRequestCount, 4, 'both requests should retry once after refresh');
    assert.equal(session?.user.role, 'admin', 'the database-backed /me role is authoritative');
    assert.equal('refreshToken' in (session ?? {}), false);
    assert.deepEqual(refreshBodies, [undefined], 'refresh tokens must not be sent in request bodies');

    const logout = await api.logout();
    assert.equal(logout.revoked, true);
    assert.equal(logoutOptions?.credentials, 'same-origin');
    assert.equal(logoutOptions?.body, undefined);

    // A 503 during renewal must not clear the in-memory user session.
    session = {
      user: { id: 7, name: 'Test Member', email: 'member@example.test', role: 'admin' },
      accessToken: 'expired-after-outage',
      expiresIn: 900,
      expiresAt: '2026-12-03T00:00:00Z',
    };
    failingRefresh = true;
    await assert.rejects(api.listTasks({}), (error: unknown) => error instanceof ApiError && error.status === 503);
    assert.equal(session?.accessToken, 'expired-after-outage');

    failingRefresh = false;
    invalidRefresh = true;
    assert.equal(await restoreSession(), null, 'a definitive 401 should return to sign-in');
    assert.equal(session, null);
  } finally {
    globalThis.fetch = originalFetch;
    bindSessionAccessor({ getSession: () => null, onSessionUpdated: () => undefined });
  }
});
