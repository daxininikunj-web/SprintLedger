import React, { useCallback, useEffect, useState } from 'react';
import {
  AlertCircle,
  AlertTriangle,
  CheckCircle2,
  ChevronLeft,
  ChevronRight,
  Circle,
  Clock,
  Pencil,
  Plus,
  Search,
  Trash2,
} from 'lucide-react';
import { api, ApiError } from '../api/client';
import type {
  AdminUserSummary,
  AuthUser,
  Task,
  TaskPagination,
  TaskPriority,
  TaskStatus,
  TaskSummary,
} from '../types';
import {
  activeDashboardCard,
  selectDashboardCard,
  selectStatusFilter,
  type DashboardCard,
} from '../taskDashboardFilters';
import { TaskModal } from './TaskModal';

interface TaskBoardProps {
  currentUser: AuthUser;
  openCreateSignal: number;
}

const STATUS_META: Record<TaskStatus, { label: string; colorClass: string; Icon: React.ElementType }> = {
  todo: {
    label: 'To Do',
    colorClass: 'text-slate-600 dark:text-slate-400',
    Icon: Circle,
  },
  'in-progress': {
    label: 'In Progress',
    colorClass: 'text-amber-700 dark:text-amber-400',
    Icon: Clock,
  },
  done: {
    label: 'Done',
    colorClass: 'text-emerald-700 dark:text-emerald-400',
    Icon: CheckCircle2,
  },
};

const PRIORITY_META: Record<TaskPriority, { label: string; textClass: string }> = {
  low: { label: 'Low', textClass: 'text-slate-500 dark:text-slate-400' },
  medium: { label: 'Medium', textClass: 'text-slate-700 dark:text-slate-300' },
  high: { label: 'High', textClass: 'text-amber-700 dark:text-amber-400 font-medium' },
  urgent: { label: 'Urgent', textClass: 'text-red-700 dark:text-red-400 font-semibold' },
};

