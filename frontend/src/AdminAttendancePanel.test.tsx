// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { AdminAttendancePanel } from './AdminAttendancePanel';
import { BiometricSyncPanel } from './RoleWorkspacePages';

describe('AdminAttendancePanel', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('renders org attendance rows, switches tabs, and isolates errors', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/attendance/admin/records')) {
        return new Response(
          JSON.stringify({
            data: [
              {
                attendance_day_id: 10,
                work_date: '2026-12-09',
                employee_id: 7,
                employee_number: 'EMP-7',
                full_name: 'Bhardwaj',
                department_name: 'Engineering',
                designation_name: 'Engineer',
                status: 'Present',
                work_mode: 'office',
                check_in_ist: '09:30 am',
                check_out_ist: null,
                worked_minutes: 120,
                break_minutes: 10,
                biometric_punch_count: 2,
                biometric_first_punch_ist: '09:25 am',
                biometric_last_punch_ist: '06:35 pm',
                biometric_status: 'present',
                system_session_status: 'present',
                tcr_status: 'submitted',
                system_status: 'Verified',
                final_status: null,
                override_reason: null,
                open_exceptions_count: 0,
                resolved_exceptions_count: 0,
              },
            ],
            summary: { total: 1, present: 1, absent: 0 },
            meta: { current_page: 1, per_page: 25, total: 1, last_page: 1 },
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } },
        );
      }
      if (url.includes('/api/v1/attendance/admin/legacy-unpaired-sessions')) {
        return new Response(
          JSON.stringify({
            data: [{
              employee_id: 19,
              employee: 'Legacy Worker',
              attendance_session_id: 42,
              check_in_at_utc: '2026-12-01T03:30:00Z',
              mode: 'office',
              reason: 'no paired device',
            }],
            meta: { current_page: 1, per_page: 50, total: 1, last_page: 1 },
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } },
        );
      }
      return new Response(JSON.stringify({ message: 'Server error' }), {
        status: 500,
        headers: { 'Content-Type': 'application/json' },
      });
    });

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter initialEntries={['/attendance?tab=records']}>
        <QueryClientProvider client={queryClient}>
          <AdminAttendancePanel />
        </QueryClientProvider>
      </MemoryRouter>,
    );

    expect(await screen.findByText(/Bhardwaj \(EMP-7\)/)).toBeTruthy();
    expect(await screen.findByText('2 · 09:25 am–06:35 pm')).toBeTruthy();

    fireEvent.click(screen.getByRole('button', { name: 'Exceptions & TCR' }));
    await waitFor(() => {
      expect(screen.getByText(/Failed to load exceptions & TCR reports/i)).toBeTruthy();
    });

    fireEvent.click(screen.getByRole('button', { name: 'Legacy Unpaired Sessions' }));
    expect(await screen.findByText('Legacy Worker')).toBeTruthy();
    expect(screen.getByText('no paired device')).toBeTruthy();
    expect(screen.getByText('#42')).toBeTruthy();
    expect(screen.getByText(/Read-only review/)).toBeTruthy();
  });
});

describe('BiometricSyncPanel device management', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('shows existing management APIs on Devices and hides registration without device-management permission', async () => {
    const requests: Array<{ url: string; method: string }> = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      requests.push({ url, method: String(init?.method ?? 'GET').toUpperCase() });
      const data = url.includes('/api/v1/organization/offices')
        ? [{ id: 7, name: 'Ghaziabad office', status: 'active' }]
        : [];
      return new Response(JSON.stringify({ data, meta: { current_page: 1, per_page: 100, total: data.length, last_page: 1 } }), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
      });
    });

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const view = render(
      <QueryClientProvider client={queryClient}>
        <BiometricSyncPanel permissions={[]} />
      </QueryClientProvider>,
    );
    expect(await screen.findByText('No biometric devices registered.')).toBeTruthy();
    expect(screen.queryByRole('heading', { name: 'Register biometric device' })).toBeNull();

    view.rerender(
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <BiometricSyncPanel permissions={['biometric.devices.manage.all']} />
      </QueryClientProvider>,
    );
    expect(await screen.findByRole('heading', { name: 'Register biometric device' })).toBeTruthy();
    expect(await screen.findByRole('option', { name: 'Ghaziabad office' })).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Register device' })).toBeTruthy();
    expect(requests.every((request) => request.method === 'GET')).toBe(true);
  });

  it('shows configuration, credential rotation, mapping, import and sync history for an authorized registered device', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      let data: unknown[] = [];
      if (url.includes('/api/v1/biometric/devices?')) {
        data = [{
          id: 12,
          office_id: 7,
          code: 'K45-PRO-01',
          name: 'Front desk biometric',
          manufacturer: 'ZKTeco',
          model: 'K45 Pro',
          serial_number: 'TEST-K45-01',
          source_timezone: 'Asia/Kolkata',
          status: 'active',
        }];
      } else if (url.includes('/api/v1/organization/offices')) {
        data = [{ id: 7, name: 'Ghaziabad office', status: 'active' }];
      }
      return new Response(JSON.stringify({ data, meta: { current_page: 1, per_page: 100, total: data.length, last_page: 1 } }), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
      });
    });

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <QueryClientProvider client={queryClient}>
        <BiometricSyncPanel permissions={['biometric.devices.manage.all']} />
      </QueryClientProvider>,
    );

    expect(await screen.findByRole('heading', { name: 'Register biometric device' })).toBeTruthy();
    expect(await screen.findByRole('option', { name: /Front desk biometric/ })).toBeTruthy();
    fireEvent.change(screen.getByLabelText('Device'), { target: { value: '12' } });
    expect(await screen.findByRole('heading', { name: 'Manage HRMS device configuration' })).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Save device configuration' })).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Generate / rotate device credential' })).toBeTruthy();
    expect(screen.getByRole('heading', { name: 'Review unmatched biometric IDs' })).toBeTruthy();
    expect(screen.getByRole('heading', { name: 'Historical attendance backup' })).toBeTruthy();
    expect(screen.getByRole('heading', { name: 'Recent ingestion batches' })).toBeTruthy();
    expect(screen.getByText(/Biometric synchronization status/i)).toBeTruthy();
  });
});
