<?php
/**
 * Role-to-permission map for endpoints that go through
 * BaseController::check_permission() (patients, visitations, lab investigations,
 * HMOs).
 *
 * Why this exists: the capabilities those endpoints check (view_patient_records,
 * manage_lab_investigations, ...) were never granted to any role, so every check
 * failed and a fallback then let *any* hospital role through, including patients,
 * who could list every patient. Access is now decided here, in one place.
 *
 * The map follows the intent declared in RoleService::getRolePermissions():
 *   access_patients      -> who may look patients up
 *   create/edit/delete_patients, add/edit_visitation, add/edit_lab_results
 *   access_visitations / access_lab_dashboard -> who may read clinical records
 *
 * A user is allowed when ANY of these hold:
 *   1. the capability was granted to them individually (a site admin can give one
 *      user extra access without editing code). Capabilities stored on a *role*
 *      are ignored here: roles get their access from MAP only. (The live doctor
 *      role stores edit_visitation, which used to override "own visits only".);
 *   2. one of their roles is listed for the capability below;
 *   3. the capability allows patients their OWN records, they are a patient, and
 *      the request is about their own record (see ownsRequestedRecord()).
 */

namespace HospitalManager\Services;

use HospitalManager\Models\Patient;

class AccessPolicy
{
    /** Patients may use this capability for their own records only. */
    const OWN = 'patient:own';

    /** Doctors may use this capability only for visits where they are the visit's doctor. */
    const DOCTOR_OWN = 'doctor:own';

    /**
     * capability => roles allowed (plus self::OWN where patients get their own records).
     *
     * Note: the "developer" role is the desk officer (RoleService::ROLE_DESK_OFFICER).
     */
    const MAP = [
        // Look patients up: list, search, view, visit history, HMO list for forms.
        // Not lab_tech: the lab sees only what a request carries (view_lab_investigations).
        // Doctors don't browse or search patients: they open one patient at a time, and
        // only patients booked with them (see doctorMayReadRequestedRecord()).
        'view_patients' => [
            'administrator', 'developer', self::DOCTOR_OWN, 'hospital_opd',
            'pharmacy_staff', self::OWN,
        ],
        'create_patients' => ['administrator', 'developer', 'hospital_opd', 'hospital_cashier'], // OPD, or the cash desk when a new patient comes straight to pay; not doctors
        'edit_patients'   => ['administrator', 'developer', 'hospital_opd'], // not doctors: their access to patient data is read-only and limited
        'delete_patients' => ['administrator'],

        // Read clinical records: visitations (diagnoses, treatment, history).
        // Doctors: only patients in their appointment schedule (and their own visits);
        // VisitationService scopes the list.
        'view_patient_records' => [
            'administrator', 'developer', self::DOCTOR_OWN, 'hospital_opd',
            self::OWN,
        ],

        // The lab worklist and lab reference data. A lab request carries what the lab
        // needs (name, age, sex, provisional diagnosis, tests); LabInvestigationService
        // gives lab-only users nothing more.
        // Doctors: their own requests and the labs of patients in their appointment
        // schedule; LabInvestigationService scopes the list.
        // Not hospital_opd: the OPD registers and books, it doesn't read lab work.
        'view_lab_investigations' => [
            'administrator', 'developer', self::DOCTOR_OWN,
            'lab_tech', self::OWN,
        ],

        // Visitations
        'add_visitation'    => ['administrator', self::DOCTOR_OWN], // doctors: recorded under themselves
        'edit_visitation'   => ['administrator', self::DOCTOR_OWN], // doctors: their own visits
        'delete_visitation' => ['administrator'],

        // Lab investigations. Doctors request and edit tests only for visits where they
        // are the visit's doctor, and change a request's status only to cancel their own
        // (LabInvestigationController::update_status). Results come from the lab.
        // Requests are never deleted by doctors, so their edit history stays complete.
        'request_lab_investigations' => ['administrator', self::DOCTOR_OWN],
        'delete_lab_investigations'  => ['administrator'],
        'update_lab_results'         => ['administrator', 'lab_tech'],
        'update_lab_status'          => ['administrator', 'lab_tech', self::DOCTOR_OWN],

        // Appointments (AppointmentController applies the "own" limits: doctors see
        // and update their own appointments, patients book, see and cancel their own)
        'view_appointments'     => ['administrator', 'developer', 'hospital_opd', self::DOCTOR_OWN, self::OWN],
        // Not doctors: bookings are made at the OPD (or by patients), and a doctor who
        // could book would put any patient into their schedule (and so their records).
        'schedule_appointments' => ['administrator', 'developer', 'hospital_opd', self::OWN],
        'manage_appointments'   => ['administrator', 'developer', 'hospital_opd', self::DOCTOR_OWN],

        // Hospital-wide dashboard figures (counts, recent activity, everyone's upcoming appointments)
        // Not doctors: the figures include every patient's upcoming appointments.
        'view_hospital_stats' => ['administrator', 'developer', 'hospital_opd'],

        // Doctor directory administration
        'manage_doctors' => ['administrator'],
    ];

