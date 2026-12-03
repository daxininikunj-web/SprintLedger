import dotenv from 'dotenv';
dotenv.config();

import express from 'express';
import path from 'node:path';
import { createServer as createViteServer } from 'vite';
import { db, LIVE_SQLITE_SCHEMA } from './server/db.ts';
import {
  type AuthenticatedRequest,
  hashPassword,
  hashRefreshToken,
  issueRefreshToken,
  requireAdmin,
  requireAuth,
  signAccessToken,
  timingSafeEqualStrings,
  verifyPassword,
} from './server/auth.ts';
import { parseNaturalLanguageTask, suggestTaskImprovements } from './server/ai.ts';

const PORT = 3000;

const VALID_STATUSES = new Set(['todo', 'in-progress', 'done']);
const VALID_PRIORITIES = new Set(['low', 'medium', 'high', 'urgent']);

function isValidEmail(email: string): boolean {
  return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
}

function isValidIsoDate(value: string): boolean {
  return /^\d{4}-\d{2}-\d{2}$/.test(value);
}

function recordAuditLog(
  actorUserId: number,
  action: string,
  targetType: string,
  targetId: number | null,
  details: string
): void {
  db.prepare(
    'INSERT INTO audit_logs (actor_user_id, action, target_type, target_id, details) VALUES (?, ?, ?, ?, ?)'
  ).run(actorUserId, action, targetType, targetId, details);
}

