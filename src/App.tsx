import React, { useEffect, useRef, useState } from 'react';
import {
  ListTodo,
  LogOut,
  Moon,
  Plus,
  RefreshCw,
  Shield,
  Sun,
} from 'lucide-react';
import { ApiError, api, bindSessionAccessor, restoreSession } from './api/client';
import { AdminPanel } from './components/AdminPanel';
import { AuthScreen } from './components/AuthScreen';
import { ForgotPasswordPage, ResetPasswordPage } from './components/PasswordRecovery';
import { TaskBoard } from './components/TaskBoard';
import type { AuthSession } from './types';

type ActiveView = 'tasks' | 'admin';
type PublicView = 'auth' | 'forgot-password' | 'reset-password';

function publicViewFromLocation(): PublicView {
  if (window.location.pathname === '/forgot-password') return 'forgot-password';
  if (window.location.pathname === '/reset-password') return 'reset-password';
  return 'auth';
}

export default function App() {
  const [session, setSession] = useState<AuthSession | null>(null);
  const [publicView, setPublicView] = useState<PublicView>(publicViewFromLocation);
  const sessionRef = useRef<AuthSession | null>(null);
  const [authStatus, setAuthStatus] = useState<'loading' | 'ready' | 'error'>('loading');
  const [authStartupError, setAuthStartupError] = useState<string | null>(null);
  const [restoreAttempt, setRestoreAttempt] = useState(0);
  const [logoutNotice, setLogoutNotice] = useState<string | null>(null);
  const [retryingLogout, setRetryingLogout] = useState(false);
  const [logoutRetryable, setLogoutRetryable] = useState(false);

  const [activeView, setActiveView] = useState<ActiveView>('tasks');
  const [openCreateSignal, setOpenCreateSignal] = useState<number>(0);
  const [darkMode, setDarkMode] = useState<boolean>(false);
  const [refreshingToken, setRefreshingToken] = useState<boolean>(false);

  sessionRef.current = session;

  useEffect(() => {
    bindSessionAccessor({
      getSession: () => sessionRef.current,
      onSessionUpdated: (next) => {
        sessionRef.current = next;
        setSession(next);
        if (next) {
          setActiveView(next.user.role === 'admin' ? 'admin' : 'tasks');
        }
      },
    });
  }, []);

  useEffect(() => {
    if (publicView !== 'auth') return;

    let cancelled = false;
    setAuthStatus('loading');
    setAuthStartupError(null);
    restoreSession()
      .then((restored) => {
        if (cancelled) return;
        setSession(restored);
        if (restored) {
          setActiveView(restored.user.role === 'admin' ? 'admin' : 'tasks');
        }
        setAuthStatus('ready');
      })
      .catch(() => {
        if (cancelled) return;
        setAuthStartupError('We could not verify your saved session. Check your connection and retry.');
        setAuthStatus('error');
      });

    return () => {
      cancelled = true;
    };
  }, [publicView, restoreAttempt]);

  useEffect(() => {
    const handlePopState = () => setPublicView(publicViewFromLocation());
    window.addEventListener('popstate', handlePopState);
    return () => window.removeEventListener('popstate', handlePopState);
  }, []);

  const navigatePublic = (view: PublicView) => {
    const path = view === 'auth' ? '/' : `/${view}`;
    window.history.pushState({}, document.title, path);
    setPublicView(view);
  };

  useEffect(() => {
    const root = document.documentElement;
    if (darkMode) {
      root.classList.add('dark');
    } else {
      root.classList.remove('dark');
    }
  }, [darkMode]);

  const handleLogout = async () => {
    setSession(null);
    setActiveView('tasks');
    setLogoutNotice(null);
    setLogoutRetryable(false);
    try {
      const result = await api.logout();
      if (!result.revoked) {
        setLogoutNotice('This device was signed out locally, but the server could not confirm refresh-session revocation.');
      }
    } catch {
      setLogoutRetryable(true);
      setLogoutNotice('This device was signed out locally, but the server could not confirm refresh-session revocation. Retry sign out when the connection is available.');
    }
  };

  const retryLogout = async () => {
    setRetryingLogout(true);
    try {
      const result = await api.logout();
      setLogoutNotice(result.revoked
        ? null
        : 'The server still could not confirm refresh-session revocation.');
      setLogoutRetryable(false);
    } catch {
      setLogoutRetryable(true);
      setLogoutNotice('The server still could not confirm refresh-session revocation. Try again when the connection is available.');
    } finally {
      setRetryingLogout(false);
    }
  };

  const handleManualRefresh = async () => {
    setRefreshingToken(true);
    try {
      const next = await api.manualRefresh();
      setSession(next);
      setActiveView(next.user.role === 'admin' ? 'admin' : 'tasks');
    } catch (error) {
      if (error instanceof ApiError && error.status === 401) {
        setSession(null);
      } else {
        setAuthStartupError('Session renewal could not reach the server. Your current view is still available; retry when connected.');
      }
    } finally {
      setRefreshingToken(false);
    }
  };

  if (publicView === 'forgot-password') {
    return <ForgotPasswordPage onBackToSignIn={() => navigatePublic('auth')} />;
  }
  if (publicView === 'reset-password') {
    return <ResetPasswordPage onBackToSignIn={() => navigatePublic('auth')} />;
  }

  if (authStatus === 'loading') {
    return <div className="min-h-screen flex items-center justify-center bg-slate-50 dark:bg-slate-950 text-sm text-slate-600 dark:text-slate-400" role="status">Restoring your session...</div>;
  }
  if (authStatus === 'error') {
    return <div className="min-h-screen flex flex-col items-center justify-center gap-4 bg-slate-50 dark:bg-slate-950 px-4 text-center">
      <p role="alert" className="text-sm text-red-700 dark:text-red-300">{authStartupError}</p>
      <button type="button" onClick={() => setRestoreAttempt((attempt) => attempt + 1)} className="text-sm font-medium text-blue-700 dark:text-blue-400">Retry session check</button>
      <button type="button" onClick={() => { setAuthStatus('ready'); setAuthStartupError(null); }} className="text-sm underline text-slate-600 dark:text-slate-400">Continue to sign in</button>
    </div>;
  }

  if (!session) {
    return <AuthScreen
      notice={logoutNotice}
      retryingLogout={retryingLogout}
      onRetryLogout={logoutRetryable ? retryLogout : undefined}
      onAuthenticated={(newSession) => {
        setSession(newSession);
        setActiveView(newSession.user.role === 'admin' ? 'admin' : 'tasks');
        setLogoutNotice(null);
        setLogoutRetryable(false);
      }}
      onForgotPassword={() => navigatePublic('forgot-password')}
    />;
  }

  const navItems: Array<{ id: ActiveView; label: string; Icon: React.ElementType }> = [
    { id: 'tasks', label: 'Tasks', Icon: ListTodo },
    ...(session.user.role === 'admin'
      ? [{ id: 'admin' as const, label: 'Team & Audit', Icon: Shield }]
      : []),
  ];

  const triggerNewTask = () => {
    setActiveView('tasks');
    setOpenCreateSignal((n) => n + 1);
  };

  return (
    <div className="min-h-screen bg-slate-50 dark:bg-slate-950 text-slate-900 dark:text-slate-100 flex flex-col">
      {/* Top Bar Contract: strictly 3 zones separated by gap-8 */}
      <header className="sticky top-0 z-30 bg-white/95 dark:bg-slate-900/95 backdrop-blur-xs border-b border-slate-200 dark:border-slate-800">
        <div className="w-full max-w-[1440px] mx-auto min-h-16 py-2 px-3 sm:px-6 flex flex-wrap md:flex-nowrap items-center justify-between gap-3 sm:gap-6">
          {/* Zone 1: Single text element Brand wordmark */}
          <a
            href="#tasks"
            onClick={(e) => {
              e.preventDefault();
              setActiveView('tasks');
            }}
            className="text-lg font-bold tracking-tight text-slate-900 dark:text-slate-100 whitespace-nowrap shrink-0"
          >
            SprintLedger
          </a>

          {/* Zone 2: Concise single-line text nav links */}
          <nav
            aria-label="Primary navigation"
            className="hidden md:flex lg:hidden items-center gap-4 text-sm font-medium"
          >
            {navItems.map((item) => {
              const active = activeView === item.id;
              return (
                <a
                  key={item.id}
                  href={`#${item.id}`}
                  onClick={(e) => {
                    e.preventDefault();
                    setActiveView(item.id);
                  }}
                  className={`py-1 transition-colors whitespace-nowrap shrink-0 border-b-2 ${
                    active
                      ? 'text-slate-900 dark:text-slate-100 border-blue-700 dark:border-blue-500'
                      : 'text-slate-600 dark:text-slate-400 border-transparent hover:text-slate-900 dark:hover:text-slate-200'
                  }`}
                >
                  {item.label}
                </a>
              );
            })}
          </nav>

          {/* Zone 3: 1 primary CTA */}
          <div className="flex items-center shrink-0">
            <button
              type="button"
              onClick={triggerNewTask}
              className="h-10 px-4 rounded-lg bg-blue-700 hover:bg-blue-800 text-white text-sm font-medium inline-flex items-center gap-2 transition-colors whitespace-nowrap shrink-0"
            >
              <Plus className="w-4 h-4" />
              <span>New Task</span>
            </button>
          </div>
        </div>
      </header>

      {/* Workspace Body: Sidebar + Main Viewport */}
      <div className="flex-1 max-w-[1440px] w-full mx-auto flex">
        {/* Desktop Sidebar */}
        <aside className="hidden lg:flex w-64 shrink-0 flex-col justify-between border-r border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 p-5">
          <div className="space-y-1">
            {navItems.map(({ id, label, Icon }) => {
              const active = activeView === id;
              return (
                <button
                  key={id}
                  type="button"
                  onClick={() => setActiveView(id)}
                  className={`w-full h-10 px-3 rounded-lg text-sm font-medium inline-flex items-center gap-3 transition-colors whitespace-nowrap ${
                    active
                      ? 'bg-slate-100 dark:bg-slate-800 text-slate-900 dark:text-slate-100'
                      : 'text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800/50 hover:text-slate-900 dark:hover:text-slate-200'
                  }`}
                >
                  <Icon className="w-4 h-4 shrink-0" />
                  <span>{label}</span>
                </button>
              );
            })}
          </div>

          <div className="pt-5 border-t border-slate-200 dark:border-slate-800 space-y-4">
            <div>
              <div className="text-sm font-semibold text-slate-900 dark:text-slate-100 truncate">
                {session.user.name}
              </div>
              <div className="text-xs text-slate-500 dark:text-slate-400 truncate">
                {session.user.email}
              </div>
              <div className="mt-1 text-xs text-slate-600 dark:text-slate-300">
                Role: {session.user.role === 'admin' ? 'Administrator' : 'Contributor'}
              </div>
              <div className="mt-1 font-mono text-[11px] text-slate-500 dark:text-slate-400 tabular-nums">
                Token exp: {new Date(session.expiresAt).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}
              </div>
            </div>

            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={handleManualRefresh}
                disabled={refreshingToken}
                title="Rotate refresh token and renew JWT"
                className="flex-1 h-9 px-2.5 rounded-lg border border-slate-200 dark:border-slate-700 text-xs font-medium text-slate-700 dark:text-slate-300 inline-flex items-center justify-center gap-1.5 hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors whitespace-nowrap"
              >
                <RefreshCw className={`w-3.5 h-3.5 ${refreshingToken ? 'animate-spin' : ''}`} />
                <span>Renew</span>
              </button>
              <button
                type="button"
                onClick={() => setDarkMode((d) => !d)}
                aria-label={darkMode ? 'Switch to light theme' : 'Switch to dark theme'}
                className="h-9 w-9 rounded-lg border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-300 inline-flex items-center justify-center hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors shrink-0"
              >
                {darkMode ? <Sun className="w-4 h-4" /> : <Moon className="w-4 h-4" />}
              </button>
            </div>

            <button
              type="button"
              onClick={handleLogout}
              className="w-full h-9 px-3 rounded-lg border border-slate-200 dark:border-slate-700 text-xs font-medium text-slate-700 dark:text-slate-300 inline-flex items-center justify-center gap-2 hover:bg-red-50 hover:text-red-700 hover:border-red-200 dark:hover:bg-red-950/40 dark:hover:text-red-300 dark:hover:border-red-900 transition-colors"
            >
              <LogOut className="w-3.5 h-3.5" />
              <span>Sign Out</span>
            </button>
          </div>
        </aside>

        {/* Main Content Viewport */}
        <main className="flex-1 min-w-0 p-4 sm:p-6 lg:p-8 space-y-6">
          {authStartupError && <div role="alert" className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-300">{authStartupError}</div>}
          {/* Mobile / Tablet compact navigation & account strip */}
          <div className="lg:hidden flex flex-wrap items-center justify-between gap-3 pb-4 border-b border-slate-200 dark:border-slate-800">
            <div className="flex md:hidden flex-wrap items-center gap-1 p-1 bg-slate-100 dark:bg-slate-800 rounded-lg">
              {navItems.map((item) => (
                <button
                  key={item.id}
                  type="button"
                  onClick={() => setActiveView(item.id)}
                  className={`px-3 py-1.5 text-xs font-medium rounded-md whitespace-nowrap ${
                    activeView === item.id
                      ? 'bg-white dark:bg-slate-900 text-slate-900 dark:text-slate-100 shadow-xs'
                      : 'text-slate-600 dark:text-slate-400'
                  }`}
                >
                  {item.label}
                </button>
              ))}
            </div>

            <div className="min-w-0 flex flex-wrap items-center justify-end gap-2 text-xs text-slate-600 dark:text-slate-400">
              <span className="max-w-32 truncate">{session.user.name}</span>
              <span aria-hidden="true">·</span>
              <button
                type="button"
                onClick={() => setDarkMode((d) => !d)}
                className="underline hover:text-slate-900 dark:hover:text-slate-100"
              >
                {darkMode ? 'Light' : 'Dark'}
              </button>
              <span aria-hidden="true">·</span>
              <button
                type="button"
                onClick={handleLogout}
                className="underline hover:text-red-700 dark:hover:text-red-400"
              >
                Sign Out
              </button>
            </div>
          </div>

          {activeView === 'tasks' && (
            <div className="space-y-6">
              <div>
                <h1 className="text-2xl font-bold tracking-tight text-slate-900 dark:text-slate-100">
                  {session.user.role === 'admin' ? 'All Workspace Tasks' : 'My Tasks'}
                </h1>
                <p className="mt-1 text-sm text-slate-600 dark:text-slate-400">
                  {session.user.role === 'admin'
                    ? 'Administrator scope active — inspect, assign, update, or remove tasks across all contributors.'
                    : 'Contributor scope active — create, filter, and manage your assigned tasks.'}
                </p>
              </div>
              <TaskBoard currentUser={session.user} openCreateSignal={openCreateSignal} />
            </div>
          )}

          {activeView === 'admin' && session.user.role === 'admin' && <AdminPanel />}
        </main>
      </div>
    </div>
  );
}