    /** Whether $user may use Billing (cashiers and administrators). */
    public static function canBill($user)
    {
        if (!$user || !$user->exists()) {
            return false;
        }
        return (bool) array_intersect((array) $user->roles, ['administrator', 'hospital_cashier'])
            || self::grantedToUser($user, 'access_billing');
    }

    /** hm_patients.ID for a WordPress user, or null. */
    public static function patientRecordId($user_id)
    {
        $patient = Patient::findByUserId($user_id);
        return $patient ? (int) $patient->ID : null;
    }

    /**
     * Whether one of $user's roles is listed for $capability with full access
     * (not limited to their own records), or it was granted to them individually.
     */
    public static function allowsAll($user, $capability)
    {
        if (!$user || !$user->exists()) {
            return false;
        }
        return self::grantedToUser($user, $capability)
            || (bool) array_intersect((array) $user->roles, self::MAP[$capability] ?? []);
    }

    /** Whether $user may use $capability for their own records as a patient. */
    public static function allowsOwnPatient($user, $capability)
    {
        return $user && in_array('patient', (array) $user->roles, true) && self::patientsOwnRecords($capability);
    }

    /** Whether $user may use $capability for their own records as a doctor. */
    public static function allowsOwnDoctor($user, $capability)
    {
        return $user && in_array('doctor', (array) $user->roles, true)
            && in_array(self::DOCTOR_OWN, self::MAP[$capability] ?? [], true);
    }

    /**
     * Decide whether the current (signed-in) user may perform $capability for $request.
     *
     * @param \WP_REST_Request $request
     * @param string           $capability
     * @return true|\WP_Error
     */
    public static function authorize($request, $capability)
    {
        $user = wp_get_current_user();
        if (!$user || !$user->exists()) {
            return new \WP_Error('rest_forbidden', 'You must be logged in to access this endpoint.', ['status' => 401]);
        }

        if (empty($capability)) {
            return true;
        }

        if (self::grantedToUser($user, $capability)) {
            return true;
        }

        $allowed = self::MAP[$capability] ?? [];
        $roles = (array) $user->roles;

        if (array_intersect($roles, $allowed)) {
            return true;
        }

        if (in_array(self::OWN, $allowed, true) && in_array('patient', $roles, true)
            && self::ownsRequestedRecord($request, $user->ID)) {
            return true;
        }

        if (in_array(self::DOCTOR_OWN, $allowed, true) && in_array('doctor', $roles, true)
            && (self::doctorOwnsRequestedVisit($request, $user->ID) || self::doctorOwnsRequestedLab($request, $user->ID)
                || self::doctorMayReadRequestedRecord($request, $user->ID))) {
            return true;
        }

        return new \WP_Error(
            'rest_forbidden',
            'You do not have permission to access this resource.',
            ['status' => 403]
        );
    }

