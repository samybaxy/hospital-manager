<?php

namespace HospitalManager\Tests\Integration;

use HospitalManager\Tests\TestCase;
use HospitalManager\Controllers\Api\LabInvestigationController;
use HospitalManager\Controllers\Api\PatientController;
use HospitalManager\Controllers\Api\VisitationController;

/**
 * A doctor records a consultation and orders lab tests with it (or later, from the
 * patient's Lab Reports tab against one of their visits); the lab is notified.
 */
class ConsultationLabRequestTest extends TestCase
{
    private $doctor_user;
    private $doctor;
    private $patient;
    private $lab_tech;

    public function setUp(): void
    {
        parent::setUp();
        $this->doctor_user = $this->createUserWithRole('doctor');
        $this->doctor = $this->createTestDoctor(['user_id' => $this->doctor_user, 'status' => 'active']);
        $this->patient = $this->createTestPatient(['first_name' => 'Chidi', 'last_name' => 'Nwosu']);
        $this->lab_tech = $this->createUserWithRole('lab_tech');
        // Booked with the doctor, so the doctor may see and treat the patient
        $this->createTestAppointment($this->patient->ID, $this->doctor->ID, ['appointment_date' => current_time('Y-m-d'), 'status' => 'confirmed']);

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

    private function as($user_id, $method, $route, ?array $body = null)
    {
        wp_set_current_user($user_id);
        $request = new \WP_REST_Request($method, '/hospital-manager/v1' . $route);
        if ($body !== null) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body(wp_json_encode($body));
        }
        return @rest_get_server()->dispatch($request);
    }

    public function test_tests_ordered_in_a_consultation_reach_the_lab()
    {
        // 1. Save the consultation (what Record Consultation does first)
        $visit = $this->as($this->doctor_user, 'POST', '/visitations', [
            'patient_id' => $this->patient->ID, 'doctor_id' => $this->doctor->ID,
            'date' => current_time('Y-m-d'), 'time' => '10:00', 'complaint' => 'Fever', 'diagnosis' => 'Suspected malaria',
        ]);
        $this->assertContains($visit->get_status(), [200, 201], wp_json_encode($visit->get_data()));
        $visit_id = (int) $visit->get_data()['data']['ID'];

        // 2. Then the tests chosen in the form, with no separate diagnosis: the visit's is used
        $sent = $this->as($this->doctor_user, 'POST', '/lab-investigations', [
            'visitation_id' => $visit_id,
            'tests' => [['test_type' => 'Malaria Parasite', 'sample_type' => 'Blood'], ['test_type' => 'Full Blood Count', 'sample_type' => 'Blood']],
            'priority' => 'urgent',
            'provisional_diagnosis' => '',
        ]);
        $this->assertSame(201, $sent->get_status(), wp_json_encode($sent->get_data()));
        $this->assertCount(2, $sent->get_data()['investigations']);
        $this->assertSame('Suspected malaria', $sent->get_data()['data']['provisional_diagnosis']);

        // The lab is notified once, pointing at the request
        global $wpdb;
        $note = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}hm_notifications WHERE user_id = %d AND type = 'lab_request'",
            $this->lab_tech
        ), ARRAY_A);
        $this->assertNotNull($note);
        $this->assertSame('URGENT Lab Request', $note['title']);
        $this->assertStringContainsString('Malaria Parasite, Full Blood Count', $note['message']);
        $this->assertSame((int) $sent->get_data()['data']['ID'], (int) $note['reference_id']);
        $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hm_notifications WHERE user_id = %d", $this->lab_tech
        )));

        // The lab's worklist has them straight away
        $rows = $this->as($this->lab_tech, 'GET', '/lab-investigations')->get_data()['data'];
        $this->assertCount(2, $rows);
    }

    public function test_lab_reports_tab_lists_the_doctors_visits_to_request_against()
    {
        $mine = $this->createTestVisitation(['patient_id' => $this->patient->ID, 'doctor_id' => $this->doctor->ID])->ID;

        $visits = json_decode(wp_json_encode($this->as($this->doctor_user, 'GET', "/patients/{$this->patient->ID}/visitations")->get_data()), true);
        $list = $visits['data'] ?? $visits;
        $this->assertContains((int) $mine, array_map('intval', array_column($list, 'ID')));
        $this->assertSame((int) $this->doctor->ID, (int) $list[0]['doctor_id']);

        // Another doctor's visit can't carry this doctor's request
        $other = $this->createTestDoctor(['user_id' => $this->createUserWithRole('doctor')]);
        $theirs = $this->createTestVisitation(['patient_id' => $this->patient->ID, 'doctor_id' => $other->ID])->ID;
        $this->assertSame(403, $this->as($this->doctor_user, 'POST', '/lab-investigations', [
            'visitation_id' => $theirs, 'tests' => [['test_type' => 'Urinalysis']], 'provisional_diagnosis' => 'UTI',
        ])->get_status());
        $this->assertSame(201, $this->as($this->doctor_user, 'POST', '/lab-investigations', [
            'visitation_id' => $mine, 'tests' => [['test_type' => 'Urinalysis']], 'provisional_diagnosis' => 'UTI',
        ])->get_status());
    }

    public function test_recording_a_consultation_marks_the_appointment_seen()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'hm_appointments';
        $today = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$table} WHERE patient_id = %d AND doctor_id = %d", $this->patient->ID, $this->doctor->ID
        ));
        // Another booking with the same doctor next week stays as it is
        $later = $this->createTestAppointment($this->patient->ID, $this->doctor->ID, ['appointment_date' => date('Y-m-d', strtotime('+7 days')), 'status' => 'confirmed']);
        $later_id = is_object($later) ? (int) $later->ID : (int) $later;

        $visit = $this->as($this->doctor_user, 'POST', '/visitations', [
            'patient_id' => $this->patient->ID, 'doctor_id' => $this->doctor->ID,
            'date' => current_time('Y-m-d'), 'time' => '10:30', 'complaint' => 'Cough', 'diagnosis' => 'URTI',
        ]);
        $this->assertContains($visit->get_status(), [200, 201], wp_json_encode($visit->get_data()));
        $visit_id = (int) $visit->get_data()['data']['ID'];

        $this->assertSame('completed', $wpdb->get_var($wpdb->prepare("SELECT status FROM {$table} WHERE ID = %d", $today)));
        $this->assertSame($today, (int) $wpdb->get_var($wpdb->prepare("SELECT appointment_id FROM {$wpdb->prefix}hm_visitations WHERE ID = %d", $visit_id)));
        $this->assertSame('confirmed', $wpdb->get_var($wpdb->prepare("SELECT status FROM {$table} WHERE ID = %d", $later_id)));

        // A linked appointment is completed directly
        $visit = $this->as($this->doctor_user, 'POST', '/visitations', [
            'patient_id' => $this->patient->ID, 'doctor_id' => $this->doctor->ID, 'appointment_id' => $later_id,
            'date' => current_time('Y-m-d'), 'time' => '11:00', 'complaint' => 'Review',
        ]);
        $this->assertContains($visit->get_status(), [200, 201]);
        $this->assertSame('completed', $wpdb->get_var($wpdb->prepare("SELECT status FROM {$table} WHERE ID = %d", $later_id)));
    }
}
