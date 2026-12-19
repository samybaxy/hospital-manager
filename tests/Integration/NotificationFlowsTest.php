<?php

namespace HospitalManager\Tests\Integration;

use HospitalManager\Tests\TestCase;
use HospitalManager\Controllers\Api\AppointmentController;
use HospitalManager\Controllers\Api\LabInvestigationController;
use HospitalManager\Controllers\Api\NotificationController;
use HospitalManager\Controllers\Api\VisitationController;

/**
 * Every hand-off that needs someone else's attention notifies them, with the
 * real roles (no extra capabilities granted):
 *   front desk books        -> doctor + patient
 *   patient cancels         -> doctor (not the patient)
 *   front desk marks missed -> doctor + patient
 *   doctor orders tests     -> lab
 *   lab reports results     -> doctor + patient; re-saving unchanged -> nobody
 *   lab cancels a request   -> doctor;  doctor cancels -> lab
 */
class NotificationFlowsTest extends TestCase
{
    private $staff;
    private $doctor_user;
    private $doctor;
    private $patient_user;
    private $patient;
    private $lab_tech;

    public function setUp(): void
    {
        parent::setUp();
        $this->staff = $this->createUserWithRole('hospital_staff');
        $this->doctor_user = $this->createUserWithRole('doctor');
        $this->doctor = $this->createTestDoctor(['user_id' => $this->doctor_user, 'first_name' => 'Ada', 'last_name' => 'Okafor', 'status' => 'active']);
        $this->patient_user = $this->createUserWithRole('patient');
        $this->patient = $this->createTestPatient(['user_id' => $this->patient_user, 'first_name' => 'Ngozi', 'last_name' => 'Eze']);
        $this->lab_tech = $this->createUserWithRole('lab_tech');

        $GLOBALS['wp_rest_server'] = null;
        rest_get_server();
        $GLOBALS['wp_rest_server'] = new \Spy_REST_Server();
        foreach ([AppointmentController::class, LabInvestigationController::class, NotificationController::class, VisitationController::class] as $controller) {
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

    /** Notifications for a user, oldest first. */
    private function inbox($user_id)
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT type, title, message, reference_id FROM {$wpdb->prefix}hm_notifications WHERE user_id = %d ORDER BY ID ASC",
            $user_id
        ), ARRAY_A);
    }

    private function latest($user_id)
    {
        $inbox = $this->inbox($user_id);
        return $inbox ? $inbox[count($inbox) - 1] : null;
    }

    private function book($date = '+3 days')
    {
        $response = $this->as($this->staff, 'POST', '/appointments', [
            'patient_id' => $this->patient->ID, 'doctor_id' => $this->doctor->ID,
            'appointment_date' => date('Y-m-d', strtotime($date)), 'appointment_time' => '10:30', 'reason' => 'Fever',
        ]);
        $this->assertSame(201, $response->get_status(), wp_json_encode($response->get_data()));
        return (int) $response->get_data()['data']['ID'];
    }

    public function test_appointment_hand_offs_notify_the_other_side()
    {
        $id = $this->book();

        $doctor = $this->inbox($this->doctor_user);
        $this->assertCount(1, $doctor);
        $this->assertSame('New Appointment', $doctor[0]['title']);
        $this->assertStringContainsString('Ngozi Eze has been booked to see you', $doctor[0]['message']);
        $this->assertSame($id, (int) $doctor[0]['reference_id']);

        $patient = $this->inbox($this->patient_user);
        $this->assertCount(1, $patient);
        $this->assertSame('Appointment Booked', $patient[0]['title']);
        $this->assertStringContainsString('Dr. Ada Okafor', $patient[0]['message']);

        // The doctor sees it in their unread count (what the bell polls)
        $this->assertSame(1, (int) $this->as($this->doctor_user, 'GET', '/notifications/unread')->get_data()['count']);

        // The patient cancels: the doctor hears about it, the patient isn't told what they just did
        $this->assertSame(200, $this->as($this->patient_user, 'PUT', "/appointments/{$id}", ['status' => 'cancelled'])->get_status());
        $doctor = $this->inbox($this->doctor_user);
        $this->assertCount(2, $doctor);
        $this->assertSame('Appointment Cancelled', $doctor[1]['title']);
        $this->assertStringContainsString('cancelled by the patient', $doctor[1]['message']);
        $this->assertCount(1, $this->inbox($this->patient_user));

        // The front desk marks another booking as missed: both are told
        $second = $this->book('+5 days');
        $this->assertSame(200, $this->as($this->staff, 'PUT', "/appointments/{$second}", ['status' => 'no_show'])->get_status());
        $this->assertSame('Missed Appointment', $this->latest($this->doctor_user)['title']);
        $last = $this->inbox($this->patient_user);
        $this->assertStringContainsString('was marked as missed', $last[count($last) - 1]['message']);
    }

    public function test_lab_hand_offs_notify_the_other_side()
    {
        // The doctor (booked with the patient) records a consultation and orders a test
        $this->book('+0 days');
        $visit = $this->as($this->doctor_user, 'POST', '/visitations', [
            'patient_id' => $this->patient->ID, 'doctor_id' => $this->doctor->ID,
            'date' => current_time('Y-m-d'), 'time' => '10:45', 'complaint' => 'Fever', 'diagnosis' => 'Malaria?',
        ]);
        $visit_id = (int) $visit->get_data()['data']['ID'];
        $sent = $this->as($this->doctor_user, 'POST', '/lab-investigations', [
            'visitation_id' => $visit_id, 'tests' => [['test_type' => 'Malaria Parasite', 'sample_type' => 'Blood']], 'priority' => 'routine',
        ]);
        $this->assertSame(201, $sent->get_status(), wp_json_encode($sent->get_data()));
        $lab_id = (int) $sent->get_data()['investigations'][0]['ID'];

        $lab = $this->inbox($this->lab_tech);
        $this->assertCount(1, $lab);
        $this->assertSame('lab_request', $lab[0]['type']);
        $this->assertSame($lab_id, (int) $lab[0]['reference_id']);

        // The lab reports results: the doctor and the patient are told
        $before_doctor = count($this->inbox($this->doctor_user));
        $before_patient = count($this->inbox($this->patient_user));
        $results = ['parameters' => [['name' => 'Malaria Parasite', 'value' => 'Not seen', 'is_abnormal' => false, 'is_critical' => false]]];
        $saved = $this->as($this->lab_tech, 'PUT', "/lab-investigations/{$lab_id}/results", ['test_results' => $results]);
        $this->assertSame(200, $saved->get_status(), wp_json_encode($saved->get_data()));

        $doctor = $this->inbox($this->doctor_user);
        $this->assertCount($before_doctor + 1, $doctor);
        $this->assertSame('Lab Results Ready', $doctor[count($doctor) - 1]['title']);
        $this->assertSame($lab_id, (int) $doctor[count($doctor) - 1]['reference_id']);
        $this->assertCount($before_patient + 1, $this->inbox($this->patient_user));

        // Verifying the same results isn't news
        $this->as($this->lab_tech, 'PUT', "/lab-investigations/{$lab_id}/results", ['test_results' => $results, 'status' => 'verified']);
        $this->assertCount($before_doctor + 1, $this->inbox($this->doctor_user));

        // A real correction is
        $results['parameters'][0]['value'] = 'P. falciparum seen';
        $this->as($this->lab_tech, 'PUT', "/lab-investigations/{$lab_id}/results", ['test_results' => $results, 'status' => 'verified']);
        $this->assertStringContainsString('(updated)', $this->latest($this->doctor_user)['title']);
    }

    public function test_cancelled_lab_requests_notify_the_other_side()
    {
        $this->book('+0 days');
        $visit_id = (int) $this->as($this->doctor_user, 'POST', '/visitations', [
            'patient_id' => $this->patient->ID, 'doctor_id' => $this->doctor->ID,
            'date' => current_time('Y-m-d'), 'time' => '11:00', 'complaint' => 'Cough', 'diagnosis' => 'URTI',
        ])->get_data()['data']['ID'];
        $ids = array_column($this->as($this->doctor_user, 'POST', '/lab-investigations', [
            'visitation_id' => $visit_id, 'tests' => [['test_type' => 'FBC'], ['test_type' => 'ESR']],
        ])->get_data()['investigations'], 'ID');

        // The doctor withdraws one: the lab is told
        $this->assertSame(200, $this->as($this->doctor_user, 'PUT', "/lab-investigations/{$ids[0]}/status", ['status' => 'cancelled'])->get_status());
        $this->assertSame('Lab Request Cancelled', $this->latest($this->lab_tech)['title']);

        // The lab cancels the other: the doctor is told
        $this->assertSame(200, $this->as($this->lab_tech, 'PUT', "/lab-investigations/{$ids[1]}/status", ['status' => 'cancelled', 'reason' => 'Sample haemolysed'])->get_status());
        $last = $this->latest($this->doctor_user);
        $this->assertSame('Lab Request Cancelled', $last['title']);
        $this->assertStringContainsString('by the lab', $last['message']);
    }

    public function test_the_patient_is_emailed_a_booking_confirmation()
    {
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'hm_patients', ['gender' => 'Female', 'age' => 34, 'phone' => '08031234567', 'city' => 'Asaba'], ['ID' => $this->patient->ID]);
        wp_update_user(['ID' => $this->patient_user, 'user_email' => 'ngozi.eze@example.com']);
        reset_phpmailer_instance();

        $response = $this->as($this->staff, 'POST', '/appointments', [
            'patient_id' => $this->patient->ID, 'doctor_id' => $this->doctor->ID,
            'appointment_date' => date('Y-m-d', strtotime('+3 days')), 'appointment_time' => '10:30', 'reason' => 'Persistent fever',
        ]);
        $this->assertSame(201, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame('sent', $response->get_data()['data']['patient_email']);

        $mail = tests_retrieve_phpmailer_instance()->mock_sent;
        $this->assertCount(1, $mail);
        $this->assertSame('ngozi.eze@example.com', $mail[0]['to'][0][0]);
        $this->assertStringContainsString('Appointment booked: Dr. Ada Okafor', $mail[0]['subject']);
        $this->assertStringContainsString('multipart/alternative', $mail[0]['header'], 'HTML with a plain-text part');
        $this->assertStringContainsString('text/html', $mail[0]['body']);
        $body = $mail[0]['body'];
        foreach (['Ngozi Eze', 'Patient number', '#' . $this->patient->ID, 'Female', '34 years', '08031234567', 'Asaba',
                  'Dr. Ada Okafor', '10:30 AM', 'Persistent fever', 'front desk (OPD)', date('j F Y', strtotime('+3 days'))] as $expected) {
            $this->assertStringContainsString($expected, $body);
        }

        // A patient without a portal account (no email on file) is booked without an email
        $walk_in = $this->createTestPatient(['first_name' => 'Uche', 'last_name' => 'Obi']);
        reset_phpmailer_instance();
        $response = $this->as($this->staff, 'POST', '/appointments', [
            'patient_id' => $walk_in->ID, 'doctor_id' => $this->doctor->ID,
            'appointment_date' => date('Y-m-d', strtotime('+3 days')), 'appointment_time' => '11:00', 'reason' => 'Review',
        ]);
        $this->assertSame(201, $response->get_status());
        $this->assertSame('no_email', $response->get_data()['data']['patient_email']);
        $this->assertEmpty(tests_retrieve_phpmailer_instance()->mock_sent);
    }

    public function test_the_patient_is_emailed_when_an_appointment_is_cancelled()
    {
        wp_update_user(['ID' => $this->patient_user, 'user_email' => 'ngozi.eze@example.com']);
        $id = $this->book('+4 days');

        // The front desk cancels with a reason: the patient is emailed it
        reset_phpmailer_instance();
        $response = $this->as($this->staff, 'PUT', "/appointments/{$id}", ['status' => 'cancelled', 'notes' => 'Dr. Okafor is away on that day']);
        $this->assertSame(200, $response->get_status());
        $this->assertSame('sent', $response->get_data()['patient_email']);
        $mail = tests_retrieve_phpmailer_instance()->mock_sent;
        $this->assertCount(1, $mail);
        $this->assertSame('ngozi.eze@example.com', $mail[0]['to'][0][0]);
        $this->assertStringContainsString('Appointment cancelled: Dr. Ada Okafor', $mail[0]['subject']);
        $body = quoted_printable_decode($mail[0]['body']);
        foreach (['Your appointment is cancelled', 'By the hospital', 'Dr. Okafor is away on that day', '#' . $id, 'Book a new appointment',
                  date('j F Y', strtotime('+4 days')), '10:30 AM'] as $expected) {
            $this->assertStringContainsString($expected, $body);
        }

        // Cancelling again (no status change) sends nothing more
        reset_phpmailer_instance();
        $this->as($this->staff, 'PUT', "/appointments/{$id}", ['status' => 'cancelled']);
        $this->assertEmpty(tests_retrieve_phpmailer_instance()->mock_sent);

        // The patient cancels their own: they're emailed a confirmation, and the
        // Appointments page's "No reason provided" placeholder isn't shown as a note
        $second = $this->book('+6 days');
        reset_phpmailer_instance();
        $response = $this->as($this->patient_user, 'PUT', "/appointments/{$second}", ['status' => 'cancelled']);
        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame('sent', $response->get_data()['patient_email']);
        $body = quoted_printable_decode(tests_retrieve_phpmailer_instance()->mock_sent[0]['body']);
        $this->assertStringContainsString('By you', $body);
        $this->assertStringNotContainsString('No reason provided', $body);

        // Other status changes don't email
        $third = $this->book('+8 days');
        reset_phpmailer_instance();
        $response = $this->as($this->staff, 'PUT', "/appointments/{$third}", ['status' => 'confirmed']);
        $this->assertArrayNotHasKey('patient_email', $response->get_data());
        $this->assertEmpty(tests_retrieve_phpmailer_instance()->mock_sent);
    }

    public function test_the_front_desk_reschedules_and_everyone_is_told()
    {
        global $wpdb;
        wp_update_user(['ID' => $this->patient_user, 'user_email' => 'ngozi.eze@example.com']);
        $id = $this->book('+3 days');
        $old_date = date('Y-m-d', strtotime('+3 days'));
        $new_date = date('Y-m-d', strtotime('+5 days'));
        $before_doctor = count($this->inbox($this->doctor_user));
        $before_patient = count($this->inbox($this->patient_user));

        // Only the front desk may move it
        $this->assertSame(403, $this->as($this->patient_user, 'POST', "/appointments/{$id}/reschedule", ['appointment_date' => $new_date, 'appointment_time' => '11:00'])->get_status());
        $this->assertSame(403, $this->as($this->doctor_user, 'POST', "/appointments/{$id}/reschedule", ['appointment_date' => $new_date, 'appointment_time' => '11:00'])->get_status());

        // Bad requests change nothing
        $this->assertSame(400, $this->as($this->staff, 'POST', "/appointments/{$id}/reschedule", ['appointment_date' => $old_date, 'appointment_time' => '10:30'])->get_status(), 'same time');
        $this->assertSame(400, $this->as($this->staff, 'POST', "/appointments/{$id}/reschedule", ['appointment_date' => date('Y-m-d', strtotime('-1 day')), 'appointment_time' => '11:00'])->get_status(), 'past');
        $this->assertSame(400, $this->as($this->staff, 'POST', "/appointments/{$id}/reschedule", ['appointment_date' => '22/12/2030', 'appointment_time' => '11:00'])->get_status(), 'format');
        $this->book('+5 days'); // 10:30 on the new day is now taken
        $this->assertSame(400, $this->as($this->staff, 'POST', "/appointments/{$id}/reschedule", ['appointment_date' => $new_date, 'appointment_time' => '10:30'])->get_status(), 'taken');

        reset_phpmailer_instance();
        $before_doctor = count($this->inbox($this->doctor_user));
        $before_patient = count($this->inbox($this->patient_user));
        $response = $this->as($this->staff, 'POST', "/appointments/{$id}/reschedule", [
            'appointment_date' => $new_date, 'appointment_time' => '11:00', 'reason' => 'The doctor is away that morning',
        ]);
        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame('sent', $response->get_data()['patient_email']);

        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}hm_appointments WHERE ID = %d", $id), ARRAY_A);
        $this->assertSame($new_date, $row['appointment_date']);
        $this->assertSame('11:00:00', $row['appointment_time']);
        $this->assertSame('pending', $row['status'], 'the status is kept, so the patient stays in the waiting list');

        $doctor = $this->inbox($this->doctor_user);
        $this->assertCount($before_doctor + 1, $doctor);
        $this->assertSame('Appointment Rescheduled', $doctor[count($doctor) - 1]['title']);
        $this->assertStringContainsString('Ngozi Eze', $doctor[count($doctor) - 1]['message']);
        $this->assertCount($before_patient + 1, $this->inbox($this->patient_user));

        $mail = tests_retrieve_phpmailer_instance()->mock_sent;
        $this->assertCount(1, $mail);
        $this->assertStringContainsString('Appointment rescheduled: Dr. Ada Okafor', $mail[0]['subject']);
        $body = quoted_printable_decode($mail[0]['body']);
        foreach (['Your appointment has moved', date('j F Y', strtotime('+5 days')), '11:00 AM',
                  'Was', date('j F Y', strtotime('+3 days')) . ', 10:30 AM', 'The doctor is away that morning'] as $expected) {
            $this->assertStringContainsString($expected, $body);
        }

        // Audited with what changed
        $audit = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hm_audit_logs WHERE action = 'reschedule_appointment' AND entity_id = %d", $id
        ));
        $this->assertSame(1, (int) $audit);

        // A cancelled appointment can't be moved
        $this->as($this->staff, 'PUT', "/appointments/{$id}", ['status' => 'cancelled']);
        $this->assertSame(409, $this->as($this->staff, 'POST', "/appointments/{$id}/reschedule", ['appointment_date' => $new_date, 'appointment_time' => '12:00'])->get_status());
    }
}
