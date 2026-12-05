<?php

namespace HospitalManager\Tests\Integration;

use HospitalManager\Tests\TestCase;
use HospitalManager\Controllers\Api\AppointmentController;
use HospitalManager\Controllers\Api\DashboardController;
use HospitalManager\Controllers\Api\DoctorController;
use HospitalManager\Controllers\Api\LabInvestigationController;
use HospitalManager\Controllers\Api\ProfileController;

/**
 * Doctors set their own weekly working hours (including weekends) and an
 * "available / away" status that the OPD, the lab and the directory show.
 */
class DoctorAvailabilityTest extends TestCase
{
    private $doctor_user;
    private $doctor;
    private $other_doctor;
    private $staff;
    private $nurse;
    private $lab_tech;

    public function setUp(): void
    {
        parent::setUp();
        $this->doctor_user = $this->createUserWithRole('doctor');
        $this->doctor = $this->createTestDoctor(['user_id' => $this->doctor_user, 'first_name' => 'Ada', 'last_name' => 'Okafor', 'status' => 'active']);
        $this->other_doctor = $this->createTestDoctor(['user_id' => $this->createUserWithRole('doctor'), 'first_name' => 'Emeka', 'last_name' => 'Obi', 'status' => 'active']);
        $this->staff = $this->createUserWithRole('hospital_staff');
        $this->nurse = $this->createUserWithRole('hospital_nurse');
        $this->lab_tech = $this->createUserWithRole('lab_tech');

        $GLOBALS['wp_rest_server'] = null;
        rest_get_server();
        $GLOBALS['wp_rest_server'] = new \Spy_REST_Server();
        foreach ([AppointmentController::class, DashboardController::class, DoctorController::class,
                  LabInvestigationController::class, ProfileController::class] as $controller) {
            (new $controller())->register_routes();
        }
    }

    public function tearDown(): void
    {
        wp_set_current_user(0);
        $GLOBALS['wp_rest_server'] = null;
        parent::tearDown();
    }

