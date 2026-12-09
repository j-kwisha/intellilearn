import test from 'node:test';
import assert from 'node:assert/strict';
import { shouldProcessDashboardRisk } from '../src/services/dashboardRisk.js';

test('dashboard never estimates risk for a student who is not assessed yet', () => {
  assert.equal(shouldProcessDashboardRisk({
    status: 'not_assessed',
    at_risk: null,
    metrics: { quiz_avg: 0, submission_rate: 0, missed_tasks: 4 },
  }), false);
});

test('dashboard respects a confirmed safe result', () => {
  assert.equal(shouldProcessDashboardRisk({ status: 'assessed', at_risk: false }), false);
});

test('dashboard displays confirmed risk and permits fallback only for assessed unavailable results', () => {
  assert.equal(shouldProcessDashboardRisk({ status: 'assessed', at_risk: true }), true);
  assert.equal(shouldProcessDashboardRisk({ status: 'assessed', at_risk: null }), true);
});