    /**
     * Whether $user may use $capability in general (explicit grant or role).
     * Own-record access for patients is per request and not included.
     */
    public static function allowsUser($user, $capability)
    {
        if (!$user || !$user->exists()) {
            return false;
        }
        if (self::grantedToUser($user, $capability)) {
            return true;
        }
        $allowed = self::MAP[$capability] ?? [];
        if (array_intersect((array) $user->roles, $allowed)) {
            return true;
        }
        // Doctors limited to their own records can still use the capability
        return in_array(self::DOCTOR_OWN, $allowed, true) && in_array('doctor', (array) $user->roles, true);
    }

    /**
     * True when $user may use $capability only on their own records as a doctor
     * (no role or explicit grant gives them all records).
     */
    public static function doctorOwnOnly($user, $capability)
    {
        if (!$user || !$user->exists() || self::grantedToUser($user, $capability)) {
            return false;
        }
        $allowed = self::MAP[$capability] ?? [];
        return !array_intersect((array) $user->roles, $allowed)
            && in_array(self::DOCTOR_OWN, $allowed, true)
            && in_array('doctor', (array) $user->roles, true);
    }

    /**
     * Was $capability granted to this user individually (not through a role)?
     */
    private static function grantedToUser($user, $capability)
    {
        return !empty($user->caps[$capability]);
    }

    /**
     * Read a visit's owner straight from the database. Access decisions must not
     * use the model cache: a stale entry could judge a visit by its old owner.
     */
    private static function visitColumn($visit_id, $column)
    {
        global $wpdb;
        $column = $column === 'doctor_id' ? 'doctor_id' : 'patient_id';
        return $wpdb->get_var($wpdb->prepare(
            "SELECT {$column} FROM {$wpdb->prefix}hm_visitations WHERE ID = %d",
            $visit_id
        ));
    }

    /** hm_doctors.ID for a WordPress user, or null. */
    public static function doctorRecordId($user_id)
    {
        $doctor = \HospitalManager\Models\Doctor::findByUserId($user_id);
        return $doctor ? (int) $doctor->ID : null;
    }

