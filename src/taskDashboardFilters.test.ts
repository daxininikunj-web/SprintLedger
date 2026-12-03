import assert from 'node:assert/strict';
import test from 'node:test';
import {
  activeDashboardCard,
  selectDashboardCard,
  selectStatusFilter,
} from './taskDashboardFilters.ts';

test('dashboard card selection maps to the expected task filters', () => {
  const initial = { status: 'all', overdue: false, ownerId: 'all', page: 3 };
  assert.deepEqual(selectDashboardCard(initial, 'in-progress'), {
    status: 'in-progress', overdue: false, ownerId: 'all', page: 1,
  });
  assert.deepEqual(selectDashboardCard(initial, 'completed'), {
    status: 'done', overdue: false, ownerId: 'all', page: 1,
  });
  assert.deepEqual(selectDashboardCard(initial, 'overdue'), {
    status: 'all', overdue: true, ownerId: 'all', page: 1,
  });
});

test('clicking the active filtered card returns to all tasks', () => {
  assert.deepEqual(selectDashboardCard(
    { status: 'in-progress', overdue: false, ownerId: 'all', page: 4 },
    'in-progress',
  ), { status: 'all', overdue: false, ownerId: 'all', page: 1 });
  assert.deepEqual(selectDashboardCard(
    { status: 'all', overdue: true, ownerId: 'all', page: 4 },
    'overdue',
  ), { status: 'all', overdue: false, ownerId: 'all', page: 1 });
});

test('all tasks clears owner, status, and overdue filters and remains selected', () => {
  const all = selectDashboardCard(
    { status: 'done', overdue: false, ownerId: '42', page: 4 },
    'all',
  );
  assert.deepEqual(all, { status: 'all', overdue: false, ownerId: 'all', page: 1 });
  assert.equal(activeDashboardCard(all), 'all');
});

test('status tabs clear overdue while preserving the owner selection', () => {
  assert.deepEqual(selectStatusFilter(
    { status: 'all', overdue: true, ownerId: '42', page: 3 },
    'todo',
  ), { status: 'todo', overdue: false, ownerId: '42', page: 1 });
});
