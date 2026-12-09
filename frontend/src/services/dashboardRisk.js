export function shouldProcessDashboardRisk(result) {
  return result?.status === 'assessed' && result.at_risk !== false;
}