    /**
     * Menu and button flags for GET /access, derived from MAP so the frontend
     * shows exactly what the API will allow. Each flag => what it unlocks.
     */
    public static function accessFlags($user)
    {
        $is_patient = $user && in_array('patient', (array) $user->roles, true);
        $records = self::allowsUser($user, 'view_patient_records') || $is_patient; // patients: own

        $labs = self::allowsUser($user, 'view_lab_investigations') || $is_patient; // patients: own

        $is_doctor_only = self::doctorOwnOnly($user, 'view_patients');

        $flags = [
            'patients'                   => self::allowsAll($user, 'view_patients'), // patient list/search menu (not doctors)
            // One patient's page: doctors may open patients booked with them (the API checks which)
            'patient_details'            => self::allowsUser($user, 'view_patients'),
            'visitations'                => $records,
            'lab_dashboard'              => $labs,
            'create_patients'            => self::allowsUser($user, 'create_patients'),
            'edit_patients'              => self::allowsUser($user, 'edit_patients'),
            'delete_patients'            => self::allowsUser($user, 'delete_patients'),
            'add_visitation'             => self::allowsUser($user, 'add_visitation'),
            // true = new visits are recorded under this doctor (doctor_id in /access)
            'add_own_visits_only'        => self::doctorOwnOnly($user, 'add_visitation'),
            'edit_visitation'            => self::allowsUser($user, 'edit_visitation'),
            // true = only visits where visit.doctor_id is this user's doctor record (see doctor_id in /access)
            'edit_own_visits_only'       => self::doctorOwnOnly($user, 'edit_visitation'),
            'delete_visitation'          => self::allowsUser($user, 'delete_visitation'),
            // Request a test, and edit a request (every edit is audited with what changed)
            'request_lab_investigations' => self::allowsUser($user, 'request_lab_investigations'),
            'edit_lab_requests'          => self::allowsUser($user, 'request_lab_investigations'),
            // true = only for visits / requests where this user is the doctor (doctor_id in /access)
            'own_lab_requests_only'      => self::doctorOwnOnly($user, 'request_lab_investigations'),
            'delete_lab_results'         => self::allowsUser($user, 'delete_lab_investigations'),
            'add_lab_results'            => self::allowsUser($user, 'update_lab_results'),
            'edit_lab_results'           => self::allowsUser($user, 'update_lab_results'),
            // Move a request through the lab (all statuses) or, for doctors, cancel it
            'update_lab_status'          => self::allowsAll($user, 'update_lab_status'),
            'cancel_lab_requests'        => self::allowsUser($user, 'update_lab_status'),
            // Only users who may read clinical records see full patient details on lab screens
            'lab_patient_details'        => self::allowsUser($user, 'view_patient_records'),
        ];

        // Book appointments for any patient (the OPD). Administrators can through the
        // API but the app leaves booking to the front desk, as before.
        $flags['book_appointments'] = self::grantedToUser($user, 'schedule_appointments')
            || (bool) array_intersect((array) ($user ? $user->roles : []), ['developer', 'hospital_opd']);
        // OPD officers run the outpatient department: their dashboard is the OPD
        $flags['opd_dashboard'] = $user && in_array('hospital_opd', (array) $user->roles, true);

        // Doctors and OPD staff don't get the doctor directory (menu and page); the OPD
        // picks doctors from its own dashboard and booking page
        $roles = (array) ($user ? $user->roles : []);
        $opd_only = in_array('hospital_opd', $roles, true) && !array_intersect($roles, ['administrator', 'developer']);
        if ($is_doctor_only || $opd_only) {
            $flags['doctors'] = false;
        }

        // Doctors don't get the hospital-wide Appointments menu and pages; they have
        // "My Consultations" (/consultations), their own appointments only
        $flags['my_consultations'] = $is_doctor_only;
        if ($is_doctor_only) {
            $flags['appointments'] = false;
        }

        // Billing: bills, payments and receipts. Cashiers (whose dashboard is the
        // cashier desk) and administrators; only administrators void a payment.
        $flags['billing'] = self::canBill($user);
        $flags['cashier_dashboard'] = $user && in_array('hospital_cashier', $roles, true);
        $flags['void_payments'] = $user && (in_array('administrator', $roles, true) || self::grantedToUser($user, 'void_payments'));
        if ($flags['cashier_dashboard'] && !array_intersect($roles, ['administrator', 'developer'])) {
            $flags['doctors'] = false;
        }

        // Settings → Hospital details (shown in patient emails) and the test email
        $flags['hospital_settings'] = \HospitalManager\Controllers\Api\SettingsController::can_manage_user($user);

        return $flags;
    }

    /**
     * hm_patients IDs a doctor may read: patients with a (not cancelled) appointment
     * with them, and patients they have recorded a visit or requested a lab for.
     * As SQL for use in "patient_id IN (...)", with the doctor ID bound.
     */
    public static function doctorPatientsSql($doctor_id)
    {
        global $wpdb;
        $doctor_id = (int) $doctor_id;
        return $wpdb->prepare(
            "SELECT patient_id FROM {$wpdb->prefix}hm_appointments WHERE doctor_id = %d AND status <> 'cancelled'
             UNION SELECT patient_id FROM {$wpdb->prefix}hm_visitations WHERE doctor_id = %d
             UNION SELECT patient_id FROM {$wpdb->prefix}hm_lab_investigations WHERE doctor_id = %d",
            $doctor_id, $doctor_id, $doctor_id
        );
    }

