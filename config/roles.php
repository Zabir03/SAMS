<?php

declare(strict_types=1);

/**
 * DEFAULT ROLES and their starting permission sets.
 *
 * These are SYSTEM roles (tenants.id = NULL on the roles row). Every school
 * gets the same six on provisioning. A School Admin may then edit the ones
 * marked `is_editable`, or create additional roles of their own — those become
 * tenant-scoped rows and never affect another school.
 *
 * `level` is the privilege ladder. LOWER IS MORE POWERFUL. It exists to close
 * a specific escalation hole: a user may never create, assign, or edit a role
 * whose level is lower than their own. Without it, a Co-admin with role.manage
 * could quietly grant themselves School Admin.
 *
 * `permissions => '*'` means every permission in the catalogue, including
 * platform ones. Only super_admin gets it.
 */

return [

    'super_admin' => [
        'name'        => 'Super Admin',
        'description' => 'Platform owner. Full access across every school.',
        'level'       => 0,
        'is_system'   => true,
        'is_editable' => false,
        'permissions' => '*',
    ],

    'school_admin' => [
        'name'        => 'School Admin',
        'description' => 'Full control of one school. Cannot see other schools.',
        'level'       => 10,
        'is_system'   => true,
        'is_editable' => false,   // Locked so a school cannot disable its own admin
        'permissions' => [
            'school.view', 'school.update', 'branding.update',
            'settings.view', 'settings.update',

            'academic_year.view', 'academic_year.manage',
            'class.view', 'class.manage',
            'section.view', 'section.manage',
            'stream.view', 'stream.manage',
            'subject.view', 'subject.manage',
            'room.view', 'room.manage',

            'student.view', 'student.create', 'student.update', 'student.delete',
            'student.import', 'student.export', 'student.promote', 'student.transfer',
            'student.document.view', 'student.document.manage',

            'faculty.view', 'faculty.create', 'faculty.update', 'faculty.delete',
            'faculty.assign', 'faculty.import',

            'guardian.view', 'guardian.create', 'guardian.update',
            'guardian.delete', 'guardian.link',

            'attendance.view', 'attendance.mark', 'attendance.update',
            'attendance.correct', 'attendance.correct.approve', 'attendance.delete',
            'attendance.override_holiday', 'attendance.export',

            'timetable.view', 'timetable.manage', 'timetable.publish', 'period.manage',

            'assignment.view', 'assignment.create', 'assignment.update', 'assignment.delete',
            'material.view', 'material.upload', 'material.delete', 'file.download',

            'leave.view', 'leave.approve', 'leave.reject', 'leave.cancel',
            'holiday.view', 'holiday.manage',

            'announcement.view', 'announcement.create', 'announcement.publish',
            'announcement.delete', 'notification.view',

            'report.view', 'report.export',

            'user.view', 'user.create', 'user.update', 'user.delete',
            'user.reset_password', 'role.view', 'role.manage', 'audit.view',

            'subscription.view', 'subscription.manage', 'invoice.view', 'payment.manage',
        ],
    ],

    'co_admin' => [
        'name'        => 'Co-admin',
        'description' => 'Delegated administrator. Permissions are configured per school.',
        'level'       => 20,
        'is_system'   => true,
        'is_editable' => true,    // The whole point of this role — see note below
        // A DELIBERATELY CONSERVATIVE starting set. The brief asks for
        // "configurable permissions"; the safe reading of that is to start
        // narrow and let the School Admin widen it, not to ship a second
        // full-power account by default.
        'permissions' => [
            'school.view', 'settings.view',
            'academic_year.view', 'class.view', 'section.view',
            'stream.view', 'subject.view', 'room.view',

            'student.view', 'student.create', 'student.update', 'student.export',
            'faculty.view',
            'guardian.view', 'guardian.link',

            'attendance.view', 'attendance.mark', 'attendance.update', 'attendance.export',
            'timetable.view',
            'assignment.view', 'material.view', 'file.download',
            'leave.view', 'leave.approve', 'leave.reject',
            'holiday.view',
            'announcement.view', 'announcement.create', 'notification.view',
            'report.view', 'report.export',
            'user.view',
        ],
    ],

    'faculty' => [
        'name'        => 'Faculty',
        'description' => 'Teaching staff. Limited to assigned classes and subjects.',
        'level'       => 40,
        'is_system'   => true,
        'is_editable' => true,
        // NOTE the .assigned scopes. Every one of these is checked a SECOND
        // time in the service layer against faculty_assignments. A teacher
        // holding attendance.mark still cannot mark a class they are not
        // assigned to — the permission alone grants nothing.
        'permissions' => [
            'school.view',
            'academic_year.view', 'class.view', 'section.view', 'stream.view',
            'subject.view', 'room.view',

            'student.view.assigned',
            'faculty.view.own',

            'attendance.view.assigned', 'attendance.mark', 'attendance.update',
            'attendance.export',
            // attendance.correct is NOT granted by default. Correcting a
            // finalised record is the action most open to abuse, so a school
            // must consciously enable it per teacher or per assignment.

            'timetable.view.own',

            'assignment.view', 'assignment.create', 'assignment.update', 'assignment.delete',
            'material.view', 'material.upload', 'material.delete', 'file.download',

            'leave.view.assigned', 'leave.view.own', 'leave.apply',
            'holiday.view',

            'announcement.view', 'announcement.create', 'notification.view',

            'report.view.assigned', 'report.export',
        ],
    ],

    'student' => [
        'name'        => 'Student',
        'description' => 'Read-only access to own academic records.',
        'level'       => 60,
        'is_system'   => true,
        'is_editable' => true,
        'permissions' => [
            'school.view',
            'student.view.own',
            'attendance.view.own',
            'timetable.view.own',
            'assignment.view', 'material.view', 'file.download',
            'leave.view.own', 'leave.apply', 'leave.cancel',
            'holiday.view',
            'announcement.view', 'notification.view',
            'report.view.own', 'report.export',
        ],
    ],

    'parent' => [
        'name'        => 'Parent',
        'description' => 'Read-only access to linked children\'s records.',
        'level'       => 70,
        'is_system'   => true,
        'is_editable' => true,
        // Every one of these is re-checked against parent_students in the
        // service layer. A parent cannot reach a child they are not linked to.
        'permissions' => [
            'school.view',
            'student.view.children',
            'attendance.view.children',
            'timetable.view.own',
            'assignment.view', 'material.view', 'file.download',
            'leave.view.own', 'leave.apply.children', 'leave.cancel',
            'holiday.view',
            'announcement.view', 'notification.view',
            'report.view.own', 'report.export',
        ],
    ],
];
