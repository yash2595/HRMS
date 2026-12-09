import { useQuery } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { api, apiBlob, ApiError } from './api';

type AdminTab = 'records' | 'reconciliation' | 'login_logout' | 'desktop' | 'exceptions' | 'overrides' | 'profile';

interface AttendanceRow {
  attendance_day_id: number | null;
  work_date: string;
  employee_id: number;
  employee_number: string;
  full_name: string;
  department_name: string | null;
  designation_name: string | null;
  status: string;
  work_mode: string | null;
  check_in_ist: string | null;
  check_out_ist: string | null;
  worked_minutes: number;
  break_minutes: number;
  biometric_status: string;
  system_session_status: string;
  tcr_status: string;
  system_status: string;
  final_status: string | null;
  override_reason: string | null;
  open_exceptions_count: number;
  resolved_exceptions_count: number;
}

interface RecordsResponse {
  data: AttendanceRow[];
  summary?: Record<string, number>;
  meta?: { current_page: number; per_page: number; total: number; last_page: number };
}

function todayIst(): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
}

function formatDurationSeconds(sec: number): string {
  const s = Math.max(0, Math.floor(sec));
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  return `${h}h ${m}m`;
}

export function AdminAttendancePanel() {
  const [searchParams, setSearchParams] = useSearchParams();
  const initialTab = (searchParams.get('tab') as AdminTab | null) ?? 'records';
  const [tab, setTab] = useState<AdminTab>(initialTab);
  const [from, setFrom] = useState(() => searchParams.get('from') ?? todayIst());
  const [to, setTo] = useState(() => searchParams.get('to') ?? todayIst());
  const [statusFilter, setStatusFilter] = useState(() => searchParams.get('status') ?? '');
  const [workModeFilter, setWorkModeFilter] = useState('');
  const [search, setSearch] = useState('');
  const [sortBy, setSortBy] = useState('work_date');
  const [sortDir, setSortDir] = useState<'asc' | 'desc'>('desc');
  const [page, setPage] = useState(1);
  const [selectedEmployeeId, setSelectedEmployeeId] = useState<number>(() => Number(searchParams.get('employee_id') ?? 0));
  const [profileMonth, setProfileMonth] = useState(() => new Date().getMonth() + 1);
  const [profileYear, setProfileYear] = useState(() => new Date().getFullYear());
  const [exportNotice, setExportNotice] = useState<string | null>(null);

  useEffect(() => {
    const urlTab = searchParams.get('tab') as AdminTab | null;
    if (urlTab && ['records', 'reconciliation', 'login_logout', 'desktop', 'exceptions', 'overrides', 'profile'].includes(urlTab)) {
      setTab(urlTab);
    }
    const urlStatus = searchParams.get('status');
    if (urlStatus !== null) setStatusFilter(urlStatus);
    const urlFrom = searchParams.get('from');
    if (urlFrom) setFrom(urlFrom);
    const urlTo = searchParams.get('to');
    if (urlTo) setTo(urlTo);
  }, [searchParams]);

  const switchTab = (next: AdminTab) => {
    setTab(next);
    setPage(1);
    const nextParams = new URLSearchParams(searchParams);
    nextParams.set('tab', next);
    setSearchParams(nextParams, { replace: true });
  };

  const buildFilterQuery = (extra: Record<string, string | number> = {}): string => {
    const q = new URLSearchParams();
    q.set('from', from);
    q.set('to', to);
    if (statusFilter) q.set('status', statusFilter);
    if (workModeFilter) q.set('work_mode', workModeFilter);
    if (search.trim()) q.set('search', search.trim());
    q.set('sort_by', sortBy);
    q.set('sort_dir', sortDir);
    q.set('page', String(page));
    q.set('per_page', '25');
    for (const [k, v] of Object.entries(extra)) q.set(k, String(v));
    return q.toString();
  };

  const recordsQuery = useQuery({
    queryKey: ['admin-att-records', from, to, statusFilter, workModeFilter, search, sortBy, sortDir, page],
    queryFn: () => api<RecordsResponse>(`/api/v1/attendance/admin/records?${buildFilterQuery()}`),
    enabled: tab === 'records',
  });

  const reconciliationQuery = useQuery({
    queryKey: ['admin-att-recon', from, to, search, page],
    queryFn: () => api<RecordsResponse>(`/api/v1/attendance/admin/reconciliation?${buildFilterQuery()}`),
    enabled: tab === 'reconciliation',
  });

  const loginLogoutQuery = useQuery({
    queryKey: ['admin-att-logins', from, to, workModeFilter, search, page],
    queryFn: () => api<{ data: Array<Record<string, unknown>>; meta?: { total: number } }>(`/api/v1/attendance/admin/login-logout?${buildFilterQuery()}`),
    enabled: tab === 'login_logout',
  });

  const blockedQuery = useQuery({
    queryKey: ['admin-att-blocked', from, to],
    queryFn: () => api<{ data: Array<Record<string, unknown>> }>(`/api/v1/attendance/system-work/blocked-attempts?from=${from}&to=${to}&per_page=50`),
    enabled: tab === 'desktop',
  });

  const heartbeatLossQuery = useQuery({
    queryKey: ['admin-att-hb-loss', from, to],
    queryFn: () => api<{ data: Array<Record<string, unknown>> }>(`/api/v1/attendance/system-work/heartbeat-loss-closures?from=${from}&to=${to}&per_page=50`),
    enabled: tab === 'desktop',
  });

  const invalidCheckinsQuery = useQuery({
    queryKey: ['admin-att-invalid-ci', from, to],
    queryFn: () => api<{ data: { count: number; items: Array<Record<string, unknown>> } }>(`/api/v1/attendance/system-work/invalid-checkins?from=${from}&to=${to}&per_page=50`),
    enabled: tab === 'desktop',
  });

  const exceptionsQuery = useQuery({
    queryKey: ['admin-att-exceptions', from, to],
    queryFn: () => api<{ data: { exceptions: Array<Record<string, unknown>>; missing_tcr: Array<Record<string, unknown>>; pending_tcr: Array<Record<string, unknown>> } }>(`/api/v1/attendance/admin/exceptions?from=${from}&to=${to}`),
    enabled: tab === 'exceptions',
  });

  const overridesQuery = useQuery({
    queryKey: ['admin-att-overrides', from, to, page],
    queryFn: () => api<{ data: Array<Record<string, unknown>> }>(`/api/v1/attendance/admin/overrides?from=${from}&to=${to}&page=${page}`),
    enabled: tab === 'overrides',
  });

  const profileQuery = useQuery({
    queryKey: ['admin-att-profile', selectedEmployeeId, profileYear, profileMonth],
    queryFn: () => api<{ data: { employee: { id: number; employee_number: string; full_name: string }; totals: Record<string, number>; calendar: AttendanceRow[]; timeline: Array<{ at_ist: string; type: string; detail: string }> } }>(`/api/v1/attendance/admin/employees/${selectedEmployeeId}/profile?year=${profileYear}&month=${profileMonth}`),
    enabled: tab === 'profile' && selectedEmployeeId > 0,
  });

  const downloadCsv = async (endpoint: string, filename: string) => {
    setExportNotice(null);
    try {
      const blob = await apiBlob(endpoint);
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = filename;
      a.click();
      URL.revokeObjectURL(url);
      setExportNotice(`Downloaded ${filename}`);
    } catch (err) {
      setExportNotice(err instanceof ApiError ? err.message : 'Export failed.');
    }
  };

  const openProfile = (employeeId: number) => {
    setSelectedEmployeeId(employeeId);
    switchTab('profile');
  };

  return (
    <section className="glass-card" style={{ marginBottom: 20 }}>
      <div style={{ display: 'flex', flexWrap: 'wrap', justifyContent: 'space-between', alignItems: 'center', gap: 12, marginBottom: 14 }}>
        <div>
          <h2 style={{ margin: 0 }}>Organization Attendance Visibility</h2>
          <p className="status" style={{ margin: '4px 0 0' }}>Org-wide attendance, 3-source reconciliation, desktop enforcement, exceptions, and employee profiles.</p>
        </div>
        <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6 }}>
          {([
            ['records', 'Org Attendance'],
            ['reconciliation', '3-Source Reconciliation'],
            ['login_logout', 'Login / Logout'],
            ['desktop', 'Desktop Enforcement'],
            ['exceptions', 'Exceptions & TCR'],
            ['overrides', 'Override History'],
            ['profile', 'Employee Profile'],
          ] as Array<[AdminTab, string]>).map(([id, label]) => (
            <button
              key={id}
              type="button"
              className={tab === id ? 'primary-button' : 'secondary-button'}
              onClick={() => switchTab(id)}
            >
              {label}
            </button>
          ))}
        </div>
      </div>

      {/* Shared filter bar */}
      <div style={{ display: 'flex', flexWrap: 'wrap', gap: 10, alignItems: 'end', marginBottom: 14 }}>
        <label>From <input type="date" value={from} onChange={(e) => { setFrom(e.target.value); setPage(1); }} /></label>
        <label>To <input type="date" value={to} onChange={(e) => { setTo(e.target.value); setPage(1); }} /></label>
        {tab === 'records' && (
          <>
            <label>Status
              <select value={statusFilter} onChange={(e) => { setStatusFilter(e.target.value); setPage(1); }}>
                <option value="">All statuses</option>
                {['Present', 'Absent', 'On Leave', 'WFH', 'On Duty', 'Half-day', 'Holiday', 'Weekend'].map((s) => <option key={s} value={s}>{s}</option>)}
              </select>
            </label>
            <label>Work mode
              <select value={workModeFilter} onChange={(e) => { setWorkModeFilter(e.target.value); setPage(1); }}>
                <option value="">All modes</option>
                <option value="office">Office</option>
                <option value="remote">Remote (WFH)</option>
                <option value="field">Field (On Duty)</option>
              </select>
            </label>
            <label>Sort
              <select value={`${sortBy}:${sortDir}`} onChange={(e) => { const [b, d] = e.target.value.split(':'); setSortBy(b); setSortDir(d as 'asc' | 'desc'); }}>
                <option value="work_date:desc">Date (Newest)</option>
                <option value="work_date:asc">Date (Oldest)</option>
                <option value="employee_name:asc">Employee (A-Z)</option>
                <option value="status:asc">Status</option>
                <option value="department:asc">Department</option>
              </select>
            </label>
          </>
        )}
        <label>Search <input type="search" placeholder="Name or EMP ID" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} /></label>
        {tab === 'records' && (
          <button type="button" className="secondary-button" onClick={() => void downloadCsv(`/api/v1/attendance/admin/records?${buildFilterQuery({ format: 'csv' })}`, `attendance-${from}-to-${to}.csv`)}>
            Export CSV
          </button>
        )}
      </div>
      {exportNotice && <p className="status">{exportNotice}</p>}

      {tab === 'records' && (
        <div>
          {recordsQuery.isError && <p className="status error">Failed to load attendance records. <button type="button" onClick={() => void recordsQuery.refetch()}>Retry</button></p>}
          {recordsQuery.isPending && <p className="status">Loading attendance records...</p>}
          {recordsQuery.data && (
            <>
              {recordsQuery.data.summary && (
                <div style={{ display: 'flex', flexWrap: 'wrap', gap: 10, marginBottom: 12 }}>
                  {Object.entries(recordsQuery.data.summary).map(([k, v]) => (
                    <span key={k} className="pill">{k.replace('_', ' ')}: <strong>{v}</strong></span>
                  ))}
                </div>
              )}
              <div style={{ overflowX: 'auto' }}>
                <table className="data-table">
                  <thead>
                    <tr>
                      <th>Date</th><th>Employee</th><th>Dept</th><th>Status</th><th>Mode</th><th>In (IST)</th><th>Out (IST)</th><th>Worked</th><th>Break</th><th>Profile</th>
                    </tr>
                  </thead>
                  <tbody>
                    {recordsQuery.data.data.length === 0 ? (
                      <tr><td colSpan={10}>No attendance records match the current filters.</td></tr>
                    ) : recordsQuery.data.data.map((r) => (
                      <tr key={`${r.employee_id}-${r.work_date}`}>
                        <td>{r.work_date}</td>
                        <td>{r.full_name} ({r.employee_number})</td>
                        <td>{r.department_name ?? '-'}</td>
                        <td><strong>{r.status}</strong></td>
                        <td>{r.work_mode ?? '-'}</td>
                        <td>{r.check_in_ist ?? '-'}</td>
                        <td>{r.check_out_ist ?? '-'}</td>
                        <td>{Math.floor(r.worked_minutes / 60)}h {r.worked_minutes % 60}m</td>
                        <td>{r.break_minutes}m</td>
                        <td><button type="button" className="secondary-button" onClick={() => openProfile(r.employee_id)}>Profile</button></td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              {recordsQuery.data.meta && (
                <div style={{ display: 'flex', gap: 10, alignItems: 'center', marginTop: 10 }}>
                  <button type="button" disabled={page <= 1} onClick={() => setPage((p) => Math.max(1, p - 1))}>Previous</button>
                  <span>Page {recordsQuery.data.meta.current_page} of {recordsQuery.data.meta.last_page} ({recordsQuery.data.meta.total} rows)</span>
                  <button type="button" disabled={page >= recordsQuery.data.meta.last_page} onClick={() => setPage((p) => p + 1)}>Next</button>
                </div>
              )}
            </>
          )}
        </div>
      )}

      {tab === 'reconciliation' && (
        <div>
          {reconciliationQuery.isError && <p className="status error">Failed to load reconciliation view. <button type="button" onClick={() => void reconciliationQuery.refetch()}>Retry</button></p>}
          {reconciliationQuery.isPending && <p className="status">Loading 3-source reconciliation...</p>}
          {reconciliationQuery.data && (
            <div style={{ overflowX: 'auto' }}>
              <table className="data-table">
                <thead>
                  <tr><th>Date</th><th>Employee</th><th>Biometric</th><th>System Login</th><th>TCR</th><th>System Status</th><th>HR Final Status</th><th>Alerts (Open / Resolved)</th></tr>
                </thead>
                <tbody>
                  {reconciliationQuery.data.data.map((r) => (
                    <tr key={`${r.employee_id}-${r.work_date}`}>
                      <td>{r.work_date}</td>
                      <td>{r.full_name} ({r.employee_number})</td>
                      <td>{r.biometric_status}</td>
                      <td>{r.system_session_status}</td>
                      <td>{r.tcr_status}</td>
                      <td><strong>{r.system_status}</strong></td>
                      <td>{r.final_status ?? '-'}</td>
                      <td>{r.open_exceptions_count} open / {r.resolved_exceptions_count} resolved</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}

      {tab === 'login_logout' && (
        <div>
          {loginLogoutQuery.isError && <p className="status error">Failed to load login/logout sessions. <button type="button" onClick={() => void loginLogoutQuery.refetch()}>Retry</button></p>}
          {loginLogoutQuery.isPending && <p className="status">Loading sessions...</p>}
          {loginLogoutQuery.data && (
            <div style={{ overflowX: 'auto' }}>
              <table className="data-table">
                <thead>
                  <tr><th>Date</th><th>Employee</th><th>Check-in (IST)</th><th>Check-out (IST)</th><th>Source</th><th>Work Mode</th><th>Activity Mode</th><th>Break</th><th>Workday Timer</th><th>Flags</th></tr>
                </thead>
                <tbody>
                  {loginLogoutQuery.data.data.length === 0 ? (
                    <tr><td colSpan={10}>No sessions found for this range.</td></tr>
                  ) : loginLogoutQuery.data.data.map((s) => (
                    <tr key={String(s.session_id)}>
                      <td>{String(s.work_date)}</td>
                      <td>{String(s.full_name)} ({String(s.employee_number)})</td>
                      <td>{String(s.check_in_ist ?? '-')}</td>
                      <td>{String(s.check_out_ist ?? '-')}</td>
                      <td>{String(s.check_in_source ?? '-')}</td>
                      <td>{String(s.work_mode ?? '-')}</td>
                      <td>{String(s.activity_mode ?? '-')}</td>
                      <td>{String(s.break_minutes ?? 0)}m</td>
                      <td>{formatDurationSeconds(Number(s.workday_timer_seconds ?? 0))}</td>
                      <td>{[s.late_flag ? 'Late' : '', s.early_departure_flag ? 'Early' : '', s.missed_logout_flag ? 'Missed Logout' : ''].filter(Boolean).join(', ') || 'OK'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}

      {tab === 'desktop' && (
        <div style={{ display: 'grid', gap: 16 }}>
          <div>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
              <h3>Blocked System Work Attempts</h3>
              <button type="button" className="secondary-button" onClick={() => void downloadCsv(`/api/v1/attendance/system-work/blocked-attempts?from=${from}&to=${to}&format=csv`, 'blocked-attempts.csv')}>Export CSV</button>
            </div>
            {blockedQuery.isError ? <p className="status error">Unable to load blocked attempts.</p> : (
              <p className="status">{(blockedQuery.data?.data ?? []).length} blocked attempt(s) in range.</p>
            )}
          </div>
          <div>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
              <h3>Heartbeat-Loss Closures</h3>
              <button type="button" className="secondary-button" onClick={() => void downloadCsv(`/api/v1/attendance/system-work/heartbeat-loss-closures?from=${from}&to=${to}&format=csv`, 'heartbeat-loss-closures.csv')}>Export CSV</button>
            </div>
            {heartbeatLossQuery.isError ? <p className="status error">Unable to load heartbeat-loss closures.</p> : (
              <p className="status">{(heartbeatLossQuery.data?.data ?? []).length} closure(s) in range.</p>
            )}
          </div>
          <div>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
              <h3>Invalid System Work Check-ins (Read-Only)</h3>
              <button type="button" className="secondary-button" onClick={() => void downloadCsv(`/api/v1/attendance/system-work/invalid-checkins?from=${from}&to=${to}&format=csv`, 'invalid-checkins.csv')}>Export CSV</button>
            </div>
            {invalidCheckinsQuery.isError ? <p className="status error">Unable to load invalid check-ins.</p> : (
              <p className="status">{invalidCheckinsQuery.data?.data?.count ?? 0} flagged check-in(s).</p>
            )}
          </div>
        </div>
      )}

      {tab === 'exceptions' && (
        <div style={{ display: 'grid', gap: 16 }}>
          {exceptionsQuery.isError && <p className="status error">Failed to load exceptions & TCR reports.</p>}
          {exceptionsQuery.data && (
            <>
              <div><h3>Attendance & Login/Logout Exceptions ({exceptionsQuery.data.data.exceptions.length})</h3></div>
              <div><h3>Missing TCR ({exceptionsQuery.data.data.missing_tcr.length})</h3></div>
              <div><h3>Pending TCR ({exceptionsQuery.data.data.pending_tcr.length})</h3></div>
            </>
          )}
        </div>
      )}

      {tab === 'overrides' && (
        <div>
          {overridesQuery.isError && <p className="status error">Failed to load override history.</p>}
          {overridesQuery.data && (
            <table className="data-table">
              <thead><tr><th>When</th><th>Actor</th><th>Action</th><th>Entity</th><th>Details</th></tr></thead>
              <tbody>
                {overridesQuery.data.data.length === 0 ? (
                  <tr><td colSpan={5}>No override records found.</td></tr>
                ) : overridesQuery.data.data.map((o) => (
                  <tr key={String(o.id)}>
                    <td>{String(o.created_at ?? '-')}</td>
                    <td>{String(o.actor_name ?? o.actor_user_id ?? '-')}</td>
                    <td>{String(o.action)}</td>
                    <td>{String(o.entity_type)} #{String(o.entity_id ?? '')}</td>
                    <td>{JSON.stringify(o.after_state ?? {})}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </div>
      )}

      {tab === 'profile' && (
        <div>
          <div style={{ display: 'flex', gap: 10, marginBottom: 12 }}>
            <label>Employee ID <input type="number" min={1} value={selectedEmployeeId || ''} onChange={(e) => setSelectedEmployeeId(Number(e.target.value))} /></label>
            <label>Month <input type="number" min={1} max={12} value={profileMonth} onChange={(e) => setProfileMonth(Number(e.target.value))} /></label>
            <label>Year <input type="number" min={2020} max={2100} value={profileYear} onChange={(e) => setProfileYear(Number(e.target.value))} /></label>
          </div>
          {selectedEmployeeId <= 0 ? <p className="status">Select an employee from Org Attendance or enter an Employee ID.</p> : profileQuery.data && (
            <div>
              <h3>{profileQuery.data.data.employee.full_name} ({profileQuery.data.data.employee.employee_number})</h3>
              <div style={{ display: 'flex', flexWrap: 'wrap', gap: 10, marginBottom: 12 }}>
                {Object.entries(profileQuery.data.data.totals).map(([k, v]) => (
                  <span key={k} className="pill">{k.replace('_', ' ')}: <strong>{v}</strong></span>
                ))}
              </div>
              <h4>Monthly Calendar ({profileQuery.data.data.calendar.length} days)</h4>
              <h4>Event Timeline ({profileQuery.data.data.timeline.length} events)</h4>
              <ul>
                {profileQuery.data.data.timeline.slice(0, 20).map((ev, idx) => (
                  <li key={idx}><strong>{ev.at_ist}</strong> — {ev.detail}</li>
                ))}
              </ul>
            </div>
          )}
        </div>
      )}
    </section>
  );
}
