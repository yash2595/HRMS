<?php

use App\Http\Controllers\Api\V1\AdminAttendanceController;
use App\Http\Controllers\Api\V1\AdminConfigurationController;
use App\Http\Controllers\Api\V1\AdminDashboardController;
use App\Http\Controllers\Api\V1\AiAssistantController;
use App\Http\Controllers\Api\V1\AssetController;
use App\Http\Controllers\Api\V1\AttendanceCorrectionController;
use App\Http\Controllers\Api\V1\AttendanceDiscrepancyController;
use App\Http\Controllers\Api\V1\AttendanceQueryController;
use App\Http\Controllers\Api\V1\AttendanceReconciliationController;
use App\Http\Controllers\Api\V1\AttendanceSessionController;
use App\Http\Controllers\Api\V1\AttendanceWorkSummaryController;
use App\Http\Controllers\Api\V1\BiometricDeviceIngestionController;
use App\Http\Controllers\Api\V1\BiometricManagementController;
use App\Http\Controllers\Api\V1\CalendarController;
use App\Http\Controllers\Api\V1\CentralApprovalController;
use App\Http\Controllers\Api\V1\CompensationController;
use App\Http\Controllers\Api\V1\DesktopActivityController;
use App\Http\Controllers\Api\V1\DesktopClockInExemptionController;
use App\Http\Controllers\Api\V1\DesktopDeviceController;
use App\Http\Controllers\Api\V1\DesktopPresenceController;
use App\Http\Controllers\Api\V1\DesktopSessionLifecycleController;
use App\Http\Controllers\Api\V1\EmployeeDirectoryController;
use App\Http\Controllers\Api\V1\EmployeeExitController;
use App\Http\Controllers\Api\V1\EmployeeImportController;
use App\Http\Controllers\Api\V1\EmployeeInvitationActivationController;
use App\Http\Controllers\Api\V1\EmployeeInvitationController;
use App\Http\Controllers\Api\V1\EmployeeLifecycleController;
use App\Http\Controllers\Api\V1\EmployeeOfficeAssignmentController;
use App\Http\Controllers\Api\V1\EmployeeOnboardingController;
use App\Http\Controllers\Api\V1\EmployeeProvisioningController;
use App\Http\Controllers\Api\V1\EmployeeWfhRequestController;
use App\Http\Controllers\Api\V1\HolidayManagementController;
use App\Http\Controllers\Api\V1\LeaveManagementController;
use App\Http\Controllers\Api\V1\LegacyAttendanceSessionController;
use App\Http\Controllers\Api\V1\LoginGeofenceExemptionController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\MeetingController;
use App\Http\Controllers\Api\V1\MfaController;
use App\Http\Controllers\Api\V1\NoticeController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OfficialDutyController;
use App\Http\Controllers\Api\V1\OrganizationCatalogController;
use App\Http\Controllers\Api\V1\OrganizationStructureController;
use App\Http\Controllers\Api\V1\OvertimeRequestController;
use App\Http\Controllers\Api\V1\PerformanceManagementController;
use App\Http\Controllers\Api\V1\PerformanceRecordController;
use App\Http\Controllers\Api\V1\ProjectCatalogController;
use App\Http\Controllers\Api\V1\ProjectDashboardController;
use App\Http\Controllers\Api\V1\ProjectFinanceController;
use App\Http\Controllers\Api\V1\ProjectMembershipController;
use App\Http\Controllers\Api\V1\ProjectWorkController;
use App\Http\Controllers\Api\V1\SalaryDocumentController;
use App\Http\Controllers\Api\V1\ShiftScheduleController;
use App\Http\Controllers\Api\V1\TaskTimeController;
use App\Http\Controllers\Api\V1\TcrController;
use App\Http\Controllers\Api\V1\WorkModeController;
use App\Http\Controllers\Api\V1\WorkspaceController;
use App\Http\Controllers\Api\V1\WorkspaceDashboardController;
use App\Http\Controllers\Employees\EmployeeDocumentController;
use App\Http\Controllers\Employees\OnboardingAddressController;
use App\Http\Controllers\Employees\OnboardingEducationController;
use App\Http\Controllers\Employees\OnboardingEmploymentClassificationController;
use App\Http\Controllers\Employees\OnboardingEmploymentHistoryController;
use App\Http\Controllers\Employees\OnboardingOrientationController;
use App\Http\Controllers\Employees\OnboardingPayrollBankController;
use App\Http\Controllers\Employees\OnboardingPersonalInformationController;
use App\Http\Controllers\Employees\OnboardingPolicyController;
use App\Http\Middleware\AuthenticateDesktopDevice;
use App\Http\Middleware\RequireDesktopTls;
use Illuminate\Support\Facades\Route;