    /** Whether the doctor record $doctor_id may read patient $patient_id's records. */
    public static function doctorMaySeePatient($doctor_id, $patient_id)
    {
        global $wpdb;
        if (!$doctor_id || !$patient_id) {
            return false;
        }
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM (" . self::doctorPatientsSql($doctor_id) . ") t WHERE t.patient_id = %d LIMIT 1",
            $patient_id
        ));
    }

    /**
     * The doctor record ID whose patients limit what $user may read, or null when
     * $user isn't limited that way (not a doctor, or also has a role that sees all).
     */
    public static function readScopeDoctorId($user, $capability)
    {
        if (!self::doctorOwnOnly($user, $capability)) {
            return null;
        }
        return self::doctorRecordId($user->ID) ?: -1; // a doctor login without a record sees nothing
    }

    /**
     * Doctors reading patient data (GET only):
     *  - /patients/{id} and /patients/{id}/visitations: patients in their schedule;
     *  - /visitations/{id}: their own visit, or a patient in their schedule;
     *  - /lab-investigations/{id}[/history]: their own request, or a patient in their schedule;
     *  - lists the services scope to those patients (/visitations, /lab-investigations)
     *    and lab reference data.
     * Patient lists and search (/patients, /patients/search) are not allowed.
     */
    private static function doctorMayReadRequestedRecord($request, $user_id)
    {
        if (strtoupper($request->get_method()) !== 'GET') {
            return false;
        }
        $own_doctor_id = self::doctorRecordId($user_id);
        if (!$own_doctor_id) {
            return false;
        }
        $route = preg_replace('#^/hospital-manager/v1#', '', (string) $request->get_route());

        if (preg_match('#^/patients/(\d+)(/visitations)?$#', $route, $m)) {
            return self::doctorMaySeePatient($own_doctor_id, (int) $m[1]);
        }
        if (preg_match('#^/visitations/(\d+)$#', $route, $m)) {
            $patient = self::visitColumn((int) $m[1], 'patient_id');
            return $patient !== null && self::doctorMaySeePatient($own_doctor_id, (int) $patient);
        }
        if (preg_match('#^/lab-investigations/(\d+)(/history)?$#', $route, $m)) {
            global $wpdb;
            $lab = $wpdb->get_row($wpdb->prepare(
                "SELECT doctor_id, patient_id FROM {$wpdb->prefix}hm_lab_investigations WHERE ID = %d",
                (int) $m[1]
            ), ARRAY_A);
            return $lab && ((int) $lab['doctor_id'] === $own_doctor_id
                || self::doctorMaySeePatient($own_doctor_id, (int) $lab['patient_id']));
        }
        foreach (['#^/visitations$#', '#^/lab-investigations$#', '#^/lab-categories$#', '#^/lab-test-definitions(/\d+)?$#'] as $pattern) {
            if (preg_match($pattern, $route)) {
                return true;
            }
        }
        return false;
    }

    /** Roles allowed for a capability (for the frontend, docs and tests). */
    public static function rolesFor($capability)
    {
        return array_values(array_diff(self::MAP[$capability] ?? [], [self::OWN, self::DOCTOR_OWN]));
    }

    /** Whether patients may use $capability for their own records. */
    public static function patientsOwnRecords($capability)
    {
        return in_array(self::OWN, self::MAP[$capability] ?? [], true);
    }

    /**
     * Doctors limited to their own visits:
     *  - POST /visitations: the new visit must be recorded under them (an empty
     *    doctor_id is filled in by VisitationController::create_visitation());
     *  - PUT /visitations/{id}: only visits where they are the visit's doctor.
     * Handing a visit to another doctor (doctor_id in the body) is refused.
     * New visits are only for patients the doctor may read (doctorMaySeePatient()).
     */
    private static function doctorOwnsRequestedVisit($request, $user_id)
    {
        $route = preg_replace('#^/hospital-manager/v1#', '', (string) $request->get_route());

        $own_doctor_id = self::doctorRecordId($user_id); // record ID, not the WordPress user ID
        if (!$own_doctor_id) {
            return false;
        }

        $new_doctor = $request->get_param('doctor_id');
        $other_doctor = $new_doctor !== null && $new_doctor !== '' && (int) $new_doctor !== $own_doctor_id;

        // New visits: only for patients they may read (booked with them or already seen)
        if ($route === '/visitations' && strtoupper($request->get_method()) === 'POST') {
            return !$other_doctor && self::doctorMaySeePatient($own_doctor_id, (int) $request->get_param('patient_id'));
        }

        if (!preg_match('#^/visitations/(\d+)$#', $route, $m)) {
            return false;
        }

        $owner = self::visitColumn((int) $m[1], 'doctor_id');
        if ($owner === null || (int) $owner !== $own_doctor_id) {
            return false;
        }

        return !$other_doctor;
    }

    /** Doctor record that requested a lab investigation, read straight from the database. */
    private static function labDoctorId($lab_id)
    {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare(
            "SELECT doctor_id FROM {$wpdb->prefix}hm_lab_investigations WHERE ID = %d",
            $lab_id
        ));
    }

    /**
     * Doctors limited to their own patients' labs:
     *  - POST /lab-investigations: the visit must be theirs, and the request is
     *    recorded under them (an empty doctor_id is filled in by the controller);
     *  - PUT /lab-investigations/{id} and /{id}/status: only requests they made.
     * Handing a request to another doctor (doctor_id in the body) is refused.
     */
    private static function doctorOwnsRequestedLab($request, $user_id)
    {
        $route = preg_replace('#^/hospital-manager/v1#', '', (string) $request->get_route());
        $method = strtoupper($request->get_method());

        $own_doctor_id = self::doctorRecordId($user_id);
        if (!$own_doctor_id) {
            return false;
        }

        $new_doctor = $request->get_param('doctor_id');
        if ($new_doctor !== null && $new_doctor !== '' && (int) $new_doctor !== $own_doctor_id) {
            return false;
        }

        if ($route === '/lab-investigations' && $method === 'POST') {
            $visit_doctor = self::visitColumn((int) $request->get_param('visitation_id'), 'doctor_id');
            return $visit_doctor !== null && (int) $visit_doctor === $own_doctor_id;
        }

        if ($method === 'PUT' && preg_match('#^/lab-investigations/(\d+)(/status)?$#', $route, $m)) {
            $owner = self::labDoctorId((int) $m[1]);
            return $owner !== null && (int) $owner === $own_doctor_id;
        }

        return false;
    }

    /**
     * Is this request about the signed-in patient's own record?
     *
     * Only routes whose handlers are known to be safe for a patient are listed;
     * anything else is refused.
     */
    private static function ownsRequestedRecord($request, $user_id)
    {
        $patient = Patient::findByUserId($user_id);
        if (!$patient) {
            return false;
        }
        $own_id = (int) $patient->ID;

        $route = preg_replace('#^/hospital-manager/v1#', '', (string) $request->get_route());
        $method = strtoupper($request->get_method());
        if ($method !== 'GET') {
            return false; // patients only ever read through this policy
        }

        // Their own patient record and visit history
        if (preg_match('#^/patients/(\d+)(/visitations)?$#', $route, $m)) {
            return (int) $m[1] === $own_id;
        }

        // One visit: must be theirs
        if (preg_match('#^/visitations/(\d+)$#', $route, $m)) {
            $owner = self::visitColumn((int) $m[1], 'patient_id');
            return $owner !== null && (int) $owner === $own_id;
        }

        // Lists the handlers already restrict to the patient's own records
        // (VisitationService::getVisitations, LabInvestigationController), and
        // lab reference data (categories, test definitions) that isn't personal.
        $scoped = [
            '#^/visitations$#',
            '#^/lab-investigations$#',
            '#^/lab-investigations/pending$#',
            '#^/lab-investigations/\d+$#',
            '#^/lab-categories$#',
            '#^/lab-test-definitions(/\d+)?$#',
        ];
        foreach ($scoped as $pattern) {
            if (preg_match($pattern, $route)) {
                return true;
            }
        }

        return false;
    }
}
