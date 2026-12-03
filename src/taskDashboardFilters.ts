export type DashboardCard = 'all' | 'in-progress' | 'completed' | 'overdue';

export interface DashboardTaskFilters {
  status: string;
  overdue: boolean;
  ownerId: string;
  page: number;
}

export function activeDashboardCard(filters: DashboardTaskFilters): DashboardCard | null {
  if (filters.overdue) return 'overdue';
  if (filters.status === 'in-progress') return 'in-progress';
  if (filters.status === 'done') return 'completed';
  if (filters.status === 'all' && filters.ownerId === 'all') return 'all';
  return null;
}

/** Select a dashboard card, or toggle an active filtered card back to all tasks. */
export function selectDashboardCard(
  filters: DashboardTaskFilters,
  card: DashboardCard,
): DashboardTaskFilters {
  if (card !== 'all' && activeDashboardCard(filters) === card) {
    return { status: 'all', overdue: false, ownerId: 'all', page: 1 };
  }

  switch (card) {
    case 'all':
      return { status: 'all', overdue: false, ownerId: 'all', page: 1 };
    case 'in-progress':
      return { ...filters, status: 'in-progress', overdue: false, page: 1 };
    case 'completed':
      return { ...filters, status: 'done', overdue: false, page: 1 };
    case 'overdue':
      return { ...filters, status: 'all', overdue: true, page: 1 };
  }
}

/** Choosing a status tab clears the separate overdue condition. */
export function selectStatusFilter(
  filters: DashboardTaskFilters,
  status: string,
): DashboardTaskFilters {
  return { ...filters, status, overdue: false, page: 1 };
}
