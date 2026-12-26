<?php

namespace HospitalManager\Tests\Integration\Controllers\Api;

use HospitalManager\Tests\TestCase;
use HospitalManager\Models\Patient;
use HospitalManager\Models\Visitation;
use HospitalManager\Models\Appointment;
use HospitalManager\Models\LabInvestigation;
use HospitalManager\Models\MedicalReport;
use HospitalManager\Controllers\Api\DashboardController;
use WP_REST_Request;
use WP_REST_Server;

class DashboardControllerTest extends TestCase
{
    /**
     * @var \WP_REST_Server
     */
    protected $server;

    /**
     * @var string
     */
    protected $namespace = 'hospital-manager/v1';

    /**
     * @var array
     */
    protected $test_users = [];

    /**
     * @var Patient
     */
    protected $test_patient;

    /**
     * @var \HospitalManager\Models\Doctor hm_doctors record linked to the doctor user
     */
    protected $test_doctor;

    /**
     * Set up before each test
     */
    public function setUp(): void
    {
        parent::setUp();
        
 global $wp_rest_server;
        // Fire rest_api_init (mock routes) once, then use a server with only the REAL controller
        $wp_rest_server = null;
        rest_get_server();
        $this->server = $wp_rest_server = new WP_REST_Server;
        (new DashboardController())->register_routes();
        
        // Create test users with different roles
        $this->test_users['admin'] = $this->createUserWithRole('administrator');
        $this->test_users['doctor'] = $this->createUserWithRole('doctor');
        $this->test_users['patient'] = $this->createUserWithRole('patient');
        $this->test_users['lab_tech'] = $this->createUserWithRole('lab_tech');
        
        // Create test data
        $this->createTestData();
    }

    /**
     * Create test data for dashboard tests
     */
    protected function createTestData()
    {
        // Create a test patient linked to the patient user
        $this->test_patient = $this->createTestPatient([
            'user_id' => $this->test_users['patient'],
            'first_name' => 'Test',
            'last_name' => 'Patient',
            'phone' => '1234567890',
            'gender' => 'Male',
            'address' => '123 Test Street',
            'hmo_id' => 1
        ]);
        
        // Doctor record linked to the doctor user. Appointments, visitations and labs
        // reference hm_doctors.ID — NOT the WordPress user ID.
        $this->test_doctor = $this->createTestDoctor(['user_id' => $this->test_users['doctor']]);

        // Create visitation records for the patient
        $visitation_ids = [];
        for ($i = 0; $i < 3; $i++) {
            $visitation_ids[] = Visitation::create([
                'patient_id' => $this->test_patient->ID,
                'doctor_id' => $this->test_doctor->ID,
                'date' => date('Y-m-d', strtotime("-{$i} days")),
                'time' => '09:00:00',
                'medical_history' => 'Lorem ipsum dolor sit amet',
                'diagnosis' => 'Test diagnosis',
                'treatment' => 'Test treatment'
            ])->ID;
        }
        
        // Create pending lab tests for the patient
        LabInvestigation::create([
            'visitation_id' => $visitation_ids[0],
            'patient_id' => $this->test_patient->ID,
            'doctor_id' => $this->test_doctor->ID,
            'lab_tech_id' => $this->test_users['lab_tech'], // lab_tech_id is the WP user ID
            'test_type' => 'Complete Blood Count',
            'status' => 'requested', // ENUM has no 'pending'
            'request_notes' => 'Test investigation',
            'created_at' => date('Y-m-d H:i:s')
        ]);
        
        // Create upcoming appointments
        Appointment::create([
            'patient_id' => $this->test_patient->ID,
            'doctor_id' => $this->test_doctor->ID,
            'appointment_date' => date('Y-m-d', strtotime('+3 days')),
            'appointment_time' => '10:00:00',
            'status' => 'confirmed', // real statuses: pending|confirmed|completed|cancelled
            'reason' => 'Follow-up check',
            'created_at' => date('Y-m-d H:i:s')
        ]);
        
        // Create today's appointments for doctor
        Appointment::create([
            'patient_id' => $this->test_patient->ID,
            'doctor_id' => $this->test_doctor->ID,
            'appointment_date' => current_time('Y-m-d'),
            'appointment_time' => '14:00:00',
            'status' => 'confirmed', // real statuses: pending|confirmed|completed|cancelled
            'reason' => 'Consultation',
            'created_at' => date('Y-m-d H:i:s')
        ]);
        
        // Create pending medical reports for doctor
        MedicalReport::create([
            'patient_id' => $this->test_patient->ID,
            'doctor_id' => $this->test_users['doctor'], // medical reports store the doctor's WP user ID
            'visitation_id' => $visitation_ids[0],
            'report_content' => 'Test diagnosis / Test treatment',
            'status' => 'pending',
            'created_at' => date('Y-m-d H:i:s')
        ]);
    }

