import type {
  AdminUserSummary,
  AuditLogEntry,
  AuthSession,
  AuthUser,
  Task,
  TaskPriority,
  TasksResponse,
  TaskStatus,
} from '../types';

export class ApiError extends Error {
  status: number;
  constructor(message: string, status: number) {
    super(message);
    this.status = status;
  }
}

type SessionAccessor = {
  getSession: () => AuthSession | null;
  onSessionUpdated: (next: AuthSession | null) => void;
};

type AuthSessionResponse = Omit<AuthSession, 'user'> & { user?: AuthUser };

let sessionAccessor: SessionAccessor | null = null;
let refreshInFlight: Promise<AuthSession> | null = null;

export function bindSessionAccessor(accessor: SessionAccessor): void {
  sessionAccessor = accessor;
}

async function parseErrorMessage(res: Response): Promise<string> {
  try {
    const data = (await res.json()) as { error?: string };
    return data.error || `Request failed (${res.status})`;
  } catch {
    return `Request failed (${res.status})`;
  }
}

async function currentUser(accessToken: string): Promise<AuthUser> {
  const res = await fetch('/api/auth/me', {
    method: 'GET',
    credentials: 'same-origin',
    headers: { Authorization: `Bearer ${accessToken}`, Accept: 'application/json' },
  });
  if (!res.ok) {
    throw new ApiError(await parseErrorMessage(res), res.status);
  }
  const data = (await res.json()) as { user: AuthUser };
  return data.user;
}

async function finishSession(data: AuthSessionResponse): Promise<AuthSession> {
  const user = await currentUser(data.accessToken);
  return {
    user,
    accessToken: data.accessToken,
    expiresIn: data.expiresIn,
    expiresAt: data.expiresAt,
  };
}

async function performRefresh(): Promise<AuthSession> {
  const res = await fetch('/api/auth/refresh', {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-SprintLedger-CSRF': '1',
    },
  });
  if (!res.ok) {
    throw new ApiError(await parseErrorMessage(res), res.status);
  }

  const data = (await res.json()) as AuthSessionResponse;
  const session = await finishSession(data);
  sessionAccessor?.onSessionUpdated(session);
  return session;
}

/** All callers share one rotation so simultaneous 401 responses cannot race. */
function refreshSession(): Promise<AuthSession> {
  if (!refreshInFlight) {
    refreshInFlight = performRefresh().finally(() => {
      refreshInFlight = null;
    });
  }
  return refreshInFlight;
}

export async function restoreSession(): Promise<AuthSession | null> {
  try {
    return await refreshSession();
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) {
      sessionAccessor?.onSessionUpdated(null);
      return null;
    }
    throw error;
  }
}

async function request<T>(path: string, options: RequestInit = {}, retryOnAuth = true): Promise<T> {
  const session = sessionAccessor?.getSession();
  const headers = new Headers(options.headers);
  if (options.body && !headers.has('Content-Type')) {
    headers.set('Content-Type', 'application/json');
  }
  if (session?.accessToken) {
    headers.set('Authorization', `Bearer ${session.accessToken}`);
  }

  const res = await fetch(path, { ...options, credentials: 'same-origin', headers });

  if (res.status === 401 && retryOnAuth && session !== null) {
    try {
      await refreshSession();
      return request<T>(path, options, false);
    } catch (error) {
      // A definitive 401 means the refresh cookie is unusable. Network and
      // server errors remain recoverable and must not erase the current UI state.
      if (error instanceof ApiError && error.status === 401) {
        sessionAccessor?.onSessionUpdated(null);
      }
      throw error;
    }
  }

  if (!res.ok) {
    throw new ApiError(await parseErrorMessage(res), res.status);
  }

  return (await res.json()) as T;
}

async function authenticate(path: string, payload: Record<string, string>): Promise<AuthSession> {
  const data = await request<AuthSessionResponse>(path, {
    method: 'POST',
    headers: { 'X-SprintLedger-CSRF': '1' },
    body: JSON.stringify(payload),
  }, false);
  return finishSession(data);
}

export const api = {
  register(payload: { name: string; email: string; password: string }): Promise<AuthSession> {
    return authenticate('/api/auth/register', payload);
  },

  login(payload: { email: string; password: string }): Promise<AuthSession> {
    return authenticate('/api/auth/login', payload);
  },

  async logout(): Promise<{ ok: boolean; revoked: boolean }> {
    const res = await fetch('/api/auth/logout', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-SprintLedger-CSRF': '1' },
    });
    if (!res.ok) {
      throw new ApiError(await parseErrorMessage(res), res.status);
    }
    return (await res.json()) as { ok: boolean; revoked: boolean };
  },

  manualRefresh(): Promise<AuthSession> {
    return refreshSession();
  },

  requestPasswordReset(email: string): Promise<{ ok: boolean; message: string }> {
    return request('/api/auth/password-reset/request', {
      method: 'POST',
      body: JSON.stringify({ email }),
    }, false);
  },

  validatePasswordReset(token: string): Promise<{ valid: boolean }> {
    return request('/api/auth/password-reset/validate', {
      method: 'POST',
      body: JSON.stringify({ token }),
    }, false);
  },

  confirmPasswordReset(token: string, password: string): Promise<{ ok: boolean }> {
    return request('/api/auth/password-reset/confirm', {
      method: 'POST',
      body: JSON.stringify({ token, password }),
    }, false);
  },

  listTasks(params: {
    status?: string;
    priority?: string;
    search?: string;
    ownerId?: string;
    overdue?: boolean;
    page?: number;
    limit?: number;
  }): Promise<TasksResponse> {
    const qs = new URLSearchParams();
    if (params.status) qs.set('status', params.status);
    if (params.priority) qs.set('priority', params.priority);
    if (params.search) qs.set('search', params.search);
    if (params.ownerId) qs.set('ownerId', params.ownerId);
    if (params.overdue) qs.set('overdue', '1');
    if (params.page) qs.set('page', String(params.page));
    if (params.limit) qs.set('limit', String(params.limit));
    return request(`/api/tasks?${qs.toString()}`);
  },

  createTask(payload: {
    title: string;
    description: string;
    status: TaskStatus;
    priority: TaskPriority;
    due_date: string | null;
    user_id?: number;
  }): Promise<{ task: Task }> {
    return request('/api/tasks', { method: 'POST', body: JSON.stringify(payload) });
  },

  updateTask(
    id: number,
    payload: Partial<{
      title: string;
      description: string;
      status: TaskStatus;
      priority: TaskPriority;
      due_date: string | null;
      user_id: number;
    }>
  ): Promise<{ task: Task }> {
    return request(`/api/tasks/${id}`, { method: 'PATCH', body: JSON.stringify(payload) });
  },

  deleteTask(id: number): Promise<{ deleted: boolean; id: number }> {
    return request(`/api/tasks/${id}`, { method: 'DELETE' });
  },

  seedSampleTasks(): Promise<{ inserted: number }> {
    return request('/api/tasks/seed', { method: 'POST' });
  },

  listAdminUsers(): Promise<{ users: AdminUserSummary[] }> {
    return request('/api/admin/users');
  },

  listAuditLogs(): Promise<{ logs: AuditLogEntry[] }> {
    return request('/api/admin/audit-logs');
  },
};
