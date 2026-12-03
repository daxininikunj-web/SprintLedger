import React, { useEffect, useState } from 'react';
import { AlertCircle, RefreshCw } from 'lucide-react';
import { api, ApiError } from '../api/client';
import type { AdminUserSummary, AuditLogEntry } from '../types';

export function AdminPanel() {
  const [users, setUsers] = useState<AdminUserSummary[]>([]);
  const [logs, setLogs] = useState<AuditLogEntry[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const loadData = async () => {
    setLoading(true);
    setError(null);
    try {
      const [usersRes, logsRes] = await Promise.all([api.listAdminUsers(), api.listAuditLogs()]);
      setUsers(usersRes.users);
      setLogs(logsRes.logs);
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Failed to load admin telemetry.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    void loadData();
  }, []);

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold tracking-tight text-slate-900 dark:text-slate-100">
            Team Workload &amp; Admin Audit Log
          </h1>
          <p className="mt-1 text-sm text-slate-600 dark:text-slate-400">
            Restricted to administrators. View per-user task distribution and immutable records of
            privileged actions.
          </p>
        </div>

        <button
          type="button"
          onClick={() => void loadData()}
          disabled={loading}
          className="h-10 px-4 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-xs font-medium text-slate-700 dark:text-slate-200 inline-flex items-center gap-2 hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors"
        >
          <RefreshCw className={`w-3.5 h-3.5 ${loading ? 'animate-spin' : ''}`} />
          <span>Refresh</span>
        </button>
      </div>

      {error && (
        <div
          role="alert"
          className="flex items-center gap-2.5 p-3.5 rounded-xl border border-red-200 dark:border-red-900/60 bg-red-50 dark:bg-red-950/40 text-sm text-red-700 dark:text-red-300"
        >
          <AlertCircle className="w-4 h-4 shrink-0" />
          <span>{error}</span>
        </div>
      )}

      {/* Team Directory */}
      <section className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl overflow-hidden">
        <div className="px-5 py-4 border-b border-slate-200 dark:border-slate-800">
          <h2 className="text-base font-semibold text-slate-900 dark:text-slate-100">
            Registered Accounts ({users.length})
          </h2>
        </div>
        <div className="overflow-x-auto">
          <table className="w-full text-left border-collapse text-sm">
            <thead>
              <tr className="border-b border-slate-200 dark:border-slate-800 bg-slate-50/70 dark:bg-slate-950/40 text-xs font-medium text-slate-500 dark:text-slate-400">
                <th className="py-3 pl-5 pr-3">ID</th>
                <th className="py-3 px-3">Member</th>
                <th className="py-3 px-3">Role</th>
                <th className="py-3 px-3 text-right">To Do</th>
                <th className="py-3 px-3 text-right">In Progress</th>
                <th className="py-3 px-3 text-right">Done</th>
                <th className="py-3 pl-3 pr-5 text-right">Total</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-200 dark:divide-slate-800">
              {users.map((u) => (
                <tr key={u.id}>
                  <td className="py-3 pl-5 pr-3 font-mono text-xs text-slate-500 tabular-nums">
                    #{u.id}
                  </td>
                  <td className="py-3 px-3">
                    <div className="font-medium text-slate-900 dark:text-slate-100">{u.name}</div>
                    <div className="text-xs text-slate-500 dark:text-slate-400">{u.email}</div>
                  </td>
                  <td className="py-3 px-3 text-xs text-slate-700 dark:text-slate-300">
                    {u.role === 'admin' ? 'Administrator' : 'Contributor'}
                  </td>
                  <td className="py-3 px-3 text-right font-mono text-xs tabular-nums text-slate-600 dark:text-slate-400">
                    {u.todo_count || 0}
                  </td>
                  <td className="py-3 px-3 text-right font-mono text-xs tabular-nums text-amber-700 dark:text-amber-400">
                    {u.in_progress_count || 0}
                  </td>
                  <td className="py-3 px-3 text-right font-mono text-xs tabular-nums text-emerald-700 dark:text-emerald-400">
                    {u.done_count || 0}
                  </td>
                  <td className="py-3 pl-3 pr-5 text-right font-mono text-xs font-semibold tabular-nums text-slate-900 dark:text-slate-100">
                    {u.total_tasks || 0}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>

      {/* Audit Log */}
      <section className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl overflow-hidden">
        <div className="px-5 py-4 border-b border-slate-200 dark:border-slate-800">
          <h2 className="text-base font-semibold text-slate-900 dark:text-slate-100">
            Admin Audit Trail
          </h2>
        </div>
        {logs.length === 0 ? (
          <div className="p-8 text-center text-sm text-slate-500 dark:text-slate-400">
            No administrative cross-user mutations recorded yet.
          </div>
        ) : (
          <div className="divide-y divide-slate-200 dark:divide-slate-800">
            {logs.map((entry) => (
              <div
                key={entry.id}
                className="px-5 py-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-sm"
              >
                <div>
                  <div className="flex items-center gap-2 text-xs text-slate-500 dark:text-slate-400">
                    <span className="font-mono font-medium text-slate-900 dark:text-slate-100">
                      {entry.action}
                    </span>
                    <span aria-hidden="true">·</span>
                    <span>{entry.actor_name}</span>
                  </div>
                  <div className="mt-0.5 text-slate-700 dark:text-slate-300">{entry.details}</div>
                </div>
                <div className="font-mono text-xs text-slate-500 dark:text-slate-400 tabular-nums shrink-0">
                  {entry.created_at} UTC
                </div>
              </div>
            ))}
          </div>
        )}
      </section>
    </div>
  );
}
