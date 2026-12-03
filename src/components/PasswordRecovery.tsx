import React, { useEffect, useState } from 'react';
import { ArrowLeft, ArrowRight, AlertCircle, CheckCircle2, Lock, Mail } from 'lucide-react';
import { ApiError, api } from '../api/client';

interface PasswordRecoveryProps {
  onBackToSignIn: () => void;
}

const fieldClassName = 'w-full h-10 px-3.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-950 text-sm text-slate-900 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-blue-600/30 focus:border-blue-600';
const buttonClassName = 'w-full h-10 px-4 rounded-lg bg-blue-700 hover:bg-blue-800 disabled:opacity-60 text-white text-sm font-medium inline-flex items-center justify-center gap-2 transition-colors';

function RecoveryCard({ title, children, onBackToSignIn }: PasswordRecoveryProps & { title: string; children: React.ReactNode }) {
  return (
    <div className="min-h-screen bg-slate-50 dark:bg-slate-950 flex flex-col justify-center py-12 px-4 sm:px-6 lg:px-8">
      <div className="max-w-5xl w-full mx-auto grid grid-cols-1 lg:grid-cols-12 gap-10 lg:gap-14 items-stretch">
        <div className="lg:col-span-6 flex flex-col justify-between py-2">
          <div>
            <div className="text-sm font-semibold tracking-tight text-blue-700 dark:text-blue-400">SprintLedger Workspace</div>
            <h1 className="mt-4 text-3xl sm:text-4xl font-bold tracking-tight text-slate-900 dark:text-slate-100 [text-wrap:balance]">Your team's work, organized and on track.</h1>
            <p className="mt-4 text-base leading-relaxed text-slate-600 dark:text-slate-400 max-w-xl">Keep projects moving, manage everyday tasks, and stay on top of deadlines — all from one simple workspace.</p>
          </div>
          <div className="mt-10 border-t border-slate-200 dark:border-slate-800 pt-8 space-y-6">
            <div><h2 className="text-sm font-semibold text-slate-900 dark:text-slate-100">Manage all your tasks</h2><p className="mt-1 text-sm text-slate-600 dark:text-slate-400">Create, update, and organize tasks in one place. Keep descriptions, priorities, and due dates together.</p></div>
            <div><h2 className="text-sm font-semibold text-slate-900 dark:text-slate-100">Know what needs attention</h2><p className="mt-1 text-sm text-slate-600 dark:text-slate-400">See what's pending, what's in progress, and what's completed. Focus on the work that matters most.</p></div>
            <div><h2 className="text-sm font-semibold text-slate-900 dark:text-slate-100">Keep team responsibilities clear</h2><p className="mt-1 text-sm text-slate-600 dark:text-slate-400">Assign ownership and give each team member the right level of access to manage their work.</p></div>
            <p className="text-sm font-semibold text-slate-900 dark:text-slate-100">One workspace. Clear priorities. Better teamwork.</p>
          </div>
        </div>
        <div className="lg:col-span-6 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl p-6 sm:p-8 flex flex-col justify-center">
          <h2 className="text-xl font-semibold text-slate-900 dark:text-slate-100">{title}</h2>
          {children}
          <button type="button" onClick={onBackToSignIn} className="mt-6 pt-5 border-t border-slate-200 dark:border-slate-800 text-sm font-medium text-blue-700 hover:text-blue-800 dark:text-blue-400 inline-flex items-center gap-2">
            <ArrowLeft className="w-4 h-4" /> Back to Sign In
          </button>
        </div>
      </div>
    </div>
  );
}