Route::post('/v1/invitations/activate', [EmployeeInvitationActivationController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('api.v1.invitations.activate');

Route::post('/v1/device-ingestion/biometric/batches', [BiometricDeviceIngestionController::class, 'store'])
    ->middleware('biometric.device')
    ->name('api.v1.device-ingestion.biometric.batches.store');

Route::post('/v1/desktop/enrollments/consume', [DesktopDeviceController::class, 'consume'])
    ->middleware([RequireDesktopTls::class, 'throttle:6,1'])
    ->name('api.v1.desktop.enrollments.consume');

Route::prefix('v1/desktop')
    ->middleware([RequireDesktopTls::class, 'auth:sanctum', AuthenticateDesktopDevice::class])
    ->group(function (): void {
        Route::get('/me', [DesktopDeviceController::class, 'status'])->name('api.v1.desktop.me');
        Route::post('/session-handoffs/consume', [DesktopSessionLifecycleController::class, 'consume'])->middleware('throttle:30,1')->name('api.v1.desktop.session-handoffs.consume');
        Route::post('/heartbeat', [DesktopDeviceController::class, 'heartbeat'])->middleware('throttle:90,1')->name('api.v1.desktop.heartbeat');
        Route::post('/activity-batches', [DesktopActivityController::class, 'sync'])->middleware('throttle:30,1')->name('api.v1.desktop.activity-batches.sync');
        Route::post('/device/credentials/rotate', [DesktopDeviceController::class, 'rotate'])->middleware('throttle:5,1')->name('api.v1.desktop.device.credentials.rotate');
        Route::post('/device/revoke', [DesktopDeviceController::class, 'revokeCurrent'])->middleware('throttle:5,1')->name('api.v1.desktop.device.revoke');
        Route::get('/task-time/current', [TaskTimeController::class, 'current'])->name('api.v1.desktop.task-time.current');
        Route::get('/task-time/days/{date}', [TaskTimeController::class, 'day'])->where('date', '\\d{4}-\\d{2}-\\d{2}')->name('api.v1.desktop.task-time.day');
        Route::post('/projects/{project}/tasks/{task}/task-time/start', [TaskTimeController::class, 'start'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1')->name('api.v1.desktop.task-time.start');
        Route::post('/projects/{project}/tasks/{task}/task-time/resume', [TaskTimeController::class, 'resume'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1')->name('api.v1.desktop.task-time.resume');
        Route::post('/projects/{project}/tasks/{task}/task-time/pause', [TaskTimeController::class, 'pause'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1')->name('api.v1.desktop.task-time.pause');
        Route::post('/projects/{project}/tasks/{task}/task-time/stop', [TaskTimeController::class, 'stop'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1')->name('api.v1.desktop.task-time.stop');
        Route::post('/projects/{project}/tasks/{task}/task-time/switch', [TaskTimeController::class, 'switch'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1')->name('api.v1.desktop.task-time.switch');
    });

Route::prefix('v1/desktop')
    ->middleware(['auth:sanctum', 'account.eligible'])
    ->group(function (): void {
        Route::get('/status', [DesktopSessionLifecycleController::class, 'status'])->middleware(['workspace.context', 'throttle:120,1'])->name('api.v1.desktop.status');
        Route::post('/session-handoffs', [DesktopSessionLifecycleController::class, 'issue'])->middleware(['workspace.context', 'throttle:10,1'])->name('api.v1.desktop.session-handoffs.issue');
        Route::post('/session-pulse', [DesktopSessionLifecycleController::class, 'pulse'])->middleware('throttle:120,1')->name('api.v1.desktop.session-pulse');
    });

Route::prefix('v1')
    ->middleware(['auth:sanctum', 'account.eligible', 'workspace.context'])
    ->group(function (): void {
        Route::get('/ai/capabilities', [AiAssistantController::class, 'capabilities'])
            ->name('api.v1.ai.capabilities');
        Route::post('/ai/assist', [AiAssistantController::class, 'assist'])
            ->middleware('throttle:5,1')->name('api.v1.ai.assist');

        Route::get('/me/login-geofence-exemptions', [LoginGeofenceExemptionController::class, 'own'])
            ->middleware('throttle:30,1')->name('api.v1.me.login-geofence-exemptions.index');
        Route::post('/login-geofence-exemptions', [LoginGeofenceExemptionController::class, 'store'])
            ->middleware('throttle:10,1')->name('api.v1.login-geofence-exemptions.store');
        Route::get('/admin/login-geofence-exemptions', [LoginGeofenceExemptionController::class, 'index'])
            ->middleware('throttle:30,1')->name('api.v1.admin.login-geofence-exemptions.index');
        Route::get('/admin/login-geofence-exemptions/audit', [LoginGeofenceExemptionController::class, 'auditLog'])
            ->middleware('throttle:30,1')->name('api.v1.admin.login-geofence-exemptions.audit');
        Route::get('/attendance/admin/legacy-unpaired-sessions', [LegacyAttendanceSessionController::class, 'index'])
            ->middleware('throttle:30,1')->name('api.v1.attendance.admin.legacy-unpaired-sessions');
        Route::get('/me/desktop-clock-in-exemptions', [DesktopClockInExemptionController::class, 'own'])
            ->middleware('throttle:30,1')->name('api.v1.me.desktop-clock-in-exemptions.index');
        Route::post('/desktop-clock-in-exemptions', [DesktopClockInExemptionController::class, 'store'])
            ->middleware('throttle:10,1')->name('api.v1.desktop-clock-in-exemptions.store');
        Route::get('/admin/desktop-clock-in-exemptions', [DesktopClockInExemptionController::class, 'index'])
            ->middleware('throttle:30,1')->name('api.v1.admin.desktop-clock-in-exemptions.index');
        Route::get('/admin/desktop-clock-in-exemptions/audit', [DesktopClockInExemptionController::class, 'auditLog'])
            ->middleware('throttle:30,1')->name('api.v1.admin.desktop-clock-in-exemptions.audit');
        Route::post('/admin/desktop-clock-in-exemptions/{exemption}/approve', [DesktopClockInExemptionController::class, 'approve'])
            ->whereNumber('exemption')->middleware('throttle:10,1')->name('api.v1.admin.desktop-clock-in-exemptions.approve');
        Route::post('/admin/desktop-clock-in-exemptions/{exemption}/reject', [DesktopClockInExemptionController::class, 'reject'])
            ->whereNumber('exemption')->middleware('throttle:10,1')->name('api.v1.admin.desktop-clock-in-exemptions.reject');
        Route::post('/admin/desktop-clock-in-exemptions/{exemption}/revoke', [DesktopClockInExemptionController::class, 'revoke'])
            ->whereNumber('exemption')->middleware('throttle:10,1')->name('api.v1.admin.desktop-clock-in-exemptions.revoke');
        Route::post('/admin/login-geofence-exemptions/{exemption}/approve', [LoginGeofenceExemptionController::class, 'approve'])
            ->whereNumber('exemption')->middleware('throttle:10,1')->name('api.v1.admin.login-geofence-exemptions.approve');
        Route::post('/admin/login-geofence-exemptions/{exemption}/reject', [LoginGeofenceExemptionController::class, 'reject'])
            ->whereNumber('exemption')->middleware('throttle:10,1')->name('api.v1.admin.login-geofence-exemptions.reject');
        Route::post('/admin/login-geofence-exemptions/{exemption}/revoke', [LoginGeofenceExemptionController::class, 'revoke'])
            ->whereNumber('exemption')->middleware('throttle:10,1')->name('api.v1.admin.login-geofence-exemptions.revoke');

        Route::get('/admin/system-settings', [AdminConfigurationController::class, 'settings'])
            ->name('api.v1.admin.system-settings.index');
        Route::get('/admin/notification-rules', [AdminConfigurationController::class, 'rules'])
            ->name('api.v1.admin.notification-rules.index');
        Route::get('/admin/notification-rules/{event}/history', [AdminConfigurationController::class, 'history'])
            ->where('event', '[a-z_]+\.[a-z_]+')->name('api.v1.admin.notification-rules.history');
        Route::put('/admin/notification-rules/{event}', [AdminConfigurationController::class, 'update'])
            ->where('event', '[a-z_]+\.[a-z_]+')->middleware('throttle:10,1')
            ->name('api.v1.admin.notification-rules.update');
        Route::get('/admin/automations', [AdminConfigurationController::class, 'automations'])
            ->name('api.v1.admin.automations.index');
        Route::get('/admin/automations/executions', [AdminConfigurationController::class, 'automationExecutions'])
            ->middleware('throttle:30,1')->name('api.v1.admin.automations.executions');
        Route::put('/admin/automations/{type}', [AdminConfigurationController::class, 'updateAutomation'])
            ->where('type', '[a-z_]+')->middleware('throttle:10,1')->name('api.v1.admin.automations.update');
        Route::post('/admin/automations/executions/{execution}/retry', [AdminConfigurationController::class, 'retryAutomation'])
            ->whereNumber('execution')->middleware('throttle:5,1')->name('api.v1.admin.automations.retry');
        Route::post('/employees/{employee}/documents', [EmployeeDocumentController::class, 'store'])
            ->whereNumber('employee')->middleware('throttle:10,1')->name('api.v1.employee-documents.store');
        Route::get('/onboarding/document-review-queue', [EmployeeDocumentController::class, 'reviewQueue'])
            ->middleware('throttle:30,1')->name('api.v1.employee-documents.review-queue');
        Route::get('/onboarding/documents', [EmployeeDocumentController::class, 'onboardingInventory'])
            ->middleware('throttle:30,1')->name('api.v1.onboarding.documents.index');
        Route::get('/employees/{employee}/documents/{document}/download', [EmployeeDocumentController::class, 'download'])
            ->whereNumber(['employee', 'document'])->middleware('throttle:30,1')->name('api.v1.employee-documents.download');
        Route::put('/employees/{employee}/documents/{document}/review', [EmployeeDocumentController::class, 'review'])
            ->whereNumber(['employee', 'document'])->middleware('throttle:20,1')->name('api.v1.employee-documents.review');
        Route::get('/onboarding/personal-information', [OnboardingPersonalInformationController::class, 'show'])->name('api.v1.onboarding.personal.show');
        Route::patch('/onboarding/personal-information', [OnboardingPersonalInformationController::class, 'update'])->middleware('throttle:30,1')->name('api.v1.onboarding.personal.update');
        Route::get('/onboarding/addresses-and-contacts', [OnboardingAddressController::class, 'show'])->name('api.v1.onboarding.addresses.show');
        Route::patch('/onboarding/addresses-and-contacts', [OnboardingAddressController::class, 'update'])->middleware('throttle:30,1')->name('api.v1.onboarding.addresses.update');
        Route::get('/onboarding/education-records', [OnboardingEducationController::class, 'index'])->name('api.v1.onboarding.education.index');
        Route::post('/onboarding/education-records/{record}/validate', [OnboardingEducationController::class, 'validateRecord'])->whereNumber('record')->middleware('throttle:30,1')->name('api.v1.onboarding.education.validate');
        Route::post('/onboarding/education-records', [OnboardingEducationController::class, 'store'])->middleware('throttle:30,1')->name('api.v1.onboarding.education.store');
        Route::patch('/onboarding/education-records/{record}', [OnboardingEducationController::class, 'update'])->whereNumber('record')->middleware('throttle:30,1')->name('api.v1.onboarding.education.update');
        Route::get('/onboarding/employment-classification', [OnboardingEmploymentClassificationController::class, 'show'])->name('api.v1.onboarding.employment-classification.show');
        Route::patch('/onboarding/employment-classification', [OnboardingEmploymentClassificationController::class, 'update'])->middleware('throttle:30,1')->name('api.v1.onboarding.employment-classification.update');
        Route::get('/onboarding/employment-history', [OnboardingEmploymentHistoryController::class, 'index'])->name('api.v1.onboarding.employment-history.index');
        Route::get('/onboarding/employment-history/{record}/documents', [EmployeeDocumentController::class, 'employmentIndex'])
            ->whereNumber('record')->middleware('throttle:30,1')->name('api.v1.onboarding.employment-history.documents');
        Route::put('/onboarding/employment-history/{record}/documents/{document}/assignment', [EmployeeDocumentController::class, 'assignEmployment'])
            ->whereNumber(['record', 'document'])->middleware('throttle:10,1')->name('api.v1.onboarding.employment-history.documents.assign');
        Route::get('/onboarding/employment-history/{record}/document-requirements', [EmployeeDocumentController::class, 'employmentRequirements'])
            ->whereNumber('record')->middleware('throttle:30,1')->name('api.v1.onboarding.employment-history.document-requirements');
        Route::post('/onboarding/employment-history/{record}/document-requirements/{requirement}/exception', [EmployeeDocumentController::class, 'requestRequirementException'])
            ->whereNumber('record')->where('requirement', '[a-z_]+')->middleware('throttle:10,1')->name('api.v1.onboarding.employment-history.document-requirements.exception');
        Route::get('/employees/{employee}/onboarding/employment-history/{record}/document-requirements', [EmployeeDocumentController::class, 'hrEmploymentRequirements'])
            ->whereNumber(['employee', 'record'])->middleware('throttle:30,1')->name('api.v1.employees.onboarding.employment-history.document-requirements');
        Route::put('/employees/{employee}/onboarding/employment-history/{record}/document-requirements/{requirement}', [EmployeeDocumentController::class, 'manageEmploymentRequirement'])
            ->whereNumber(['employee', 'record'])->where('requirement', '[a-z_]+')->middleware('throttle:20,1')->name('api.v1.employees.onboarding.employment-history.document-requirements.update');
        Route::post('/onboarding/employment-history', [OnboardingEmploymentHistoryController::class, 'store'])->middleware('throttle:30,1')->name('api.v1.onboarding.employment-history.store');
        Route::put('/onboarding/employment-history/order', [OnboardingEmploymentHistoryController::class, 'reorder'])->middleware('throttle:30,1')->name('api.v1.onboarding.employment-history.order');
        Route::put('/onboarding/employment-history/latest-employer', [OnboardingEmploymentHistoryController::class, 'confirmLatest'])->middleware('throttle:20,1')->name('api.v1.onboarding.employment-history.confirm-latest');
        Route::patch('/onboarding/employment-history/{record}', [OnboardingEmploymentHistoryController::class, 'update'])->whereNumber('record')->middleware('throttle:30,1')->name('api.v1.onboarding.employment-history.update');
        Route::delete('/onboarding/employment-history/{record}', [OnboardingEmploymentHistoryController::class, 'destroy'])->whereNumber('record')->middleware('throttle:20,1')->name('api.v1.onboarding.employment-history.destroy');
        Route::get('/me', MeController::class)->name('api.v1.me');
        Route::get('/onboarding', [EmployeeOnboardingController::class, 'show'])->name('api.v1.onboarding.show');
        Route::post('/onboarding/password', [EmployeeOnboardingController::class, 'password'])->middleware('throttle:10,1')->name('api.v1.onboarding.password.update');
        Route::post('/onboarding/profile-submit', [EmployeeOnboardingController::class, 'profile'])->middleware('throttle:10,1')->name('api.v1.onboarding.profile');
        Route::post('/onboarding/submit', [EmployeeOnboardingController::class, 'submit'])->middleware('throttle:10,1')->name('api.v1.onboarding.submit');
        Route::get('/employees/{employee}/onboarding/review-details', [EmployeeOnboardingController::class, 'reviewDetails'])
            ->whereNumber('employee')->middleware('throttle:20,1')->name('api.v1.onboarding.review-details');
        Route::post('/employees/{employee}/onboarding/review', [EmployeeOnboardingController::class, 'review'])->whereNumber('employee')->middleware('throttle:10,1')->name('api.v1.onboarding.review');
        Route::get('/onboarding/review-queue', [EmployeeOnboardingController::class, 'reviewQueue'])
            ->middleware('throttle:30,1')->name('api.v1.onboarding.review-queue');

        Route::get('/onboarding/policies', [OnboardingPolicyController::class, 'index'])->name('api.v1.onboarding.policies.index');
        Route::get('/onboarding/policies/manage', [OnboardingPolicyController::class, 'manage'])
            ->middleware('throttle:30,1')->name('api.v1.onboarding.policies.manage');
        Route::get('/onboarding/policies/manage/{policy}/content', [OnboardingPolicyController::class, 'manageContent'])
            ->whereNumber('policy')->middleware('throttle:20,1')->name('api.v1.onboarding.policies.manage-content');
        Route::get('/onboarding/policies/{policy}/content', [OnboardingPolicyController::class, 'content'])
            ->whereNumber('policy')->middleware('throttle:20,1')->name('api.v1.onboarding.policies.content');
        Route::post('/onboarding/policies/{policy}/read', [OnboardingPolicyController::class, 'read'])
            ->whereNumber('policy')->middleware('throttle:20,1')->name('api.v1.onboarding.policies.read');
        Route::post('/onboarding/policies/{policy}/accept', [OnboardingPolicyController::class, 'accept'])
            ->whereNumber('policy')->middleware('throttle:10,1')->name('api.v1.onboarding.policies.accept');
        Route::post('/onboarding/policies', [OnboardingPolicyController::class, 'upload'])
            ->middleware('throttle:10,1')->name('api.v1.onboarding.policies.upload');
        Route::patch('/onboarding/policies/{policy}', [OnboardingPolicyController::class, 'update'])
            ->whereNumber('policy')->middleware('throttle:10,1')->name('api.v1.onboarding.policies.update');
        Route::post('/onboarding/policies/{policy}/update', [OnboardingPolicyController::class, 'update'])
            ->whereNumber('policy')->middleware('throttle:10,1')->name('api.v1.onboarding.policies.update.post');
        Route::post('/onboarding/policies/{policy}/publish', [OnboardingPolicyController::class, 'publish'])
            ->whereNumber('policy')->middleware('throttle:10,1')->name('api.v1.onboarding.policies.publish');

        Route::get('/onboarding/orientation/manage', [OnboardingOrientationController::class, 'manage'])->name('api.v1.onboarding.orientation.manage');
        Route::post('/onboarding/orientation/manage', [OnboardingOrientationController::class, 'upload'])
            ->middleware('throttle:10,1')->name('api.v1.onboarding.orientation.manage.upload');
        Route::post('/onboarding/orientation/manage/{config}/update', [OnboardingOrientationController::class, 'update'])
            ->whereNumber('config')->middleware('throttle:10,1')->name('api.v1.onboarding.orientation.manage.update');
        Route::get('/onboarding/orientation/manage/{config}/content', [OnboardingOrientationController::class, 'manageContent'])
            ->whereNumber('config')->middleware('throttle:20,1')->name('api.v1.onboarding.orientation.manage.content');
        Route::get('/onboarding/orientation', [OnboardingOrientationController::class, 'show'])->name('api.v1.onboarding.orientation.show');
        Route::get('/onboarding/orientation/content', [OnboardingOrientationController::class, 'content'])
            ->middleware('throttle:10,1')->name('api.v1.onboarding.orientation.content');
        Route::post('/onboarding/orientation/progress', [OnboardingOrientationController::class, 'progress'])
            ->middleware('throttle:90,1')->name('api.v1.onboarding.orientation.progress');
        Route::post('/onboarding/orientation/sessions', [OnboardingOrientationController::class, 'startSession'])
            ->middleware('throttle:30,1')->name('api.v1.onboarding.orientation.sessions');
        Route::post('/onboarding/orientation/heartbeat', [OnboardingOrientationController::class, 'heartbeat'])
            ->middleware('throttle:120,1')->name('api.v1.onboarding.orientation.heartbeat');
        Route::get('/onboarding/orientation/captions/{lang}', [OnboardingOrientationController::class, 'captions'])
            ->where('lang', 'en|hi')->name('api.v1.onboarding.orientation.captions');
        Route::post('/onboarding/orientation/employees/{employee}/override', [OnboardingOrientationController::class, 'override'])
            ->whereNumber('employee')->middleware('throttle:20,1')->name('api.v1.onboarding.orientation.override');
        Route::get('/onboarding/orientation/compliance', [OnboardingOrientationController::class, 'compliance'])
            ->name('api.v1.onboarding.orientation.compliance');

        Route::get('/onboarding/payroll-bank-details', [OnboardingPayrollBankController::class, 'show'])
            ->name('api.v1.onboarding.payroll-bank-details.show');
        Route::put('/onboarding/payroll-bank-details', [OnboardingPayrollBankController::class, 'save'])
            ->middleware('throttle:10,1')->name('api.v1.onboarding.payroll-bank-details.save');
        Route::get('/employees/{employee}/onboarding/payroll-bank-details/review', [OnboardingPayrollBankController::class, 'reviewDetails'])
            ->whereNumber('employee')->middleware('throttle:10,1')->name('api.v1.employees.onboarding.payroll-bank-details.review-details');
        Route::put('/employees/{employee}/onboarding/payroll-bank-details/review', [OnboardingPayrollBankController::class, 'review'])
            ->whereNumber('employee')->middleware('throttle:10,1')->name('api.v1.employees.onboarding.payroll-bank-details.review');

        Route::post('/employees', [EmployeeProvisioningController::class, 'store'])
            ->middleware('throttle:10,1')->name('api.v1.employees.store');

        Route::get('/employees/archived', [EmployeeLifecycleController::class, 'index'])
            ->middleware('permission:employees.lifecycle.manage')->name('api.v1.employees.archived.index');
        Route::get('/employees/archived/{employee}', [EmployeeLifecycleController::class, 'show'])
            ->whereNumber('employee')->middleware('permission:employees.lifecycle.manage')->name('api.v1.employees.archived.show');
        Route::post('/employees/{employee}/archive', [EmployeeLifecycleController::class, 'archive'])
            ->whereNumber('employee')->middleware(['permission:employees.lifecycle.manage', 'throttle:5,1'])->name('api.v1.employees.archive');
        Route::post('/employees/archived/{employee}/restore', [EmployeeLifecycleController::class, 'restore'])
            ->whereNumber('employee')->middleware(['permission:employees.lifecycle.manage', 'throttle:5,1'])->name('api.v1.employees.archived.restore');
        Route::post('/employees/{employee}/reactivate', [EmployeeLifecycleController::class, 'reactivate'])
            ->whereNumber('employee')->middleware(['permission:employees.lifecycle.manage', 'throttle:5,1'])->name('api.v1.employees.reactivate');

        Route::get('/notifications', [NotificationController::class, 'index'])->name('api.v1.notifications.index');
        Route::get('/notifications/counts', [NotificationController::class, 'counts'])->name('api.v1.notifications.counts');
        Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])
            ->middleware('throttle:60,1')->name('api.v1.notifications.read');

        Route::get('/official-duty-requests', [OfficialDutyController::class, 'index'])
            ->middleware('permission:official-duty.requests.manage-own')->name('api.v1.official-duty.index');
        Route::post('/official-duty-requests', [OfficialDutyController::class, 'store'])
            ->middleware(['permission:official-duty.requests.manage-own', 'throttle:10,1'])->name('api.v1.official-duty.store');
        Route::post('/employees/{employee}/official-duty-requests', [OfficialDutyController::class, 'assign'])
            ->whereNumber('employee')->middleware(['permission:official-duty.requests.assign', 'throttle:10,1'])->name('api.v1.official-duty.assign');
        Route::get('/reporting/official-duty-requests', [OfficialDutyController::class, 'review'])
            ->middleware('permission:official-duty.requests.decide')->name('api.v1.official-duty.review');
        Route::post('/official-duty-requests/{duty}/decision', [OfficialDutyController::class, 'decide'])
            ->whereNumber('duty')->middleware(['permission:official-duty.requests.decide', 'throttle:20,1'])->name('api.v1.official-duty.decide');
        Route::post('/official-duty-requests/{duty}/cancel', [OfficialDutyController::class, 'cancel'])
            ->whereNumber('duty')->middleware(['permission:official-duty.requests.manage-own', 'throttle:10,1'])->name('api.v1.official-duty.cancel');
        Route::post('/official-duty-requests/{duty}/revoke', [OfficialDutyController::class, 'revoke'])
            ->whereNumber('duty')->middleware(['permission:official-duty.requests.decide', 'throttle:20,1'])->name('api.v1.official-duty.revoke');
        Route::patch('/official-duty-requests/{duty}', [OfficialDutyController::class, 'correct'])
            ->whereNumber('duty')->middleware(['permission:official-duty.requests.decide', 'throttle:10,1'])->name('api.v1.official-duty.correct');

        Route::get('/approvals', [CentralApprovalController::class, 'index'])->name('api.v1.approvals.index');
        Route::get('/approvals/counts', [CentralApprovalController::class, 'counts'])->name('api.v1.approvals.counts');
        Route::get('/approvals/{category}/{id}', [CentralApprovalController::class, 'show'])
            ->whereIn('category', ['wfh', 'official_duty', 'overtime', 'attendance_correction', 'tcr', 'incentive', 'leave', 'finance_expense', 'finance_invoice', 'finance_revenue'])->whereNumber('id')->name('api.v1.approvals.show');
        Route::post('/approvals/{category}/{id}/decision', [CentralApprovalController::class, 'decide'])
            ->whereIn('category', ['wfh', 'official_duty', 'overtime', 'attendance_correction', 'tcr', 'incentive', 'leave', 'finance_expense', 'finance_invoice', 'finance_revenue'])->whereNumber('id')
            ->middleware('throttle:20,1')->name('api.v1.approvals.decide');

        Route::get('/finance/reports', [ProjectFinanceController::class, 'organizationReport'])
            ->middleware('permission:finance.organization.view')->name('api.v1.finance.reports.index');
        Route::patch('/finance/policy/monthly-cost-basis-hours', [ProjectFinanceController::class, 'configureCostBasis'])
            ->middleware('permission:finance.policy.manage')->name('api.v1.finance.policy.cost-basis.update');
        Route::get('/finance/expense-categories', [ProjectFinanceController::class, 'expenseCategories'])
            ->middleware('permission:finance.project.view')->name('api.v1.finance.expense-categories.index');
        Route::patch('/finance/expense-categories/{category}/allocation-method', [ProjectFinanceController::class, 'updateExpenseAllocationMethod'])
            ->whereNumber('category')->middleware('permission:finance.policy.manage')->name('api.v1.finance.expense-categories.allocation-method.update');
        Route::post('/finance/expenses', [ProjectFinanceController::class, 'submitExpense'])
            ->middleware(['permission:finance.expenses.submit', 'throttle:20,1'])->name('api.v1.finance.expenses.store');
        Route::post('/finance/expenses/{expense}/documents', [ProjectFinanceController::class, 'uploadExpenseDocument'])
            ->whereNumber('expense')->middleware(['permission:finance.expenses.submit', 'throttle:10,1'])->name('api.v1.finance.expenses.documents.store');
        Route::get('/finance/expenses/{expense}/documents/{document}', [ProjectFinanceController::class, 'downloadExpenseDocument'])
            ->whereNumber('expense')->whereNumber('document')->middleware('permission:finance.project.view')->name('api.v1.finance.expenses.documents.show');
        Route::post('/finance/expenses/{expense}/allocations', [ProjectFinanceController::class, 'allocateExpense'])
            ->whereNumber('expense')->middleware('permission:finance.expense-allocations.manage')->name('api.v1.finance.expenses.allocations.store');

        Route::get('/finance/vendors', [ProjectFinanceController::class, 'vendors'])
            ->middleware('permission:finance.project.view')->name('api.v1.finance.vendors.index');
        Route::post('/finance/vendors', [ProjectFinanceController::class, 'createVendor'])
            ->middleware(['permission:finance.expenses.submit', 'throttle:20,1'])->name('api.v1.finance.vendors.store');
        Route::patch('/finance/expenses/{expense}/payment', [ProjectFinanceController::class, 'recordVendorPayment'])
            ->whereNumber('expense')->middleware('throttle:20,1')->name('api.v1.finance.expenses.payment.update');
        Route::post('/finance/periods/lock', [ProjectFinanceController::class, 'lockPeriod'])
            ->middleware(['permission:finance.policy.manage', 'throttle:10,1'])->name('api.v1.finance.periods.lock');

        Route::get('/projects/{project}/finance', [ProjectFinanceController::class, 'report'])
            ->whereNumber('project')->middleware('permission:finance.project.view')->name('api.v1.projects.finance.show');
        Route::get('/projects/{project}/finance/details', [ProjectFinanceController::class, 'details'])
            ->whereNumber('project')->middleware('permission:finance.project.view')->name('api.v1.projects.finance.details');
        Route::get('/projects/{project}/finance/export', [ProjectFinanceController::class, 'export'])
            ->whereNumber('project')->middleware('permission:finance.project.view')->name('api.v1.projects.finance.export');
        Route::patch('/projects/{project}/finance/budget', [ProjectFinanceController::class, 'updateBudget'])
            ->whereNumber('project')->middleware('permission:finance.revenue.manage')->name('api.v1.projects.finance.budget.update');
        Route::post('/projects/{project}/finance/revenue-records', [ProjectFinanceController::class, 'submitRevenue'])
            ->whereNumber('project')->middleware(['permission:finance.revenue.manage', 'throttle:20,1'])->name('api.v1.projects.finance.revenue.store');
        Route::post('/projects/{project}/finance/revenue-records/{record}/reversal', [ProjectFinanceController::class, 'reverseRevenue'])
            ->whereNumber('project')->whereNumber('record')->middleware(['permission:finance.revenue.manage', 'throttle:10,1'])->name('api.v1.projects.finance.revenue.reverse');
        Route::post('/projects/{project}/finance/invoices', [ProjectFinanceController::class, 'submitInvoice'])
            ->whereNumber('project')->middleware(['permission:finance.invoices.manage', 'throttle:20,1'])->name('api.v1.projects.finance.invoices.store');
        Route::post('/projects/{project}/finance/invoices/{invoice}/payments', [ProjectFinanceController::class, 'recordPayment'])
            ->whereNumber('project')->whereNumber('invoice')->middleware(['permission:finance.revenue.manage', 'throttle:30,1'])->name('api.v1.projects.finance.invoice-payments.store');
        Route::post('/projects/{project}/finance/invoices/{invoice}/payments/{payment}/reversal', [ProjectFinanceController::class, 'reversePayment'])
            ->whereNumber('project')->whereNumber('invoice')->whereNumber('payment')->middleware(['permission:finance.revenue.manage', 'throttle:10,1'])->name('api.v1.projects.finance.invoice-payments.reverse');
        Route::post('/projects/{project}/finance/employee-cost-allocations', [ProjectFinanceController::class, 'allocateEmployeeCosts'])
            ->whereNumber('project')->middleware(['permission:finance.employee-costs.manage', 'throttle:10,1'])->name('api.v1.projects.finance.employee-costs.allocate');

        Route::get('/employees/{employee}/office-assignments', [EmployeeOfficeAssignmentController::class, 'index'])
            ->whereNumber('employee')->name('api.v1.employees.office-assignments.index');
        Route::post('/employees/{employee}/office-assignments', [EmployeeOfficeAssignmentController::class, 'store'])
            ->whereNumber('employee')->middleware('throttle:10,1')->name('api.v1.employees.office-assignments.store');
        Route::post('/employees/{employee}/office-assignments/{assignment}/cancel', [EmployeeOfficeAssignmentController::class, 'cancel'])
            ->whereNumber('employee')->whereNumber('assignment')->middleware('throttle:10,1')->name('api.v1.employees.office-assignments.cancel');

        Route::post('/desktop/enrollments', [DesktopDeviceController::class, 'enroll'])
            ->middleware([RequireDesktopTls::class, 'throttle:5,1'])->name('api.v1.desktop.enrollments.store');
        Route::get('/desktop/devices', [DesktopDeviceController::class, 'index'])
            ->middleware(RequireDesktopTls::class)->name('api.v1.desktop.devices.index');
        Route::post('/desktop/devices/{device}/revoke', [DesktopDeviceController::class, 'revoke'])
            ->whereNumber('device')->middleware([RequireDesktopTls::class, 'throttle:10,1'])->name('api.v1.desktop.devices.revoke');
        Route::get('/desktop/presence', [DesktopPresenceController::class, 'index'])
            ->middleware([RequireDesktopTls::class, 'throttle:30,1'])->name('api.v1.desktop.presence.index');

        Route::post('/attendance/work-sessions', [AttendanceSessionController::class, 'start'])
            ->middleware('throttle:10,1')->name('api.v1.attendance.sessions.start');
        Route::post('/attendance/work-sessions/{session}/end', [AttendanceSessionController::class, 'end'])
            ->whereNumber('session')->middleware('throttle:10,1')->name('api.v1.attendance.sessions.end');
        Route::post('/attendance/work-sessions/{session}/breaks', [AttendanceSessionController::class, 'startBreak'])
            ->whereNumber('session')->middleware('throttle:10,1')->name('api.v1.attendance.breaks.start');
        Route::post('/attendance/work-sessions/{session}/breaks/{break}/end', [AttendanceSessionController::class, 'endBreak'])
            ->whereNumber('session')->whereNumber('break')->middleware('throttle:10,1')->name('api.v1.attendance.breaks.end');

        Route::get('/attendance/work-sessions/{session}/work-mode', [WorkModeController::class, 'current'])
            ->whereNumber('session')->name('api.v1.attendance.work-mode.current');
        Route::post('/attendance/work-sessions/{session}/work-mode', [WorkModeController::class, 'switch'])
            ->whereNumber('session')->middleware('throttle:20,1')->name('api.v1.attendance.work-mode.switch');
        Route::get('/attendance/me/work-modes', [WorkModeController::class, 'ownHistory'])
            ->name('api.v1.attendance.me.work-modes');
        Route::get('/attendance/employees/{employee}/work-modes', [WorkModeController::class, 'employeeHistory'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.work-modes');
        Route::get('/attendance/me/days/{date}/work-mode-summary', [WorkModeController::class, 'ownSummary'])
            ->name('api.v1.attendance.me.work-mode-summary');
        Route::get('/attendance/employees/{employee}/days/{date}/work-mode-summary', [WorkModeController::class, 'employeeSummary'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.work-mode-summary');
        Route::get('/attendance/me/activity-report', [WorkModeController::class, 'ownActivityReport'])
            ->name('api.v1.attendance.me.activity-report');
        Route::get('/attendance/employees/{employee}/activity-report', [WorkModeController::class, 'employeeActivityReport'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.activity-report');
        Route::get('/attendance/employees/{employee}/activity-export', [WorkModeController::class, 'employeeActivityExport'])
            ->whereNumber('employee')->middleware('throttle:5,1')->name('api.v1.attendance.employees.activity-export');
        Route::get('/attendance/system-work/blocked-attempts', [WorkModeController::class, 'blockedAttempts'])
            ->name('api.v1.attendance.system-work.blocked-attempts');
        Route::get('/attendance/system-work/heartbeat-loss-closures', [WorkModeController::class, 'heartbeatLossClosures'])
            ->name('api.v1.attendance.system-work.heartbeat-loss-closures');
        Route::get('/attendance/system-work/invalid-checkins', [WorkModeController::class, 'invalidSystemWorkCheckins'])
            ->name('api.v1.attendance.system-work.invalid-checkins');
        Route::get('/attendance/admin/records', [AdminAttendanceController::class, 'records'])
            ->name('api.v1.attendance.admin.records');
        Route::get('/attendance/admin/reconciliation', [AdminAttendanceController::class, 'reconciliation'])
            ->name('api.v1.attendance.admin.reconciliation');
        Route::get('/attendance/admin/login-logout', [AdminAttendanceController::class, 'loginLogout'])
            ->name('api.v1.attendance.admin.login-logout');
        Route::get('/attendance/admin/exceptions', [AdminAttendanceController::class, 'exceptionsAndTcr'])
            ->name('api.v1.attendance.admin.exceptions');
        Route::get('/attendance/admin/overrides', [AdminAttendanceController::class, 'overrides'])
            ->name('api.v1.attendance.admin.overrides');
        Route::post('/attendance/admin/days/{day}/override', [AdminAttendanceController::class, 'overrideFinalStatus'])
            ->whereNumber('day')->middleware('throttle:20,1')->name('api.v1.attendance.admin.days.override');
        Route::post('/attendance/admin/exceptions/{exception}/resolve', [AdminAttendanceController::class, 'resolveException'])
            ->whereNumber('exception')->middleware('throttle:20,1')->name('api.v1.attendance.admin.exceptions.resolve');
        Route::get('/attendance/admin/employees/{employee}/profile', [AdminAttendanceController::class, 'employeeProfile'])
            ->whereNumber('employee')->name('api.v1.attendance.admin.employees.profile');
        Route::get('/attendance/me/days/{date}/work-summary', [AttendanceWorkSummaryController::class, 'own'])
            ->name('api.v1.attendance.me.work-summary');
        Route::get('/attendance/me/work-sessions/{session}/work-summary', [AttendanceWorkSummaryController::class, 'ownSession'])
            ->whereNumber('session')->name('api.v1.attendance.me.session-work-summary');
        Route::put('/attendance/me/work-sessions/{session}/work-summary', [AttendanceWorkSummaryController::class, 'saveSession'])
            ->whereNumber('session')->middleware('throttle:20,1')->name('api.v1.attendance.me.session-work-summary.save');
        Route::post('/attendance/me/work-sessions/{session}/work-summary/submit', [AttendanceWorkSummaryController::class, 'submitSession'])
            ->whereNumber('session')->middleware('throttle:10,1')->name('api.v1.attendance.me.session-work-summary.submit');
        Route::post('/attendance/me/days/{date}/work-summary', [AttendanceWorkSummaryController::class, 'submit'])
            ->middleware('throttle:10,1')->name('api.v1.attendance.me.work-summary.submit');
        Route::get('/attendance/me/task-time/current', [TaskTimeController::class, 'current'])
            ->name('api.v1.attendance.me.task-time.current');
        Route::post('/attendance/me/task-time/pause-on-tab-close', [TaskTimeController::class, 'pauseOnTabClose'])
            ->middleware('throttle:20,1')->name('api.v1.attendance.me.task-time.pause-on-tab-close');
        Route::get('/attendance/me/task-time/days/{date}', [TaskTimeController::class, 'day'])
            ->where('date', '\\d{4}-\\d{2}-\\d{2}')->name('api.v1.attendance.me.task-time.day');
        Route::post('/projects/{project}/tasks/{task}/task-time/start', [TaskTimeController::class, 'start'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1')->name('api.v1.projects.tasks.task-time.start');
        Route::post('/projects/{project}/tasks/{task}/task-time/resume', [TaskTimeController::class, 'resume'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1')->name('api.v1.projects.tasks.task-time.resume');
        Route::post('/projects/{project}/tasks/{task}/task-time/pause', [TaskTimeController::class, 'pause'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1')->name('api.v1.projects.tasks.task-time.pause');
        Route::post('/projects/{project}/tasks/{task}/task-time/stop', [TaskTimeController::class, 'stop'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1')->name('api.v1.projects.tasks.task-time.stop');
        Route::post('/projects/{project}/tasks/{task}/task-time/switch', [TaskTimeController::class, 'switch'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1')->name('api.v1.projects.tasks.task-time.switch');
        Route::get('/attendance/employees/{employee}/days/{date}/work-summary', [AttendanceWorkSummaryController::class, 'employee'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.work-summary');

        Route::get('/attendance/me/days', [AttendanceQueryController::class, 'ownHistory'])->name('api.v1.attendance.me.days');
        Route::get('/attendance/me/summary', [AttendanceQueryController::class, 'ownSummary'])->name('api.v1.attendance.me.summary');
        Route::get('/attendance/discrepancies', [AttendanceDiscrepancyController::class, 'index'])
            ->name('api.v1.attendance.discrepancies.index');
        Route::get('/attendance/reconciliations', [AttendanceReconciliationController::class, 'index'])
            ->middleware('permission:attendance.reconciliation.review')
            ->name('api.v1.attendance.reconciliations.index');
        Route::get('/attendance/reconciliation-rules', [AttendanceReconciliationController::class, 'rules'])
            ->middleware('permission:attendance.reconciliation.review')
            ->name('api.v1.attendance.reconciliation-rules.index');
        Route::get('/attendance/reconciliation-rules/history', [AttendanceReconciliationController::class, 'ruleHistory'])
            ->middleware('permission:attendance.reconciliation.review')
            ->name('api.v1.attendance.reconciliation-rules.history');
        Route::put('/attendance/reconciliation-rules', [AttendanceReconciliationController::class, 'publishRules'])
            ->middleware(['permission:attendance.reconciliation.rules.manage', 'throttle:10,1'])->name('api.v1.attendance.reconciliation-rules.publish');
        Route::post('/attendance/reconciliations/{reconciliation}/decision', [AttendanceReconciliationController::class, 'decide'])
            ->whereNumber('reconciliation')->middleware(['permission:attendance.reconciliation.review', 'throttle:20,1'])->name('api.v1.attendance.reconciliations.decision');
        Route::post('/attendance/reconciliations/{reconciliation}/unlock', [AttendanceReconciliationController::class, 'unlock'])
            ->whereNumber('reconciliation')->middleware(['permission:attendance.reconciliation.unlock', 'throttle:10,1'])->name('api.v1.attendance.reconciliations.unlock');
        Route::post('/attendance/discrepancies/{exception}/acknowledge', [AttendanceReconciliationController::class, 'acknowledge'])
            ->whereNumber('exception')->middleware(['permission:attendance.reconciliation.review', 'throttle:20,1'])->name('api.v1.attendance.discrepancies.acknowledge');
        Route::post('/attendance/discrepancies/{exception}/resolve', [AttendanceReconciliationController::class, 'resolve'])
            ->whereNumber('exception')->middleware(['permission:attendance.reconciliation.review', 'throttle:20,1'])->name('api.v1.attendance.discrepancies.resolve');
        Route::get('/attendance/employees/{employee}/days', [AttendanceQueryController::class, 'history'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.days');
        Route::get('/attendance/employees/{employee}/summary', [AttendanceQueryController::class, 'summary'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.summary');
        Route::get('/attendance/employees/{employee}/location-events', [AttendanceQueryController::class, 'locationEvents'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.location-events');
        Route::get('/attendance/employees/{employee}/export', [AttendanceQueryController::class, 'export'])
            ->whereNumber('employee')->middleware('throttle:5,1')->name('api.v1.attendance.employees.export');

        Route::get('/attendance/me/corrections', [AttendanceCorrectionController::class, 'index'])
            ->name('api.v1.attendance.corrections.own');
        Route::post('/attendance/corrections', [AttendanceCorrectionController::class, 'store'])
            ->middleware('throttle:10,1')->name('api.v1.attendance.corrections.store');
        Route::get('/attendance/corrections/review-queue', [AttendanceCorrectionController::class, 'reviewQueue'])
            ->name('api.v1.attendance.corrections.review-queue');
        Route::post('/attendance/corrections/{correction}/decision', [AttendanceCorrectionController::class, 'decide'])
            ->whereNumber('correction')->middleware('throttle:20,1')->name('api.v1.attendance.corrections.decide');
        Route::post('/attendance/days/{day}/reconcile', [AttendanceReconciliationController::class, 'store'])
            ->whereNumber('day')->middleware('throttle:10,1')->name('api.v1.attendance.days.reconcile');

        Route::get('/overtime/me/requests', [OvertimeRequestController::class, 'own'])->name('api.v1.overtime.me.requests');
        Route::post('/overtime/requests', [OvertimeRequestController::class, 'store'])
            ->middleware('throttle:10,1')->name('api.v1.overtime.requests.store');
        Route::get('/overtime/requests/review-queue', [OvertimeRequestController::class, 'reviewQueue'])
            ->name('api.v1.overtime.requests.review-queue');
        Route::post('/overtime/requests/{overtimeRequest}/decision', [OvertimeRequestController::class, 'decide'])
            ->whereNumber('overtimeRequest')->middleware('throttle:20,1')->name('api.v1.overtime.requests.decide');
        Route::post('/overtime/requests/{overtimeRequest}/cancel', [OvertimeRequestController::class, 'cancel'])
            ->whereNumber('overtimeRequest')->middleware('throttle:10,1')->name('api.v1.overtime.requests.cancel');

        Route::get('/me/workspaces', [WorkspaceController::class, 'index'])->name('api.v1.me.workspaces');
        Route::get('/dashboard', WorkspaceDashboardController::class)->name('api.v1.dashboard.show');
        Route::get('/admin-dashboard', AdminDashboardController::class)
            ->middleware('permission:organization.dashboard.view')->name('api.v1.admin-dashboard.show');
        Route::get('/admin-dashboard/export', [AdminDashboardController::class, 'export'])
            ->middleware(['permission:organization.dashboard.view', 'permission:finance.organization.view', 'throttle:5,1'])
            ->name('api.v1.admin-dashboard.export');
        Route::get('/me/workspace', [WorkspaceController::class, 'active'])->name('api.v1.me.workspace.active');
        Route::put('/me/workspace', [WorkspaceController::class, 'update'])
            ->middleware('throttle:10,1')->block(10, 10)->name('api.v1.me.workspace.switch');

        Route::get('/biometric/devices', [BiometricManagementController::class, 'indexDevices'])->name('api.v1.biometric.devices.index');
        Route::post('/biometric/devices', [BiometricManagementController::class, 'storeDevice'])
            ->middleware('throttle:20,1')->name('api.v1.biometric.devices.store');
        Route::get('/biometric/devices/{device}', [BiometricManagementController::class, 'showDevice'])
            ->whereNumber('device')->name('api.v1.biometric.devices.show');
        Route::get('/biometric/devices/{device}/history', [BiometricManagementController::class, 'deviceHistory'])
            ->whereNumber('device')->name('api.v1.biometric.devices.history');
        Route::patch('/biometric/devices/{device}', [BiometricManagementController::class, 'updateDevice'])
            ->whereNumber('device')->middleware('throttle:30,1')->name('api.v1.biometric.devices.update');
        Route::post('/biometric/devices/{device}/archive', [BiometricManagementController::class, 'archiveDevice'])
            ->whereNumber('device')->middleware('throttle:10,1')->name('api.v1.biometric.devices.archive');
        Route::post('/biometric/devices/{device}/credentials/rotate', [BiometricManagementController::class, 'rotateCredential'])
            ->whereNumber('device')->middleware('throttle:5,1')->name('api.v1.biometric.devices.credentials.rotate');
        Route::delete('/biometric/devices/{device}/credentials', [BiometricManagementController::class, 'revokeCredentials'])
            ->whereNumber('device')->middleware('throttle:5,1')->name('api.v1.biometric.devices.credentials.revoke');

        Route::get('/biometric/devices/{device}/employee-mappings', [BiometricManagementController::class, 'mappingHistory'])
            ->whereNumber('device')->name('api.v1.biometric.devices.mappings.index');
        Route::get('/biometric/devices/{device}/unmapped-identifiers', [BiometricManagementController::class, 'unmappedIdentifiers'])
            ->whereNumber('device')->middleware('throttle:60,1')->name('api.v1.biometric.devices.unmapped-identifiers');
        Route::post('/biometric/devices/{device}/employee-mappings', [BiometricManagementController::class, 'assignMapping'])
            ->whereNumber('device')->middleware('throttle:20,1')->name('api.v1.biometric.devices.mappings.store');
        Route::post('/biometric/employee-mappings/{mapping}/cancel', [BiometricManagementController::class, 'cancelMapping'])
            ->whereNumber('mapping')->middleware('throttle:20,1')->name('api.v1.biometric.mappings.cancel');
        Route::post('/biometric/devices/{device}/attendance-imports/preview', [BiometricManagementController::class, 'previewImport'])
            ->whereNumber('device')->middleware('throttle:10,1')->name('api.v1.biometric.imports.preview');
        Route::post('/biometric/devices/{device}/attendance-imports/confirm', [BiometricManagementController::class, 'confirmImport'])
            ->whereNumber('device')->middleware('throttle:10,1')->name('api.v1.biometric.imports.confirm');
        Route::post('/biometric/devices/{device}/historical-imports', [BiometricManagementController::class, 'uploadHistoricalImport'])
            ->whereNumber('device')->middleware('throttle:5,1')->name('api.v1.biometric.historical-imports.store');
        Route::post('/biometric/historical-imports/{import}/confirm', [BiometricManagementController::class, 'confirmHistoricalImport'])
            ->whereNumber('import')->middleware('throttle:10,1')->name('api.v1.biometric.historical-imports.confirm');
        Route::post('/biometric/historical-imports/{import}/resume', [BiometricManagementController::class, 'resumeHistoricalImport'])
            ->whereNumber('import')->middleware('throttle:10,1')->name('api.v1.biometric.historical-imports.resume');
        Route::get('/biometric/historical-imports/{import}', [BiometricManagementController::class, 'showHistoricalImport'])
            ->whereNumber('import')->middleware('throttle:60,1')->name('api.v1.biometric.historical-imports.show');
        Route::get('/biometric/historical-imports/{import}/records', [BiometricManagementController::class, 'historicalImportRecords'])
            ->whereNumber('import')->middleware('throttle:60,1')->name('api.v1.biometric.historical-imports.records');
        Route::get('/biometric/historical-imports/{import}/source', [BiometricManagementController::class, 'downloadHistoricalImportSource'])
            ->whereNumber('import')->middleware('throttle:10,1')->name('api.v1.biometric.historical-imports.source');
        Route::get('/biometric/devices/{device}/ingestion-batches', [BiometricManagementController::class, 'indexBatches'])
            ->whereNumber('device')->name('api.v1.biometric.batches.index');
        Route::get('/biometric/ingestion-batches/{batch}', [BiometricManagementController::class, 'showBatch'])
            ->whereNumber('batch')->name('api.v1.biometric.batches.show');

        Route::prefix('/me/mfa')->name('api.v1.me.mfa.')->middleware('throttle:mfa-sensitive')->group(function (): void {
            Route::get('/', [MfaController::class, 'status'])->name('status');
            Route::post('/enrollment', [MfaController::class, 'enroll'])->name('enroll');
            Route::post('/enrollment/confirm', [MfaController::class, 'confirm'])->name('confirm');
            Route::post('/recovery-codes', [MfaController::class, 'regenerateRecoveryCodes'])->name('recovery-codes');
            Route::delete('/', [MfaController::class, 'disable'])->name('disable');
        });

        Route::get('/employee-invitations', [EmployeeInvitationController::class, 'index'])
            ->name('api.v1.employee-invitations.index');
        Route::post('/employee-invitations', [EmployeeInvitationController::class, 'store'])
            ->middleware('throttle:10,1')->name('api.v1.employee-invitations.store');
        Route::post('/employee-invitations/{invitation}/cancel', [EmployeeInvitationController::class, 'cancel'])
            ->middleware('throttle:10,1')->whereNumber('invitation')->name('api.v1.employee-invitations.cancel');
        Route::post('/employee-invitations/{invitation}/reissue', [EmployeeInvitationController::class, 'reissue'])
            ->middleware('throttle:10,1')->whereNumber('invitation')->name('api.v1.employee-invitations.reissue');

        Route::get('/shifts', [ShiftScheduleController::class, 'indexShifts'])->name('api.v1.shifts.index');
        Route::post('/shifts', [ShiftScheduleController::class, 'storeShift'])->middleware('throttle:30,1')->name('api.v1.shifts.store');
        Route::get('/shifts/{shift}', [ShiftScheduleController::class, 'showShift'])->whereNumber('shift')->name('api.v1.shifts.show');
        Route::patch('/shifts/{shift}', [ShiftScheduleController::class, 'updateShift'])->whereNumber('shift')->middleware('throttle:30,1')->name('api.v1.shifts.update');
        Route::post('/shifts/{shift}/publish', [ShiftScheduleController::class, 'publishShift'])->whereNumber('shift')->middleware('throttle:20,1')->name('api.v1.shifts.publish');
        Route::post('/shifts/{shift}/archive', [ShiftScheduleController::class, 'archiveShift'])->whereNumber('shift')->middleware('throttle:20,1')->name('api.v1.shifts.archive');

        Route::get('/work-schedules', [ShiftScheduleController::class, 'indexSchedules'])->name('api.v1.work-schedules.index');
        Route::post('/work-schedules', [ShiftScheduleController::class, 'storeSchedule'])->middleware('throttle:30,1')->name('api.v1.work-schedules.store');
        Route::get('/work-schedules/{schedule}', [ShiftScheduleController::class, 'showSchedule'])->whereNumber('schedule')->name('api.v1.work-schedules.show');
        Route::patch('/work-schedules/{schedule}', [ShiftScheduleController::class, 'updateSchedule'])->whereNumber('schedule')->middleware('throttle:30,1')->name('api.v1.work-schedules.update');
        Route::put('/work-schedules/{schedule}/days/{dayOfWeek}', [ShiftScheduleController::class, 'setScheduleDay'])->whereNumber('schedule')->whereNumber('dayOfWeek')->middleware('throttle:30,1')->name('api.v1.work-schedules.days.update');
        Route::post('/work-schedules/{schedule}/publish', [ShiftScheduleController::class, 'publishSchedule'])->whereNumber('schedule')->middleware('throttle:20,1')->name('api.v1.work-schedules.publish');
        Route::post('/work-schedules/{schedule}/archive', [ShiftScheduleController::class, 'archiveSchedule'])->whereNumber('schedule')->middleware('throttle:20,1')->name('api.v1.work-schedules.archive');

        Route::post('/shift-assignments/bulk', [ShiftScheduleController::class, 'storeBulkAssignments'])->middleware('throttle:10,1')->name('api.v1.shift-assignments.bulk');
        Route::get('/employees/{employee}/shift-assignments', [ShiftScheduleController::class, 'assignmentHistory'])->whereNumber('employee')->name('api.v1.employees.shift-assignments.index');
        Route::post('/employees/{employee}/shift-assignments', [ShiftScheduleController::class, 'storeAssignment'])->whereNumber('employee')->middleware('throttle:20,1')->name('api.v1.employees.shift-assignments.store');
        Route::get('/employees/{employee}/resolved-schedule', [ShiftScheduleController::class, 'resolveEmployeeSchedule'])->whereNumber('employee')->name('api.v1.employees.resolved-schedule');
        Route::post('/shift-assignments/{assignment}/cancel', [ShiftScheduleController::class, 'cancelAssignment'])->whereNumber('assignment')->middleware('throttle:20,1')->name('api.v1.shift-assignments.cancel');
        Route::post('/shift-assignments/{assignment}/replace', [ShiftScheduleController::class, 'replaceAssignment'])->whereNumber('assignment')->middleware('throttle:20,1')->name('api.v1.shift-assignments.replace');

        Route::get('/wfh-requests', [EmployeeWfhRequestController::class, 'index'])
            ->middleware('permission:wfh.requests.manage-own')->name('api.v1.wfh-requests.index');
        Route::post('/wfh-requests', [EmployeeWfhRequestController::class, 'store'])
            ->middleware(['permission:wfh.requests.manage-own', 'throttle:10,1'])->name('api.v1.wfh-requests.store');
        Route::get('/reporting/wfh-requests', [EmployeeWfhRequestController::class, 'reportingIndex'])
            ->middleware('permission:wfh.requests.decide')->name('api.v1.wfh-requests.reporting-index');
        Route::post('/wfh-requests/{wfhRequest}/approve', [EmployeeWfhRequestController::class, 'approve'])
            ->middleware(['permission:wfh.requests.decide', 'throttle:20,1'])->whereNumber('wfhRequest')->name('api.v1.wfh-requests.approve');
        Route::post('/wfh-requests/{wfhRequest}/reject', [EmployeeWfhRequestController::class, 'reject'])
            ->middleware(['permission:wfh.requests.decide', 'throttle:20,1'])->whereNumber('wfhRequest')->name('api.v1.wfh-requests.reject');
        Route::post('/wfh-requests/{wfhRequest}/cancel', [EmployeeWfhRequestController::class, 'cancel'])
            ->middleware(['permission:wfh.requests.manage-own', 'throttle:10,1'])->whereNumber('wfhRequest')->name('api.v1.wfh-requests.cancel');
        Route::post('/wfh-requests/{wfhRequest}/revoke', [EmployeeWfhRequestController::class, 'revoke'])
            ->middleware(['permission:wfh.requests.decide', 'throttle:20,1'])->whereNumber('wfhRequest')->name('api.v1.wfh-requests.revoke');

        Route::get('/tcr/daily/{workDate}', [TcrController::class, 'show'])
            ->where('workDate', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('api.v1.tcr.daily.show');
        Route::put('/tcr/daily/{workDate}', [TcrController::class, 'save'])
            ->where('workDate', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->middleware('throttle:30,1')->name('api.v1.tcr.daily.save');
        Route::post('/tcr/daily/{workDate}/prepare', [TcrController::class, 'prepare'])
            ->where('workDate', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->middleware('throttle:10,1')->name('api.v1.tcr.daily.prepare');
        Route::get('/tcr/history', [TcrController::class, 'history'])->name('api.v1.tcr.history');
        Route::post('/tcr/reports/{report}/submit', [TcrController::class, 'submit'])
            ->whereNumber('report')->middleware('throttle:10,1')->name('api.v1.tcr.reports.submit');
        Route::post('/tcr/reports/{report}/revisions', [TcrController::class, 'revise'])
            ->whereNumber('report')->middleware('throttle:10,1')->name('api.v1.tcr.reports.revisions.store');

        Route::get('/leave/types', [LeaveManagementController::class, 'types'])->name('api.v1.leave.types.index');
        Route::get('/leave/applications', [LeaveManagementController::class, 'applications'])->name('api.v1.leave.applications.index');
        Route::post('/leave/applications', [LeaveManagementController::class, 'apply'])
            ->middleware('throttle:10,1')->name('api.v1.leave.applications.store');
        Route::get('/leave/applications/{application}', [LeaveManagementController::class, 'showApplication'])
            ->whereNumber('application')->name('api.v1.leave.applications.show');
        Route::patch('/leave/applications/{application}', [LeaveManagementController::class, 'updateApplication'])
            ->whereNumber('application')->middleware('throttle:10,1')->name('api.v1.leave.applications.update');
        Route::post('/leave/applications/{application}/cancel', [LeaveManagementController::class, 'cancelApplication'])
            ->whereNumber('application')->middleware('throttle:10,1')->name('api.v1.leave.applications.cancel');
        Route::post('/leave/applications/{application}/clarification-response', [LeaveManagementController::class, 'respondToClarification'])
            ->whereNumber('application')->middleware('throttle:10,1')->name('api.v1.leave.applications.respond');
        Route::post('/leave/applications/{application}/approve', [LeaveManagementController::class, 'approveApplication'])
            ->whereNumber('application')->middleware('throttle:10,1')->name('api.v1.leave.applications.approve');
        Route::post('/leave/applications/{application}/reject', [LeaveManagementController::class, 'rejectApplication'])
            ->whereNumber('application')->middleware('throttle:10,1')->name('api.v1.leave.applications.reject');
        Route::post('/leave/applications/{application}/request-modification', [LeaveManagementController::class, 'requestModification'])
            ->whereNumber('application')->middleware('throttle:10,1')->name('api.v1.leave.applications.request-modification');
        Route::post('/leave/types', [LeaveManagementController::class, 'storeType'])
            ->middleware('throttle:20,1')->name('api.v1.leave.types.store');
        Route::get('/leave/policies', [LeaveManagementController::class, 'policies'])->name('api.v1.leave.policies.index');
        Route::post('/leave/policies', [LeaveManagementController::class, 'storePolicy'])
            ->middleware('throttle:10,1')->name('api.v1.leave.policies.store');
        Route::post('/leave/policies/{policy}/activate', [LeaveManagementController::class, 'activatePolicy'])
            ->whereNumber('policy')->middleware('throttle:10,1')->name('api.v1.leave.policies.activate');
        Route::post('/leave/policies/import', [LeaveManagementController::class, 'importPolicy'])
            ->middleware('throttle:10,1')->name('api.v1.leave.policies.import');
        Route::get('/leave/balances', [LeaveManagementController::class, 'balances'])->name('api.v1.leave.balances.index');
        Route::post('/leave/balances/opening-adjustments', [LeaveManagementController::class, 'adjustOpeningBalance'])
            ->middleware('throttle:10,1')->name('api.v1.leave.balances.opening-adjustments');

        Route::get('/meetings', [MeetingController::class, 'index'])->name('api.v1.meetings.index');
        Route::post('/meetings', [MeetingController::class, 'store'])
            ->middleware('throttle:20,1')->name('api.v1.meetings.store');
        Route::get('/meetings/{meeting}', [MeetingController::class, 'show'])
            ->whereNumber('meeting')->name('api.v1.meetings.show');
        Route::patch('/meetings/{meeting}', [MeetingController::class, 'update'])
            ->whereNumber('meeting')->middleware('throttle:20,1')->name('api.v1.meetings.update');
        Route::post('/meetings/{meeting}/cancel', [MeetingController::class, 'cancel'])
            ->whereNumber('meeting')->middleware('throttle:10,1')->name('api.v1.meetings.cancel');

        Route::get('/calendar', [CalendarController::class, 'index'])->name('api.v1.calendar.index');
        Route::post('/calendar/custom-events', [CalendarController::class, 'storeCustomEvent'])
            ->middleware('throttle:10,1')->name('api.v1.calendar.custom-events.store');

        Route::get('/performance/kpi-templates', [PerformanceManagementController::class, 'templates'])->name('api.v1.performance.kpi-templates.index');
        Route::post('/performance/kpi-templates', [PerformanceManagementController::class, 'storeTemplate'])
            ->middleware('throttle:10,1')->name('api.v1.performance.kpi-templates.store');
        Route::post('/performance/kpi-templates/{template}/activate', [PerformanceManagementController::class, 'activateTemplate'])
            ->whereNumber('template')->middleware('throttle:10,1')->name('api.v1.performance.kpi-templates.activate');
        Route::get('/performance/cycles', [PerformanceManagementController::class, 'cycles'])->name('api.v1.performance.cycles.index');
        Route::post('/performance/cycles', [PerformanceManagementController::class, 'storeCycle'])
            ->middleware('throttle:10,1')->name('api.v1.performance.cycles.store');
        Route::post('/performance/cycles/{cycle}/open', [PerformanceManagementController::class, 'openCycle'])
            ->whereNumber('cycle')->middleware('throttle:10,1')->name('api.v1.performance.cycles.open');
        Route::get('/performance/cycles/{cycle}/kpis', [PerformanceManagementController::class, 'records'])
            ->whereNumber('cycle')->name('api.v1.performance.cycles.kpis.index');
        Route::post('/performance/kpis', [PerformanceManagementController::class, 'assignKpi'])
            ->middleware('throttle:20,1')->name('api.v1.performance.kpis.store');
        Route::put('/performance/kpis/{record}/actual', [PerformanceManagementController::class, 'submitActual'])
            ->whereNumber('record')->middleware('throttle:20,1')->name('api.v1.performance.kpis.actual.update');
        Route::post('/performance/cycles/{cycle}/submit', [PerformanceManagementController::class, 'submitCycle'])
            ->whereNumber('cycle')->middleware('throttle:10,1')->name('api.v1.performance.cycles.submit');
        Route::post('/performance/kpis/{record}/review', [PerformanceManagementController::class, 'reviewKpi'])
            ->whereNumber('record')->middleware('throttle:10,1')->name('api.v1.performance.kpis.review');

        Route::get('/performance/records', [PerformanceRecordController::class, 'index'])->name('api.v1.performance.records.index');
        Route::post('/performance/records', [PerformanceRecordController::class, 'issue'])
            ->middleware('throttle:10,1')->name('api.v1.performance.records.store');
        Route::post('/performance/records/{record}/acknowledge', [PerformanceRecordController::class, 'acknowledge'])
            ->whereNumber('record')->middleware('throttle:10,1')->name('api.v1.performance.records.acknowledge');
        Route::post('/performance/records/{record}/transition', [PerformanceRecordController::class, 'transition'])
            ->whereNumber('record')->middleware('throttle:10,1')->name('api.v1.performance.records.transition');

        Route::get('/salary/history', [CompensationController::class, 'salaryHistory'])->name('api.v1.salary.history');
        Route::post('/salary/records', [CompensationController::class, 'createSalaryDraft'])
            ->middleware('throttle:10,1')->name('api.v1.salary.records.store');
        Route::post('/salary/records/{record}/activate', [CompensationController::class, 'activateSalary'])
            ->whereNumber('record')->middleware('throttle:10,1')->name('api.v1.salary.records.activate');
        Route::post('/incentives', [CompensationController::class, 'requestIncentive'])
            ->middleware('throttle:10,1')->name('api.v1.incentives.store');

        Route::get('/employees/{employee}/salary-documents', [SalaryDocumentController::class, 'index'])
            ->whereNumber('employee')->name('api.v1.employees.salary-documents.index');
        Route::post('/employees/{employee}/salary-slips', [SalaryDocumentController::class, 'uploadSlip'])
            ->whereNumber('employee')->middleware('throttle:10,1')->name('api.v1.employees.salary-slips.store');
        Route::post('/employees/{employee}/form16-documents', [SalaryDocumentController::class, 'uploadForm16'])
            ->whereNumber('employee')->middleware('throttle:10,1')->name('api.v1.employees.form16-documents.store');
        Route::get('/employees/{employee}/salary-documents/{kind}/{document}/download', [SalaryDocumentController::class, 'download'])
            ->whereNumber(['employee', 'document'])->name('api.v1.employees.salary-documents.download');

        Route::get('/assets', [AssetController::class, 'index'])->name('api.v1.assets.index');
        Route::post('/assets', [AssetController::class, 'store'])->middleware('throttle:20,1')->name('api.v1.assets.store');
        Route::post('/assets/{asset}/issue', [AssetController::class, 'issue'])
            ->whereNumber('asset')->middleware('throttle:20,1')->name('api.v1.assets.issue');
        Route::post('/asset-assignments/{assignment}/transfer', [AssetController::class, 'transfer'])
            ->whereNumber('assignment')->middleware('throttle:20,1')->name('api.v1.asset-assignments.transfer');
        Route::post('/asset-assignments/{assignment}/return', [AssetController::class, 'return'])
            ->whereNumber('assignment')->middleware('throttle:20,1')->name('api.v1.asset-assignments.return');

        Route::get('/employees/{employee}/exits', [EmployeeExitController::class, 'index'])
            ->whereNumber('employee')->name('api.v1.employees.exits.index');
        Route::post('/employee-exits', [EmployeeExitController::class, 'start'])
            ->middleware('throttle:10,1')->name('api.v1.employee-exits.store');
        Route::post('/employee-exits/{exit}/complete', [EmployeeExitController::class, 'complete'])
            ->whereNumber('exit')->middleware('throttle:10,1')->name('api.v1.employee-exits.complete');

        Route::get('/employee-directory', [EmployeeDirectoryController::class, 'index'])
            ->name('api.v1.employee-directory.index');
        Route::post('/employee-imports/preview', [EmployeeImportController::class, 'preview'])
            ->middleware('throttle:5,1')->name('api.v1.employee-imports.preview');
        Route::post('/employee-imports/{batch}/confirm', [EmployeeImportController::class, 'confirm'])
            ->whereNumber('batch')->middleware('throttle:5,1')->name('api.v1.employee-imports.confirm');
        Route::get('/employee-imports/{batch}', [EmployeeImportController::class, 'show'])
            ->whereNumber('batch')->name('api.v1.employee-imports.show');

        Route::get('/notices', [NoticeController::class, 'index'])->name('api.v1.notices.index');
        Route::get('/hr/notices', [NoticeController::class, 'manageIndex'])->name('api.v1.hr.notices.index');
        Route::post('/notices', [NoticeController::class, 'store'])
            ->middleware('throttle:10,1')->name('api.v1.notices.store');
        Route::post('/notices/{notice}/publish', [NoticeController::class, 'publish'])
            ->whereNumber('notice')->middleware('throttle:10,1')->name('api.v1.notices.publish');
        Route::post('/notices/{notice}/withdraw', [NoticeController::class, 'withdraw'])
            ->whereNumber('notice')->middleware('throttle:10,1')->name('api.v1.notices.withdraw');
        Route::post('/notices/{notice}/read', [NoticeController::class, 'markRead'])
            ->whereNumber('notice')->middleware('throttle:30,1')->name('api.v1.notices.read');

        Route::get('/hr/holidays', [HolidayManagementController::class, 'index'])->name('api.v1.hr.holidays.index');
        Route::post('/hr/holidays', [HolidayManagementController::class, 'store'])
            ->middleware('throttle:20,1')->name('api.v1.hr.holidays.store');
        Route::post('/hr/holidays/import', [HolidayManagementController::class, 'import'])
            ->middleware('throttle:10,1')->name('api.v1.hr.holidays.import');
        Route::patch('/hr/holidays/{holiday}', [HolidayManagementController::class, 'update'])
            ->whereNumber('holiday')->middleware('throttle:20,1')->name('api.v1.hr.holidays.update');
        Route::post('/hr/holidays/{holiday}/cancel', [HolidayManagementController::class, 'cancel'])
            ->whereNumber('holiday')->middleware('throttle:10,1')->name('api.v1.hr.holidays.cancel');

        foreach (['departments', 'designations', 'offices', 'teams'] as $resource) {
            Route::get('/organization/'.$resource, [OrganizationCatalogController::class, 'index'])
                ->defaults('resource', $resource)->name('api.v1.organization.'.$resource.'.index');
            Route::post('/organization/'.$resource, [OrganizationCatalogController::class, 'store'])
                ->defaults('resource', $resource)->middleware('throttle:30,1')->name('api.v1.organization.'.$resource.'.store');
            Route::patch('/organization/'.$resource.'/{id}', [OrganizationCatalogController::class, 'update'])
                ->defaults('resource', $resource)->whereNumber('id')->middleware('throttle:30,1')->name('api.v1.organization.'.$resource.'.update');
            Route::delete('/organization/'.$resource.'/{id}', [OrganizationCatalogController::class, 'archive'])
                ->defaults('resource', $resource)->whereNumber('id')->middleware('throttle:10,1')->name('api.v1.organization.'.$resource.'.archive');
        }

        Route::get('/organization/teams/{team}/members', [OrganizationStructureController::class, 'teamMembers'])
            ->whereNumber('team')->name('api.v1.organization.teams.members');
        Route::post('/organization/teams/{team}/members', [OrganizationStructureController::class, 'assignTeamMember'])
            ->whereNumber('team')->middleware('throttle:30,1')->name('api.v1.organization.teams.members.assign');
        Route::get('/organization/teams/{team}/leader', [OrganizationStructureController::class, 'currentTeamLeader'])
            ->whereNumber('team')->name('api.v1.organization.teams.leader');
        Route::get('/organization/teams/{team}/leadership-history', [OrganizationStructureController::class, 'teamLeadershipHistory'])
            ->whereNumber('team')->name('api.v1.organization.teams.leadership-history');
        Route::post('/organization/teams/{team}/leader-assignments', [OrganizationStructureController::class, 'assignTeamLeader'])
            ->whereNumber('team')->middleware('throttle:20,1')->name('api.v1.organization.teams.leader-assignments.store');
        Route::post('/organization/teams/{team}/leader-assignments/{assignment}/remove', [OrganizationStructureController::class, 'removeTeamLeader'])
            ->whereNumber('team')->whereNumber('assignment')->middleware('throttle:20,1')
            ->name('api.v1.organization.teams.leader-assignments.remove');
        Route::post('/organization/employees/{employee}/team-transfers', [OrganizationStructureController::class, 'transferTeamMember'])
            ->whereNumber('employee')->middleware('throttle:20,1')->name('api.v1.organization.employees.team-transfer');
        Route::get('/organization/employees/{employee}/team-history', [OrganizationStructureController::class, 'teamHistory'])
            ->whereNumber('employee')->name('api.v1.organization.employees.team-history');
        Route::post('/organization/reporting-relationships', [OrganizationStructureController::class, 'assignReportingRelationship'])
            ->middleware('throttle:20,1')->name('api.v1.organization.reporting-relationships.store');
        Route::get('/organization/employees/{employee}/reporting-history', [OrganizationStructureController::class, 'reportingHistory'])
            ->whereNumber('employee')->name('api.v1.organization.employees.reporting-history');
        Route::get('/organization/chart', [OrganizationStructureController::class, 'organizationChart'])
            ->name('api.v1.organization.chart');

        Route::get('/projects', [ProjectCatalogController::class, 'index'])->middleware('throttle:60,1')->name('api.v1.projects.index');
        Route::post('/projects', [ProjectCatalogController::class, 'store'])->middleware('throttle:20,1')->name('api.v1.projects.store');
        Route::get('/projects/{project}', [ProjectCatalogController::class, 'show'])->whereNumber('project')->middleware('throttle:60,1')->name('api.v1.projects.show');
        Route::patch('/projects/{project}', [ProjectCatalogController::class, 'update'])->whereNumber('project')
            ->middleware('throttle:30,1')->name('api.v1.projects.update');
        Route::post('/projects/{project}/status', [ProjectCatalogController::class, 'transition'])->whereNumber('project')
            ->middleware('throttle:20,1')->name('api.v1.projects.status');
        Route::post('/projects/{project}/archive', [ProjectCatalogController::class, 'archive'])->whereNumber('project')
            ->middleware('throttle:10,1')->name('api.v1.projects.archive');
        Route::get('/projects/{project}/history', [ProjectCatalogController::class, 'history'])->whereNumber('project')
            ->name('api.v1.projects.history');
        Route::get('/projects/{project}/members', [ProjectMembershipController::class, 'index'])->whereNumber('project')
            ->name('api.v1.projects.members.index');
        Route::get('/projects/{project}/eligible-employees', [ProjectMembershipController::class, 'eligible'])
            ->whereNumber('project')->name('api.v1.projects.eligible-employees.index');
        Route::post('/projects/{project}/members', [ProjectMembershipController::class, 'store'])->whereNumber('project')
            ->middleware('throttle:20,1')->name('api.v1.projects.members.store');
        Route::post('/projects/{project}/members/{membership}/reassign', [ProjectMembershipController::class, 'reassign'])
            ->whereNumber(['project', 'membership'])->middleware('throttle:20,1')->name('api.v1.projects.members.reassign');
        Route::post('/projects/{project}/members/{membership}/end', [ProjectMembershipController::class, 'end'])
            ->whereNumber(['project', 'membership'])->middleware('throttle:20,1')->name('api.v1.projects.members.end');
        Route::get('/projects/{project}/milestones', [ProjectWorkController::class, 'milestones'])->whereNumber('project')
            ->name('api.v1.projects.milestones.index');
        Route::post('/projects/{project}/milestones', [ProjectWorkController::class, 'addMilestone'])->whereNumber('project')
            ->middleware('throttle:20,1')->name('api.v1.projects.milestones.store');
        Route::post('/projects/{project}/milestones/{milestone}/status', [ProjectWorkController::class, 'milestoneStatus'])
            ->whereNumber(['project', 'milestone'])->middleware('throttle:20,1')->name('api.v1.projects.milestones.status');
        Route::get('/projects/{project}/deliverables', [ProjectWorkController::class, 'deliverables'])->whereNumber('project')
            ->name('api.v1.projects.deliverables.index');
        Route::post('/projects/{project}/deliverables', [ProjectWorkController::class, 'addDeliverable'])->whereNumber('project')
            ->middleware('throttle:20,1')->name('api.v1.projects.deliverables.store');
        Route::post('/projects/{project}/deliverables/{deliverable}/status', [ProjectWorkController::class, 'deliverableStatus'])
            ->whereNumber(['project', 'deliverable'])->middleware('throttle:20,1')->name('api.v1.projects.deliverables.status');
        Route::get('/projects/{project}/kpis', [ProjectWorkController::class, 'kpis'])->whereNumber('project')
            ->name('api.v1.projects.kpis.index');
        Route::post('/projects/{project}/kpis', [ProjectWorkController::class, 'addKpi'])->whereNumber('project')
            ->middleware('throttle:20,1')->name('api.v1.projects.kpis.store');
        Route::patch('/projects/{project}/kpis/{kpi}', [ProjectWorkController::class, 'updateKpi'])
            ->whereNumber(['project', 'kpi'])->middleware('throttle:20,1')->name('api.v1.projects.kpis.update');
        Route::get('/projects/{project}/tasks', [ProjectWorkController::class, 'tasks'])->whereNumber('project')
            ->middleware('throttle:60,1')->name('api.v1.projects.tasks.index');
        Route::post('/projects/{project}/tasks', [ProjectWorkController::class, 'addTask'])->whereNumber('project')
            ->middleware('throttle:30,1')->name('api.v1.projects.tasks.store');
        Route::patch('/projects/{project}/tasks/{task}', [ProjectWorkController::class, 'updateTask'])
            ->whereNumber(['project', 'task'])->middleware('throttle:30,1')->name('api.v1.projects.tasks.update');
        Route::get('/projects/{project}/tasks/{task}', [ProjectWorkController::class, 'task'])->whereNumber(['project', 'task'])
            ->name('api.v1.projects.tasks.show');
        Route::post('/projects/{project}/tasks/{task}/status', [ProjectWorkController::class, 'status'])
            ->whereNumber(['project', 'task'])->middleware('throttle:30,1')->name('api.v1.projects.tasks.status');
        Route::patch('/projects/{project}/tasks/{task}/progress', [ProjectWorkController::class, 'progress'])
            ->whereNumber(['project', 'task'])->middleware('throttle:30,1')->name('api.v1.projects.tasks.progress');
        Route::post('/projects/{project}/tasks/{task}/reassign', [ProjectWorkController::class, 'reassign'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1')->name('api.v1.projects.tasks.reassign');
        Route::get('/projects/{project}/tasks/{task}/history', [ProjectWorkController::class, 'history'])
            ->whereNumber(['project', 'task'])->name('api.v1.projects.tasks.history');
        Route::get('/projects/{project}/tasks/{task}/assignments', [ProjectWorkController::class, 'assignmentHistory'])
            ->whereNumber(['project', 'task'])->name('api.v1.projects.tasks.assignments.index');
        Route::get('/projects/{project}/tasks/{task}/comments', [ProjectWorkController::class, 'comments'])
            ->whereNumber(['project', 'task'])->name('api.v1.projects.tasks.comments.index');
        Route::post('/projects/{project}/tasks/{task}/comments', [ProjectWorkController::class, 'addComment'])
            ->whereNumber(['project', 'task'])->middleware('throttle:30,1')->name('api.v1.projects.tasks.comments.store');
        Route::get('/projects/{project}/tasks/{task}/attachments', [ProjectWorkController::class, 'attachments'])
            ->whereNumber(['project', 'task'])->name('api.v1.projects.tasks.attachments.index');
        Route::post('/projects/{project}/tasks/{task}/attachments', [ProjectWorkController::class, 'uploadAttachment'])
            ->whereNumber(['project', 'task'])->middleware('throttle:10,1')->name('api.v1.projects.tasks.attachments.store');
        Route::get('/projects/{project}/tasks/{task}/attachments/{attachment}/download', [ProjectWorkController::class, 'downloadAttachment'])
            ->whereNumber(['project', 'task', 'attachment'])->middleware('throttle:30,1')
            ->name('api.v1.projects.tasks.attachments.download');
        Route::get('/project-dashboard/employee', [ProjectDashboardController::class, 'employee'])
            ->middleware('throttle:60,1')->name('api.v1.project-dashboard.employee');
        Route::get('/project-dashboard/team', [ProjectDashboardController::class, 'team'])
            ->name('api.v1.project-dashboard.team');

        require __DIR__.'/employee-profile.php';
    });
