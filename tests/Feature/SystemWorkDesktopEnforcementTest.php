<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SystemWorkDesktopEnforcementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('account_status')->default('active');
            $table->boolean('must_change_password')->default(false);
            $table->rememberToken();
            $table->boolean('initial_setup_required')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('employee_number')->unique();
            $table->string('full_name');
            $table->string('official_email')->unique();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('employment_ended_at')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedInteger('submission_version')->default(1);
            $table->string('status')->default('approved');
            $table->timestamps();
        });
        Schema::create('system_access_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->string('session_fingerprint')->nullable();
            $table->string('web_session_id')->nullable();
            $table->timestamp('logged_in_at_utc')->nullable();
            $table->timestamp('logged_out_at_utc')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('approved_work_locations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('location_type')->default('remote');
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->unsignedInteger('geofence_radius_meters')->default(500);
            $table->string('status')->default('approved');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_wfh_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('approved');
            $table->timestamp('starts_at_utc')->nullable();
            $table->timestamp('ends_at_utc')->nullable();
            $table->timestamp('revoked_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('official_duty_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('approved');
            $table->timestamp('starts_at_utc')->nullable();
            $table->timestamp('ends_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_shift_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->string('status')->default('active');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_task_time_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_session_id')->nullable();
            $table->timestamp('started_at_utc')->nullable();
            $table->timestamp('ended_at_utc')->nullable();
            $table->string('close_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_work_schedules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('work_schedule_id')->nullable();
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->string('status')->default('active');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_office_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('shifts', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->default('General');
            $table->string('timezone')->default('Asia/Kolkata');
            $table->string('start_time')->default('09:30:00');
            $table->string('end_time')->default('18:30:00');
            $table->unsignedInteger('grace_minutes')->default(15);
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->date('work_date');
            $table->string('work_timezone')->default('Asia/Kolkata');
            $table->string('status')->default('open');
            $table->timestamps();
        });
        Schema::create('attendance_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedInteger('session_number')->default(1);
            $table->timestamp('check_in_at_utc')->nullable();
            $table->timestamp('check_out_at_utc')->nullable();
            $table->string('check_in_source')->default('manual_entry');
            $table->string('check_out_source')->nullable();
            $table->string('work_mode')->default('remote');
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('attendance_location_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('system_access_session_id')->nullable();
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('approved_work_location_id')->nullable();
            $table->string('event_type')->default('attendance_checkin');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('accuracy_meters', 8, 2)->nullable();
            $table->string('verification_status')->default('verified');
            $table->json('metadata')->nullable();
            $table->timestamp('captured_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('attendance_break_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('break_type')->default('unscheduled');
            $table->timestamp('started_at_utc');
            $table->timestamp('ended_at_utc')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('attendance_work_mode_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->string('mode');
            $table->string('non_system_category')->nullable();
            $table->string('description', 500)->nullable();
            $table->timestamp('started_at_utc');
            $table->timestamp('ended_at_utc')->nullable();
            $table->string('ended_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('attendance_work_summaries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('draft');
            $table->timestamps();
        });
        Schema::create('desktop_devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('device_name')->default('Win Desktop');
            $table->unsignedBigInteger('access_token_id')->nullable();
            $table->timestamp('credential_expires_at_utc')->nullable();
            $table->timestamp('last_heartbeat_at_utc')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('desktop_session_handoffs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('desktop_device_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('system_access_session_id')->nullable();
            $table->string('status')->default('consumed');
            $table->timestamp('expires_at_utc')->nullable();
            $table->timestamp('consumed_at_utc')->nullable();
            $table->timestamp('revoked_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity');
        });
        Schema::create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        Schema::create('system_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('setting_key')->unique();
            $table->text('setting_value')->nullable();
            $table->timestamps();
        });
        Schema::create('notification_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key');
            $table->string('status')->default('active');
            $table->unsignedInteger('version')->default(1);
            $table->boolean('enabled')->default(true);
            $table->json('channels')->nullable();
            $table->timestamps();
        });
        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('event_key');
            $table->string('channel')->default('in_app');
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->string('notifiable_type');
            $table->unsignedBigInteger('notifiable_id');
            $table->text('data');
            $table->string('idempotency_key')->unique();
            $table->string('category')->nullable();
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('channel')->default('in_app');
            $table->string('delivery_status')->default('delivered');
            $table->timestamp('delivered_at_utc')->nullable();
            $table->timestamp('next_attempt_at_utc')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role')->nullable();
            $table->string('action');
            $table->string('entity_type');
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('occurred_at_utc')->nullable();
            $table->timestamps();
        });
    }

    public function test_system_work_requires_live_desktop_heartbeat_while_non_system_work_allows_manual_checkin_and_blocks_bypass(): void
    {
        Permission::findOrCreate('attendance.sessions.manage-own', 'web');
        Permission::findOrCreate('attendance.reports.view.all', 'web');
        $empRole = Role::findOrCreate('Employee', 'web');
        $empRole->syncPermissions(['attendance.sessions.manage-own']);
        $adminRole = Role::findOrCreate('Admin', 'web');
        $adminRole->syncPermissions(['attendance.reports.view.all']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $empUser = User::factory()->create([
            'email' => 'worker@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $empUser->assignRole($empRole);
        $empId = DB::table('employees')->insertGetId([
            'user_id' => $empUser->id, 'employee_number' => 'EMP-W1', 'full_name' => 'Worker One',
            'official_email' => 'worker@example.com', 'status' => 'active',
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $empId, 'status' => 'approved']);
        $shiftId = DB::table('shifts')->insertGetId(['name' => 'General', 'timezone' => 'Asia/Kolkata']);
        DB::table('employee_work_schedules')->insert(['employee_id' => $empId, 'shift_id' => $shiftId, 'status' => 'active']);
        DB::table('employee_wfh_requests')->insert([
            'employee_id' => $empId, 'status' => 'approved',
            'starts_at_utc' => now('UTC')->subHour(), 'ends_at_utc' => now('UTC')->addHours(8),
        ]);
        DB::table('approved_work_locations')->insert([
            'employee_id' => $empId, 'office_id' => null, 'location_type' => 'remote',
            'latitude' => 28.5355, 'longitude' => 77.3910, 'geofence_radius_meters' => 500,
            'status' => 'approved', 'effective_from' => now('UTC')->subDay()->toDateString(),
        ]);

        $this->selectWorkspaceForTest($empUser, 'Employee');
        Sanctum::actingAs($empUser->fresh(), [], 'web');

        $location = ['latitude' => 28.5355, 'longitude' => 77.3910, 'accuracy_meters' => 15.0, 'captured_at' => now('UTC')->toIso8601String()];

        // 1. Not registered -> desktop status is not_registered & SYSTEM_WORK check-in is BLOCKED (409 DESKTOP_NOT_CONNECTED)
        $this->getJson('/api/v1/desktop/status')
            ->assertOk()
            ->assertJsonPath('data.connected', false)
            ->assertJsonPath('data.state', 'not_registered');

        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'SYSTEM_WORK', 'location' => $location,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');

        // Zero attendance rows created on blocked attempt
        $this->assertSame(0, DB::table('attendance_sessions')->count());
        $this->assertSame(0, DB::table('attendance_days')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'attendance.system_work.blocked')->count());

        // 2. Registered device but stale heartbeat -> BLOCKED (409 DESKTOP_HEARTBEAT_STALE)
        $now = CarbonImmutable::now('UTC');
        $deviceId = DB::table('desktop_devices')->insertGetId([
            'employee_id' => $empId, 'device_name' => 'Win-01', 'access_token_id' => 101,
            'credential_expires_at_utc' => $now->addDays(30)->format('Y-m-d H:i:s.u'),
            'last_heartbeat_at_utc' => $now->subMinutes(5)->format('Y-m-d H:i:s.u'),
            'status' => 'active',
        ]);
        $this->getJson('/api/v1/desktop/status')
            ->assertOk()
            ->assertJsonPath('data.connected', false)
            ->assertJsonPath('data.state', 'stale')
            ->assertJsonPath('data.code', 'DESKTOP_HEARTBEAT_STALE');
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'SYSTEM_WORK', 'location' => $location,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_HEARTBEAT_STALE');

        // 3. Fresh heartbeat but no active bound browser session -> BLOCKED (409 DESKTOP_SESSION_EXPIRED)
        DB::table('desktop_devices')->where('id', $deviceId)->update([
            'last_heartbeat_at_utc' => $now->subSeconds(10)->format('Y-m-d H:i:s.u'),
        ]);
        $this->getJson('/api/v1/desktop/status')
            ->assertOk()
            ->assertJsonPath('data.connected', false)
            ->assertJsonPath('data.state', 'expired_link')
            ->assertJsonPath('data.code', 'DESKTOP_SESSION_EXPIRED');
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'SYSTEM_WORK', 'location' => $location,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_SESSION_EXPIRED');

        // 4. Non-System Work (Manual) -> ALLOWED without desktop connection
        $sessionId = $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'NON_SYSTEM_WORK', 'location' => $location,
        ])->assertStatus(201)->json('data.id');

        // 5. Bypass attempt: switching from Non-System Work to SYSTEM_WORK without bound desktop -> BLOCKED (409)
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/work-mode", [
            'mode' => 'SYSTEM_WORK',
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_SESSION_EXPIRED');

        // 6. Clock-out always works even with desktop disconnected
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/end", [
            'location' => [...$location, 'captured_at' => now('UTC')->addSeconds(2)->toIso8601String()],
        ])->assertStatus(200);

        // 7. Admin can view blocked attempt audit records
        $adminUser = User::factory()->create([
            'email' => 'admin@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $adminUser->assignRole($adminRole);
        $adminEmp = DB::table('employees')->insertGetId([
            'user_id' => $adminUser->id, 'employee_number' => 'EMP-A1', 'full_name' => 'Admin One',
            'official_email' => 'admin@example.com', 'status' => 'active',
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $adminEmp, 'status' => 'approved']);
        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($adminUser, 'Admin');
        Sanctum::actingAs($adminUser->fresh(), [], 'web');

        $this->getJson('/api/v1/attendance/system-work/blocked-attempts')
            ->assertOk()
            ->assertJsonPath('meta.total', 4);

        // 8. Mid-session heartbeat loss beyond grace closes SYSTEM_WORK interval at last_heartbeat + grace
        $session2Id = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => 1, 'employee_id' => $empId, 'session_number' => 2,
            'check_in_at_utc' => $now->subMinutes(15)->format('Y-m-d H:i:s.u'),
            'work_mode' => 'remote', 'status' => 'active',
        ]);
        $staleHb = $now->subMinutes(10);
        DB::table('desktop_devices')->where('id', $deviceId)->update([
            'last_heartbeat_at_utc' => $staleHb->format('Y-m-d H:i:s.u'),
        ]);
        DB::table('attendance_work_mode_intervals')->insert([
            'employee_id' => $empId, 'attendance_day_id' => 1, 'attendance_session_id' => $session2Id,
            'mode' => 'SYSTEM_WORK', 'started_at_utc' => $now->subMinutes(12)->format('Y-m-d H:i:s.u'),
        ]);
        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($empUser, 'Employee');
        Sanctum::actingAs($empUser->fresh(), [], 'web');
        $this->getJson("/api/v1/attendance/work-sessions/{$session2Id}/work-mode")
            ->assertOk()
            ->assertJsonPath('data', null);
        $closedInterval = DB::table('attendance_work_mode_intervals')->where('attendance_session_id', $session2Id)->first();
        $this->assertSame('heartbeat_lost', $closedInterval->ended_reason);
        $this->assertNotNull($closedInterval->ended_at_utc);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'attendance.work_mode.paused_heartbeat_lost')->count());

        // 9. Boundary tests: (window - 1s) passes, (window + 1s) fails; different user & different session fail
        $window = (int) config('desktop.system_work_required_heartbeat_max_age_seconds', 90);
        $freshNow = CarbonImmutable::now('UTC');
        $boundRequest = \Illuminate\Http\Request::create('/api/v1/desktop/status', 'GET');
        $sessionDriver = app('session')->driver();
        $sessionDriver->start();
        $boundRequest->setLaravelSession($sessionDriver);
        $boundRequest->attributes->set('workspace.role_id', $empRole->id);
        $webSessionId = $sessionDriver->getId();

        $accessSessionId = DB::table('system_access_sessions')->insertGetId([
            'user_id' => $empUser->id,
            'employee_id' => $empId,
            'session_fingerprint' => hash('sha256', $webSessionId),
            'status' => 'active',
            'logged_in_at_utc' => $freshNow->subMinutes(5)->format('Y-m-d H:i:s.u'),
        ]);
        DB::table('sessions')->insertOrIgnore([
            'id' => $webSessionId,
            'user_id' => $empUser->id,
            'payload' => base64_encode('a:0:{}'),
            'last_activity' => $freshNow->getTimestamp(),
        ]);
        \Illuminate\Support\Facades\Cache::store('database')->put('desktop:session-handoff:active-session:'.$deviceId, [
            'employee_id' => $empId,
            'user_id' => $empUser->id,
            'workspace_role_id' => $empRole->id,
            'system_access_session_id' => $accessSessionId,
            'mfa_secret_digest' => null,
            'mfa_confirmed_at_utc' => null,
        ], $freshNow->addHour());

        $handoffSvc = app(\App\Services\Desktop\DesktopSessionHandoffService::class);
        CarbonImmutable::setTestNow($freshNow);
        try {
            // (window - 1s) with matching active session -> connected: true
            DB::table('desktop_devices')->where('id', $deviceId)->update([
                'last_heartbeat_at_utc' => $freshNow->subSeconds($window - 1)->format('Y-m-d H:i:s.u'),
            ]);
            $okStatus = $handoffSvc->desktopReadinessStatus($empUser->fresh(), $boundRequest);
            $this->assertTrue($okStatus['connected']);
            $this->assertSame('connected', $okStatus['state']);

            // (window + 1s) -> stale
            DB::table('desktop_devices')->where('id', $deviceId)->update([
                'last_heartbeat_at_utc' => $freshNow->subSeconds($window + 1)->format('Y-m-d H:i:s.u'),
            ]);
            $staleStatus = $handoffSvc->desktopReadinessStatus($empUser->fresh(), $boundRequest);
            $this->assertFalse($staleStatus['connected']);
            $this->assertSame('DESKTOP_HEARTBEAT_STALE', $staleStatus['code']);

            // Heartbeat bound to a different browser session -> DESKTOP_SESSION_EXPIRED
            DB::table('desktop_devices')->where('id', $deviceId)->update([
                'last_heartbeat_at_utc' => $freshNow->subSeconds($window - 1)->format('Y-m-d H:i:s.u'),
            ]);
            \Illuminate\Support\Facades\Cache::store('database')->put('desktop:session-handoff:active-session:'.$deviceId, [
                'employee_id' => $empId,
                'user_id' => $empUser->id,
                'workspace_role_id' => $empRole->id,
                'system_access_session_id' => $accessSessionId + 999,
                'mfa_secret_digest' => null,
                'mfa_confirmed_at_utc' => null,
            ], $freshNow->addHour());
            $diffSessionStatus = $handoffSvc->desktopReadinessStatus($empUser->fresh(), $boundRequest);
            $this->assertFalse($diffSessionStatus['connected']);
            $this->assertSame('DESKTOP_SESSION_EXPIRED', $diffSessionStatus['code']);
        } finally {
            CarbonImmutable::setTestNow();
            DB::table('system_access_sessions')->where('id', $accessSessionId)->delete();
        }

        // Task timer start without fresh heartbeat returns 409 + error_code
        DB::table('desktop_devices')->where('id', $deviceId)->update([
            'last_heartbeat_at_utc' => $freshNow->subSeconds($window + 1)->format('Y-m-d H:i:s.u'),
        ]);
        $this->postJson('/api/v1/projects/1/tasks/1/task-time/start', [
            'event_id' => (string) Str::uuid(),
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_HEARTBEAT_STALE');

        // Heartbeat from a different user's device does not satisfy $empId -> DESKTOP_NOT_CONNECTED
        DB::table('desktop_devices')->where('id', $deviceId)->update(['employee_id' => $adminEmp]);
        $this->getJson('/api/v1/desktop/status')
            ->assertOk()
            ->assertJsonPath('data.connected', false)
            ->assertJsonPath('data.code', 'DESKTOP_NOT_CONNECTED');

        // 10. Direct heartbeat spoofing with browser token is rejected (401)
        $this->postJson('https://localhost/api/v1/desktop/heartbeat', ['device_id' => $deviceId])->assertStatus(401);

        // 11. Read-only invalid check-ins report: Employee 403, Admin 200 with count & items
        $this->getJson('/api/v1/attendance/system-work/invalid-checkins')->assertStatus(403);
        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($adminUser, 'Admin');
        Sanctum::actingAs($adminUser->fresh(), [], 'web');
        $this->getJson('/api/v1/attendance/system-work/invalid-checkins')
            ->assertOk()
            ->assertJsonPath('data.count', 1);
    }
}