async function startServer(): Promise<void> {
  const app = express();
  app.use(express.json({ limit: '1mb' }));

  // Health endpoint
  app.get('/api/health', (_req, res) => {
    res.json({ ok: true, timestamp: new Date().toISOString() });
  });

  // Bootstrap status: check whether an admin account exists yet and whether ADMIN_PASSCODE is configured
  app.get('/api/auth/bootstrap-status', (_req, res) => {
    const adminRow = db
      .prepare(
        `SELECT COUNT(*) AS count
         FROM users u
         INNER JOIN roles r ON r.id = u.role_id
         WHERE r.name = 'admin'`
      )
      .get() as { count: number };

    const configuredPasscode = (process.env.ADMIN_PASSCODE || '').trim();
    res.json({
      hasAdmin: adminRow.count > 0,
      passcodeConfigured: configuredPasscode.length > 0,
    });
  });

  // One-time / passcode-gated admin setup
  app.post('/api/auth/setup-admin', (req, res) => {
    const { name, email, password, passcode } = req.body ?? {};
    const cleanName = typeof name === 'string' ? name.trim() : '';
    const cleanEmail = typeof email === 'string' ? email.trim().toLowerCase() : '';
    const rawPassword = typeof password === 'string' ? password : '';
    const rawPasscode = typeof passcode === 'string' ? passcode : '';

    if (cleanName.length < 2 || cleanName.length > 80) {
      res.status(400).json({ error: 'Name must be between 2 and 80 characters.' });
      return;
    }
    if (!isValidEmail(cleanEmail)) {
      res.status(400).json({ error: 'Please provide a valid email address.' });
      return;
    }
    if (rawPassword.length < 8) {
      res.status(400).json({ error: 'Password must be at least 8 characters long.' });
      return;
    }

    const configuredPasscode = (process.env.ADMIN_PASSCODE || '').trim();
    const adminCountRow = db
      .prepare(
        `SELECT COUNT(*) AS count
         FROM users u
         INNER JOIN roles r ON r.id = u.role_id
         WHERE r.name = 'admin'`
      )
      .get() as { count: number };

    if (configuredPasscode.length > 0) {
      if (!rawPasscode || !timingSafeEqualStrings(rawPasscode, configuredPasscode)) {
        res.status(403).json({ error: 'Invalid admin setup passcode.' });
        return;
      }
    } else if (adminCountRow.count > 0) {
      res.status(403).json({
        error: 'Initial admin account has already been claimed. Sign in as admin or configure ADMIN_PASSCODE.',
      });
      return;
    }

    const existing = db.prepare('SELECT id FROM users WHERE email = ?').get(cleanEmail) as
      | { id: number }
      | undefined;
    if (existing) {
      res.status(409).json({ error: 'An account with this email already exists.' });
      return;
    }

    const adminRole = db.prepare("SELECT id FROM roles WHERE name = 'admin'").get() as { id: number };
    const passwordHash = hashPassword(rawPassword);

    const insertResult = db
      .prepare('INSERT INTO users (name, email, password_hash, role_id) VALUES (?, ?, ?, ?)')
      .run(cleanName, cleanEmail, passwordHash, adminRole.id);

    const userId = Number(insertResult.lastInsertRowid);
    const authUser = { id: userId, name: cleanName, email: cleanEmail, role: 'admin' as const };
    const access = signAccessToken(authUser);
    const refresh = issueRefreshToken(userId);

    recordAuditLog(userId, 'ADMIN_BOOTSTRAP', 'user', userId, `Initialized admin account (${cleanEmail})`);

    res.status(201).json({
      user: authUser,
      accessToken: access.token,
      expiresIn: access.expiresIn,
      expiresAt: access.expiresAt,
      refreshToken: refresh.refreshToken,
    });
  });

  // Public user registration (always creates standard 'user' role)
  app.post('/api/auth/register', (req, res) => {
    const { name, email, password } = req.body ?? {};
    const cleanName = typeof name === 'string' ? name.trim() : '';
    const cleanEmail = typeof email === 'string' ? email.trim().toLowerCase() : '';
    const rawPassword = typeof password === 'string' ? password : '';

    if (cleanName.length < 2 || cleanName.length > 80) {
      res.status(400).json({ error: 'Name must be between 2 and 80 characters.' });
      return;
    }
    if (!isValidEmail(cleanEmail)) {
      res.status(400).json({ error: 'Please provide a valid email address.' });
      return;
    }
    if (rawPassword.length < 8) {
      res.status(400).json({ error: 'Password must be at least 8 characters long.' });
      return;
    }

    const existing = db.prepare('SELECT id FROM users WHERE email = ?').get(cleanEmail) as
      | { id: number }
      | undefined;
    if (existing) {
      res.status(409).json({ error: 'An account with this email already exists.' });
      return;
    }

    const userRole = db.prepare("SELECT id FROM roles WHERE name = 'user'").get() as { id: number };
    const passwordHash = hashPassword(rawPassword);

    const result = db
      .prepare('INSERT INTO users (name, email, password_hash, role_id) VALUES (?, ?, ?, ?)')
      .run(cleanName, cleanEmail, passwordHash, userRole.id);

    const userId = Number(result.lastInsertRowid);
    const authUser = { id: userId, name: cleanName, email: cleanEmail, role: 'user' as const };
    const access = signAccessToken(authUser);
    const refresh = issueRefreshToken(userId);

    res.status(201).json({
      user: authUser,
      accessToken: access.token,
      expiresIn: access.expiresIn,
      expiresAt: access.expiresAt,
      refreshToken: refresh.refreshToken,
    });
  });

  // Login
  app.post('/api/auth/login', (req, res) => {
    const { email, password } = req.body ?? {};
    const cleanEmail = typeof email === 'string' ? email.trim().toLowerCase() : '';
    const rawPassword = typeof password === 'string' ? password : '';

    if (!cleanEmail || !rawPassword) {
      res.status(400).json({ error: 'Email and password are required.' });
      return;
    }

    const row = db
      .prepare(
        `SELECT u.id, u.name, u.email, u.password_hash, r.name AS role
         FROM users u
         INNER JOIN roles r ON r.id = u.role_id
         WHERE u.email = ?`
      )
      .get(cleanEmail) as
      | { id: number; name: string; email: string; password_hash: string; role: 'admin' | 'user' }
      | undefined;

    if (!row || !verifyPassword(rawPassword, row.password_hash)) {
      res.status(401).json({ error: 'Invalid email or password.' });
      return;
    }

    const authUser = {
      id: row.id,
      name: row.name,
      email: row.email,
      role: row.role,
    };
    const access = signAccessToken(authUser);
    const refresh = issueRefreshToken(row.id);

    res.json({
      user: authUser,
      accessToken: access.token,
      expiresIn: access.expiresIn,
      expiresAt: access.expiresAt,
      refreshToken: refresh.refreshToken,
    });
  });

  // Refresh access token (rotates refresh token)
  app.post('/api/auth/refresh', (req, res) => {
    const { refreshToken } = req.body ?? {};
    if (typeof refreshToken !== 'string' || !refreshToken.trim()) {
      res.status(400).json({ error: 'Refresh token is required.' });
      return;
    }

    const tokenHash = hashRefreshToken(refreshToken.trim());
    const stored = db
      .prepare(
        `SELECT rt.id, rt.user_id, rt.expires_at, rt.revoked_at,
                u.name, u.email, r.name AS role
         FROM refresh_tokens rt
         INNER JOIN users u ON u.id = rt.user_id
         INNER JOIN roles r ON r.id = u.role_id
         WHERE rt.token_hash = ?`
      )
      .get(tokenHash) as
      | {
          id: number;
          user_id: number;
          expires_at: string;
          revoked_at: string | null;
          name: string;
          email: string;
          role: 'admin' | 'user';
        }
      | undefined;

    if (!stored || stored.revoked_at !== null || new Date(stored.expires_at) <= new Date()) {
      res.status(401).json({ error: 'Refresh token is invalid or expired. Please sign in again.' });
      return;
    }

    // Revoke old token (rotation)
    db.prepare("UPDATE refresh_tokens SET revoked_at = datetime('now') WHERE id = ?").run(stored.id);

    const authUser = {
      id: stored.user_id,
      name: stored.name,
      email: stored.email,
      role: stored.role,
    };
    const access = signAccessToken(authUser);
    const nextRefresh = issueRefreshToken(stored.user_id);

    res.json({
      user: authUser,
      accessToken: access.token,
      expiresIn: access.expiresIn,
      expiresAt: access.expiresAt,
      refreshToken: nextRefresh.refreshToken,
    });
  });

  // Logout (revoke refresh token)
  app.post('/api/auth/logout', (req, res) => {
    const { refreshToken } = req.body ?? {};
    if (typeof refreshToken === 'string' && refreshToken.trim()) {
      const tokenHash = hashRefreshToken(refreshToken.trim());
      db.prepare("UPDATE refresh_tokens SET revoked_at = datetime('now') WHERE token_hash = ?").run(
        tokenHash
      );
    }
    res.json({ ok: true });
  });

  // Current authenticated user
  app.get('/api/auth/me', requireAuth, (req: AuthenticatedRequest, res) => {
    res.json({ user: req.authUser });
  });

  // List tasks with status/priority/search/owner filtering & pagination (RBAC enforced)
  app.get('/api/tasks', requireAuth, (req: AuthenticatedRequest, res) => {
    const authUser = req.authUser!;
    const status = typeof req.query.status === 'string' ? req.query.status : 'all';
    const priority = typeof req.query.priority === 'string' ? req.query.priority : 'all';
    const search = typeof req.query.search === 'string' ? req.query.search.trim() : '';
    const ownerIdParam = typeof req.query.ownerId === 'string' ? req.query.ownerId : 'all';

    const page = Math.max(1, Number.parseInt(String(req.query.page || '1'), 10) || 1);
    const limit = Math.min(50, Math.max(1, Number.parseInt(String(req.query.limit || '8'), 10) || 8));
    const offset = (page - 1) * limit;

    const conditions: string[] = [];
    const params: (string | number)[] = [];

    if (authUser.role !== 'admin') {
      conditions.push('t.user_id = ?');
      params.push(authUser.id);
    } else if (ownerIdParam !== 'all' && /^\d+$/.test(ownerIdParam)) {
      conditions.push('t.user_id = ?');
      params.push(Number.parseInt(ownerIdParam, 10));
    }

    if (status !== 'all') {
      if (!VALID_STATUSES.has(status)) {
        res.status(400).json({ error: 'Invalid status filter.' });
        return;
      }
      conditions.push('t.status = ?');
      params.push(status);
    }

    if (priority !== 'all') {
      if (!VALID_PRIORITIES.has(priority)) {
        res.status(400).json({ error: 'Invalid priority filter.' });
        return;
      }
      conditions.push('t.priority = ?');
      params.push(priority);
    }

    if (search.length > 0) {
      conditions.push('(t.title LIKE ? OR t.description LIKE ?)');
      const pattern = `%${search}%`;
      params.push(pattern, pattern);
    }

    const whereClause = conditions.length > 0 ? `WHERE ${conditions.join(' AND ')}` : '';

    const countRow = db
      .prepare(`SELECT COUNT(*) AS total FROM tasks t ${whereClause}`)
      .get(...params) as { total: number };

    const tasks = db
      .prepare(
        `SELECT t.id, t.title, t.description, t.status, t.priority, t.due_date,
                t.user_id, t.created_at, t.updated_at,
                u.name AS owner_name, u.email AS owner_email, r.name AS owner_role
         FROM tasks t
         INNER JOIN users u ON u.id = t.user_id
         INNER JOIN roles r ON r.id = u.role_id
         ${whereClause}
         ORDER BY
           CASE t.status WHEN 'in-progress' THEN 1 WHEN 'todo' THEN 2 ELSE 3 END,
           CASE WHEN t.due_date IS NULL THEN 1 ELSE 0 END,
           t.due_date ASC,
           t.id DESC
         LIMIT ? OFFSET ?`
      )
      .all(...params, limit, offset);

    // Summary counts scoped by RBAC (user sees own summary, admin sees all or selected owner)
    const summaryConditions: string[] = [];
    const summaryParams: (string | number)[] = [];
    if (authUser.role !== 'admin') {
      summaryConditions.push('user_id = ?');
      summaryParams.push(authUser.id);
    } else if (ownerIdParam !== 'all' && /^\d+$/.test(ownerIdParam)) {
      summaryConditions.push('user_id = ?');
      summaryParams.push(Number.parseInt(ownerIdParam, 10));
    }
    const summaryWhere = summaryConditions.length > 0 ? `WHERE ${summaryConditions.join(' AND ')}` : '';
    const today = new Date().toISOString().slice(0, 10);

    const summary = db
      .prepare(
        `SELECT
           COUNT(*) AS total,
           SUM(CASE WHEN status = 'todo' THEN 1 ELSE 0 END) AS todo,
           SUM(CASE WHEN status = 'in-progress' THEN 1 ELSE 0 END) AS inProgress,
           SUM(CASE WHEN status = 'done' THEN 1 ELSE 0 END) AS done,
           SUM(CASE WHEN status != 'done' AND due_date IS NOT NULL AND due_date < ? THEN 1 ELSE 0 END) AS overdue
         FROM tasks
         ${summaryWhere}`
      )
      .get(today, ...summaryParams) as {
      total: number;
      todo: number | null;
      inProgress: number | null;
      done: number | null;
      overdue: number | null;
    };

    res.json({
      tasks,
      pagination: {
        page,
        limit,
        total: countRow.total,
        totalPages: Math.max(1, Math.ceil(countRow.total / limit)),
      },
      summary: {
        total: summary.total || 0,
        todo: summary.todo || 0,
        inProgress: summary.inProgress || 0,
        done: summary.done || 0,
        overdue: summary.overdue || 0,
      },
    });
  });

  // Create task
  app.post('/api/tasks', requireAuth, (req: AuthenticatedRequest, res) => {
    const authUser = req.authUser!;
    const { title, description, status, priority, due_date, user_id } = req.body ?? {};

    const cleanTitle = typeof title === 'string' ? title.trim() : '';
    const cleanDescription = typeof description === 'string' ? description.trim() : '';
    const cleanStatus = typeof status === 'string' ? status : 'todo';
    const cleanPriority = typeof priority === 'string' ? priority : 'medium';
    const cleanDueDate =
      typeof due_date === 'string' && due_date.trim() !== '' ? due_date.trim() : null;

    if (cleanTitle.length < 2 || cleanTitle.length > 160) {
      res.status(400).json({ error: 'Task title must be between 2 and 160 characters.' });
      return;
    }
    if (cleanDescription.length > 4000) {
      res.status(400).json({ error: 'Description cannot exceed 4000 characters.' });
      return;
    }
    if (!VALID_STATUSES.has(cleanStatus)) {
      res.status(400).json({ error: 'Status must be todo, in-progress, or done.' });
      return;
    }
    if (!VALID_PRIORITIES.has(cleanPriority)) {
      res.status(400).json({ error: 'Priority must be low, medium, high, or urgent.' });
      return;
    }
    if (cleanDueDate !== null && !isValidIsoDate(cleanDueDate)) {
      res.status(400).json({ error: 'Due date must be formatted as YYYY-MM-DD.' });
      return;
    }

    let targetOwnerId = authUser.id;
    if (user_id !== undefined && user_id !== null && Number(user_id) !== authUser.id) {
      if (authUser.role !== 'admin') {
        res.status(403).json({ error: 'Forbidden. Only admins can assign tasks to other users.' });
        return;
      }
      const ownerRow = db.prepare('SELECT id FROM users WHERE id = ?').get(Number(user_id)) as
        | { id: number }
        | undefined;
      if (!ownerRow) {
        res.status(400).json({ error: 'Assigned owner user_id does not exist.' });
        return;
      }
      targetOwnerId = ownerRow.id;
    }

    const result = db
      .prepare(
        `INSERT INTO tasks (title, description, status, priority, due_date, user_id)
         VALUES (?, ?, ?, ?, ?, ?)`
      )
      .run(cleanTitle, cleanDescription, cleanStatus, cleanPriority, cleanDueDate, targetOwnerId);

    const newTaskId = Number(result.lastInsertRowid);
    if (authUser.role === 'admin' && targetOwnerId !== authUser.id) {
      recordAuditLog(
        authUser.id,
        'ASSIGN_TASK',
        'task',
        newTaskId,
        `Created task "${cleanTitle}" assigned to user #${targetOwnerId}`
      );
    }

    const created = db
      .prepare(
        `SELECT t.id, t.title, t.description, t.status, t.priority, t.due_date,
                t.user_id, t.created_at, t.updated_at,
                u.name AS owner_name, u.email AS owner_email, r.name AS owner_role
         FROM tasks t
         INNER JOIN users u ON u.id = t.user_id
         INNER JOIN roles r ON r.id = u.role_id
         WHERE t.id = ?`
      )
      .get(newTaskId);

    res.status(201).json({ task: created });
  });

  // Update task
  app.patch('/api/tasks/:id', requireAuth, (req: AuthenticatedRequest, res) => {
    const authUser = req.authUser!;
    const taskId = Number.parseInt(req.params.id, 10);
    if (!Number.isInteger(taskId) || taskId <= 0) {
      res.status(400).json({ error: 'Invalid task ID.' });
      return;
    }

    const existing = db.prepare('SELECT * FROM tasks WHERE id = ?').get(taskId) as
      | {
          id: number;
          title: string;
          description: string;
          status: string;
          priority: string;
          due_date: string | null;
          user_id: number;
        }
      | undefined;

    if (!existing) {
      res.status(404).json({ error: 'Task not found.' });
      return;
    }

    if (authUser.role !== 'admin' && existing.user_id !== authUser.id) {
      res.status(403).json({ error: 'Forbidden. You can only modify your own tasks.' });
      return;
    }

    const { title, description, status, priority, due_date, user_id } = req.body ?? {};
    const nextTitle = title !== undefined ? String(title).trim() : existing.title;
    const nextDescription =
      description !== undefined ? String(description).trim() : existing.description;
    const nextStatus = status !== undefined ? String(status) : existing.status;
    const nextPriority = priority !== undefined ? String(priority) : existing.priority;
    const nextDueDate =
      due_date !== undefined
        ? typeof due_date === 'string' && due_date.trim() !== ''
          ? due_date.trim()
          : null
        : existing.due_date;

    if (nextTitle.length < 2 || nextTitle.length > 160) {
      res.status(400).json({ error: 'Task title must be between 2 and 160 characters.' });
      return;
    }
    if (nextDescription.length > 4000) {
      res.status(400).json({ error: 'Description cannot exceed 4000 characters.' });
      return;
    }
    if (!VALID_STATUSES.has(nextStatus)) {
      res.status(400).json({ error: 'Status must be todo, in-progress, or done.' });
      return;
    }
    if (!VALID_PRIORITIES.has(nextPriority)) {
      res.status(400).json({ error: 'Priority must be low, medium, high, or urgent.' });
      return;
    }
    if (nextDueDate !== null && !isValidIsoDate(nextDueDate)) {
      res.status(400).json({ error: 'Due date must be formatted as YYYY-MM-DD.' });
      return;
    }

    let nextOwnerId = existing.user_id;
    if (user_id !== undefined && Number(user_id) !== existing.user_id) {
      if (authUser.role !== 'admin') {
        res.status(403).json({ error: 'Forbidden. Only admins can reassign task ownership.' });
        return;
      }
      const ownerRow = db.prepare('SELECT id FROM users WHERE id = ?').get(Number(user_id)) as
        | { id: number }
        | undefined;
      if (!ownerRow) {
        res.status(400).json({ error: 'Target owner user_id does not exist.' });
        return;
      }
      nextOwnerId = ownerRow.id;
    }

    db.prepare(
      `UPDATE tasks
       SET title = ?, description = ?, status = ?, priority = ?, due_date = ?, user_id = ?,
           updated_at = datetime('now')
       WHERE id = ?`
    ).run(nextTitle, nextDescription, nextStatus, nextPriority, nextDueDate, nextOwnerId, taskId);

    if (authUser.role === 'admin' && existing.user_id !== authUser.id) {
      recordAuditLog(
        authUser.id,
        'ADMIN_UPDATE_TASK',
        'task',
        taskId,
        `Updated task #${taskId} ("${nextTitle}") owned by user #${existing.user_id}`
      );
    }

    const updated = db
      .prepare(
        `SELECT t.id, t.title, t.description, t.status, t.priority, t.due_date,
                t.user_id, t.created_at, t.updated_at,
                u.name AS owner_name, u.email AS owner_email, r.name AS owner_role
         FROM tasks t
         INNER JOIN users u ON u.id = t.user_id
         INNER JOIN roles r ON r.id = u.role_id
         WHERE t.id = ?`
      )
      .get(taskId);

    res.json({ task: updated });
  });

  // Delete task
  app.delete('/api/tasks/:id', requireAuth, (req: AuthenticatedRequest, res) => {
    const authUser = req.authUser!;
    const taskId = Number.parseInt(req.params.id, 10);
    if (!Number.isInteger(taskId) || taskId <= 0) {
      res.status(400).json({ error: 'Invalid task ID.' });
      return;
    }

    const existing = db.prepare('SELECT id, title, user_id FROM tasks WHERE id = ?').get(taskId) as
      | { id: number; title: string; user_id: number }
      | undefined;

    if (!existing) {
      res.status(404).json({ error: 'Task not found.' });
      return;
    }

    if (authUser.role !== 'admin' && existing.user_id !== authUser.id) {
      res.status(403).json({ error: 'Forbidden. You can only delete your own tasks.' });
      return;
    }

    db.prepare('DELETE FROM tasks WHERE id = ?').run(taskId);

    if (authUser.role === 'admin') {
      recordAuditLog(
        authUser.id,
        'ADMIN_DELETE_TASK',
        'task',
        taskId,
        `Deleted task #${taskId} ("${existing.title}") originally owned by user #${existing.user_id}`
      );
    }

    res.json({ deleted: true, id: taskId });
  });

  // Populate realistic engineering sample sprint tasks for current user
  app.post('/api/tasks/seed', requireAuth, (req: AuthenticatedRequest, res) => {
    const authUser = req.authUser!;
    const addDays = (days: number): string => {
      const d = new Date();
      d.setDate(d.getDate() + days);
      return d.toISOString().slice(0, 10);
    };

    const samples = [
      {
        title: 'Add composite index on tasks(user_id, status, due_date)',
        description:
          'Verify EXPLAIN output eliminates filesort on paginated user task queries and reduces scanned rows below 20.',
        status: 'done',
        priority: 'high',
        due_date: addDays(-1),
      },
      {
        title: 'Implement JWT refresh token rotation & logout revocation',
        description:
          'Store SHA-256 refresh token hashes in database, rotate on /api/auth/refresh, and enforce 15-minute access TTL.',
        status: 'in-progress',
        priority: 'urgent',
        due_date: addDays(1),
      },
      {
        title: 'Build server-side input validation for Task PATCH endpoint',
        description:
          'Validate enum values for status/priority, ISO date formatting, and strict ownership checks returning HTTP 403.',
        status: 'in-progress',
        priority: 'high',
        due_date: addDays(2),
      },
      {
        title: 'Containerize PHP-FPM, Nginx, and MySQL 8 via Docker Compose',
        description:
          'Configure healthchecks, .env variable injection, and persistent MySQL volume without hardcoded credentials.',
        status: 'todo',
        priority: 'medium',
        due_date: addDays(4),
      },
      {
        title: 'Audit admin action logging coverage across mutations',
        description:
          'Ensure cross-user task reassignment, updates, and deletions write immutable records to audit_logs.',
        status: 'todo',
        priority: 'medium',
        due_date: addDays(6),
      },
      {
        title: 'Document AWS ECS + RDS deployment and Secrets Manager',
        description:
          'Outline VPC subnet isolation, RDS parameter groups, and GitHub Actions OIDC pipeline.',
        status: 'todo',
        priority: 'low',
        due_date: addDays(9),
      },
    ];

    const stmt = db.prepare(
      `INSERT INTO tasks (title, description, status, priority, due_date, user_id)
       VALUES (?, ?, ?, ?, ?, ?)`
    );
    for (const item of samples) {
      stmt.run(item.title, item.description, item.status, item.priority, item.due_date, authUser.id);
    }

    res.status(201).json({ inserted: samples.length });
  });

  // Admin: list users with aggregated task counts
  app.get('/api/admin/users', requireAuth, requireAdmin, (_req, res) => {
    const users = db
      .prepare(
        `SELECT u.id, u.name, u.email, r.name AS role, u.created_at,
                COUNT(t.id) AS total_tasks,
                SUM(CASE WHEN t.status = 'todo' THEN 1 ELSE 0 END) AS todo_count,
                SUM(CASE WHEN t.status = 'in-progress' THEN 1 ELSE 0 END) AS in_progress_count,
                SUM(CASE WHEN t.status = 'done' THEN 1 ELSE 0 END) AS done_count
         FROM users u
         INNER JOIN roles r ON r.id = u.role_id
         LEFT JOIN tasks t ON t.user_id = u.id
         GROUP BY u.id, u.name, u.email, r.name, u.created_at
         ORDER BY u.id ASC`
      )
      .all();

    res.json({ users });
  });

  // Admin: view audit logs
  app.get('/api/admin/audit-logs', requireAuth, requireAdmin, (req, res) => {
    const limit = Math.min(100, Math.max(1, Number.parseInt(String(req.query.limit || '30'), 10) || 30));
    const logs = db
      .prepare(
        `SELECT a.id, a.action, a.target_type, a.target_id, a.details, a.created_at,
                u.name AS actor_name, u.email AS actor_email
         FROM audit_logs a
         INNER JOIN users u ON u.id = a.actor_user_id
         ORDER BY a.id DESC
         LIMIT ?`
      )
      .all(limit);

    res.json({ logs });
  });

  // Database Lab: live schema inspection & safe pre-defined EXPLAIN QUERY PLAN runner
  app.get('/api/db/overview', requireAuth, (req: AuthenticatedRequest, res) => {
    const authUser = req.authUser!;
    const indexes = db
      .prepare(
        `SELECT name, tbl_name AS table_name, sql
         FROM sqlite_master
         WHERE type = 'index' AND name NOT LIKE 'sqlite_autoindex%'
         ORDER BY tbl_name, name`
      )
      .all();

    const tableCounts = {
      roles: (db.prepare('SELECT COUNT(*) AS c FROM roles').get() as { c: number }).c,
      users: (db.prepare('SELECT COUNT(*) AS c FROM users').get() as { c: number }).c,
      tasks: (db.prepare('SELECT COUNT(*) AS c FROM tasks').get() as { c: number }).c,
      refresh_tokens: (db.prepare('SELECT COUNT(*) AS c FROM refresh_tokens').get() as { c: number }).c,
      audit_logs: (db.prepare('SELECT COUNT(*) AS c FROM audit_logs').get() as { c: number }).c,
    };

    res.json({
      schema: LIVE_SQLITE_SCHEMA.trim(),
      indexes,
      tableCounts,
      currentUserId: authUser.id,
    });
  });

  app.post('/api/db/explain', requireAuth, (req: AuthenticatedRequest, res) => {
    const authUser = req.authUser!;
    const { queryKey, statusFilter } = req.body ?? {};
    const status = VALID_STATUSES.has(String(statusFilter)) ? String(statusFilter) : 'in-progress';

    if (queryKey === 'user_tasks_by_status') {
      const sql = `SELECT id, title, status, priority, due_date
FROM tasks
WHERE user_id = ? AND status = ?
ORDER BY due_date ASC
LIMIT 20 OFFSET 0`;
      const t0 = performance.now();
      const rows = db.prepare(sql).all(authUser.id, status);
      const durationMs = Number((performance.now() - t0).toFixed(3));
      const plan = db.prepare(`EXPLAIN QUERY PLAN ${sql}`).all(authUser.id, status);

      res.json({
        title: "User's tasks filtered by status with composite index",
        sql,
        params: [authUser.id, status],
        durationMs,
        rowCount: rows.length,
        rows: rows.slice(0, 8),
        plan,
      });
      return;
    }

    if (queryKey === 'admin_tasks_with_owner') {
      if (authUser.role !== 'admin') {
        res.status(403).json({ error: 'Only admins can run the cross-user task join benchmark.' });
        return;
      }
      const sql = `SELECT t.id, t.title, t.status, t.priority, t.due_date,
       u.name AS owner_name, u.email AS owner_email, r.name AS role_name
FROM tasks t
INNER JOIN users u ON u.id = t.user_id
INNER JOIN roles r ON r.id = u.role_id
WHERE t.status = ?
ORDER BY t.priority DESC, t.due_date ASC
LIMIT 25`;
      const t0 = performance.now();
      const rows = db.prepare(sql).all(status);
      const durationMs = Number((performance.now() - t0).toFixed(3));
      const plan = db.prepare(`EXPLAIN QUERY PLAN ${sql}`).all(status);

      res.json({
        title: "Admin view: all users' tasks joined with owner & role",
        sql,
        params: [status],
        durationMs,
        rowCount: rows.length,
        rows: rows.slice(0, 8),
        plan,
      });
      return;
    }

    if (queryKey === 'task_counts_per_user') {
      if (authUser.role !== 'admin') {
        res.status(403).json({ error: 'Only admins can run cross-user aggregation benchmarks.' });
        return;
      }
      const sql = `SELECT u.id AS user_id, u.name, r.name AS role,
       COUNT(t.id) AS total_tasks,
       SUM(CASE WHEN t.status = 'todo' THEN 1 ELSE 0 END) AS todo_count,
       SUM(CASE WHEN t.status = 'in-progress' THEN 1 ELSE 0 END) AS in_progress_count,
       SUM(CASE WHEN t.status = 'done' THEN 1 ELSE 0 END) AS done_count
FROM users u
INNER JOIN roles r ON r.id = u.role_id
LEFT JOIN tasks t ON t.user_id = u.id
GROUP BY u.id, u.name, r.name
ORDER BY total_tasks DESC`;
      const t0 = performance.now();
      const rows = db.prepare(sql).all();
      const durationMs = Number((performance.now() - t0).toFixed(3));
      const plan = db.prepare(`EXPLAIN QUERY PLAN ${sql}`).all();

      res.json({
        title: 'Task counts per user grouped by status',
        sql,
        params: [],
        durationMs,
        rowCount: rows.length,
        rows: rows.slice(0, 8),
        plan,
      });
      return;
    }

    res.status(400).json({ error: 'Unknown queryKey.' });
  });

  // Task 7: AI-powered natural language task parser & auto-suggestion via Gemini 4 Hydrogen
  app.post('/api/ai/parse-task', requireAuth, async (req, res) => {
    const { naturalText } = req.body ?? {};
    const text = typeof naturalText === 'string' ? naturalText.trim() : '';
    if (text.length < 4 || text.length > 1000) {
      res.status(400).json({ error: 'Please enter between 4 and 1000 characters describing the task.' });
      return;
    }

    try {
      const todayIso = new Date().toISOString().slice(0, 10);
      const result = await parseNaturalLanguageTask(text, todayIso);
      res.json(result);
    } catch (error) {
      const message = error instanceof Error ? error.message : 'Failed to parse task with Gemini API.';
      res.status(502).json({ error: message });
    }
  });

  app.post('/api/ai/suggest-task', requireAuth, async (req, res) => {
    const { title, description } = req.body ?? {};
    const cleanTitle = typeof title === 'string' ? title.trim() : '';
    const cleanDesc = typeof description === 'string' ? description.trim() : '';
    if (cleanTitle.length < 2) {
      res.status(400).json({ error: 'Provide a task title before requesting AI suggestions.' });
      return;
    }

    try {
      const result = await suggestTaskImprovements(cleanTitle, cleanDesc);
      res.json(result);
    } catch (error) {
      const message = error instanceof Error ? error.message : 'Failed to generate AI suggestions.';
      res.status(502).json({ error: message });
    }
  });

  // Vite dev middleware or production static assets
  if (process.env.NODE_ENV !== 'production') {
    const vite = await createViteServer({
      server: { middlewareMode: true },
      appType: 'spa',
    });
    app.use(vite.middlewares);
  } else {
    const distDir = path.resolve(process.cwd(), 'dist');
    app.use(express.static(distDir));
    app.get('*', (_req, res) => {
      res.sendFile(path.join(distDir, 'index.html'));
    });
  }

  app.listen(PORT, '0.0.0.0', () => {
    console.log(`SprintLedger server listening on http://0.0.0.0:${PORT}`);
  });
}

startServer().catch((err) => {
  console.error('Failed to start server:', err);
  process.exit(1);
});
