<?php

namespace App\Policies;

/**
 * view: calendar, list, detail, route sheet. create: book, edit, reschedule, cancel, confirm, arrive, collect, remind, convert.
 * manage: schedules, resources, blackouts, public-booking switch. override: book into a full slot (with a reason).
 */
class AppointmentPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'appointments.view', 'view' => 'appointments.view', 'create' => 'appointments.create', 'update' => 'appointments.create', 'progress' => 'appointments.create', 'manage' => 'appointments.manage', 'override' => 'appointments.override'];
}
