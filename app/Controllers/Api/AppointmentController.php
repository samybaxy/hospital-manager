<?php

namespace HospitalManager\Controllers\Api;

use Error;
use WP_REST_Response;
use WP_Error;
use WP_REST_Server;
use HospitalManager\Models\Appointment;
use HospitalManager\Models\Patient;
use HospitalManager\Services\NotificationService;
use HospitalManager\Services\AppointmentService;
use HospitalManager\Services\AccessPolicy;
use HospitalManager\Models\Doctor;

class AppointmentController extends BaseController
{
    public function register_routes()
    {
        register_rest_route($this->namespace, '/appointments', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'get_appointments'],
                'permission_callback' => function() {
                    return self::can('view_appointments');
                }
            ]
        ]);

        register_rest_route($this->namespace, '/appointments', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'create_appointment'],
                'permission_callback' => function() {
                    return self::can('schedule_appointments');
                }
            ]
        ]);

        register_rest_route($this->namespace, '/appointments/availability', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'get_availability'],
                'permission_callback' => function() {
                    return self::can('');
                }
            ]
        ]);

        register_rest_route($this->namespace, '/appointments/stats', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'get_appointment_stats'],
                'permission_callback' => function() {
                    return self::can('view_appointments');
                }
            ]
        ]);

        // Single appointment route - consolidated
        register_rest_route($this->namespace, '/appointments/(?P<ID>\d+)', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'get_appointment'],
                'permission_callback' => function() {
                    return self::can('view_appointments');
                },
                'args' => [
                    'ID' => [
                        'validate_callback' => function($param, $request, $key) {
                            return is_numeric($param);
                        },
                        'sanitize_callback' => 'absint'
                    ]
                ]
            ],
            [
                'methods' => WP_REST_Server::EDITABLE,
                'callback' => [$this, 'update_appointment'],
                'permission_callback' => function() {
                    return self::can('view_appointments');
                },
                'args' => [
                    'ID' => [
                        'validate_callback' => function($param, $request, $key) {
                            return is_numeric($param);
                        },
                        'sanitize_callback' => 'absint'
                    ]
                ]
            ]
        ]);

        // Move an appointment to another date/time with the same doctor (the front desk)
        register_rest_route($this->namespace, '/appointments/(?P<ID>\d+)/reschedule', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this, 'reschedule_appointment'],
            'permission_callback' => function() {
                $user = wp_get_current_user();
                if (!$user || !$user->exists()) {
                    return new WP_Error('rest_forbidden', 'You must be logged in to access this endpoint.', ['status' => 401]);
                }
                return AccessPolicy::allowsAll($user, 'schedule_appointments')
                    ? true
                    : new WP_Error('rest_forbidden', 'Only the front desk can reschedule appointments.', ['status' => 403]);
            },
            'args' => ['ID' => ['sanitize_callback' => 'absint']],
        ]);
    }

    /**
     * Reschedule: a new date and free time with the same doctor. The status is
     * kept (the patient stays in the OPD's waiting list); the doctor and the
     * patient are notified, and the patient is emailed the old and new times.
     */
    public function reschedule_appointment($request)
    {
        global $wpdb;
        $id = (int) $request['ID'];
        $table = $wpdb->prefix . 'hm_appointments';
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE ID = %d", $id), ARRAY_A);
        if (!$row) {
            return new WP_Error('appointment_not_found', 'Appointment not found', ['status' => 404]);
        }
        if (in_array($row['status'], ['completed', 'cancelled', 'no_show'], true)) {
            return new WP_Error('appointment_closed', 'This appointment is ' . str_replace('_', ' ', $row['status']) . ' and can no longer be rescheduled. Book a new one instead.', ['status' => 409]);
        }

        $date = (string) ($request->get_param('appointment_date') ?: $request->get_param('date'));
        $time = (string) ($request->get_param('appointment_time') ?: $request->get_param('time'));
        $parsed = \DateTime::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            return new WP_Error('invalid_date', 'Date must be in YYYY-MM-DD format', ['status' => 400]);
        }
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $time)) {
            return new WP_Error('invalid_time', 'Time must be in HH:MM format', ['status' => 400]);
        }
        if (strtotime($date) < strtotime(current_time('Y-m-d'))) {
            return new WP_Error('invalid_appointment_time', 'The new date must be today or later', ['status' => 400]);
        }
        $time = strlen($time) === 5 ? $time . ':00' : $time;
        if ($date === $row['appointment_date'] && $time === $row['appointment_time']) {
            return new WP_Error('same_time', 'Choose a different date or time.', ['status' => 400]);
        }
        if (!AppointmentService::isSlotAvailable((int) $row['doctor_id'], $date, $time)) {
            return new WP_Error('slot_unavailable', 'That time is not free for this doctor. Choose another time.', ['status' => 400]);
        }

        $old_date = $row['appointment_date'];
        $old_time = $row['appointment_time'];
        $note = sanitize_textarea_field((string) $request->get_param('reason'));
        $updated = $wpdb->update($table, [
            'appointment_date' => $date,
            'appointment_time' => $time,
            'updated_at' => current_time('mysql'),
        ], ['ID' => $id], ['%s', '%s', '%s'], ['%d']);
        if ($updated === false) {
            return new WP_Error('reschedule_failed', 'The appointment could not be rescheduled. Please try again.', ['status' => 500]);
        }
        Appointment::invalidateCache();

        \HospitalManager\Services\AuditLogger::log('reschedule_appointment', 'appointment', $id, [
            'patient_id' => (int) $row['patient_id'],
            'doctor_id' => (int) $row['doctor_id'],
            'reason' => $note ?: null,
        ], null, [
            'appointment_date' => ['from' => $old_date, 'to' => $date],
            'appointment_time' => ['from' => $old_time, 'to' => $time],
        ]);

        $this->notifyRescheduled($row, $date, $time);
        $patient_email = 'failed';
        try {
            $patient_email = \HospitalManager\Services\MailService::sendAppointmentRescheduled($id, $old_date, $old_time, $note);
        } catch (\Throwable $e) {
            error_log('Hospital Manager: reschedule email failed: ' . $e->getMessage());
        }

        $fresh = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE ID = %d", $id), ARRAY_A);
        return new WP_REST_Response(array_merge($fresh, ['patient_email' => $patient_email]), 200);
    }

    /** In-app notices to the doctor and the patient (not the person who moved it). */
    private function notifyRescheduled(array $row, $date, $time)
    {
        $fmt = function ($d, $t) {
            return date('l, F j, Y', strtotime($d)) . ' at ' . date('g:i A', strtotime($t));
        };
        $from = $fmt($row['appointment_date'], $row['appointment_time']);
        $to = $fmt($date, $time);
        $meta = ['appointment_id' => (int) $row['ID'], 'appointment_date' => $date];
        $me = get_current_user_id();

        $patient = Patient::find($row['patient_id']);
        $patient_user = $patient ? (int) $patient->user_id : 0;
        $doctor = Doctor::find($row['doctor_id']);
        $doctor_user = $doctor ? (int) $doctor->user_id : 0;

        if ($doctor_user && $doctor_user !== $me) {
            $p = $patient ? $patient->getAttributes() : [];
            $name = trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? '')) ?: 'A patient';
            NotificationService::create($doctor_user, 'appointment_update', 'Appointment Rescheduled',
                "{$name}'s appointment with you has moved from {$from} to {$to}.", $meta);
        }
        if ($patient_user && $patient_user !== $me) {
            $doctor_name = $doctor ? trim(($doctor->first_name ?? '') . ' ' . ($doctor->last_name ?? '')) : '';
            NotificationService::create($patient_user, 'appointment_update', 'Appointment Rescheduled',
                'Your appointment' . ($doctor_name ? " with Dr. {$doctor_name}" : '') . " has moved to {$to}.", $meta);
        }
    }

    /** Statuses an appointment may have. */
    const STATUSES = ['pending', 'confirmed', 'completed', 'cancelled', 'rescheduled', 'no_show'];

    /**
     * Route-level check: signed in, and the role may use $capability at all
     * (fully or for their own appointments). '' = any signed-in user.
     */
    public static function can($capability)
    {
        $user = wp_get_current_user();
        if (!$user || !$user->exists()) {
            return new WP_Error('rest_forbidden', 'You must be logged in to access this endpoint.', ['status' => 401]);
        }
        if ($capability === ''
            || AccessPolicy::allowsAll($user, $capability)
            || AccessPolicy::allowsOwnPatient($user, $capability)
            || AccessPolicy::allowsOwnDoctor($user, $capability)) {
            return true;
        }
        return new WP_Error('rest_forbidden', 'You do not have permission to access this resource.', ['status' => 403]);
    }

    /**
     * Whether the current user may see/act on $appointment for $capability:
     * full access, or it's their own (patient: patient_id; doctor: doctor_id).
     */
    private function ownsOrMay($appointment, $capability)
    {
        $user = wp_get_current_user();
        if (AccessPolicy::allowsAll($user, $capability)) {
            return true;
        }
        $patient_id = is_array($appointment) ? ($appointment['patient_id'] ?? null) : ($appointment->patient_id ?? null);
        $doctor_id = is_array($appointment) ? ($appointment['doctor_id'] ?? null) : ($appointment->doctor_id ?? null);
        if (AccessPolicy::allowsOwnPatient($user, $capability)) {
            $own = AccessPolicy::patientRecordId($user->ID);
            return $own && (int) $patient_id === $own;
        }
        if (AccessPolicy::allowsOwnDoctor($user, $capability)) {
            $own = AccessPolicy::doctorRecordId($user->ID);
            return $own && (int) $doctor_id === $own;
        }
        return false;
    }

    private function forbidden()
    {
        return new WP_Error('rest_forbidden', 'You do not have permission to access this appointment.', ['status' => 403]);
    }

    /**
     * Get appointments with enhanced filtering and error handling - Updated implementation
     */
    public function get_appointments($request)
    {
        try {
            // Extract parameters from request
            $params = $request->get_params();

            // Doctors without full access see only their own appointments
            // (patients are limited to their own inside the service).
            $user = wp_get_current_user();
            if (!AccessPolicy::allowsAll($user, 'view_appointments') && AccessPolicy::allowsOwnDoctor($user, 'view_appointments')) {
                $params['doctor_id'] = AccessPolicy::doctorRecordId($user->ID) ?: -1;
            }
            
            // Use the service to handle all business logic
            $result = AppointmentService::getAppointments($params);
            
            return $this->success_response(
                $result, 
                'Appointments retrieved successfully'
            );
        } catch (\Exception $e) {
            error_log('Hospital Manager: error retrieving appointments: ' . $e->getMessage());
            return $this->error_response('Error retrieving appointments.', 500);
        }
    }

    public function create_appointment($request)
    {
        // Get parameters from request body
        $requested_patient_id = $request->get_param('patient_id');
        $doctor_id = $request->get_param('doctor_id');
        $date = $request->get_param('appointment_date') ?: $request->get_param('date');
        $time = $request->get_param('appointment_time') ?: $request->get_param('time');
        $reason = $request->get_param('reason');
        $notes = $request->get_param('notes');

        // Determine the patient ID to use
        $patient_id = null;
        $user_id = null;

        // Patients book for themselves only, whatever patient_id says.
        if (!AccessPolicy::allowsAll(wp_get_current_user(), 'schedule_appointments')) {
            $requested_patient_id = null;
        }

        if ($requested_patient_id) {
            // Admin/Doctor is creating appointment for a specific patient
            // Verify the patient exists
            $patient = Patient::find($requested_patient_id);
            if (!$patient) {
                return new WP_Error(
                    'patient_not_found',
                    'Patient not found with the provided patient_id',
                    ['status' => 400]
                );
            }
            $patient_id = $patient->ID;
            $user_id = $patient->user_id; // For notifications
        } else {
            // Patient is creating their own appointment
            $current_user_id = get_current_user_id();
            if (!$current_user_id) {
                return new WP_Error(
                    'unauthorized',
                    'Must be logged in to create appointment',
                    ['status' => 401]
                );
            }

            // Find the patient record using the current user's WordPress ID
            $patient = Patient::findByUserId($current_user_id);
            if (!$patient) {
                return new WP_Error(
                    'patient_not_found',
                    'No patient record found for current user',
                    ['status' => 400]
                );
            }
            $patient_id = $patient->ID;
            $user_id = $current_user_id;
        }

        // Validate required fields
        if (!$patient_id || !$doctor_id || !$date || !$time) {
            return new WP_Error(
                'missing_required_fields',
                'Missing required fields: patient_id, doctor_id, date, and time are required',
                ['status' => 400]
            );
        }
        
        // The doctor must exist and be active (doctor_id is the hm_doctors record ID)
        $doctor = Doctor::find((int) $doctor_id);
        if (!$doctor || (isset($doctor->status) && $doctor->status !== '' && $doctor->status !== 'active')) {
            return new WP_Error('doctor_not_found', 'Doctor not found or not accepting appointments', ['status' => 400]);
        }
        $doctor_id = (int) $doctor->ID;

        // Date as YYYY-MM-DD and time as HH:MM[:SS]
        $parsed_date = \DateTime::createFromFormat('!Y-m-d', (string) $date);
        if (!$parsed_date || $parsed_date->format('Y-m-d') !== $date) {
            return new WP_Error('invalid_date', 'Date must be in YYYY-MM-DD format', ['status' => 400]);
        }
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', (string) $time)) {
            return new WP_Error('invalid_time', 'Time must be in HH:MM format', ['status' => 400]);
        }

        // Validate that the appointment date is in the future
        $appointment_date = strtotime("$date");
        $current_datetime = current_time('timestamp'); // Use current_time instead of current_datetime for better compatibility
        
        if ($appointment_date < strtotime('today')) {
            return new WP_Error(
                'invalid_appointment_time',
                'Appointment time must be in the future',
                ['status' => 400]
            );
        }

        // Check if slot is available
        if (!AppointmentService::isSlotAvailable($doctor_id, $date, $time)) {
            return new WP_Error(
                'slot_unavailable',
                'This time slot is not available',
                ['status' => 400]
            );
        }
        
        // Create the appointment
        try {
            $appointment_data = [
                'patient_id' => $patient_id,
                'doctor_id' => $doctor_id,
                'appointment_date' => $date,
                'appointment_time' => $time,
                'reason' => sanitize_text_field($reason),
                'notes' => sanitize_textarea_field($notes),
                'status' => 'pending'
            ];
            
            $appointment = Appointment::create($appointment_data);
            
            // Create notification for the appointment
            // createAppointmentNotification() expects the patient *record* ID (it looks
            // the name up in hm_patients). Passing the WP user ID showed "A patient", or
            // another patient's name when a record happened to have that ID.
            Appointment::createAppointmentNotification(
                $appointment->ID,
                $patient_id,
                $doctor_id,
                $date,
                $time,
                (bool) $requested_patient_id // staff booked on the patient's behalf
            );
            // Booked for them at the front desk: tell the patient too (if they have an account)
            if ($requested_patient_id) {
                $this->notifyPatientOfBooking($appointment->ID, $patient_id, $doctor_id, $date, $time);
            }
            // The consultation fee goes on the patient's bill for the cashier (never blocks the booking)
            $consultation_fee = null;
            try {
                if (\HospitalManager\Services\BillingService::chargeAppointment($appointment->ID)) {
                    $consultation_fee = \HospitalManager\Services\BillingService::fees()['consultation_fee'];
                }
            } catch (\Throwable $e) {
                error_log('Hospital Manager: consultation charge failed: ' . $e->getMessage());
            }
            // And a confirmation email with the booking and their details (never blocks the booking)
            $patient_email = 'failed';
            try {
                $patient_email = \HospitalManager\Services\MailService::sendAppointmentBooked($appointment->ID, (bool) $requested_patient_id);
            } catch (\Throwable $e) {
                error_log('Hospital Manager: booking email failed: ' . $e->getMessage());
            }
            
            return new WP_REST_Response([
                'message' => 'Appointment booked successfully',
                'data' => [
                    'ID' => $appointment->ID,
                    'doctor_id' => $appointment->doctor_id,
                    'patient_id' => $appointment->patient_id,
                    'appointment_date' => $appointment->appointment_date,
                    'appointment_time' => $appointment->appointment_time,
                    'reason' => $appointment->reason,
                    'notes' => $appointment->notes,
                    'status' => $appointment->status,
                    'created_at' => $appointment->created_at,
                    'patient_email' => $patient_email, // sent | no_email | failed
                    'consultation_fee' => $consultation_fee, // charged to the patient's bill, or null
                ]
            ], 201);
        } catch (\Exception $e) {
            error_log('Hospital Manager: appointment creation error: ' . $e->getMessage());
            return new WP_Error(
                'appointment_creation_failed',
                'Failed to create appointment.',
                ['status' => 500]
            );
        }
    }

    public function update_appointment($request)
    {
        $appointment_id = $request->get_param('ID');
        $status = $request->get_param('status');
        $notes = $request->get_param('notes');

        $appointment = Appointment::find($appointment_id);
        if (!$appointment) {
            return new WP_Error(
                'appointment_not_found',
                'Appointment not found',
                ['status' => 404]
            );
        }

        $user = wp_get_current_user();
        $is_patient_own = !AccessPolicy::allowsAll($user, 'manage_appointments')
            && AccessPolicy::allowsOwnPatient($user, 'view_appointments');

        if ($is_patient_own) {
            // Patients may only cancel their own appointments
            if (!$this->ownsOrMay($appointment, 'view_appointments')) {
                return $this->forbidden();
            }
            if ($status !== 'cancelled' || ($notes !== null && $notes !== '')) {
                return new WP_Error('rest_forbidden', 'Patients can only cancel their appointments.', ['status' => 403]);
            }
        } elseif (!$this->ownsOrMay($appointment, 'manage_appointments')) {
            return $this->forbidden();
        }

        if ($status !== null && $status !== '' && !in_array($status, self::STATUSES, true)) {
            return new WP_Error('invalid_status', 'Status must be one of: ' . implode(', ', self::STATUSES), ['status' => 400]);
        }

        $status_changed = $status !== null && $status !== '' && $status !== $appointment->getAttribute('status');
        if ($status !== null && $status !== '') {
            $appointment->setAttribute('status', $status);
        }
        if ($notes !== null) {
            $appointment->setAttribute('notes', sanitize_textarea_field($notes));
        }
        $appointment->save();

        if ($status_changed) {
            $this->notifyStatusChange($appointment, $status, (int) $appointment_id);
        }

        $body = $appointment->toArray();
        // Cancelled: email the patient too (never blocks the cancellation)
        if ($status_changed && $status === 'cancelled') {
            try {
                \HospitalManager\Services\BillingService::voidChargeFor('consultation', (int) $appointment_id, 'Appointment cancelled');
            } catch (\Throwable $e) {
                error_log('Hospital Manager: voiding the consultation charge failed: ' . $e->getMessage());
            }
            $body['patient_email'] = 'failed';
            try {
                $body['patient_email'] = \HospitalManager\Services\MailService::sendAppointmentCancelled(
                    (int) $appointment_id, $is_patient_own, $notes
                );
            } catch (\Throwable $e) {
                error_log('Hospital Manager: cancellation email failed: ' . $e->getMessage());
            }
        }

        return new WP_REST_Response($body);
    }

    private const STATUS_WORDS = [
        'pending' => 'is pending', 'scheduled' => 'is scheduled', 'confirmed' => 'is confirmed',
        'completed' => 'is complete', 'cancelled' => 'was cancelled', 'no_show' => 'was marked as missed',
    ];

    /**
     * A status change: tell the patient (unless they made it) and, for a
     * cancellation or a missed appointment, the doctor (unless they made it).
     */
    private function notifyStatusChange($appointment, $status, $id)
    {
        $date = $appointment->getAttribute('appointment_date');
        $time = $appointment->getAttribute('appointment_time');
        $when = date('F j, Y', strtotime($date)) . ($time ? ' at ' . date('g:i A', strtotime($time)) : '');
        $words = self::STATUS_WORDS[$status] ?? "is now {$status}";
        $me = get_current_user_id();
        $meta = ['appointment_id' => $id, 'appointment_date' => $date];

        $patient = Patient::find($appointment->getAttribute('patient_id'));
        $patient_user = $patient ? (int) $patient->user_id : 0;
        $doctor = Doctor::find($appointment->getAttribute('doctor_id'));
        $doctor_user = $doctor ? (int) $doctor->user_id : 0;

        if ($patient_user && $patient_user !== $me) {
            $doctor_name = $doctor ? trim(($doctor->first_name ?? '') . ' ' . ($doctor->last_name ?? '')) : '';
            NotificationService::create(
                $patient_user,
                'appointment_update',
                $status === 'cancelled' ? 'Appointment Cancelled' : 'Appointment Update',
                "Your appointment" . ($doctor_name ? " with Dr. {$doctor_name}" : '') . " on {$when} {$words}.",
                $meta
            );
        }

        if ($doctor_user && $doctor_user !== $me && in_array($status, ['cancelled', 'no_show'], true)) {
            $p = $patient ? $patient->getAttributes() : [];
            $name = trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? '')) ?: 'A patient';
            $by = $patient_user && $patient_user === $me ? ' by the patient' : '';
            NotificationService::create(
                $doctor_user,
                'appointment_update',
                $status === 'cancelled' ? 'Appointment Cancelled' : 'Missed Appointment',
                "{$name}'s appointment with you on {$when} {$words}{$by}.",
                $meta
            );
        }
    }

    /** The front desk booked this patient: let them know when and with whom. */
    private function notifyPatientOfBooking($appointment_id, $patient_id, $doctor_id, $date, $time)
    {
        $patient = Patient::find($patient_id);
        $patient_user = $patient ? (int) $patient->user_id : 0;
        if (!$patient_user || $patient_user === get_current_user_id()) {
            return;
        }
        $doctor = Doctor::find($doctor_id);
        $doctor_name = $doctor ? trim(($doctor->first_name ?? '') . ' ' . ($doctor->last_name ?? '')) : '';
        NotificationService::create(
            $patient_user,
            'appointment',
            'Appointment Booked',
            'You have been booked to see ' . ($doctor_name ? "Dr. {$doctor_name}" : 'a doctor')
                . ' on ' . date('F j, Y', strtotime($date)) . ' at ' . date('g:i A', strtotime($time)) . '.',
            ['appointment_id' => (int) $appointment_id, 'appointment_date' => $date]
        );
    }

    public function get_availability($request)
    {
        $doctor_id = $request->get_param('doctor_id');
        $date = $request->get_param('date');

        if (!$doctor_id) {
            return new WP_Error(
                'missing_required_fields',
                'Doctor ID is required',
                ['status' => 400]
            );
        }

        try {
            $availability = AppointmentService::getAvailability($doctor_id, $date);
            return new WP_REST_Response($availability);
        } catch (\Exception $e) {
            error_log('Hospital Manager: error getting availability: ' . $e->getMessage());
            return new WP_Error(
                'availability_error',
                'Failed to retrieve availability.',
                ['status' => 500]
            );
        }
    }

    /**
     * Get a single appointment with robust error handling
     */
    public function get_appointment($request)
    {
        try {
            $ID = (int)$request->get_param('ID');
            
            if (!$ID) {
                return new WP_Error('missing_id', 'Appointment ID is required', ['status' => 400]);
            }
            
            $appointment = Appointment::getWithDetails($ID);
            
            if (!$appointment) {
                return new WP_Error('not_found', 'Appointment not found', ['status' => 404]);
            }
            if (!$this->ownsOrMay($appointment, 'view_appointments')) {
                return $this->forbidden();
            }
            
            return new WP_REST_Response($appointment, 200);
            
        } catch (\Exception $e) {
            error_log('Hospital Manager: error getting appointment: ' . $e->getMessage());
            return new WP_Error('error', 'Failed to retrieve appointment.', ['status' => 500]);
        }
    }

    // Removed redundant get_appointment_fixed method - consolidated into get_appointment

    /**
     * Get appointment statistics for a doctor - Updated implementation
     */
    public function get_appointment_stats($request)
    {
        $doctor_id = $request->get_param('doctor_id');
        $user = wp_get_current_user();

        // Patients have no stats view; doctors without full access only their own
        if (!AccessPolicy::allowsAll($user, 'view_appointments')) {
            $own = AccessPolicy::allowsOwnDoctor($user, 'view_appointments') ? AccessPolicy::doctorRecordId($user->ID) : null;
            if (!$own) {
                return $this->forbidden();
            }
            if ($doctor_id && (int) $doctor_id !== $own) {
                return $this->forbidden();
            }
            $doctor_id = $own;
        }
        
        if (!$doctor_id) {
            return new WP_Error('missing_doctor_id', 'Doctor ID is required', ['status' => 400]);
        }
        
        try {
            $stats = AppointmentService::getAppointmentStats($doctor_id);
            
            // Debug logging
            \HospitalManager\Helpers\DebugLog::payload('Appointment stats for doctor ' . $doctor_id, $stats);
            
            return new WP_REST_Response($stats, 200);
            
        } catch (\Exception $e) {
            error_log('Hospital Manager: error getting appointment stats: ' . $e->getMessage());
            return new WP_Error('stats_error', 'Failed to retrieve appointment statistics.', ['status' => 500]);
        }
    }
}
