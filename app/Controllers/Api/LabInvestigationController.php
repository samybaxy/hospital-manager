<?php

namespace HospitalManager\Controllers\Api;

use WP_REST_Response;
use WP_REST_Request;
use HospitalManager\Models\LabInvestigation;
use HospitalManager\Models\Patient;
use HospitalManager\Models\Doctor;
use HospitalManager\Models\LabCategory;
use HospitalManager\Models\LabTestDefinition;
use HospitalManager\Services\AccessPolicy;
use HospitalManager\Services\AuditLogger;
use HospitalManager\Services\LabResultService;
use HospitalManager\Services\LabInvestigationService;

/**
 * Lab requests and results.
 *
 *  - Doctors request tests for visits where they are the visit's doctor, and may edit
 *    or cancel their own requests until results are in. Every edit is audited with
 *    what changed, and the lab is told.
 *  - The lab (lab_tech) sees the worklist, moves requests through the lab and enters
 *    results; the requesting doctor and the patient are then notified. Lab staff see
 *    only what a request carries, never the patient's record or visits.
 *  - Who may call what is decided by AccessPolicy (see the capabilities below).
 */
class LabInvestigationController extends BaseController
{
    const STATUSES = ['requested', 'sample_collected', 'in_progress', 'completed', 'verified', 'cancelled'];

    /** Fields a request edit may change. */
    const REQUEST_FIELDS = ['test_type', 'sample_type', 'provisional_diagnosis', 'priority', 'request_notes'];

