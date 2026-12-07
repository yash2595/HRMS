import { useQuery } from '@tanstack/react-query';
import { api, ApiError } from './api';
import { DesktopPresencePanel } from './DesktopPresencePanel';

type DashboardData = { data?: { sections?: Record<string, { status?: string; data?: unknown; endpoint?: string }> } };

const sections = [
  ['Attendance', 'attendance_today'], ['Current session', 'current_work_state'], ['Breaks', 'break_summary'],
  ['Attendance trend', 'attendance_trend'], ['Work activity', 'activity_summary'], ['Projects', 'projects'],
  ['Task timer', 'task_time'], ['Daily TCR', 'tcr'], ['Work summaries', 'work_summaries'],
  ['Leave balance', 'leave_balances'], ['Pending requests', 'pending_requests'], ['Notifications', 'notifications'],
  ['WFH requests', 'wfh_requests'], ['Overtime', 'overtime_requests'], ['Official duty', 'official_duty_requests'],
  ['Desktop presence', 'desktop_presence'], ['Approved overtime', 'approved_overtime'],
] as const;

function printable(value: unknown): string {
  if (value === null || value === undefined) return 'No data returned';
  if (typeof value !== 'object') return String(value);
  return Object.entries(value as Record<string, unknown>).map(([key, item]) => `${key.replaceAll('_', ' ')}: ${typeof item === 'object' ? JSON.stringify(item) : String(item ?? '—')}`).join(' · ');
}

export function EmployeeWorkspaceDashboard() {
  const query = useQuery({ queryKey: ['workspace-dashboard', 'Employee'], queryFn: () => api<DashboardData>('/api/v1/dashboard'), refetchInterval: 15000, refetchIntervalInBackground: false });
  return <div className="employee-live-dashboard">
    {query.isPending && <p role="status">Loading your authorized workspace data…</p>}
    {query.isError && <p role="alert" className="status error">{query.error instanceof ApiError && query.error.status === 403 ? 'Your account is not authorized for this workspace.' : 'Dashboard data is unavailable. Retry to load current records.'}</p>}
    {query.isError && <button className="secondary-button" onClick={() => void query.refetch()}>Retry</button>}
    {query.data && sections.map(([title, key]) => {
      const section = query.data.data?.sections?.[key];
      if (key === 'desktop_presence') return <DesktopPresencePanel key={key} enabled={section?.status === 'ready'} />;
      return <section className="glass-card employee-live-card" key={key}><h2>{title}</h2>
        {!section || section.status !== 'ready' ? <p className="status">This data is unavailable for the current account or backend contract.</p>
          : <p>{printable(section.data)}</p>}</section>;
    })}
  </div>;
}