export function ForgotPasswordPage({ onBackToSignIn }: PasswordRecoveryProps) {
  const [email, setEmail] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [sent, setSent] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const submit = async (event: React.FormEvent) => {
    event.preventDefault();
    setError(null);
    setSubmitting(true);
    try {
      await api.requestPasswordReset(email.trim());
      setSent(true);
    } catch (caught) {
      setError(caught instanceof ApiError ? caught.message : 'Unable to contact the password recovery service.');
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <RecoveryCard title="Reset your password" onBackToSignIn={onBackToSignIn}>
      <p className="mt-2 text-sm text-slate-600 dark:text-slate-400">Enter your account email. If it matches an account, reset instructions will be sent.</p>
      {sent ? (
        <div role="status" className="mt-6 rounded-lg border border-green-200 dark:border-green-900/60 bg-green-50 dark:bg-green-950/40 p-4 text-sm text-green-800 dark:text-green-300 flex gap-2">
          <CheckCircle2 className="w-4 h-4 mt-0.5 shrink-0" /> If an account matches that email, reset instructions will be sent.
        </div>
      ) : (
        <form onSubmit={submit} className="mt-6 space-y-4">
          {error && <div role="alert" className="rounded-lg border border-red-200 dark:border-red-900/60 bg-red-50 dark:bg-red-950/40 p-3 text-sm text-red-700 dark:text-red-300 flex gap-2"><AlertCircle className="w-4 h-4 mt-0.5 shrink-0" />{error}</div>}
          <div>
            <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1.5" htmlFor="recovery-email">Email Address</label>
            <div className="relative"><Mail className="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" /><input id="recovery-email" type="email" required maxLength={190} autoComplete="email" value={email} onChange={(event) => setEmail(event.target.value)} className={`${fieldClassName} pl-10`} /></div>
          </div>
          <button type="submit" disabled={submitting} className={buttonClassName}>{submitting ? 'Sending request...' : 'Send Reset Link'}{!submitting && <ArrowRight className="w-4 h-4" />}</button>
        </form>
      )}
    </RecoveryCard>
  );
}

export function ResetPasswordPage({ onBackToSignIn }: PasswordRecoveryProps) {
  const [token, setToken] = useState<string | null>(null);
  const [checking, setChecking] = useState(true);
  const [valid, setValid] = useState(false);
  const [password, setPassword] = useState('');
  const [confirmation, setConfirmation] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [complete, setComplete] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    const parsedToken = new URLSearchParams(window.location.hash.slice(1)).get('token');
    window.history.replaceState({}, document.title, window.location.pathname + window.location.search);
    if (!parsedToken) {
      setChecking(false);
      return;
    }
    setToken(parsedToken);
    api.validatePasswordReset(parsedToken)
      .then((result) => setValid(result.valid))
      .catch(() => setValid(false))
      .finally(() => setChecking(false));
  }, []);

  const submit = async (event: React.FormEvent) => {
    event.preventDefault();
    setError(null);
    if (password.length < 8) {
      setError('Password must be at least 8 characters long.');
      return;
    }
    if (password !== confirmation) {
      setError('The passwords do not match.');
      return;
    }
    if (!token) return;
    setSubmitting(true);
    try {
      await api.confirmPasswordReset(token, password);
      setComplete(true);
      setValid(false);
      setPassword('');
      setConfirmation('');
      setToken(null);
    } catch (caught) {
      setValid(false);
      setToken(null);
      setError(caught instanceof ApiError ? caught.message : 'Unable to reset the password. Please request a new link.');
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <RecoveryCard title="Choose a new password" onBackToSignIn={onBackToSignIn}>
      {checking ? (
        <p role="status" className="mt-4 text-sm text-slate-600 dark:text-slate-400">Checking your reset link...</p>
      ) : complete ? (
        <div role="status" className="mt-6 rounded-lg border border-green-200 dark:border-green-900/60 bg-green-50 dark:bg-green-950/40 p-4 text-sm text-green-800 dark:text-green-300 flex gap-2"><CheckCircle2 className="w-4 h-4 mt-0.5 shrink-0" />Your password has been changed. Please sign in with your new password.</div>
      ) : !valid ? (
        <div role="alert" className="mt-6 rounded-lg border border-amber-200 dark:border-amber-900/60 bg-amber-50 dark:bg-amber-950/40 p-4 text-sm text-amber-800 dark:text-amber-300">{error ?? 'This reset link is invalid, expired, or already used. Request a new link to continue.'}</div>
      ) : (
        <form onSubmit={submit} className="mt-6 space-y-4">
          {error && <div role="alert" className="rounded-lg border border-red-200 dark:border-red-900/60 bg-red-50 dark:bg-red-950/40 p-3 text-sm text-red-700 dark:text-red-300 flex gap-2"><AlertCircle className="w-4 h-4 mt-0.5 shrink-0" />{error}</div>}
          <div>
            <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1.5" htmlFor="new-password">New Password</label>
            <div className="relative"><Lock className="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" /><input id="new-password" type="password" required minLength={8} maxLength={4096} autoComplete="new-password" value={password} onChange={(event) => setPassword(event.target.value)} className={`${fieldClassName} pl-10`} /></div>
          </div>
          <div>
            <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1.5" htmlFor="confirm-password">Confirm New Password</label>
            <div className="relative"><Lock className="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" /><input id="confirm-password" type="password" required minLength={8} maxLength={4096} autoComplete="new-password" value={confirmation} onChange={(event) => setConfirmation(event.target.value)} className={`${fieldClassName} pl-10`} /></div>
          </div>
          <button type="submit" disabled={submitting} className={buttonClassName}>{submitting ? 'Updating password...' : 'Update Password'}{!submitting && <ArrowRight className="w-4 h-4" />}</button>
        </form>
      )}
    </RecoveryCard>
  );
}