    public function register_routes()
    {
        $view = function ($request) {
            return $this->check_permission($request, 'view_lab_investigations');
        };

        register_rest_route($this->namespace, '/lab-investigations', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_investigations'],
                'permission_callback' => $view,
                'args' => [
                    'patient_id' => ['type' => 'integer', 'sanitize_callback' => 'absint'],
                    'doctor_id' => ['type' => 'integer', 'sanitize_callback' => 'absint'],
                    'lab_tech_id' => ['type' => 'integer', 'sanitize_callback' => 'absint'],
                    'status' => [
                        'description' => 'A status, or "outstanding" (requested, sample collected or in progress)',
                        'type' => 'string',
                        'enum' => array_merge(self::STATUSES, ['outstanding']),
                    ],
                    'priority' => ['type' => 'string', 'enum' => LabInvestigation::PRIORITIES],
                    'date_from' => ['description' => 'Y-m-d, inclusive', 'type' => 'string'],
                    'date_to' => ['description' => 'Y-m-d, inclusive', 'type' => 'string'],
                    'date_field' => [
                        'description' => 'Which date the range applies to. "auto": the result date for completed/verified, else the request date',
                        'type' => 'string',
                        'enum' => ['auto', 'requested', 'resulted'],
                        'default' => 'auto',
                    ],
                    'search' => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                    'page' => ['type' => 'integer', 'default' => 1, 'sanitize_callback' => 'absint'],
                    'per_page' => ['type' => 'integer', 'default' => 20, 'sanitize_callback' => 'absint'],
                ],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'create_investigation'],
                'permission_callback' => function ($request) {
                    return $this->check_permission($request, 'request_lab_investigations');
                },
                'args' => [
                    'visitation_id' => ['required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint'],
                    'patient_id' => ['type' => 'integer', 'sanitize_callback' => 'absint'],
                    'doctor_id' => ['type' => 'integer', 'sanitize_callback' => 'absint'],
                    'lab_tech_id' => ['type' => 'integer', 'sanitize_callback' => 'absint'],
                ],
            ],
        ]);

        register_rest_route($this->namespace, '/lab-investigations/(?P<ID>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_investigation'],
                'permission_callback' => $view,
            ],
            [
                'methods' => 'PUT',
                'callback' => [$this, 'update_investigation'],
                'permission_callback' => function ($request) {
                    return $this->check_permission($request, 'request_lab_investigations');
                },
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'delete_investigation'],
                'permission_callback' => function ($request) {
                    return $this->check_permission($request, 'delete_lab_investigations');
                },
            ],
        ]);

        register_rest_route($this->namespace, '/lab-investigations/(?P<ID>\d+)/history', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_history'],
                // Patients are refused by AccessPolicy (not one of their routes)
                'permission_callback' => $view,
            ],
        ]);

        register_rest_route($this->namespace, '/lab-investigations/(?P<ID>\d+)/results', [
            [
                'methods' => 'PUT',
                'callback' => [$this, 'update_results'],
                'permission_callback' => function ($request) {
                    return $this->check_permission($request, 'update_lab_results');
                },
                'args' => [
                    'test_results' => ['required' => true],
                    'flags' => ['type' => 'object'],
                    'lab_notes' => ['type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field'],
                    'status' => ['type' => 'string', 'enum' => ['completed', 'verified']],
                ],
            ],
        ]);

        register_rest_route($this->namespace, '/lab-investigations/(?P<ID>\d+)/status', [
            [
                'methods' => 'PUT',
                'callback' => [$this, 'update_status'],
                'permission_callback' => function ($request) {
                    return $this->check_permission($request, 'update_lab_status');
                },
                'args' => [
                    'status' => ['required' => true, 'type' => 'string', 'enum' => self::STATUSES],
                    'lab_notes' => ['type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field'],
                    'reason' => ['type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field'],
                ],
            ],
        ]);

        register_rest_route($this->namespace, '/lab-investigations/pending', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_pending_investigations'],
                'permission_callback' => $view,
            ],
        ]);

        register_rest_route($this->namespace, '/lab-categories', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_lab_categories'],
                'permission_callback' => $view,
            ],
        ]);

        register_rest_route($this->namespace, '/lab-test-definitions', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_test_definitions'],
                'permission_callback' => $view,
                'args' => [
                    'category_id' => ['type' => 'integer', 'sanitize_callback' => 'absint'],
                ],
            ],
        ]);

        register_rest_route($this->namespace, '/lab-test-definitions/(?P<ID>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_test_definition'],
                'permission_callback' => $view,
            ],
        ]);
    }

    // ------------------------------------------------------------------ helpers

    private function current_user_is_patient()
    {
        $roles = (array) wp_get_current_user()->roles;
        return in_array('patient', $roles, true) && !array_intersect($roles, ['administrator', 'doctor']);
    }

    private function get_current_user_patient_id()
    {
        $patient = Patient::findByUserId(get_current_user_id());
        return $patient ? (int) $patient->ID : null;
    }

    /** Whether the current user may see full patient details (not lab-only staff). */
    private function sees_patient_records()
    {
        return AccessPolicy::allowsUser(wp_get_current_user(), 'view_patient_records');
    }

    private function error($message, $status, $code = 'lab_request_error')
    {
        return new WP_REST_Response(['success' => false, 'code' => $code, 'error' => $message, 'message' => $message], $status);
    }

    /** Raw row, straight from the database (no model cache). */
    private function row($id)
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}hm_lab_investigations WHERE ID = %d",
            $id
        ), ARRAY_A);
    }

    private function visit($id)
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT ID, patient_id, doctor_id, diagnosis FROM {$wpdb->prefix}hm_visitations WHERE ID = %d",
            $id
        ), ARRAY_A);
    }

    private function is_lab_tech($user_id)
    {
        $user = get_userdata((int) $user_id);
        return $user && in_array('lab_tech', (array) $user->roles, true);
    }

    /** "Results are in": request fields can no longer change. */
    private function is_closed($row)
    {
        return in_array($row['status'], ['completed', 'verified', 'cancelled'], true);
    }

    private function details($id)
    {
        return LabInvestigationService::getInvestigationWithDetails($id, $this->sees_patient_records());
    }

    /**
     * The tests in a create request: `tests` (strings or {test_type|name, sample_type}),
     * `test_types` (strings) or a single `test_type`.
     *
     * @return array<int, array{test_type: string, sample_type: string}>
     */
    private function requested_tests(WP_REST_Request $request)
    {
        $default_sample = sanitize_text_field((string) $request->get_param('sample_type'));
        $raw = $request->get_param('tests');
        if (!is_array($raw)) {
            $raw = $request->get_param('test_types');
        }
        if (!is_array($raw)) {
            $raw = [$request->get_param('test_type')];
        }

        $tests = [];
        foreach ($raw as $item) {
            $name = is_array($item) ? ($item['test_type'] ?? $item['name'] ?? '') : $item;
            $sample = is_array($item) && !empty($item['sample_type']) ? $item['sample_type'] : $default_sample;
            $name = trim(sanitize_text_field((string) $name));
            if ($name === '') {
                continue;
            }
            $tests[strtolower($name)] = [
                'test_type' => mb_substr($name, 0, 100),
                'sample_type' => mb_substr(sanitize_text_field((string) $sample), 0, 100),
            ];
        }
        return array_values($tests);
    }

    // ------------------------------------------------------------------ reading

    public function get_investigations(WP_REST_Request $request)
    {
        try {
            $page = max(1, (int) ($request->get_param('page') ?: 1));
            $per_page = min(100, max(1, (int) ($request->get_param('per_page') ?: 20)));

            $filters = [
                'patient_id' => $request->get_param('patient_id'),
                'doctor_id' => $request->get_param('doctor_id'),
                'lab_tech_id' => $request->get_param('lab_tech_id'),
                'test_type' => $request->get_param('test_type'),
                'status' => $request->get_param('status'),
                'priority' => $request->get_param('priority'),
                'date_from' => $request->get_param('date_from'),
                'date_to' => $request->get_param('date_to'),
                'date_field' => $request->get_param('date_field'),
                'search' => $request->get_param('search'),
            ];

            // Patients only ever see their own tests
            if ($this->current_user_is_patient()) {
                $own = $this->get_current_user_patient_id();
                if (!$own) {
                    return new WP_REST_Response([
                        'data' => [],
                        'pagination' => ['total' => 0, 'total_pages' => 0, 'current_page' => $page, 'per_page' => $per_page],
                    ], 200);
                }
                $filters['patient_id'] = $own;
            }

            // Doctors see their own requests and their scheduled patients' labs only
            $scope = AccessPolicy::readScopeDoctorId(wp_get_current_user(), 'view_lab_investigations');
            if ($scope !== null) {
                $filters['scope_doctor_id'] = $scope;
            }

            $filters = array_filter($filters, function ($value) {
                return $value !== null && $value !== '';
            });

            $result = LabInvestigationService::getInvestigationsWithPagination(
                $filters, $page, $per_page, $this->sees_patient_records()
            );

            return new WP_REST_Response($result, 200);
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 400, 'invalid_filter');
        } catch (\Exception $e) {
            return $this->error('Failed to fetch lab investigations: ' . $e->getMessage(), 500);
        }
    }

    public function get_investigation(WP_REST_Request $request)
    {
        $row = $this->row((int) $request['ID']);
        if (!$row) {
            return $this->error('Investigation not found', 404, 'not_found');
        }
        if ($this->current_user_is_patient() && (int) $row['patient_id'] !== (int) $this->get_current_user_patient_id()) {
            return $this->error('Investigation not found', 404, 'not_found');
        }
        return new WP_REST_Response($this->details($row['ID']), 200);
    }

    /** Who changed what on a request, newest first. */
    public function get_history(WP_REST_Request $request)
    {
        global $wpdb;
        $row = $this->row((int) $request['ID']);
        if (!$row) {
            return $this->error('Investigation not found', 404, 'not_found');
        }

        $entries = $wpdb->get_results($wpdb->prepare(
            "SELECT a.ID, a.user_id, a.action, a.changes, a.details, a.created_at, u.display_name AS user_name
             FROM {$wpdb->prefix}hm_audit_logs a
             LEFT JOIN {$wpdb->users} u ON u.ID = a.user_id
             WHERE a.entity_type = 'lab_investigation' AND a.entity_id = %d
             ORDER BY a.created_at DESC, a.ID DESC",
            $row['ID']
        ), ARRAY_A) ?: [];

        $history = array_map(function ($entry) {
            $details = json_decode((string) $entry['details'], true) ?: [];
            return [
                'ID' => (int) $entry['ID'],
                'action' => $entry['action'],
                'description' => AuditLogger::getFormattedDescription($entry['action'], $details),
                'user_id' => (int) $entry['user_id'],
                'user_name' => $entry['user_name'] ?: 'Unknown user',
                'changes' => json_decode((string) $entry['changes'], true) ?: (object) [],
                'reason' => $details['reason'] ?? null,
                'old_status' => $details['old_status'] ?? null,
                'new_status' => $details['new_status'] ?? null,
                'created_at' => $entry['created_at'],
            ];
        }, $entries);

        return new WP_REST_Response(['data' => $history], 200);
    }

    public function get_pending_investigations(WP_REST_Request $request)
    {
        try {
            if ($this->current_user_is_patient()) {
                $patient_id = $this->get_current_user_patient_id();
                $investigations = $patient_id ? LabInvestigation::getPendingForPatient($patient_id) : [];
            } else {
                $investigations = LabInvestigation::getPendingForTech(
                    $request->get_param('lab_tech_id'),
                    $request->get_param('limit') ?: 20
                );
            }
            return new WP_REST_Response(\HospitalManager\Services\ApiService::serializeModels($investigations), 200);
        } catch (\Exception $e) {
            return $this->error($e->getMessage(), 500);
        }
    }

    // ------------------------------------------------------------------ requests (doctors)

    /**
     * Request one or more tests for a visit. One row per test; the lab is notified once.
     */
    public function create_investigation(WP_REST_Request $request)
    {
        $visit = $this->visit((int) $request->get_param('visitation_id'));
        if (!$visit) {
            return $this->error('Visit not found', 400, 'invalid_visit');
        }

        // The patient comes from the visit; a different patient_id is a mistake
        $patient_id = (int) $visit['patient_id'];
        if ($request->get_param('patient_id') && (int) $request->get_param('patient_id') !== $patient_id) {
            return $this->error('This visit belongs to another patient', 400, 'patient_mismatch');
        }
        if (!Patient::find($patient_id)) {
            return $this->error('Patient not found', 400, 'invalid_patient');
        }

        // Doctors request under themselves (AccessPolicy already refused anyone else's
        // visit or doctor_id); administrators may name the doctor, else the visit's.
        $own_doctor = AccessPolicy::doctorRecordId(get_current_user_id());
        $doctor_id = (int) $request->get_param('doctor_id')
            ?: ($own_doctor && in_array('doctor', (array) wp_get_current_user()->roles, true) ? $own_doctor : (int) $visit['doctor_id']);
        if (!Doctor::find($doctor_id)) {
            return $this->error('Doctor not found', 400, 'invalid_doctor');
        }

        // Requests go to the whole lab unless a technician is named
        $lab_tech_id = (int) $request->get_param('lab_tech_id');
        if ($lab_tech_id && !$this->is_lab_tech($lab_tech_id)) {
            return $this->error('Lab technician not found', 400, 'invalid_lab_tech');
        }

        $tests = $this->requested_tests($request);
        if (!$tests) {
            return $this->error('Choose at least one test', 400, 'no_tests');
        }

        $priority = $request->get_param('priority') ?: 'routine';
        if (!in_array($priority, LabInvestigation::PRIORITIES, true)) {
            return $this->error('Priority must be one of: ' . implode(', ', LabInvestigation::PRIORITIES), 400, 'invalid_priority');
        }

        $diagnosis = $request->get_param('provisional_diagnosis');
        $diagnosis = $diagnosis !== null && trim((string) $diagnosis) !== ''
            ? sanitize_textarea_field((string) $diagnosis)
            : (string) ($visit['diagnosis'] ?? '');

        $created = [];
        try {
            foreach ($tests as $test) {
                $lab = LabInvestigation::create([
                    'visitation_id' => (int) $visit['ID'],
                    'patient_id' => $patient_id,
                    'doctor_id' => $doctor_id,
                    'lab_tech_id' => $lab_tech_id,
                    'test_type' => $test['test_type'],
                    'sample_type' => $test['sample_type'],
                    'provisional_diagnosis' => $diagnosis,
                    'priority' => $priority,
                    'request_notes' => sanitize_textarea_field((string) $request->get_param('request_notes')),
                    'status' => 'requested',
                ]);
                $id = (int) $lab->getAttributes()['ID'];
                $created[] = $id;

                AuditLogger::log('create_lab_request', 'lab_investigation', $id, [
                    'patient_id' => $patient_id,
                    'visitation_id' => (int) $visit['ID'],
                    'doctor_id' => $doctor_id,
                    'test_type' => $test['test_type'],
                    'priority' => $priority,
                ]);
            }
        } catch (\Exception $e) {
            return $this->error('Failed to create the lab request: ' . $e->getMessage(), 500);
        }

        // The tests go on the patient's bill for the cashier
        try {
            \HospitalManager\Services\BillingService::chargeLabRequests($created);
        } catch (\Throwable $e) {
            error_log('LabInvestigationController::create_investigation - lab charge failed: ' . $e->getMessage());
        }

        try {
            LabResultService::notifyLabRequest($created);
        } catch (\Exception $e) {
            error_log('LabInvestigationController::create_investigation - notification failed: ' . $e->getMessage());
        }

        $rows = array_map([$this, 'details'], $created);
        return new WP_REST_Response([
            'success' => true,
            'message' => count($rows) === 1 ? 'Lab request sent to the lab' : count($rows) . ' lab requests sent to the lab',
            'data' => $rows[0],
            'investigations' => $rows,
        ], 201);
    }

    /**
     * Edit a request (test, sample, provisional diagnosis, priority, notes). Each change
     * is audited as field => {from, to}, and the lab is told what changed.
     */
    public function update_investigation(WP_REST_Request $request)
    {
        $row = $this->row((int) $request['ID']);
        if (!$row) {
            return $this->error('Investigation not found', 404, 'not_found');
        }
        if ($this->is_closed($row)) {
            return $this->error(
                $row['status'] === 'cancelled'
                    ? 'This request was cancelled and can no longer be edited.'
                    : 'The lab has already reported results for this request. Request a new test instead.',
                409,
                'request_closed'
            );
        }

        $params = $request->get_params();
        $updates = [];
        foreach (self::REQUEST_FIELDS as $field) {
            if (!array_key_exists($field, $params) || $params[$field] === null) {
                continue;
            }
            $value = in_array($field, ['provisional_diagnosis', 'request_notes'], true)
                ? sanitize_textarea_field((string) $params[$field])
                : trim(sanitize_text_field((string) $params[$field]));
            if ($field === 'test_type' && $value === '') {
                return $this->error('The test cannot be empty', 400, 'no_tests');
            }
            if ($field === 'priority' && !in_array($value, LabInvestigation::PRIORITIES, true)) {
                return $this->error('Priority must be one of: ' . implode(', ', LabInvestigation::PRIORITIES), 400, 'invalid_priority');
            }
            $updates[$field] = in_array($field, ['test_type', 'sample_type'], true) ? mb_substr($value, 0, 100) : $value;
        }

        // Administrators may also reassign the request
        if (AccessPolicy::allowsAll(wp_get_current_user(), 'request_lab_investigations')) {
            if (!empty($params['doctor_id']) && (int) $params['doctor_id'] !== (int) $row['doctor_id']) {
                if (!Doctor::find((int) $params['doctor_id'])) {
                    return $this->error('Doctor not found', 400, 'invalid_doctor');
                }
                $updates['doctor_id'] = (int) $params['doctor_id'];
            }
            if (isset($params['lab_tech_id']) && $params['lab_tech_id'] !== '' && (int) $params['lab_tech_id'] !== (int) $row['lab_tech_id']) {
                if ((int) $params['lab_tech_id'] && !$this->is_lab_tech((int) $params['lab_tech_id'])) {
                    return $this->error('Lab technician not found', 400, 'invalid_lab_tech');
                }
                $updates['lab_tech_id'] = (int) $params['lab_tech_id'];
            }
        }

        $changes = [];
        foreach ($updates as $field => $value) {
            if ((string) $row[$field] !== (string) $value) {
                $changes[$field] = ['from' => $row[$field], 'to' => $value];
            }
        }

        if (!$changes) {
            return new WP_REST_Response(['success' => true, 'message' => 'Nothing changed', 'changes' => (object) [], 'data' => $this->details($row['ID'])], 200);
        }

        $lab = LabInvestigation::find($row['ID']);
        if (!$lab || $lab->update(array_map(function ($change) { return $change['to']; }, $changes)) === false) {
            return $this->error('Failed to update the request', 500);
        }
        LabInvestigationService::forget();

        $reason = sanitize_textarea_field((string) $request->get_param('reason'));
        AuditLogger::log('update_lab_request', 'lab_investigation', (int) $row['ID'], array_filter([
            'patient_id' => (int) $row['patient_id'],
            'fields' => array_keys($changes),
            'reason' => $reason ?: null,
        ]), null, $changes);

        LabResultService::notifyRequestChanged((int) $row['ID'], $changes, $reason);

        return new WP_REST_Response([
            'success' => true,
            'message' => 'Lab request updated',
            'changes' => $changes,
            'data' => $this->details($row['ID']),
        ], 200);
    }

    public function delete_investigation(WP_REST_Request $request)
    {
        $lab = LabInvestigation::find((int) $request['ID']);
        if (!$lab) {
            return $this->error('Investigation not found', 404, 'not_found');
        }
        $row = $lab->getAttributes();
        if (!$lab->delete()) {
            return $this->error('Failed to delete investigation', 500);
        }
        LabInvestigationService::forget();
        AuditLogger::log('delete_lab_request', 'lab_investigation', (int) $row['ID'], [
            'patient_id' => (int) $row['patient_id'],
            'test_type' => $row['test_type'],
            'status' => $row['status'],
        ]);
        return new WP_REST_Response(['success' => true, 'message' => 'Investigation deleted successfully'], 200);
    }

    // ------------------------------------------------------------------ the lab

    public function update_results(WP_REST_Request $request)
    {
        $row = $this->row((int) $request['ID']);
        if (!$row) {
            return $this->error('Investigation not found', 404, 'not_found');
        }
        if ($row['status'] === 'cancelled') {
            return $this->error('This request was cancelled', 409, 'request_closed');
        }

        $results = $request->get_param('test_results');
        if (is_string($results)) {
            $decoded = json_decode($results, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return $this->error('Results must be valid JSON', 400, 'invalid_results');
            }
            $results = $decoded;
        }
        if (!is_array($results) || !$results) {
            return $this->error('Enter at least one result', 400, 'invalid_results');
        }

        $success = LabResultService::updateLabResults(
            (int) $row['ID'],
            $results,
            $request->get_param('flags'),
            $request->get_param('lab_notes'),
            $request->get_param('status') ?: 'completed'
        );
        if (!$success) {
            return $this->error('Failed to update results', 500);
        }

        return new WP_REST_Response($this->details($row['ID']), 200);
    }

    /**
     * Move a request through the lab. Doctors (own requests) may only cancel, and only
     * before results are in. A cancelled request tells the other side.
     */
    public function update_status(WP_REST_Request $request)
    {
        $row = $this->row((int) $request['ID']);
        if (!$row) {
            return $this->error('Investigation not found', 404, 'not_found');
        }

        $status = $request->get_param('status');
        if (!in_array($status, self::STATUSES, true)) {
            return $this->error('Invalid status. Allowed: ' . implode(', ', self::STATUSES), 400, 'invalid_status');
        }

        $lab_side = AccessPolicy::allowsAll(wp_get_current_user(), 'update_lab_status');
        if (!$lab_side) {
            if ($status !== 'cancelled') {
                return $this->error('Only the lab can change this status. You can cancel your request.', 403, 'rest_forbidden');
            }
            if ($this->is_closed($row)) {
                return $this->error('Results are already in, so this request can no longer be cancelled.', 409, 'request_closed');
            }
        }
        if (in_array($status, ['completed', 'verified'], true) && empty($row['test_results'])) {
            return $this->error('Enter the results first', 409, 'no_results');
        }

        $success = LabResultService::updateStatus(
            (int) $row['ID'],
            $status,
            $request->get_param('lab_notes'),
            sanitize_textarea_field((string) $request->get_param('reason'))
        );
        if (!$success) {
            return $this->error('Failed to update status', 500);
        }

        return new WP_REST_Response($this->details($row['ID']), 200);
    }

    // ------------------------------------------------------------------ reference data

    public function get_lab_categories(WP_REST_Request $request)
    {
        try {
            return new WP_REST_Response(['success' => true, 'data' => LabCategory::getAllActive()], 200);
        } catch (\Exception $e) {
            return $this->error($e->getMessage(), 500);
        }
    }

    public function get_test_definitions(WP_REST_Request $request)
    {
        try {
            return new WP_REST_Response([
                'success' => true,
                'data' => LabTestDefinition::getActive($request->get_param('category_id')),
            ], 200);
        } catch (\Exception $e) {
            return $this->error($e->getMessage(), 500);
        }
    }

    public function get_test_definition(WP_REST_Request $request)
    {
        try {
            $test_definition = LabTestDefinition::getActiveWithCategory((int) $request['ID']);
            if (!$test_definition) {
                return $this->error('Test definition not found', 404, 'not_found');
            }
            return new WP_REST_Response(['success' => true, 'data' => $test_definition], 200);
        } catch (\Exception $e) {
            return $this->error($e->getMessage(), 500);
        }
    }
}