    /**
     * Test getting dashboard data as a patient
     */
    public function testGetDashboardAsPatient()
    {
        // Set current user as patient
        wp_set_current_user($this->test_users['patient']);
        
        // Create request to get dashboard data
        $request = new WP_REST_Request('GET', "/{$this->namespace}/dashboard");
        $response = $this->server->dispatch($request);
        
        // Check response status
        $this->assertEquals(200, $response->get_status());
        
        // Check response data
        $data = $response->get_data();
        $this->assertArrayHasKey('patient', $data);
        $this->assertArrayHasKey('recent_visitations', $data);
        $this->assertArrayHasKey('pending_lab_tests', $data);
        $this->assertArrayHasKey('upcoming_appointments', $data);
        
        // Verify patient data
        $this->assertEquals($this->test_patient->ID, $data['patient']['ID']);
        $this->assertEquals($this->test_users['patient'], $data['patient']['user_id']);
        $this->assertEquals('Test', $data['patient']['first_name']);
        $this->assertEquals('Patient', $data['patient']['last_name']);
        
        // Verify visitations data
        $this->assertNotEmpty($data['recent_visitations']);
        $this->assertLessThanOrEqual(5, count($data['recent_visitations']));
        
        // Verify lab tests data
        $this->assertNotEmpty($data['pending_lab_tests']);
        
        // Verify appointments data
        $this->assertNotEmpty($data['upcoming_appointments']);
    }
    
    /**
     * The doctor's dashboard counts only their own visits, lab requests and appointments,
     * and lists recent results with the critical ones first.
     */
    public function testDoctorDashboardSummaryIsTheirOwn()
    {
        global $wpdb;
        $other = $this->createTestDoctor(['user_id' => $this->createUserWithRole('doctor')]);
        $other_visit = Visitation::create([
            'patient_id' => $this->test_patient->ID, 'doctor_id' => $other->ID,
            'date' => date('Y-m-d'), 'time' => '10:00:00',
        ])->ID;
        $visit = (int) $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->prefix}hm_visitations WHERE doctor_id = %d LIMIT 1", $this->test_doctor->ID));
        $now = current_time('mysql');
        $lab = function ($doctor, $visit, $extra) use ($now) {
            return LabInvestigation::create(array_merge([
                'visitation_id' => $visit, 'patient_id' => $this->test_patient->ID, 'doctor_id' => $doctor,
                'test_type' => 'Malaria Parasite (Blood Film)', 'created_at' => $now,
            ], $extra))->ID;
        };
        $normal = $lab($this->test_doctor->ID, $visit, ['status' => 'completed', 'results_at' => $now]);
        $critical = $lab($this->test_doctor->ID, $visit, ['status' => 'verified', 'results_at' => $now, 'is_abnormal' => 1, 'is_critical' => 1]);
        $lab($this->test_doctor->ID, $visit, ['status' => 'completed', 'results_at' => date('Y-m-d H:i:s', strtotime($now) - 30 * DAY_IN_SECONDS)]);
        $lab($other->ID, $other_visit, ['status' => 'completed', 'results_at' => $now, 'is_critical' => 1]);
        Appointment::create([
            'patient_id' => $this->test_patient->ID, 'doctor_id' => $other->ID,
            'appointment_date' => date('Y-m-d', strtotime('+1 day')), 'appointment_time' => '09:00:00', 'status' => 'confirmed',
        ]);

        // Consultations are completed appointments: two of this doctor's (one last year), one of the other's
        foreach ([[$this->test_doctor->ID, current_time('Y-m-d')], [$this->test_doctor->ID, (current_time('Y') - 1) . '-06-15'], [$other->ID, current_time('Y-m-d')]] as [$doctor, $day]) {
            Appointment::create([
                'patient_id' => $this->test_patient->ID, 'doctor_id' => $doctor,
                'appointment_date' => $day, 'appointment_time' => '08:00:00', 'status' => 'completed',
            ]);
        }

        wp_set_current_user($this->test_users['doctor']);
        $data = $this->server->dispatch(new WP_REST_Request('GET', "/{$this->namespace}/dashboard"))->get_data();
        $summary = $data['summary'];

