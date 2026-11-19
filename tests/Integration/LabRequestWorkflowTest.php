<?php

namespace HospitalManager\Tests\Integration;

use HospitalManager\Tests\TestCase;
use HospitalManager\Controllers\Api\LabInvestigationController;
use HospitalManager\Controllers\Api\PatientController;
use HospitalManager\Controllers\Api\VisitationController;
use HospitalManager\Services\LabInvestigationService;

/**
 * Doctor requests a test ─▶ the lab is told ─▶ the lab works on it and reports results
 * ─▶ the doctor and patient are told. Doctor edits are audited with what changed.
 * The lab sees what a request carries, never the patient's record.
 */
class LabRequestWorkflowTest extends TestCase
{
    private $tech_a;
    private $tech_b;
    private $doctor_user;
    private $doctor;
    private $other_doctor_user;
    private $other_doctor;
    private $patient_user;
    private $patient;
    private $visit;
    private $other_visit;

    public function setUp(): void
    {
        parent::setUp();

        $this->tech_a = $this->createUserWithRole('lab_tech');
        $this->tech_b = $this->createUserWithRole('lab_tech');
        $this->doctor_user = $this->createUserWithRole('doctor');
        $this->doctor = $this->createTestDoctor(['user_id' => $this->doctor_user, 'first_name' => 'Kelechi', 'last_name' => 'Eze'])->ID;
        $this->other_doctor_user = $this->createUserWithRole('doctor');
        $this->other_doctor = $this->createTestDoctor(['user_id' => $this->other_doctor_user])->ID;
        $this->patient_user = $this->createUserWithRole('patient');
        $this->patient = $this->createTestPatient([
            'user_id' => $this->patient_user, 'first_name' => 'Ada', 'last_name' => 'Obi',
            'age' => 34, 'gender' => 'Female', 'phone' => '08099990000', 'address' => '12 Private Road',
        ])->ID;
        $this->visit = $this->createTestVisitation([
            'patient_id' => $this->patient, 'doctor_id' => $this->doctor, 'diagnosis' => 'Suspected malaria',
        ])->ID;
        $this->other_visit = $this->createTestVisitation(['patient_id' => $this->patient, 'doctor_id' => $this->other_doctor])->ID;

        wp_set_current_user(0);
        $GLOBALS['wp_rest_server'] = null;
        rest_get_server();
        $GLOBALS['wp_rest_server'] = new \Spy_REST_Server();
        foreach ([LabInvestigationController::class, PatientController::class, VisitationController::class] as $controller) {
            (new $controller())->register_routes();
        }
    }

    public function tearDown(): void
    {
        wp_set_current_user(0);
        $GLOBALS['wp_rest_server'] = null;
        parent::tearDown();
    }

    // ------------------------------------------------------------------ requesting

    public function test_a_doctor_requests_tests_and_the_whole_lab_is_told_once()
    {
        $response = $this->call($this->doctor_user, 'POST', '/lab-investigations', [
            'visitation_id' => $this->visit,
            'tests' => [['test_type' => 'Full Blood Count', 'sample_type' => 'Blood'], ['test_type' => 'Malaria Parasite', 'sample_type' => 'Blood']],
            'priority' => 'urgent',
            'request_notes' => 'Febrile for 3 days',
        ]);

        $this->assertSame(201, $response->get_status(), $this->json($response));
        $rows = $response->get_data()['investigations'];
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertEquals($this->patient, $row['patient_id'], 'patient comes from the visit');
            $this->assertEquals($this->doctor, $row['doctor_id'], 'recorded under the requesting doctor');
            $this->assertEquals(0, $row['lab_tech_id'], 'sent to the lab, not one technician');
            $this->assertSame('urgent', $row['priority']);
            $this->assertSame('Suspected malaria', $row['provisional_diagnosis'], 'defaults to the visit diagnosis');
        }

