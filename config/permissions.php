<?php

declare(strict_types=1);

/**
 * THE PERMISSION CATALOGUE — the single source of truth.
 *
 * This FILE is authoritative, not the `permissions` table. PermissionSeeder
 * mirrors it into the database so roles can join against it, and removes any
 * database row that no longer appears here.
 *
 * Why the file wins:
 *   1. Permissions are reviewable in a pull request. A new one shows up in a
 *      diff instead of appearing silently in production.
 *   2. Nobody can invent a permission by inserting a row. If it is not here,
 *      PermissionMiddleware will never grant it.
 *   3. Renaming or deleting one is a code change with a migration path, not an
 *      UPDATE statement someone runs at 11pm.
 *
 * Naming: {resource}.{action}, with an optional scope suffix.
 *   attendance.mark            — full scope
 *   attendance.view.assigned   — limited to the user's own assignments
 *   student.view.own           — the user's own record
 *   student.view.children      — the user's linked children
 *
 * IMPORTANT: a permission is a COARSE gate ("may this role do X at all?").
 * It never answers "may this user do X to THIS record?" — that is the second
 * stage, checked in the service layer against faculty_assignments,
 * parent_students, or student ownership. Both stages must pass.
 */

return [

    // ─────────────────────────────────────────────────────────────────────
    // PLATFORM — Super Admin only. `platform => true` means these can never
    // be attached to a school role, even by a School Admin editing roles.
    // ─────────────────────────────────────────────────────────────────────
    'platform' => [
        'label'       => 'Platform Administration',
        'platform'    => true,
        'permissions' => [
            'platform.dashboard.view'   => 'View platform dashboard and analytics',
            'platform.tenant.view'      => 'View all schools',
            'platform.tenant.create'    => 'Create a school',
            'platform.tenant.update'    => 'Edit any school',
            'platform.tenant.approve'   => 'Approve a school registration',
            'platform.tenant.suspend'   => 'Suspend or reactivate a school',
            'platform.tenant.impersonate' => 'Sign in as a school user for support',
            'platform.plan.view'        => 'View subscription plans',
            'platform.plan.manage'      => 'Create and edit subscription plans',
            'platform.limit.override'   => 'Override a school\'s plan limits',
            'platform.revenue.view'     => 'View revenue and billing analytics',
            'platform.announcement.manage' => 'Publish platform-wide announcements',
            'platform.audit.view'       => 'View platform audit and API logs',
            'platform.backup.manage'    => 'Trigger and manage backups',
            'platform.settings.manage'  => 'Edit platform settings',
            'platform.support.manage'   => 'Manage support tickets',
            'platform.maintenance'      => 'Toggle maintenance mode',
        ],
    ],

    // ─────────────────────────────────────────────────────────────────────
    'school' => [
        'label'       => 'School Profile',
        'permissions' => [
            'school.view'      => 'View school profile',
            'school.update'    => 'Edit school profile',
            'branding.update'  => 'Change logo, colours and branding',
            'settings.view'    => 'View school settings',
            'settings.update'  => 'Change school settings',
        ],
    ],

    'academic' => [
        'label'       => 'Academic Structure',
        'permissions' => [
            'academic_year.view'   => 'View academic years',
            'academic_year.manage' => 'Create, edit and lock academic years',
            'class.view'           => 'View classes',
            'class.manage'         => 'Create and edit classes',
            'section.view'         => 'View sections',
            'section.manage'       => 'Create and edit sections',
            'stream.view'          => 'View streams',
            'stream.manage'        => 'Create and edit streams',
            'subject.view'         => 'View subjects',
            'subject.manage'       => 'Create, edit and assign subjects',
            'room.view'            => 'View rooms',
            'room.manage'          => 'Create and edit rooms',
        ],
    ],

    'students' => [
        'label'       => 'Students',
        'permissions' => [
            'student.view'          => 'View all students',
            'student.view.assigned' => 'View students in assigned classes only',
            'student.view.own'      => 'View own student record',
            'student.view.children' => 'View own children\'s records',
            'student.create'        => 'Admit a student',
            'student.update'        => 'Edit student details',
            'student.delete'        => 'Remove a student',
            'student.import'        => 'Bulk import students',
            'student.export'        => 'Export student data',
            'student.promote'       => 'Promote students to the next year',
            'student.transfer'      => 'Transfer or mark a student as left',
            'student.document.view' => 'View student documents',
            'student.document.manage' => 'Upload and verify student documents',
        ],
    ],

    'faculty' => [
        'label'       => 'Faculty',
        'permissions' => [
            'faculty.view'      => 'View all faculty',
            'faculty.view.own'  => 'View own faculty profile',
            'faculty.create'    => 'Add a faculty member',
            'faculty.update'    => 'Edit faculty details',
            'faculty.delete'    => 'Remove a faculty member',
            'faculty.assign'    => 'Assign classes, sections and subjects',
            'faculty.import'    => 'Bulk import faculty',
        ],
    ],

    'guardians' => [
        'label'       => 'Parents and Guardians',
        'permissions' => [
            'guardian.view'   => 'View guardians',
            'guardian.create' => 'Add a guardian',
            'guardian.update' => 'Edit guardian details',
            'guardian.delete' => 'Remove a guardian',
            'guardian.link'   => 'Link or unlink guardians and students',
        ],
    ],

    'attendance' => [
        'label'       => 'Attendance',
        'permissions' => [
            'attendance.view'          => 'View all attendance',
            'attendance.view.assigned' => 'View attendance for assigned classes only',
            'attendance.view.own'      => 'View own attendance',
            'attendance.view.children' => 'View children\'s attendance',
            'attendance.mark'          => 'Mark attendance',
            'attendance.update'        => 'Re-save an unlocked session',
            'attendance.correct'       => 'Correct a finalised attendance record',
            'attendance.correct.approve' => 'Approve corrections made by faculty',
            'attendance.delete'        => 'Void an attendance session',
            'attendance.override_holiday' => 'Mark attendance on a holiday',
            'attendance.export'        => 'Export attendance data',
        ],
    ],

    'timetable' => [
        'label'       => 'Timetable',
        'permissions' => [
            'timetable.view'     => 'View all timetables',
            'timetable.view.own' => 'View own timetable',
            'timetable.manage'   => 'Create and edit timetables',
            'timetable.publish'  => 'Publish a timetable',
            'period.manage'      => 'Manage the bell schedule',
        ],
    ],

    'content' => [
        'label'       => 'Assignments and Study Material',
        'permissions' => [
            'assignment.view'    => 'View assignments',
            'assignment.create'  => 'Create assignments',
            'assignment.update'  => 'Edit assignments',
            'assignment.delete'  => 'Delete assignments',
            'material.view'      => 'View study materials',
            'material.upload'    => 'Upload study materials',
            'material.delete'    => 'Delete study materials',
            'file.download'      => 'Download files',
        ],
    ],

    'leave' => [
        'label'       => 'Leave',
        'permissions' => [
            'leave.view'          => 'View all leave requests',
            'leave.view.assigned' => 'View leave for assigned students',
            'leave.view.own'      => 'View own leave requests',
            'leave.apply'         => 'Apply for leave',
            'leave.apply.children' => 'Apply for leave on behalf of a child',
            'leave.approve'       => 'Approve leave requests',
            'leave.reject'        => 'Reject leave requests',
            'leave.cancel'        => 'Cancel a leave request',
            'holiday.view'        => 'View the holiday calendar',
            'holiday.manage'      => 'Manage holidays and working days',
        ],
    ],

    'communication' => [
        'label'       => 'Announcements and Notifications',
        'permissions' => [
            'announcement.view'    => 'View announcements',
            'announcement.create'  => 'Create announcements',
            'announcement.publish' => 'Publish announcements',
            'announcement.delete'  => 'Delete announcements',
            'notification.view'    => 'View own notifications',
        ],
    ],

    'reports' => [
        'label'       => 'Reports',
        'permissions' => [
            'report.view'          => 'View all reports',
            'report.view.assigned' => 'View reports for assigned classes only',
            'report.view.own'      => 'View own reports',
            'report.export'        => 'Export and download reports',
        ],
    ],

    'users' => [
        'label'       => 'Users and Access',
        'permissions' => [
            'user.view'           => 'View user accounts',
            'user.create'         => 'Create user accounts',
            'user.update'         => 'Edit user accounts',
            'user.delete'         => 'Deactivate user accounts',
            'user.reset_password' => 'Reset another user\'s password',
            'role.view'           => 'View roles and permissions',
            'role.manage'         => 'Create roles and change their permissions',
            'audit.view'          => 'View the school audit log',
        ],
    ],

    'billing' => [
        'label'       => 'Subscription and Billing',
        'permissions' => [
            'subscription.view'   => 'View the current subscription',
            'subscription.manage' => 'Change plan, renew or cancel',
            'invoice.view'        => 'View invoices',
            'payment.manage'      => 'Make payments',
        ],
    ],
];