    private function as($user_id, $method, $route, ?array $body = null, array $query = [])
    {
        wp_set_current_user($user_id);
        $request = new \WP_REST_Request($method, '/hospital-manager/v1' . $route);
        if ($query) {
            $request->set_query_params($query);
        }
        if ($body !== null) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body(wp_json_encode($body));
        }
        return @rest_get_server()->dispatch($request);
    }

    private function nextDay($name)
    {
        return date('Y-m-d', strtotime("next {$name}"));
    }

    public function test_doctor_sets_weekly_hours_including_weekends()
    {
        $schedule = [
            'monday' => [['start' => '08:00', 'end' => '12:00'], ['start' => '14:00', 'end' => '16:00']],
            'saturday' => [['start' => '09:00', 'end' => '11:00']],
            'sunday' => [],
        ];
        $response = $this->as($this->doctor_user, 'PUT', '/profile/availability', ['appointment_availability' => $schedule]);
        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertArrayNotHasKey('sunday', $response->get_data()['data']['appointment_availability'], 'an empty day is a day off');

        // The OPD can now book Saturdays; Sundays and unlisted days are off
        $saturday = $this->as($this->staff, 'GET', '/appointments/availability', null, ['doctor_id' => $this->doctor->ID, 'date' => $this->nextDay('saturday')])->get_data();
        $this->assertSame(['09:00:00', '09:30:00', '10:00:00', '10:30:00'], $saturday['available_slots']);
        $sunday = $this->as($this->staff, 'GET', '/appointments/availability', null, ['doctor_id' => $this->doctor->ID, 'date' => $this->nextDay('sunday')])->get_data();
        $this->assertSame([], $sunday['available_slots']);
        $monday = $this->as($this->staff, 'GET', '/appointments/availability', null, ['doctor_id' => $this->doctor->ID, 'date' => $this->nextDay('monday')])->get_data();
        $this->assertContains('14:30:00', $monday['available_slots']);
        $this->assertNotContains('12:30:00', $monday['available_slots'], 'lunch break between sessions');

        $booked = $this->as($this->staff, 'POST', '/appointments', [
            'patient_id' => $this->createTestPatient()->ID, 'doctor_id' => $this->doctor->ID,
            'appointment_date' => $this->nextDay('saturday'), 'appointment_time' => '09:30', 'reason' => 'Weekend clinic',
        ]);
        $this->assertSame(201, $booked->get_status(), wp_json_encode($booked->get_data()));

        // The profile shows the saved hours
        $profile = $this->as($this->doctor_user, 'GET', '/profile')->get_data()['data'];
        $this->assertSame('09:00', json_decode($profile['appointment_availability'], true)['saturday'][0]['start']);
    }

    public function test_bad_hours_are_refused_and_only_doctors_set_them()
    {
        foreach ([
            ['monday' => [['start' => '12:00', 'end' => '09:00']]],
            ['monday' => [['start' => '8am', 'end' => '12:00']]],
            ['funday' => [['start' => '08:00', 'end' => '12:00']]],
            ['monday' => [['start' => '08:00', 'end' => '12:00'], ['start' => '11:00', 'end' => '13:00']]],
            ['monday' => []],
        ] as $bad) {
            $this->assertSame(400, $this->as($this->doctor_user, 'PUT', '/profile/availability', ['appointment_availability' => $bad])->get_status(), wp_json_encode($bad));
        }
        $good = ['appointment_availability' => ['monday' => [['start' => '08:00', 'end' => '12:00']]]];
        $this->assertSame(403, $this->as($this->nurse, 'PUT', '/profile/availability', $good)->get_status());
        $this->assertSame(403, $this->as($this->staff, 'PUT', '/profile/presence', ['status' => 'away'])->get_status());
    }

    public function test_away_status_is_shown_to_the_opd_lab_and_directory()
    {
        $this->assertSame('available', $this->as($this->doctor_user, 'GET', '/dashboard')->get_data()['presence']['status'], 'available by default');
        $this->assertSame(400, $this->as($this->doctor_user, 'PUT', '/profile/presence', ['status' => 'gone'])->get_status());

        $response = $this->as($this->doctor_user, 'PUT', '/profile/presence', ['status' => 'away', 'note' => 'In theatre until 2pm']);
        $this->assertSame(200, $response->get_status());
        $this->assertSame('In theatre until 2pm', $response->get_data()['data']['note']);

        // OPD: flagged and listed after available doctors
        $opd = $this->as($this->staff, 'GET', '/dashboard/opd')->get_data();
        $ours = array_values(array_filter($opd['doctors'], function ($d) { return (int) $d['ID'] === (int) $this->doctor->ID; }))[0];
        $this->assertTrue($ours['doctor_away']);
        $this->assertSame('In theatre until 2pm', $ours['doctor_presence']['note']);
        $this->assertSame((int) $this->doctor->ID, (int) end($opd['doctors'])['ID']);

        // Lab worklist: the requesting doctor's status
        $patient = $this->createTestPatient()->ID;
        $visit = $this->createTestVisitation(['patient_id' => $patient, 'doctor_id' => $this->doctor->ID])->ID;
        $this->createTestLabInvestigation(['patient_id' => $patient, 'doctor_id' => $this->doctor->ID, 'visitation_id' => $visit]);
        $rows = $this->as($this->lab_tech, 'GET', '/lab-investigations')->get_data()['data'];
        $this->assertNotEmpty($rows);
        $this->assertTrue($rows[0]['doctor_away']);

        // Directory
        $this->assertSame('away', $this->as($this->nurse, 'GET', "/doctors/{$this->doctor->ID}")->get_data()['presence']['status']);

        // Back to available clears the note
        $back = $this->as($this->doctor_user, 'PUT', '/profile/presence', ['status' => 'available', 'note' => 'ignored'])->get_data()['data'];
        $this->assertSame(['available', ''], [$back['status'], $back['note']]);
        $this->assertFalse($this->as($this->staff, 'GET', '/dashboard/opd')->get_data()['doctors'][0]['doctor_away']);
    }
}