        $this->assertSame(2, $summary['consultations_count'], 'own completed appointments only');
        $this->assertSame(1, $summary['consultations_this_month']);

        $this->assertSame(3, $summary['visitations_count']);
        $this->assertSame(4, $summary['lab_requests']['total'], '1 from setUp + 3 here, not the other doctor\'s');
        $this->assertSame(1, $summary['lab_requests']['outstanding']);
        $this->assertSame(2, $summary['recent_results']['count'], 'the 30-day-old result is not recent');
        $this->assertSame(1, $summary['recent_results']['critical']);
        $this->assertSame([$critical, $normal], array_column($summary['recent_results']['items'], 'ID'));
        $this->assertSame('Test Patient', $summary['recent_results']['items'][0]['patient_name']);
        $this->assertSame(2, $summary['upcoming_appointments_count']);
        foreach ($data['upcoming_appointments'] as $appointment) {
            $this->assertEquals($this->test_doctor->ID, $appointment->doctor_id);
        }
    }

    /**
     * Test getting dashboard data as a doctor
     */
    public function testGetDashboardAsDoctor()
    {
        // Set current user as doctor
        wp_set_current_user($this->test_users['doctor']);
        
        // Create request to get dashboard data
        $request = new WP_REST_Request('GET', "/{$this->namespace}/dashboard");
        $response = $this->server->dispatch($request);
        
        // Check response status
        $this->assertEquals(200, $response->get_status());
        
        // Check response data
        $data = $response->get_data();
        $this->assertArrayHasKey('todays_appointments', $data);
        $this->assertArrayHasKey('pending_reports', $data);
        $this->assertArrayHasKey('total_patients_today', $data);
        
        // Resolved through hm_doctors.user_id, not the WP user ID
        $this->assertEquals($this->test_doctor->ID, $data['doctor_id']);

        // Verify today's appointments
        $this->assertCount(1, $data['todays_appointments']);
        $this->assertEquals($this->test_doctor->ID, $data['todays_appointments'][0]['doctor_id']);
        
        // Verify pending reports
        $this->assertNotEmpty($data['pending_reports']);
        
        // Verify total patients count
        $this->assertEquals(count($data['todays_appointments']), $data['total_patients_today']);
    }
    
    /**
     * Test getting dashboard data as a lab technician
     */
    public function testGetDashboardAsLabTech()
    {
        // Set current user as lab technician
        wp_set_current_user($this->test_users['lab_tech']);
        
        // Create request to get dashboard data
        $request = new WP_REST_Request('GET', "/{$this->namespace}/dashboard");
        $response = $this->server->dispatch($request);
        
        // Check response status
        $this->assertEquals(200, $response->get_status());
        
        // Lab dashboard should have specific data structure
        $data = $response->get_data();
        
        // Verify lab dashboard structure
        $this->assertArrayHasKey('pending_tests', $data);
        $this->assertArrayHasKey('tests_completed_today', $data);
        
        // Verify pending tests data
        $this->assertNotEmpty($data['pending_tests']);
        
        // Check if at least one test has the expected fields
        if (!empty($data['pending_tests'])) {
            $test = $data['pending_tests'][0];
            $this->assertEquals($this->test_patient->ID, $test['patient_id']);
            $this->assertEquals('requested', $test['status']);
        }
        
        // Verify tests completed count is an integer
        $this->assertIsInt($data['tests_completed_today']);
    }
    
    /**
     * Test that unauthenticated users cannot access dashboard
     */
    public function testUnauthorizedAccessToDashboard()
    {
        // Set current user as 0 (not logged in)
        wp_set_current_user(0);
        
        // Create request to get dashboard data
        $request = new WP_REST_Request('GET', "/{$this->namespace}/dashboard");
        $response = $this->server->dispatch($request);
        
        // Check response status (should be 401 Unauthorized)
        $this->assertEquals(401, $response->get_status());
    }
    
    /**
     * Test with an invalid role
     */
    public function testInvalidRoleForDashboard()
    {
        // Create a user with a custom role that doesn't have dashboard data
        $custom_user_id = $this->createUserWithRole('subscriber');
        wp_set_current_user($custom_user_id);
        
        // Create request to get dashboard data
        $request = new WP_REST_Request('GET', "/{$this->namespace}/dashboard");
        $response = $this->server->dispatch($request);
        
        // Check response status (should be 403 Forbidden for invalid role)
        $this->assertEquals(403, $response->get_status());
    }
}