export function TaskBoard({ currentUser, openCreateSignal }: TaskBoardProps) {
  const [tasks, setTasks] = useState<Task[]>([]);
  const [pagination, setPagination] = useState<TaskPagination>({
    page: 1,
    limit: 8,
    total: 0,
    totalPages: 1,
  });
  const [summary, setSummary] = useState<TaskSummary>({
    total: 0,
    todo: 0,
    inProgress: 0,
    done: 0,
    overdue: 0,
  });

  const [statusFilter, setStatusFilter] = useState<string>('all');
  const [overdueFilter, setOverdueFilter] = useState<boolean>(false);
  const [priorityFilter, setPriorityFilter] = useState<string>('all');
  const [ownerFilter, setOwnerFilter] = useState<string>('all');
  const [searchInput, setSearchInput] = useState<string>('');
  const [debouncedSearch, setDebouncedSearch] = useState<string>('');
  const [page, setPage] = useState<number>(1);

  const [loading, setLoading] = useState<boolean>(true);
  const [error, setError] = useState<string | null>(null);
  const [seeding, setSeeding] = useState<boolean>(false);

  const [teamUsers, setTeamUsers] = useState<AdminUserSummary[]>([]);

  // Modal state
  const [modalOpen, setModalOpen] = useState<boolean>(false);
  const [editingTask, setEditingTask] = useState<Task | null>(null);
  const [deletingId, setDeletingId] = useState<number | null>(null);

  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedSearch(searchInput.trim());
      setPage(1);
    }, 250);
    return () => clearTimeout(timer);
  }, [searchInput]);

  useEffect(() => {
    if (openCreateSignal > 0) {
      setEditingTask(null);
      setModalOpen(true);
    }
  }, [openCreateSignal]);

  const loadTasks = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await api.listTasks({
        status: statusFilter,
        overdue: overdueFilter,
        priority: priorityFilter,
        search: debouncedSearch,
        ownerId: currentUser.role === 'admin' ? ownerFilter : undefined,
        page,
        limit: 8,
      });
      setTasks(res.tasks);
      setPagination(res.pagination);
      setSummary(res.summary);
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Failed to load tasks.');
    } finally {
      setLoading(false);
    }
  }, [statusFilter, overdueFilter, priorityFilter, debouncedSearch, ownerFilter, page, currentUser.role]);

  useEffect(() => {
    void loadTasks();
  }, [loadTasks]);

  useEffect(() => {
    if (currentUser.role === 'admin') {
      api
        .listAdminUsers()
        .then((res) => setTeamUsers(res.users))
        .catch(() => {
          // Non-fatal if admin directory fails
        });
    }
  }, [currentUser.role]);

  const handleStatusChange = async (task: Task, nextStatus: TaskStatus) => {
    setError(null);
    const previous = tasks;
    setTasks((curr) => curr.map((t) => (t.id === task.id ? { ...t, status: nextStatus } : t)));
    try {
      await api.updateTask(task.id, { status: nextStatus });
      void loadTasks();
    } catch (err) {
      setTasks(previous);
      setError(err instanceof ApiError ? err.message : 'Failed to update task status.');
    }
  };

  const handleDelete = async (task: Task) => {
    setError(null);
    setDeletingId(task.id);
    try {
      await api.deleteTask(task.id);
      void loadTasks();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Failed to delete task.');
    } finally {
      setDeletingId(null);
    }
  };

  const handleSeedSamples = async () => {
    setSeeding(true);
    setError(null);
    try {
      await api.seedSampleTasks();
      setPage(1);
      await loadTasks();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Failed to add sample tasks.');
    } finally {
      setSeeding(false);
    }
  };

  const todayIso = new Date().toISOString().slice(0, 10);
  const dashboardFilters = { status: statusFilter, overdue: overdueFilter, ownerId: ownerFilter, page };
  const selectedDashboardCard = activeDashboardCard(dashboardFilters);
  const applyDashboardCard = (card: DashboardCard) => {
    const next = selectDashboardCard(dashboardFilters, card);
    setStatusFilter(next.status);
    setOverdueFilter(next.overdue);
    setOwnerFilter(next.ownerId);
    setPage(next.page);
  };

  return (
    <div className="space-y-6">
      <div className="grid grid-cols-1 min-[480px]:grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
        {([
          {
            id: 'all',
            label: currentUser.role === 'admin' ? 'All Tasks' : 'My Tasks',
            count: summary.total,
            countClass: 'text-slate-900 dark:text-slate-100',
          },
          {
            id: 'in-progress',
            label: 'In Progress',
            count: summary.inProgress,
            countClass: 'text-amber-700 dark:text-amber-400',
          },
          {
            id: 'completed',
            label: 'Completed',
            count: summary.done,
            countClass: 'text-emerald-700 dark:text-emerald-400',
          },
          {
            id: 'overdue',
            label: 'Overdue',
            count: summary.overdue,
            countClass: summary.overdue > 0
              ? 'text-red-700 dark:text-red-400'
              : 'text-slate-900 dark:text-slate-100',
          },
        ] as const).map((card) => {
          const selected = selectedDashboardCard === card.id;
          return (
            <button
              key={card.id}
              type="button"
              aria-pressed={selected}
              onClick={() => applyDashboardCard(card.id)}
              className={`min-h-24 w-full rounded-xl border p-4 text-left transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600 ${
                selected
                  ? 'border-blue-600 bg-blue-50/70 ring-2 ring-blue-600/25 dark:bg-blue-950/30'
                  : 'border-slate-200 bg-white hover:border-blue-300 hover:bg-slate-50 dark:border-slate-800 dark:bg-slate-900 dark:hover:border-blue-700 dark:hover:bg-slate-800/70'
              }`}
            >
              <span className="block text-xs font-medium text-slate-500 dark:text-slate-400">
                {card.label}
              </span>
              <span className={`mt-1.5 block text-2xl font-semibold tabular-nums ${card.countClass}`}>
                {card.count}
              </span>
            </button>
          );
        })}
      </div>

      {/* Filter Toolbar & Task Table */}
      <section className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl overflow-hidden">
        <div className="p-4 sm:p-5 border-b border-slate-200 dark:border-slate-800 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
          {/* Segmented status filter */}
          <div
            role="group"
            aria-label="Filter tasks by status"
            className="flex flex-wrap items-center gap-1 p-1 bg-slate-100 dark:bg-slate-800 rounded-lg self-start max-w-full"
          >
            {[
              { key: 'all', label: 'All' },
              { key: 'todo', label: 'To Do' },
              { key: 'in-progress', label: 'In Progress' },
              { key: 'done', label: 'Done' },
            ].map((item) => (
              <button
                key={item.key}
                type="button"
                aria-pressed={statusFilter === item.key && !overdueFilter}
                onClick={() => {
                  const next = selectStatusFilter(dashboardFilters, item.key);
                  setStatusFilter(next.status);
                  setOverdueFilter(next.overdue);
                  setPage(next.page);
                }}
                className={`px-3 py-1.5 text-xs font-medium rounded-md transition-colors whitespace-nowrap shrink-0 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600 ${
                  statusFilter === item.key
                    ? 'bg-white dark:bg-slate-900 text-slate-900 dark:text-slate-100 shadow-xs'
                    : 'text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-slate-200'
                }`}
              >
                {item.label}
              </button>
            ))}
          </div>

          {/* Search, Priority, Owner (Admin) */}
          <div className="flex flex-wrap items-center gap-3">
            <div className="relative min-w-0 w-full flex-1 sm:w-auto sm:flex-initial">
              <Search className="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
              <input
                type="search"
                value={searchInput}
                onChange={(e) => setSearchInput(e.target.value)}
                placeholder="Search title or notes..."
                aria-label="Search tasks"
                className="min-w-0 w-full sm:w-56 h-9 pl-9 pr-3 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-950 text-xs text-slate-900 dark:text-slate-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600"
              />
            </div>

            <select
              aria-label="Filter by priority"
              value={priorityFilter}
              onChange={(e) => {
                setPriorityFilter(e.target.value);
                setPage(1);
              }}
              className="h-9 max-w-full px-3 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-950 text-xs text-slate-700 dark:text-slate-300 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600"
            >
              <option value="all">All Priorities</option>
              <option value="urgent">Urgent</option>
              <option value="high">High</option>
              <option value="medium">Medium</option>
              <option value="low">Low</option>
            </select>

            {currentUser.role === 'admin' && teamUsers.length > 0 && (
              <select
                aria-label="Filter by owner"
                value={ownerFilter}
                onChange={(e) => {
                  setOwnerFilter(e.target.value);
                  setPage(1);
                }}
                className="h-9 max-w-full px-3 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-950 text-xs text-slate-700 dark:text-slate-300 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600"
              >
                <option value="all">All Owners</option>
                {teamUsers.map((u) => (
                  <option key={u.id} value={String(u.id)}>
                    {u.name}
                  </option>
                ))}
              </select>
            )}

            <button
              type="button"
              onClick={handleSeedSamples}
              disabled={seeding}
              className="h-9 px-3 rounded-lg border border-slate-200 dark:border-slate-700 text-xs font-medium text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors whitespace-nowrap shrink-0 disabled:opacity-60"
            >
              {seeding ? 'Adding...' : 'Add Sample Tasks'}
            </button>
          </div>
        </div>

        {error && (
          <div
            role="alert"
            className="mx-5 mt-4 flex items-center gap-2.5 p-3 rounded-lg border border-red-200 dark:border-red-900/60 bg-red-50 dark:bg-red-950/40 text-sm text-red-700 dark:text-red-300"
          >
            <AlertCircle className="w-4 h-4 shrink-0" />
            <span>{error}</span>
          </div>
        )}

        {/* Loading skeletons */}
        {loading ? (
          <div className="divide-y divide-slate-200 dark:divide-slate-800">
            {Array.from({ length: 5 }).map((_, idx) => (
              <div key={idx} className="px-5 py-4 flex items-center justify-between gap-4">
                <div className="space-y-2 flex-1">
                  <div className="h-4 w-2/5 bg-slate-100 dark:bg-slate-800 rounded animate-pulse" />
                  <div className="h-3 w-3/5 bg-slate-100 dark:bg-slate-800 rounded animate-pulse" />
                </div>
                <div className="h-7 w-24 bg-slate-100 dark:bg-slate-800 rounded animate-pulse" />
              </div>
            ))}
          </div>
        ) : tasks.length === 0 ? (
          <div className="py-16 px-6 text-center">
            <h3 className="text-base font-semibold text-slate-900 dark:text-slate-100">
              No tasks match your current filters
            </h3>
            <p className="mt-1.5 text-sm text-slate-600 dark:text-slate-400 max-w-md mx-auto">
              Create your first task or add a few sample business tasks to explore filtering and pagination.
            </p>
            <div className="mt-6 flex flex-col min-[420px]:flex-row items-stretch min-[420px]:items-center justify-center gap-3">
              <button
                type="button"
                onClick={() => {
                  setEditingTask(null);
                  setModalOpen(true);
                }}
                className="h-10 w-full min-[420px]:w-auto px-4 rounded-lg bg-blue-700 hover:bg-blue-800 text-white text-sm font-medium inline-flex items-center justify-center gap-2 transition-colors"
              >
                <Plus className="w-4 h-4" />
                <span>Create First Task</span>
              </button>
              <button
                type="button"
                onClick={handleSeedSamples}
                disabled={seeding}
                className="h-10 w-full min-[420px]:w-auto px-4 rounded-lg border border-slate-200 dark:border-slate-700 text-sm font-medium text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors"
              >
                {seeding ? 'Adding...' : 'Add Sample Tasks'}
              </button>
            </div>
          </div>
        ) : (
          <div
            className="overflow-x-auto overscroll-x-contain focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-600"
            role="region"
            aria-label="Task list; scroll horizontally to view all columns"
            tabIndex={0}
          >
            <table className="w-full min-w-[720px] text-left border-collapse">
              <thead>
                <tr className="border-b border-slate-200 dark:border-slate-800 bg-slate-50/70 dark:bg-slate-950/40 text-xs font-medium text-slate-500 dark:text-slate-400">
                  <th className="py-3 px-3">Task</th>
                  <th className="py-3 px-3 w-40">Status</th>
                  <th className="py-3 px-3 w-28">Priority</th>
                  <th className="py-3 px-3 w-32">Due Date</th>
                  <th className="py-3 px-3 w-40">Owner</th>
                  <th className="py-3 pl-3 pr-5 text-right w-28">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-200 dark:divide-slate-800 text-sm">
                {tasks.map((task) => {
                  const statusMeta = STATUS_META[task.status];
                  const priorityMeta = PRIORITY_META[task.priority];
                  const StatusIcon = statusMeta.Icon;
                  const isOverdue =
                    task.status !== 'done' && task.due_date !== null && task.due_date < todayIso;

                  return (
                    <tr
                      key={task.id}
                      className="hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition-colors"
                    >
                      <td className="py-3.5 px-3 align-top max-w-md">
                        <div className="font-medium text-slate-900 dark:text-slate-100">
                          {task.title}
                        </div>
                        {task.description && (
                          <p className="mt-1 text-xs text-slate-600 dark:text-slate-400 line-clamp-2">
                            {task.description}
                          </p>
                        )}
                      </td>
                      <td className="py-3.5 px-3 align-top">
                        <div className="inline-flex items-center gap-1.5">
                          <StatusIcon className={`w-4 h-4 shrink-0 ${statusMeta.colorClass}`} />
                          <select
                            aria-label={`Change status for ${task.title}`}
                            value={task.status}
                            onChange={(e) => handleStatusChange(task, e.target.value as TaskStatus)}
                            className={`bg-transparent text-xs font-medium cursor-pointer focus:outline-none ${statusMeta.colorClass}`}
                          >
                            <option value="todo" className="text-slate-900 bg-white">
                              To Do
                            </option>
                            <option value="in-progress" className="text-slate-900 bg-white">
                              In Progress
                            </option>
                            <option value="done" className="text-slate-900 bg-white">
                              Done
                            </option>
                          </select>
                        </div>
                      </td>
                      <td className="py-3.5 px-3 align-top">
                        <span className={`text-xs ${priorityMeta.textClass}`}>
                          {priorityMeta.label}
                        </span>
                      </td>
                      <td className="py-3.5 px-3 align-top font-mono text-xs tabular-nums">
                        {task.due_date ? (
                          <span
                            className={`inline-flex items-center gap-1 ${
                              isOverdue
                                ? 'text-red-700 dark:text-red-400 font-medium'
                                : 'text-slate-600 dark:text-slate-400'
                            }`}
                          >
                            {isOverdue && <AlertTriangle className="w-3.5 h-3.5 shrink-0" />}
                            <span>{task.due_date}</span>
                          </span>
                        ) : (
                          <span className="text-slate-400 dark:text-slate-500">—</span>
                        )}
                      </td>
                      <td className="py-3.5 px-3 align-top">
                        <div className="text-xs text-slate-700 dark:text-slate-300 truncate max-w-[150px]">
                          {task.owner_name}
                        </div>
                        <div className="text-[11px] text-slate-500 dark:text-slate-400">
                          {task.owner_role === 'admin' ? 'Admin' : 'Contributor'}
                        </div>
                      </td>
                      <td className="py-3.5 pl-3 pr-5 align-top text-right">
                        <div className="inline-flex items-center justify-end gap-1">
                          <button
                            type="button"
                            aria-label={`Edit ${task.title}`}
                            onClick={() => {
                              setEditingTask(task);
                              setModalOpen(true);
                            }}
                            className="p-2 rounded-lg text-slate-500 hover:text-slate-900 dark:hover:text-slate-100 hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors"
                          >
                            <Pencil className="w-4 h-4" />
                          </button>
                          <button
                            type="button"
                            aria-label={`Delete ${task.title}`}
                            disabled={deletingId === task.id}
                            onClick={() => handleDelete(task)}
                            className="p-2 rounded-lg text-slate-500 hover:text-red-700 dark:hover:text-red-400 hover:bg-red-50 dark:hover:bg-red-950/40 transition-colors disabled:opacity-50"
                          >
                            <Trash2 className="w-4 h-4" />
                          </button>
                        </div>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}

        {/* Pagination footer */}
        <div className="px-3 sm:px-5 py-3.5 border-t border-slate-200 dark:border-slate-800 flex flex-col sm:flex-row sm:flex-wrap items-start sm:items-center justify-between gap-3 text-xs text-slate-600 dark:text-slate-400">
          <div className="tabular-nums min-w-0">
            Showing <span className="font-medium text-slate-900 dark:text-slate-100">{tasks.length}</span> of{' '}
            <span className="font-medium text-slate-900 dark:text-slate-100">{pagination.total}</span> tasks
            <span aria-hidden="true"> · </span>
            Page <span className="font-medium text-slate-900 dark:text-slate-100">{pagination.page}</span> of{' '}
            <span className="font-medium text-slate-900 dark:text-slate-100">{pagination.totalPages}</span>
          </div>
          <div className="flex w-full sm:w-auto items-center justify-between sm:justify-start gap-2">
            <button
              type="button"
              disabled={pagination.page <= 1 || loading}
              onClick={() => setPage((p) => Math.max(1, p - 1))}
              className="h-9 px-3 rounded-lg border border-slate-200 dark:border-slate-700 inline-flex items-center gap-1 hover:bg-slate-50 dark:hover:bg-slate-800 disabled:opacity-40 transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600"
            >
              <ChevronLeft className="w-3.5 h-3.5" />
              <span>Previous</span>
            </button>
            <button
              type="button"
              disabled={pagination.page >= pagination.totalPages || loading}
              onClick={() => setPage((p) => Math.min(pagination.totalPages, p + 1))}
              className="h-9 px-3 rounded-lg border border-slate-200 dark:border-slate-700 inline-flex items-center gap-1 hover:bg-slate-50 dark:hover:bg-slate-800 disabled:opacity-40 transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600"
            >
              <span>Next</span>
              <ChevronRight className="w-3.5 h-3.5" />
            </button>
          </div>
        </div>
      </section>

      <TaskModal
        open={modalOpen}
        initialTask={editingTask}
        currentUser={currentUser}
        teamUsers={teamUsers}
        onClose={() => setModalOpen(false)}
        onSaved={() => {
          void loadTasks();
        }}
      />
    </div>
  );
}