        foreach ([$this->tech_a, $this->tech_b] as $tech) {
            $notes = $this->notificationsFor($tech);
            $this->assertCount(1, $notes, 'one notification for the whole request');
            $this->assertSame('URGENT Lab Request', $notes[0]['title']);
            $this->assertStringContainsString('Full Blood Count, Malaria Parasite', $notes[0]['message']);
            $this->assertStringContainsString('Ada Obi (34y, F)', $notes[0]['message']);
        }
        $this->assertSame(2, $this->auditCount('create_lab_request'));
    }

    public function test_a_doctor_can_only_request_for_their_own_visits()
    {
        $body = ['visitation_id' => $this->other_visit, 'test_type' => 'Full Blood Count'];
        $this->assertSame(403, $this->call($this->doctor_user, 'POST', '/lab-investigations', $body)->get_status());

        // nor record a request under another doctor
        $body = ['visitation_id' => $this->visit, 'doctor_id' => $this->other_doctor, 'test_type' => 'Full Blood Count'];
        $this->assertSame(403, $this->call($this->doctor_user, 'POST', '/lab-investigations', $body)->get_status());

        $this->assertSame(0, $this->labCount());
    }

    public function test_an_explicit_provisional_diagnosis_wins_and_tests_are_required()
    {
        $response = $this->call($this->doctor_user, 'POST', '/lab-investigations', [
            'visitation_id' => $this->visit, 'test_type' => 'Widal', 'provisional_diagnosis' => 'Typhoid fever',
        ]);
        $this->assertSame(201, $response->get_status(), $this->json($response));
        $this->assertSame('Typhoid fever', $response->get_data()['data']['provisional_diagnosis']);

        $response = $this->call($this->doctor_user, 'POST', '/lab-investigations', ['visitation_id' => $this->visit]);
        $this->assertSame(400, $response->get_status());
    }

    // ------------------------------------------------------------------ editing

    public function test_doctor_edits_are_logged_with_what_changed_and_the_lab_is_told()
    {
        $lab = $this->request();

        $response = $this->call($this->doctor_user, 'PUT', "/lab-investigations/{$lab}", [
            'priority' => 'stat', 'test_type' => 'Malaria RDT', 'request_notes' => 'Febrile for 3 days', 'reason' => 'Patient deteriorating',
        ]);
        $this->assertSame(200, $response->get_status(), $this->json($response));

        $entry = $this->lastAudit('update_lab_request');
        $changes = json_decode($entry['changes'], true);
        $this->assertEquals(['from' => 'routine', 'to' => 'stat'], $changes['priority']);
        $this->assertEquals(['from' => 'Malaria Parasite', 'to' => 'Malaria RDT'], $changes['test_type']);
        $this->assertArrayNotHasKey('request_notes', $changes, 'unchanged fields are not logged');
        $this->assertSame('Patient deteriorating', json_decode($entry['details'], true)['reason']);

        $note = $this->notificationsFor($this->tech_a)[0];
        $this->assertSame('Lab Request Changed', $note['title']);
        $this->assertStringContainsString('priority Routine → STAT', $note['message']);
        $this->assertStringContainsString('test Malaria Parasite → Malaria RDT', $note['message']);

        // The edit history shows who changed what (lab and doctors yes, patients no)
        $history = $this->call($this->tech_a, 'GET', "/lab-investigations/{$lab}/history");
        $this->assertSame(200, $history->get_status());
        $first = $history->get_data()['data'][0];
        $this->assertSame('update_lab_request', $first['action']);
        $this->assertSame('stat', $first['changes']['priority']['to']);
        $this->assertSame(403, $this->call($this->patient_user, 'GET', "/lab-investigations/{$lab}/history")->get_status());
    }

    public function test_saving_without_changes_logs_nothing()
    {
        $lab = $this->request();
        $response = $this->call($this->doctor_user, 'PUT', "/lab-investigations/{$lab}", ['priority' => 'routine']);
        $this->assertSame(200, $response->get_status());
        $this->assertSame(0, $this->auditCount('update_lab_request'));
    }

    public function test_only_the_requesting_doctor_or_an_admin_edits_a_request()
    {
        $lab = $this->request();
        $admin = $this->createUserWithRole('administrator');

        $this->assertSame(403, $this->call($this->other_doctor_user, 'PUT', "/lab-investigations/{$lab}", ['priority' => 'urgent'])->get_status());
        $this->assertSame(403, $this->call($this->tech_a, 'PUT', "/lab-investigations/{$lab}", ['priority' => 'urgent'])->get_status());
        $this->assertSame(200, $this->call($admin, 'PUT', "/lab-investigations/{$lab}", ['priority' => 'urgent'])->get_status());
    }

    public function test_a_request_with_results_can_no_longer_be_edited_or_cancelled()
    {
        $lab = $this->request();
        $this->enterResults($lab, '12.5');

        $this->assertSame(409, $this->call($this->doctor_user, 'PUT', "/lab-investigations/{$lab}", ['priority' => 'urgent'])->get_status());
        $this->assertSame(409, $this->call($this->doctor_user, 'PUT', "/lab-investigations/{$lab}/status", ['status' => 'cancelled'])->get_status());
    }

    public function test_a_doctor_may_cancel_their_request_but_not_run_the_lab()
    {
        $lab = $this->request();

        $this->assertSame(403, $this->call($this->doctor_user, 'PUT', "/lab-investigations/{$lab}/status", ['status' => 'in_progress'])->get_status());
        $this->assertSame(403, $this->call($this->other_doctor_user, 'PUT', "/lab-investigations/{$lab}/status", ['status' => 'cancelled'])->get_status());

        $response = $this->call($this->doctor_user, 'PUT', "/lab-investigations/{$lab}/status", ['status' => 'cancelled', 'reason' => 'Ordered in error']);
        $this->assertSame(200, $response->get_status(), $this->json($response));
        $this->assertSame('cancelled', $this->row($lab)['status']);

        $note = $this->notificationsFor($this->tech_a)[0];
        $this->assertSame('Lab Request Cancelled', $note['title']);
        $this->assertStringContainsString('Ordered in error', $note['message']);
    }

    // ------------------------------------------------------------------ the lab

    public function test_the_lab_sees_the_request_but_not_the_patient_record()
    {
        $lab = $this->request();

        foreach (['/patients', "/patients/{$this->patient}", '/visitations', "/visitations/{$this->visit}"] as $route) {
            $this->assertSame(403, $this->call($this->tech_a, 'GET', $route)->get_status(), $route);
        }

        $list = $this->call($this->tech_a, 'GET', '/lab-investigations');
        $this->assertSame(200, $list->get_status());
        $row = $list->get_data()['data'][0];
        $this->assertSame('Ada Obi', $row['patient_name']);
        $this->assertEquals(34, $row['patient_age']);
        $this->assertSame('Female', $row['patient_gender']);
        $this->assertSame('Suspected malaria', $row['provisional_diagnosis']);
        $this->assertSame('Malaria Parasite', $row['test_type']);
        $this->assertSame([], array_diff(array_keys($row), LabInvestigationService::LAB_FIELDS), 'nothing beyond what the lab needs');
        $this->assertStringNotContainsString('08099990000', wp_json_encode($list->get_data()));
        $this->assertStringNotContainsString('Private Road', wp_json_encode($list->get_data()));

        $this->assertSame(200, $this->call($this->tech_a, 'GET', "/lab-investigations/{$lab}")->get_status());
    }

    public function test_working_on_an_unassigned_request_assigns_it_and_results_notify_doctor_and_patient()
    {
        $lab = $this->request();

        $this->assertSame(200, $this->call($this->tech_b, 'PUT', "/lab-investigations/{$lab}/status", ['status' => 'sample_collected'])->get_status());
        $this->assertEquals($this->tech_b, $this->row($lab)['lab_tech_id'], 'assigned to the technician who picked it up');

        $response = $this->enterResults($lab, '25');  // reference 4-10: high
        $this->assertSame(200, $response->get_status(), $this->json($response));

        $row = $this->row($lab);
        $this->assertSame('completed', $row['status']);
        $this->assertNotEmpty($row['results_at']);
        $this->assertSame('1', (string) $row['is_abnormal'], 'out of the reference range');
        $this->assertSame('H', json_decode($row['test_results'], true)['parameters'][0]['flag']);

        $doctor_note = $this->notificationsFor($this->doctor_user)[0];
        $this->assertSame('Abnormal Lab Results', $doctor_note['title']);
        $this->assertStringContainsString('Ada Obi', $doctor_note['message']);
        $patient_note = $this->notificationsFor($this->patient_user)[0];
        $this->assertSame('Lab Results Available', $patient_note['title']);

        // A correction is audited with the earlier values and announced as an update
        $this->enterResults($lab, '8');
        $entry = $this->lastAudit('update_lab_results');
        $changes = json_decode($entry['changes'], true);
        $this->assertSame('25', $changes['test_results']['from']['parameters'][0]['value']);
        $this->assertSame('8', $changes['test_results']['to']['parameters'][0]['value']);
        $this->assertSame('Lab Results Updated', $this->notificationsFor($this->patient_user)[0]['title']);
        $this->assertSame('0', (string) $this->row($lab)['is_abnormal']);
    }

    public function test_critical_and_age_or_sex_specific_ranges_flag_results()
    {
        $lab = $this->request();
        $response = $this->call($this->tech_a, 'PUT', "/lab-investigations/{$lab}/results", [
            'test_results' => ['parameters' => [
                // Ada is a 34-year-old woman: female and adult ranges apply
                ['name' => 'ESR', 'value' => '18', 'reference_range' => ['male' => ['min' => 0, 'max' => 15], 'female' => ['min' => 0, 'max' => 20]]],
                ['name' => 'WBC', 'value' => '13', 'reference_range' => ['adult' => ['min' => 4, 'max' => 11], 'child' => ['min' => 5, 'max' => 14.5]]],
                ['name' => 'K', 'value' => '7.2', 'reference_range' => ['min' => 3.5, 'max' => 5.1], 'critical_range' => ['min' => 2.5, 'max' => 6.5]],
            ]],
        ]);
        $this->assertSame(200, $response->get_status(), $this->json($response));

        $params = json_decode($this->row($lab)['test_results'], true)['parameters'];
        $this->assertFalse($params[0]['is_abnormal'], 'ESR 18 is normal for a woman');
        $this->assertSame('H', $params[1]['flag'], 'WBC 13 is high for an adult');
        $this->assertSame('HH', $params[2]['flag']);
        $this->assertTrue($params[2]['is_critical']);
        $this->assertSame('1', (string) $this->row($lab)['is_critical']);
        $this->assertSame('CRITICAL Lab Results', $this->notificationsFor($this->doctor_user)[0]['title']);
    }

    public function test_status_changes_show_immediately_in_the_list()
    {
        $lab = $this->request();
        $this->call($this->tech_a, 'GET', '/lab-investigations'); // would have cached "requested"
        $this->call($this->tech_a, 'PUT', "/lab-investigations/{$lab}/status", ['status' => 'in_progress']);

        $this->assertSame('in_progress', $this->call($this->tech_a, 'GET', '/lab-investigations')->get_data()['data'][0]['status']);
        $this->assertSame('in_progress', $this->call($this->tech_a, 'GET', "/lab-investigations/{$lab}")->get_data()['status']);
    }

    // ------------------------------------------------------------------ the worklist

    public function test_outstanding_work_is_listed_most_urgent_then_longest_waiting()
    {
        $old_routine = $this->lab(['priority' => 'routine', 'created_at' => '2026-11-10 08:00:00']);
        $new_stat = $this->lab(['priority' => 'stat', 'created_at' => '2026-11-18 08:00:00']);
        $old_urgent = $this->lab(['priority' => 'urgent', 'created_at' => '2026-11-12 08:00:00']);
        $this->lab(['status' => 'completed', 'test_results' => '{"parameters":[]}', 'created_at' => '2026-11-18 09:00:00']);

        $data = $this->list(['status' => 'outstanding']);
        $this->assertSame([$new_stat, $old_urgent, $old_routine], array_map('intval', array_column($data, 'ID')));

        $this->assertSame([$new_stat], array_map('intval', array_column($this->list(['priority' => 'stat']), 'ID')));
    }

    public function test_date_filters_use_the_request_date_or_for_finished_work_the_result_date()
    {
        $requested_10th = $this->lab(['created_at' => '2026-11-10 09:00:00']);
        $requested_15th = $this->lab(['created_at' => '2026-11-15 23:30:00']);
        // Requested on the 1st, results out on the 15th
        $resulted_15th = $this->lab(['status' => 'completed', 'test_results' => '{"parameters":[]}', 'created_at' => '2026-11-01 09:00:00', 'results_at' => '2026-11-15 10:00:00']);

        $ids = function ($filters) {
            $ids = array_map('intval', array_column($this->list($filters), 'ID'));
            sort($ids);
            return $ids;
        };

        $this->assertSame([$requested_15th], $ids(['date_from' => '2026-11-15', 'date_to' => '2026-11-15', 'status' => 'requested']), 'the whole last day is included');
        $this->assertSame([$resulted_15th], $ids(['date_from' => '2026-11-15', 'date_to' => '2026-11-15', 'status' => 'completed']), 'finished work: by result date');
        $this->assertSame([$requested_10th, $requested_15th], $ids(['date_from' => '2026-11-16', 'date_to' => '2026-11-09', 'status' => 'requested']) ?: [], 'a range given backwards is swapped');
        $this->assertSame([$resulted_15th], $ids(['date_from' => '2026-11-01', 'date_to' => '2026-11-01', 'date_field' => 'requested']));

        $bad = $this->call($this->tech_a, 'GET', '/lab-investigations', ['date_from' => '15/11/2026']);
        $this->assertSame(400, $bad->get_status());
    }

    public function test_search_by_full_name_or_request_number()
    {
        $lab = $this->lab();
        $this->assertSame([$lab], array_map('intval', array_column($this->list(['search' => 'Ada Obi']), 'ID')));
        $this->assertSame([$lab], array_map('intval', array_column($this->list(['search' => 'obi ada']), 'ID')));
        $this->assertSame([$lab], array_map('intval', array_column($this->list(['search' => "#{$lab}"]), 'ID')));
        $this->assertSame([], $this->list(['search' => 'Nobody']));
    }

    // ------------------------------------------------------------------ helpers

    private function call($user, $method, $route, array $body = [])
    {
        wp_set_current_user($user);
        $request = new \WP_REST_Request($method, '/hospital-manager/v1' . $route);
        if ($method === 'GET') {
            $request->set_query_params($body);
        } elseif ($body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body(wp_json_encode($body));
        }
        return rest_get_server()->dispatch($request);
    }

    private function json($response)
    {
        return wp_json_encode($response->get_data());
    }

    /** A request made through the API, as the doctor. */
    private function request()
    {
        $response = $this->call($this->doctor_user, 'POST', '/lab-investigations', [
            'visitation_id' => $this->visit, 'test_type' => 'Malaria Parasite', 'sample_type' => 'Blood',
            'request_notes' => 'Febrile for 3 days',
        ]);
        $this->assertSame(201, $response->get_status(), $this->json($response));
        $this->clearNotifications();
        return (int) $response->get_data()['data']['ID'];
    }

    private function lab(array $overrides = [])
    {
        return (int) $this->createTestLabInvestigation(array_merge([
            'visitation_id' => $this->visit, 'patient_id' => $this->patient, 'doctor_id' => $this->doctor,
            'test_type' => 'Full Blood Count', 'provisional_diagnosis' => 'Anaemia',
        ], $overrides))->ID;
    }

    private function list(array $filters)
    {
        $response = $this->call($this->tech_a, 'GET', '/lab-investigations', $filters);
        $this->assertSame(200, $response->get_status(), $this->json($response));
        return $response->get_data()['data'];
    }

    private function enterResults($lab, $value)
    {
        $this->clearNotifications();
        return $this->call($this->tech_b, 'PUT', "/lab-investigations/{$lab}/results", [
            'test_results' => ['parameters' => [[
                'name' => 'WBC', 'value' => $value, 'unit' => 'x10^9/L', 'reference_range' => ['min' => 4, 'max' => 10],
            ]]],
            'lab_notes' => 'Checked twice',
        ]);
    }

    private function row($id)
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}hm_lab_investigations WHERE ID = %d", $id), ARRAY_A);
    }

    private function labCount()
    {
        global $wpdb;
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}hm_lab_investigations");
    }

    private function notificationsFor($user_id)
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}hm_notifications WHERE user_id = %d ORDER BY ID DESC", $user_id
        ), ARRAY_A);
    }

    private function clearNotifications()
    {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}hm_notifications");
    }

    private function auditCount($action)
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hm_audit_logs WHERE action = %s", $action
        ));
    }

    private function lastAudit($action)
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}hm_audit_logs WHERE action = %s ORDER BY ID DESC LIMIT 1", $action
        ), ARRAY_A);
    }
}
