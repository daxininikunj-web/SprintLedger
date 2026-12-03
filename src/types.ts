export type RoleName = 'admin' | 'user';
export type TaskStatus = 'todo' | 'in-progress' | 'done';
export type TaskPriority = 'low' | 'medium' | 'high' | 'urgent';

export interface AuthUser {
  id: number;
  name: string;
  email: string;
  role: RoleName;
}

export interface AuthSession {
  user: AuthUser;
  accessToken: string;
  refreshToken: string;
  expiresAt: string;
}

export interface Task {
  id: number;
  title: string;
  description: string;
  status: TaskStatus;
  priority: TaskPriority;
  due_date: string | null;
  user_id: number;
  created_at: string;
  updated_at: string;
  owner_name: string;
  owner_email: string;
  owner_role: RoleName;
}

export interface TaskPagination {
  page: number;
  limit: number;
  total: number;
  totalPages: number;
}

export interface TaskSummary {
  total: number;
  todo: number;
  inProgress: number;
  done: number;
  overdue: number;
}

export interface TasksResponse {
  tasks: Task[];
  pagination: TaskPagination;
  summary: TaskSummary;
}

export interface AdminUserSummary {
  id: number;
  name: string;
  email: string;
  role: RoleName;
  created_at: string;
  total_tasks: number;
  todo_count: number;
  in_progress_count: number;
  done_count: number;
}

export interface AuditLogEntry {
  id: number;
  action: string;
  target_type: string;
  target_id: number | null;
  details: string;
  created_at: string;
  actor_name: string;
  actor_email: string;
}

