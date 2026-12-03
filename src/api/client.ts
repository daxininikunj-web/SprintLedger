import type {
  AdminUserSummary,
  AuditLogEntry,
  AuthSession,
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

let sessionAccessor: SessionAccessor | null = null;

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

async function refreshSession(current: AuthSession): Promise<AuthSession | null> {
  try {
    const res = await fetch('/api/auth/refresh', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ refreshToken: current.refreshToken }),
    });
    if (!res.ok) return null;
    const data = (await res.json()) as AuthSession;
    sessionAccessor?.onSessionUpdated(data);
    return data;
  } catch {
    return null;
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

  const res = await fetch(path, { ...options, headers });

  if (res.status === 401 && retryOnAuth && session?.refreshToken) {
    const refreshed = await refreshSession(session);
    if (refreshed) {
      return request<T>(path, options, false);
    }
    sessionAccessor?.onSessionUpdated(null);
  }

  if (!res.ok) {
    throw new ApiError(await parseErrorMessage(res), res.status);
  }

  return (await res.json()) as T;
}

export const api = {
  register(payload: { name: string; email: string; password: string }): Promise<AuthSession> {
    return request('/api/auth/register', { method: 'POST', body: JSON.stringify(payload) }, false);
  },

  login(payload: { email: string; password: string }): Promise<AuthSession> {
    return request('/api/auth/login', { method: 'POST', body: JSON.stringify(payload) }, false);
  },

  logout(refreshToken: string): Promise<{ ok: boolean }> {
    return request('/api/auth/logout', { method: 'POST', body: JSON.stringify({ refreshToken }) }, false);
  },

  manualRefresh(refreshToken: string): Promise<AuthSession> {
    return request('/api/auth/refresh', { method: 'POST', body: JSON.stringify({ refreshToken }) }, false);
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
