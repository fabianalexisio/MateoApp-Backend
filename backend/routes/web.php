<?php

use App\Http\Controllers\Api\V1\Catalog\ConsoleAssetController;
use App\Http\Controllers\Api\V1\Catalog\DashboardPreferenceController;
use App\Http\Controllers\Api\V1\Catalog\ExternalIdentityLoginController;
use App\Http\Controllers\Api\V1\Catalog\IdentityLinkController;
use App\Http\Controllers\Api\V1\Catalog\IdentityProviderCallbackController;
use App\Http\Controllers\Api\V1\Catalog\PlatformModuleController;
use App\Http\Controllers\Api\V1\Catalog\SchoolConfigurationController;
use App\Http\Controllers\Api\V1\Catalog\SchoolController;
use App\Http\Controllers\Api\V1\Catalog\SchoolInstitutionalLogoController;
use App\Http\Controllers\Api\V1\Catalog\SchoolInstitutionalProfileController;
use App\Http\Controllers\Api\V1\Catalog\SchoolInstitutionalRoleController;
use App\Http\Controllers\Api\V1\Catalog\SessionController;
use App\Http\Controllers\Api\V1\Catalog\SupportSessionController;
use App\Http\Controllers\Api\V1\Catalog\UserAvatarProfileController;
use App\Http\Controllers\Api\V1\Catalog\UserController;
use App\Http\Controllers\Api\V1\School\AcademicOrganizationController;
use App\Http\Controllers\Api\V1\School\DirectoryStaffController;
use App\Http\Controllers\Api\V1\School\EnrollmentController;
use App\Http\Controllers\Api\V1\School\MySchoolController;
use App\Http\Controllers\Api\V1\School\RegularStudentCertificateController;
use App\Http\Controllers\Api\V1\School\SchoolAssetController;
use App\Http\Controllers\Api\V1\School\SchoolDashboardPreferenceController;
use App\Http\Controllers\Api\V1\School\SchoolInvitationController;
use App\Http\Controllers\Api\V1\School\SchoolUsersController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/catalog')->name('catalog.')->group(function (): void {
    Route::get('csrf', [SessionController::class, 'csrf'])->name('csrf');
    Route::post('login', [SessionController::class, 'login'])->middleware('throttle:catalog-login')->name('login');
    Route::post('school-invitations/accept', [SchoolInvitationController::class, 'accept'])->middleware('throttle:6,1,school-invitation-accept:')->name('school.invitations.accept');
    Route::get('auth/login/providers', [ExternalIdentityLoginController::class, 'index'])->name('auth-login.providers');
    Route::get('auth/login/{provider}/redirect', [ExternalIdentityLoginController::class, 'redirect'])
        ->whereIn('provider', ['google', 'microsoft'])
        ->middleware('throttle:catalog-external-login')
        ->name('auth-login.redirect');
    Route::match(['get', 'post'], 'auth-identities/{provider}/callback', IdentityProviderCallbackController::class)
        ->whereIn('provider', ['google', 'microsoft', 'apple'])
        ->middleware('throttle:catalog-identity-callbacks')
        ->name('auth-identities.callback');

    Route::middleware(['auth', 'auth.session'])->group(function (): void {
        Route::post('logout', [SessionController::class, 'logout'])->name('logout');
        Route::get('me', [SessionController::class, 'me'])->name('me');
        Route::patch('me/password', [SessionController::class, 'changePassword'])->name('me.password');
        Route::middleware('catalog.active-user')->group(function (): void {
            Route::get('me/schools', [MySchoolController::class, 'index'])->name('school.mine');
            Route::get('schools/{school}/documents/regular-student', [RegularStudentCertificateController::class, 'index'])->name('school.documents.regular-student.index');
            Route::post('schools/{school}/documents/regular-student', [RegularStudentCertificateController::class, 'issue'])->middleware('throttle:60,1')->name('school.documents.regular-student.issue');
            Route::get('schools/{school}/documents/course-lists', [RegularStudentCertificateController::class, 'courseListIndex'])->name('school.documents.course-lists.index');
            Route::post('schools/{school}/documents/course-lists', [RegularStudentCertificateController::class, 'courseListIssue'])->middleware('throttle:60,1')->name('school.documents.course-lists.issue');
            Route::post('schools/{school}/documents/enrollment-book', [RegularStudentCertificateController::class, 'enrollmentBookIssue'])->middleware('throttle:60,1')->name('school.documents.enrollment-book.issue');
            Route::post('schools/{school}/documents/class-book', [RegularStudentCertificateController::class, 'classBookIssue'])->middleware('throttle:60,1')->name('school.documents.class-book.issue');
            Route::post('schools/{school}/assets/{purpose}', [SchoolAssetController::class, 'store'])->middleware('throttle:catalog-console-assets')->name('school.assets.store');
            Route::get('schools/{school}/assets/{asset}', [SchoolAssetController::class, 'show'])->name('school.assets.show');
            Route::get('schools/{school}/dashboard-preferences', [SchoolDashboardPreferenceController::class, 'showSchool'])->name('school.dashboard-preferences.show');
            Route::put('schools/{school}/dashboard-preferences', [SchoolDashboardPreferenceController::class, 'updateSchool'])->name('school.dashboard-preferences.update');
            Route::get('schools/{school}/school-users/memberships', [SchoolUsersController::class, 'memberships'])->name('school.users.memberships');
            Route::get('schools/{school}/school-users/memberships/{userUuid}/access-methods', [SchoolUsersController::class, 'accessMethods'])->name('school.users.access-methods');
            Route::post('schools/{school}/school-users/memberships/{userUuid}/access-methods/{provider}/start', [SchoolUsersController::class, 'startAccessLink'])->whereIn('provider', ['google', 'microsoft', 'apple'])->middleware('throttle:catalog-identity-links')->name('school.users.access-methods.start');
            Route::get('schools/{school}/school-users/memberships/{userUuid}/access-methods/launch', [SchoolUsersController::class, 'launchAccessLink'])->middleware('throttle:catalog-identity-links')->name('school.users.access-methods.launch');
            Route::post('schools/{school}/school-users/memberships/{userUuid}/access-methods/attempts/{attemptUuid}/confirm', [SchoolUsersController::class, 'confirmAccessLink'])->middleware('throttle:catalog-identity-confirmations')->name('school.users.access-methods.confirm');
            Route::delete('schools/{school}/school-users/memberships/{userUuid}/access-methods/attempts/{attemptUuid}', [SchoolUsersController::class, 'cancelAccessLink'])->middleware('throttle:catalog-identity-confirmations')->name('school.users.access-methods.cancel');
            Route::delete('schools/{school}/school-users/memberships/{userUuid}/access-methods/{identityUuid}', [SchoolUsersController::class, 'revokeAccessLink'])->middleware('throttle:catalog-identity-confirmations')->name('school.users.access-methods.revoke');
            Route::post('schools/{school}/school-users/invitations', [SchoolInvitationController::class, 'store'])->middleware('throttle:10,1,school-invitation-store:')->name('school.users.invitations.store');
            Route::put('schools/{school}/school-users/memberships/{userUuid}', [SchoolUsersController::class, 'updateMembership'])->name('school.users.membership.update');
            Route::get('schools/{school}/school-users/staff', [SchoolUsersController::class, 'staff'])->name('school.users.staff');
            Route::put('schools/{school}/school-users/staff/{staffKey}/account', [SchoolUsersController::class, 'link'])->name('school.users.link');
            Route::get('schools/{school}/directory/staff', [DirectoryStaffController::class, 'index'])->name('school.directory.staff.index');
            Route::post('schools/{school}/directory/staff-import/xlsx', [DirectoryStaffController::class, 'parseImportXlsx'])->middleware('throttle:30,1')->name('school.directory.staff-import.xlsx');
            Route::post('schools/{school}/directory/staff-import/preview', [DirectoryStaffController::class, 'previewImport'])->middleware('throttle:30,1')->name('school.directory.staff-import.preview');
            Route::post('schools/{school}/directory/staff-import', [DirectoryStaffController::class, 'import'])->middleware('throttle:10,1')->name('school.directory.staff-import.store');
            Route::get('schools/{school}/academic-organization', [AcademicOrganizationController::class, 'index'])->name('school.academic.index');
            Route::get('schools/{school}/enrollment', [EnrollmentController::class, 'index'])->name('school.enrollment.index');
            Route::get('schools/{school}/pre-enrollment/dashboard', [EnrollmentController::class, 'preEnrollmentDashboard'])->name('school.pre-enrollment.dashboard');
            Route::get('schools/{school}/pre-enrollment/family-access', [EnrollmentController::class, 'familyAccess'])->name('school.pre-enrollment.family-access');
            Route::put('schools/{school}/pre-enrollment/family-access', [EnrollmentController::class, 'setFamilyAccess'])->name('school.pre-enrollment.family-access.update');
            Route::get('schools/{school}/family/pre-enrollments', [EnrollmentController::class, 'familyPending'])->name('school.family.pre-enrollments');
            Route::get('schools/{school}/family/pre-enrollments/{preEnrollment}', [EnrollmentController::class, 'familyRecord'])->name('school.family.pre-enrollments.show');
            Route::put('schools/{school}/family/pre-enrollments/{preEnrollment}/draft', [EnrollmentController::class, 'familyDraft'])->middleware('throttle:60,1')->name('school.family.pre-enrollments.draft');
            Route::get('schools/{school}/family/pre-enrollments/{preEnrollment}/sensitive/{section}', [EnrollmentController::class, 'familySensitiveRead'])->whereIn('section', ['health', 'declarations'])->name('school.family.pre-enrollments.sensitive');
            Route::put('schools/{school}/family/pre-enrollments/{preEnrollment}/sensitive/{section}', [EnrollmentController::class, 'familySensitiveSave'])->whereIn('section', ['health', 'declarations'])->middleware('throttle:60,1')->name('school.family.pre-enrollments.sensitive.update');
            Route::post('schools/{school}/family/pre-enrollments/{preEnrollment}/confirm', [EnrollmentController::class, 'familyConfirm'])->middleware('throttle:30,1')->name('school.family.pre-enrollments.confirm');
            Route::get('schools/{school}/pre-enrollment/course-roster', [EnrollmentController::class, 'preEnrollmentCourseRoster'])->name('school.pre-enrollment.course-roster');
            Route::post('schools/{school}/pre-enrollment/{preEnrollment}/admin-confirmation', [EnrollmentController::class, 'confirmPreEnrollmentAsAdmin'])->middleware('throttle:30,1')->name('school.pre-enrollment.admin-confirmation');
            Route::get('schools/{school}/pre-enrollment/transfer/preview', [EnrollmentController::class, 'preEnrollmentTransferPreview'])->name('school.pre-enrollment.transfer-preview');
            Route::post('schools/{school}/pre-enrollment/transfer', [EnrollmentController::class, 'preEnrollmentTransferCommit'])->middleware('throttle:10,1')->name('school.pre-enrollment.transfer');
            Route::put('schools/{school}/pre-enrollment/{preEnrollment}/course', [EnrollmentController::class, 'changePreEnrollmentCourse'])->name('school.pre-enrollment.course');
            Route::put('schools/{school}/pre-enrollment/{preEnrollment}/continuation', [EnrollmentController::class, 'setPreEnrollmentContinuation'])->name('school.pre-enrollment.continuation');
            Route::post('schools/{school}/pre-enrollment/fichas.pdf', [EnrollmentController::class, 'preEnrollmentFichaPdf'])->name('school.pre-enrollment.fichas.pdf');
            Route::get('schools/{school}/pre-enrollment/guardian-candidates', [EnrollmentController::class, 'preEnrollmentGuardianCandidates'])->name('school.pre-enrollment.guardian-candidates');
            Route::get('schools/{school}/pre-enrollment/next-year/preview', [EnrollmentController::class, 'preEnrollmentNextYearPreview'])->name('school.pre-enrollment.next-year.preview');
            Route::post('schools/{school}/pre-enrollment/next-year', [EnrollmentController::class, 'preEnrollmentNextYearCreate'])->middleware('throttle:10,1')->name('school.pre-enrollment.next-year.create');
            Route::get('schools/{school}/pre-enrollment/annual-reconciliation/preview', [EnrollmentController::class, 'preEnrollmentAnnualReconciliation'])->name('school.pre-enrollment.annual-reconciliation.preview');
            Route::post('schools/{school}/pre-enrollment/annual-reconciliation/close', [EnrollmentController::class, 'closePreEnrollmentYear'])->middleware('throttle:10,1')->name('school.pre-enrollment.annual-reconciliation.close');
            Route::post('schools/{school}/pre-enrollment/annual-reconciliation/reopen', [EnrollmentController::class, 'reopenPreEnrollmentYear'])->middleware('throttle:10,1')->name('school.pre-enrollment.annual-reconciliation.reopen');
            Route::get('schools/{school}/enrollment/guardian-candidates', [EnrollmentController::class, 'enrolledGuardianCandidates'])->name('school.enrollment.guardian-candidates');
            Route::get('schools/{school}/enrollment/{enrollment}/guardian-account', [EnrollmentController::class, 'enrolledGuardianAccount'])->name('school.enrollment.guardian-account.show');
            Route::put('schools/{school}/enrollment/{enrollment}/guardian-access', [EnrollmentController::class, 'changeEnrolledGuardianAccess'])->middleware('throttle:30,1')->name('school.enrollment.guardian-access');
            Route::match(['post', 'put'], 'schools/{school}/enrollment/{enrollment}/guardian-account', [EnrollmentController::class, 'saveEnrolledGuardianAccount'])->middleware('throttle:10,1,guardian-account:')->name('school.enrollment.guardian-account.save');
            Route::get('schools/{school}/pre-enrollment/{preEnrollment}/record', [EnrollmentController::class, 'preEnrollmentRecord'])->name('school.pre-enrollment.record');
            Route::get('schools/{school}/pre-enrollment/{preEnrollment}/edit', [EnrollmentController::class, 'adminPreEnrollmentEditRead'])->name('school.pre-enrollment.edit');
            Route::put('schools/{school}/pre-enrollment/{preEnrollment}/edit', [EnrollmentController::class, 'adminPreEnrollmentEditSave'])->middleware('throttle:60,1')->name('school.pre-enrollment.edit.save');
            Route::put('schools/{school}/pre-enrollment/{preEnrollment}/sensitive/{section}', [EnrollmentController::class, 'adminPreEnrollmentSensitiveSave'])->whereIn('section', ['health', 'declarations'])->middleware('throttle:60,1')->name('school.pre-enrollment.sensitive.save');
            Route::get('schools/{school}/pre-enrollment/{preEnrollment}/sensitive/{section}', [EnrollmentController::class, 'preEnrollmentSensitiveRead'])->whereIn('section', ['health', 'declarations'])->name('school.pre-enrollment.sensitive');
            Route::get('schools/{school}/pre-enrollment/{preEnrollment}/guardian-account', [EnrollmentController::class, 'preEnrollmentGuardianAccount'])->name('school.pre-enrollment.guardian-account.show');
            Route::put('schools/{school}/pre-enrollment/{preEnrollment}/guardian-account', [EnrollmentController::class, 'updatePreEnrollmentGuardianAccount'])->middleware('throttle:10,1,guardian-account:')->name('school.pre-enrollment.guardian-account.update');
            Route::post('schools/{school}/pre-enrollment/{preEnrollment}/guardian-account', [EnrollmentController::class, 'createPreEnrollmentGuardianAccount'])->middleware('throttle:10,1,guardian-account:')->name('school.pre-enrollment.guardian-account.create');
            Route::post('schools/{school}/pre-enrollment/{preEnrollment}/guardian-review', [EnrollmentController::class, 'reviewPreEnrollmentGuardian'])->name('school.pre-enrollment.guardian-review');
            Route::post('schools/{school}/pre-enrollment/{preEnrollment}/guardians/link', [EnrollmentController::class, 'linkPreEnrollmentGuardian'])->name('school.pre-enrollment.guardians.link');
            Route::post('schools/{school}/pre-enrollment/{preEnrollment}/guardians/link-verified', [EnrollmentController::class, 'linkVerifiedPreEnrollmentGuardian'])->name('school.pre-enrollment.guardians.link-verified');
            Route::post('schools/{school}/pre-enrollment/{preEnrollment}/guardians/{link}/unlink', [EnrollmentController::class, 'unlinkPreEnrollmentGuardian'])->name('school.pre-enrollment.guardians.unlink');
            Route::get('schools/{school}/pre-enrollment/course-candidates', [EnrollmentController::class, 'preEnrollmentCourseCandidates'])->name('school.pre-enrollment.course-candidates');
            Route::post('schools/{school}/pre-enrollment/import/preview', [EnrollmentController::class, 'preEnrollmentPreview'])->name('school.pre-enrollment.import.preview');
            Route::post('schools/{school}/pre-enrollment/import', [EnrollmentController::class, 'preEnrollmentImport'])->name('school.pre-enrollment.import.store');
            Route::get('schools/{school}/enrollment/students', [EnrollmentController::class, 'students'])->name('school.enrollment.students');
            Route::get('schools/{school}/enrollment/people', [EnrollmentController::class, 'people'])->name('school.enrollment.people');
            Route::post('schools/{school}/enrollment/people', [EnrollmentController::class, 'createPerson'])->name('school.enrollment.people.store');
            Route::post('schools/{school}/enrollment/students', [EnrollmentController::class, 'createStudent'])->name('school.enrollment.students.store');
            Route::post('schools/{school}/enrollment/register', [EnrollmentController::class, 'registerStudent'])->name('school.enrollment.register');
            Route::post('schools/{school}/enrollment/students/attach', [EnrollmentController::class, 'attachStudent'])->name('school.enrollment.students.attach');
            Route::put('schools/{school}/enrollment/students/{studentKey}', [EnrollmentController::class, 'updateStudent'])->name('school.enrollment.students.update');
            Route::put('schools/{school}/enrollment/students/{studentKey}/guardian-details', [EnrollmentController::class, 'updateGuardianDetails'])->name('school.enrollment.guardians.details');
            Route::post('schools/{school}/enrollment/students/{studentKey}/guardians', [EnrollmentController::class, 'linkGuardian'])->name('school.enrollment.guardians.store');
            Route::post('schools/{school}/enrollment/students/{studentKey}/guardians/new-person', [EnrollmentController::class, 'createAndLinkGuardian'])->name('school.enrollment.guardians.create-person');
            Route::post('schools/{school}/enrollment/students/{studentKey}/guardians/{guardianLinkKey}/change', [EnrollmentController::class, 'changeGuardian'])->name('school.enrollment.guardians.change');
            Route::post('schools/{school}/enrollment/students/{studentKey}/guardians/{guardianLinkKey}/end', [EnrollmentController::class, 'endGuardian'])->name('school.enrollment.guardians.end');
            Route::get('schools/{school}/enrollment/records', [EnrollmentController::class, 'records'])->name('school.enrollment.records');
            Route::post('schools/{school}/enrollment/documents/course-list', [EnrollmentController::class, 'courseListDocument'])->name('school.enrollment.documents.course-list');
            Route::post('schools/{school}/enrollment/documents/blank-ficha.pdf', [EnrollmentController::class, 'blankFichaPdf'])->name('school.enrollment.documents.blank-ficha');
            Route::get('schools/{school}/enrollment/historical-reports', [EnrollmentController::class, 'historicalReports'])->name('school.enrollment.historical.index');
            Route::post('schools/{school}/enrollment/historical-reports/preview', [EnrollmentController::class, 'historicalPreview'])->middleware('throttle:30,1')->name('school.enrollment.historical.preview');
            Route::post('schools/{school}/enrollment/historical-reports', [EnrollmentController::class, 'historicalImport'])->middleware('throttle:10,1')->name('school.enrollment.historical.store');
            Route::post('schools/{school}/enrollment/import/preview', [EnrollmentController::class, 'previewImport'])->name('school.enrollment.import.preview');
            Route::post('schools/{school}/enrollment/import', [EnrollmentController::class, 'import'])->name('school.enrollment.import.store');
            Route::get('schools/{school}/enrollment/records/{enrollmentKey}', [EnrollmentController::class, 'show'])->name('school.enrollment.show');
            Route::post('schools/{school}/enrollment/records/{enrollmentKey}/health/read', [EnrollmentController::class, 'readHealth'])->name('school.enrollment.health.read');
            Route::post('schools/{school}/enrollment/records/{enrollmentKey}/pie-support/read', [EnrollmentController::class, 'readPieSupport'])->name('school.enrollment.pie-support.read');
            Route::post('schools/{school}/enrollment/records/{enrollmentKey}/health', [EnrollmentController::class, 'saveHealth'])->name('school.enrollment.health.save');
            Route::post('schools/{school}/enrollment/records/{enrollmentKey}/declarations/read', [EnrollmentController::class, 'readDeclarations'])->name('school.enrollment.declarations.read');
            Route::post('schools/{school}/enrollment/records/{enrollmentKey}/declarations', [EnrollmentController::class, 'saveDeclarations'])->name('school.enrollment.declarations.save');
            Route::post('schools/{school}/enrollment/records/{enrollmentKey}/documents/{type}', [EnrollmentController::class, 'document'])->whereIn('type', ['enrollment', 'regular-student'])->name('school.enrollment.document');
            Route::post('schools/{school}/enrollment/records/{enrollmentKey}/ficha.pdf', [EnrollmentController::class, 'fichaPdf'])->name('school.enrollment.ficha-pdf');
            Route::post('schools/{school}/enrollment', [EnrollmentController::class, 'createForExistingStudent'])->name('school.enrollment.store');
            Route::post('schools/{school}/enrollment/records/{enrollmentKey}/withdraw', [EnrollmentController::class, 'withdraw'])->name('school.enrollment.withdraw');
            Route::post('schools/{school}/enrollment/records/{enrollmentKey}/reinstate', [EnrollmentController::class, 'reinstate'])->name('school.enrollment.reinstate');
            Route::post('schools/{school}/enrollment/records/{enrollmentKey}/change-course', [EnrollmentController::class, 'changeCourse'])->name('school.enrollment.change-course');
            Route::get('schools/{school}/academic-organization/courses/{courseKey}/schedule', [AcademicOrganizationController::class, 'courseSchedule'])->name('school.academic.schedules.show');
            Route::post('schools/{school}/academic-organization/schedule-templates', [AcademicOrganizationController::class, 'createScheduleTemplate'])->name('school.academic.schedule-templates.store');
            Route::post('schools/{school}/academic-organization/courses/{courseKey}/schedule-drafts', [AcademicOrganizationController::class, 'createScheduleDraft'])->name('school.academic.schedules.store');
            Route::post('schools/{school}/academic-organization/courses/{courseKey}/schedule-drafts/{versionKey}/publish', [AcademicOrganizationController::class, 'publishSchedule'])->name('school.academic.schedules.publish');
            Route::post('schools/{school}/academic-organization/courses/{courseKey}/schedules/{versionKey}/copy', [AcademicOrganizationController::class, 'copySchedule'])->name('school.academic.schedules.copy');
            Route::post('schools/{school}/academic-organization/courses/{courseKey}/schedules/{versionKey}/end', [AcademicOrganizationController::class, 'endSchedule'])->name('school.academic.schedules.end');
            Route::post('schools/{school}/academic-organization/courses/{courseKey}/schedule-drafts/{versionKey}/activities', [AcademicOrganizationController::class, 'addScheduleActivity'])->name('school.academic.schedule-activities.store');
            Route::post('schools/{school}/academic-organization/courses/{courseKey}/schedule-drafts/{versionKey}/swap', [AcademicOrganizationController::class, 'swapScheduleActivities'])->name('school.academic.schedule-activities.swap');
            Route::put('schools/{school}/academic-organization/courses/{courseKey}/schedule-drafts/{versionKey}/activities/{activityKey}', [AcademicOrganizationController::class, 'addScheduleActivity'])->name('school.academic.schedule-activities.update');
            Route::delete('schools/{school}/academic-organization/courses/{courseKey}/schedule-drafts/{versionKey}/activities/{activityKey}', [AcademicOrganizationController::class, 'deleteScheduleActivity'])->name('school.academic.schedule-activities.destroy');
            Route::get('schools/{school}/academic-organization/teams', [AcademicOrganizationController::class, 'teams'])->name('school.academic.teams.index');
            Route::post('schools/{school}/academic-organization/teams', [AcademicOrganizationController::class, 'saveSupportAssignment'])->name('school.academic.teams.store');
            Route::put('schools/{school}/academic-organization/teams/{assignmentKey}', [AcademicOrganizationController::class, 'saveSupportAssignment'])->name('school.academic.teams.update');
            Route::get('schools/{school}/academic-organization/courses/{courseKey}/team', [AcademicOrganizationController::class, 'courseTeam'])->name('school.academic.course-team.show');
            Route::put('schools/{school}/academic-organization/courses/{courseKey}/homeroom', [AcademicOrganizationController::class, 'setHomeroomTeacher'])->name('school.academic.homeroom.update');
            Route::post('schools/{school}/academic-organization/years', [AcademicOrganizationController::class, 'saveYear'])->name('school.academic.years.store');
            Route::post('schools/{school}/academic-organization/years/{yearKey}/course-subject-copy', [AcademicOrganizationController::class, 'copyCourseSubjects'])->name('school.academic.years.course-subject-copy');
            Route::put('schools/{school}/academic-organization/years/{yearKey}', [AcademicOrganizationController::class, 'saveYear'])->name('school.academic.years.update');
            Route::post('schools/{school}/academic-organization/courses', [AcademicOrganizationController::class, 'saveCourse'])->name('school.academic.courses.store');
            Route::put('schools/{school}/academic-organization/courses/{courseKey}', [AcademicOrganizationController::class, 'saveCourse'])->name('school.academic.courses.update');
            Route::post('schools/{school}/academic-organization/subjects', [AcademicOrganizationController::class, 'saveSubject'])->name('school.academic.subjects.store');
            Route::put('schools/{school}/academic-organization/subjects/{subjectKey}', [AcademicOrganizationController::class, 'saveSubject'])->name('school.academic.subjects.update');
            Route::put('schools/{school}/academic-organization/courses/{courseKey}/subjects/{subjectKey}', [AcademicOrganizationController::class, 'setCourseSubject'])->name('school.academic.course-subjects.update');
            Route::put('schools/{school}/academic-organization/courses/{courseKey}/subjects/{subjectKey}/teacher', [AcademicOrganizationController::class, 'setSubjectTeacher'])->name('school.academic.course-subjects.teacher');
            Route::post('schools/{school}/academic-organization/courses/{courseKey}/subjects/{subjectKey}/replacements', [AcademicOrganizationController::class, 'addSubjectReplacement'])->name('school.academic.course-subjects.replacements.store');
            Route::post('schools/{school}/directory/staff', [DirectoryStaffController::class, 'store'])->name('school.directory.staff.store');
            Route::put('schools/{school}/directory/staff/{staffKey}', [DirectoryStaffController::class, 'update'])->name('school.directory.staff.update');
            Route::get('me/auth-identities', [IdentityLinkController::class, 'index'])->name('auth-identities.index');
            Route::post('me/auth-identities/link-attempts', [IdentityLinkController::class, 'store'])
                ->middleware('throttle:catalog-identity-links')
                ->name('auth-identities.attempts.store');
            Route::get('me/auth-identities/{provider}/redirect', [IdentityLinkController::class, 'redirect'])
                ->whereIn('provider', ['google', 'microsoft', 'apple'])
                ->middleware('throttle:catalog-identity-links')
                ->name('auth-identities.redirect');
            Route::post('me/auth-identities/link-attempts/{identityLinkAttempt}/confirm', [IdentityLinkController::class, 'confirm'])
                ->middleware('throttle:catalog-identity-confirmations')
                ->name('auth-identities.attempts.confirm');
            Route::delete('me/auth-identities/link-attempts/{identityLinkAttempt}', [IdentityLinkController::class, 'destroy'])
                ->name('auth-identities.attempts.destroy');
            Route::delete('me/auth-identities/{userAuthIdentity}', [IdentityLinkController::class, 'revoke'])
                ->middleware('throttle:catalog-identity-confirmations')
                ->name('auth-identities.revoke');
        });

        Route::middleware('platform.superadmin')->group(function (): void {
            Route::get('me/dashboard-preferences', [DashboardPreferenceController::class, 'show'])->name('dashboard-preferences.show');
            Route::put('me/dashboard-preferences', [DashboardPreferenceController::class, 'update'])->name('dashboard-preferences.update');
            Route::get('me/avatar-profile', [UserAvatarProfileController::class, 'show'])->name('avatar-profile.show');
            Route::put('me/avatar-profile', [UserAvatarProfileController::class, 'update'])->name('avatar-profile.update');
            Route::post('me/console-assets/{purpose}', [ConsoleAssetController::class, 'store'])
                ->middleware('throttle:catalog-console-assets')
                ->name('console-assets.store');
            Route::get('me/console-assets/{consoleAsset}', [ConsoleAssetController::class, 'show'])->name('console-assets.show');
            Route::delete('me/console-assets/{consoleAsset}', [ConsoleAssetController::class, 'destroy'])
                ->middleware('throttle:catalog-console-assets')
                ->name('console-assets.destroy');
            Route::get('schools', [SchoolController::class, 'index'])->name('schools.index');
            Route::get('platform-modules', [PlatformModuleController::class, 'index'])->name('platform-modules.index');
            Route::post('schools', [SchoolController::class, 'store'])->name('schools.store');
            Route::get('schools/{school}/institutional-profile', [SchoolInstitutionalProfileController::class, 'show'])->name('schools.institutional-profile.show');
            Route::put('schools/{school}/institutional-profile', [SchoolInstitutionalProfileController::class, 'update'])->name('schools.institutional-profile.update');
            Route::get('schools/{school}/institutional-logo', [SchoolInstitutionalLogoController::class, 'show'])->name('schools.institutional-logo.show');
            Route::post('schools/{school}/institutional-logo', [SchoolInstitutionalLogoController::class, 'store'])->middleware('throttle:catalog-console-assets')->name('schools.institutional-logo.store');
            Route::get('schools/{school}/institutional-roles', [SchoolInstitutionalRoleController::class, 'index'])->name('schools.institutional-roles.index');
            Route::put('schools/{school}/institutional-roles/{roleKey}', [SchoolInstitutionalRoleController::class, 'update'])->name('schools.institutional-roles.update');
            Route::get('schools/{school}/institutional-roles/{roleKey}/assets/{kind}', [SchoolInstitutionalRoleController::class, 'showAsset'])->name('schools.institutional-roles.assets.show');
            Route::post('schools/{school}/institutional-roles/{roleKey}/assets/{kind}', [SchoolInstitutionalRoleController::class, 'storeAsset'])->middleware('throttle:catalog-console-assets')->name('schools.institutional-roles.assets.store');
            Route::delete('schools/{school}/institutional-roles/{roleKey}/assets/{kind}', [SchoolInstitutionalRoleController::class, 'removeAsset'])->name('schools.institutional-roles.assets.destroy');
            Route::get('schools/{school}', [SchoolController::class, 'show'])->name('schools.show');
            Route::patch('schools/{school}', [SchoolController::class, 'update'])->name('schools.update');
            Route::patch('schools/{school}/status', [SchoolController::class, 'status'])->name('schools.status');
            Route::get('schools/{school}/configuration', [SchoolConfigurationController::class, 'show'])->name('schools.configuration');
            Route::get('schools/{school}/module-installation-events', [PlatformModuleController::class, 'history'])->name('schools.module-installation-events.index');
            Route::put('schools/{school}/databases/{purpose}', [SchoolConfigurationController::class, 'database'])->name('schools.database');
            Route::put('schools/{school}/databases/{purpose}/credentials', [SchoolConfigurationController::class, 'credentials'])->name('schools.database.credentials');
            Route::put('schools/{school}/databases/{purpose}/connection', [SchoolConfigurationController::class, 'connection'])->name('schools.database.connection');
            Route::post('schools/{school}/databases/{purpose}/verify', [SchoolConfigurationController::class, 'verifyDatabase'])->name('schools.database.verify');
            Route::put('schools/{school}/modules/{moduleKey}', [SchoolConfigurationController::class, 'module'])->name('schools.module');
            Route::get('schools/{school}/memberships', [SchoolConfigurationController::class, 'memberships'])->name('schools.memberships');
            Route::put('schools/{school}/memberships/{user}', [SchoolConfigurationController::class, 'membership'])->name('schools.membership');
            Route::get('users', [UserController::class, 'index'])->name('users.index');
            Route::post('users', [UserController::class, 'store'])->name('users.store');
            Route::patch('users/{user}/status', [UserController::class, 'status'])->name('users.status');
            Route::post('users/{user}/superadmin', [UserController::class, 'grantSuperadmin'])->name('users.superadmin');
            Route::get('audit-events', [UserController::class, 'audit'])->name('audit.index');
            Route::get('support-sessions', [SupportSessionController::class, 'index'])->name('support.index');
            Route::post('support-sessions', [SupportSessionController::class, 'store'])->name('support.store');
            Route::post('support-sessions/{supportSession}/end', [SupportSessionController::class, 'end'])->name('support.end');
        });
    });
});
