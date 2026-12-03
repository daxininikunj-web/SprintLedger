import React, { useState } from 'react';
import { ArrowRight, Lock, Mail, User, AlertCircle } from 'lucide-react';
import { api, ApiError } from '../api/client';
import type { AuthSession } from '../types';

interface AuthScreenProps {
  onAuthenticated: (session: AuthSession) => void;
  onForgotPassword: () => void;
  notice?: string | null;
  onRetryLogout?: () => void;
  retryingLogout?: boolean;
}

type AuthTab = 'login' | 'register';

export function AuthScreen({
  onAuthenticated,
  onForgotPassword,
  notice,
  onRetryLogout,
  retryingLogout = false,
}: AuthScreenProps) {
  const [tab, setTab] = useState<AuthTab>('login');
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);

    const cleanEmail = email.trim();
    if (!cleanEmail || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(cleanEmail)) {
      setError('Enter a valid email address.');
      return;
    }
    if (password.length < (tab === 'login' ? 1 : 8)) {
      setError(
        tab === 'login'
          ? 'Enter your password.'
          : 'Password must be at least 8 characters long.'
      );
      return;
    }
    if (tab === 'register' && name.trim().length < 2) {
      setError('Full name must be at least 2 characters.');
      return;
    }

    setSubmitting(true);
    try {
      let session: AuthSession;
      if (tab === 'login') {
        session = await api.login({ email: cleanEmail, password });
      } else {
        session = await api.register({ name: name.trim(), email: cleanEmail, password });
      }
      onAuthenticated(session);
    } catch (err) {
      if (err instanceof ApiError) {
        setError(err.message);
      } else {
        setError('Unable to reach authentication server.');
      }
    } finally {
      setSubmitting(false);
    }
  };

  const switchTab = (next: AuthTab) => {
    setTab(next);
    setError(null);
  };

  return (
    <div className="min-h-screen bg-slate-50 dark:bg-slate-950 flex flex-col justify-center py-12 px-4 sm:px-6 lg:px-8">
      <div className="max-w-5xl w-full mx-auto grid grid-cols-1 lg:grid-cols-12 gap-10 lg:gap-14 items-stretch">
        {/* Left editorial overview */}
        <div className="lg:col-span-6 flex flex-col justify-between py-2">
          <div>
            <div className="text-sm font-semibold tracking-tight text-blue-700 dark:text-blue-400">
              SprintLedger Workspace
            </div>
            <h1 className="mt-4 text-3xl sm:text-4xl font-bold tracking-tight text-slate-900 dark:text-slate-100 [text-wrap:balance]">
              Your team's work, organized and on track.
            </h1>
            <p className="mt-4 text-base leading-relaxed text-slate-600 dark:text-slate-400 max-w-xl">
              Keep projects moving, manage everyday tasks, and stay on top of deadlines — all from
              one simple workspace.
            </p>
          </div>

          <div className="mt-10 border-t border-slate-200 dark:border-slate-800 pt-8 space-y-6">
            <div>
              <h2 className="text-sm font-semibold text-slate-900 dark:text-slate-100">
                Manage all your tasks
              </h2>
              <p className="mt-1 text-sm text-slate-600 dark:text-slate-400">
                Create, update, and organize tasks in one place. Keep descriptions, priorities, and
                due dates together.
              </p>
            </div>
            <div>
              <h2 className="text-sm font-semibold text-slate-900 dark:text-slate-100">
                Know what needs attention
              </h2>
              <p className="mt-1 text-sm text-slate-600 dark:text-slate-400">
                See what's pending, what's in progress, and what's completed. Focus on the work that
                matters most.
              </p>
            </div>
            <div>
              <h2 className="text-sm font-semibold text-slate-900 dark:text-slate-100">
                Keep team responsibilities clear
              </h2>
              <p className="mt-1 text-sm text-slate-600 dark:text-slate-400">
                Assign ownership and give each team member the right level of access to manage their
                work.
              </p>
            </div>
            <p className="text-sm font-semibold text-slate-900 dark:text-slate-100">
              One workspace. Clear priorities. Better teamwork.
            </p>
          </div>
        </div>

        {/* Right auth card */}
        <div className="lg:col-span-6 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl p-6 sm:p-8 flex flex-col justify-center">
              <div
                role="tablist"
                aria-label="Authentication mode"
                className="flex items-center gap-1 p-1 bg-slate-100 dark:bg-slate-800 rounded-lg"
              >
                <button
                  type="button"
                  role="tab"
                  aria-selected={tab === 'login'}
                  onClick={() => switchTab('login')}
                  className={`flex-1 py-2 px-3 text-xs sm:text-sm font-medium rounded-md transition-colors whitespace-nowrap ${
                    tab === 'login'
                      ? 'bg-white dark:bg-slate-900 text-slate-900 dark:text-slate-100 shadow-xs'
                      : 'text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-slate-200'
                  }`}
                >
                  Sign In
                </button>
                <button
                  type="button"
                  role="tab"
                  aria-selected={tab === 'register'}
                  onClick={() => switchTab('register')}
                  className={`flex-1 py-2 px-3 text-xs sm:text-sm font-medium rounded-md transition-colors whitespace-nowrap ${
                    tab === 'register'
                      ? 'bg-white dark:bg-slate-900 text-slate-900 dark:text-slate-100 shadow-xs'
                      : 'text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-slate-200'
                  }`}
                >
                  Create Account
                </button>
              </div>

              <div className="mt-6">
                <h2 className="text-xl font-semibold text-slate-900 dark:text-slate-100">
                  {tab === 'login' ? 'Sign in to your workspace' : 'Register contributor account'}
                </h2>
                <p className="mt-1 text-sm text-slate-600 dark:text-slate-400">
                  {tab === 'login'
                    ? 'Enter your credentials to sign in.'
                    : 'New registrations start with standard contributor permissions.'}
                </p>
              </div>

              {notice && (
                <div role="alert" className="mt-4 rounded-lg border border-amber-200 dark:border-amber-900/60 bg-amber-50 dark:bg-amber-950/40 p-3 text-sm text-amber-800 dark:text-amber-300">
                  <p>{notice}</p>
                  {onRetryLogout && (
                    <button type="button" onClick={onRetryLogout} disabled={retryingLogout} className="mt-2 underline disabled:opacity-60">
                      {retryingLogout ? 'Retrying sign out...' : 'Retry sign out'}
                    </button>
                  )}
                </div>
              )}

              {error && (
                <div
                  role="alert"
                  className="mt-4 flex items-start gap-2.5 p-3 rounded-lg border border-red-200 dark:border-red-900/60 bg-red-50 dark:bg-red-950/40 text-sm text-red-700 dark:text-red-300"
                >
                  <AlertCircle className="w-4 h-4 mt-0.5 shrink-0" />
                  <span>{error}</span>
                </div>
              )}

              <form onSubmit={handleSubmit} className="mt-6 space-y-4">
                {tab === 'register' && (
                  <div>
                    <label
                      htmlFor="auth-name"
                      className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1.5"
                    >
                      Full Name
                    </label>
                    <div className="relative">
                      <User className="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                      <input
                        id="auth-name"
                        type="text"
                        required
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        placeholder="Aarav Mehta"
                        className="w-full h-10 pl-10 pr-3.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-950 text-sm text-slate-900 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-blue-600/30 focus:border-blue-600"
                      />
                    </div>
                  </div>
                )}

                <div>
                  <label
                    htmlFor="auth-email"
                    className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1.5"
                  >
                    Email Address
                  </label>
                  <div className="relative">
                    <Mail className="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                    <input
                      id="auth-email"
                      type="email"
                      required
                      value={email}
                      onChange={(e) => setEmail(e.target.value)}
                      placeholder="engineer@company.com"
                      className="w-full h-10 pl-10 pr-3.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-950 text-sm text-slate-900 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-blue-600/30 focus:border-blue-600"
                    />
                  </div>
                </div>

                <div>
                  <label
                    htmlFor="auth-password"
                    className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1.5"
                  >
                    Password
                  </label>
                  <div className="relative">
                    <Lock className="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                    <input
                      id="auth-password"
                      type="password"
                      required
                      minLength={tab === 'login' ? 1 : 8}
                      value={password}
                      onChange={(e) => setPassword(e.target.value)}
                      placeholder={tab === 'login' ? 'Enter password' : 'Minimum 8 characters'}
                      className="w-full h-10 pl-10 pr-3.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-950 text-sm text-slate-900 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-blue-600/30 focus:border-blue-600"
                    />
                  </div>
                </div>

                {tab === 'login' && (
                  <div className="text-right -mt-1">
                    <button type="button" onClick={onForgotPassword} className="text-sm font-medium text-blue-700 hover:text-blue-800 dark:text-blue-400">
                      Forgot password?
                    </button>
                  </div>
                )}

                <button
                  type="submit"
                  disabled={submitting}
                  className="w-full h-10 px-4 rounded-lg bg-blue-700 hover:bg-blue-800 disabled:opacity-60 text-white text-sm font-medium inline-flex items-center justify-center gap-2 transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600"
                >
                  <span>
                    {submitting
                      ? 'Authenticating...'
                      : tab === 'login'
                      ? 'Sign In'
                      : 'Create Contributor Account'}
                  </span>
                  {!submitting && <ArrowRight className="w-4 h-4" />}
                </button>
              </form>

              <div className="mt-6 pt-5 border-t border-slate-200 dark:border-slate-800 text-xs text-slate-500 dark:text-slate-400">
                Access tokens stay in memory. A protected HttpOnly refresh cookie restores your
                session after a reload.
              </div>
        </div>
      </div>
    </div>
  );
}
