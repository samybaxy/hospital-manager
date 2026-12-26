<?php

namespace HospitalManager\Tests\Integration;

use HospitalManager\Tests\TestCase;
use HospitalManager\Controllers\Api\AppointmentController;
use HospitalManager\Controllers\Api\BillingController;
use HospitalManager\Controllers\Api\PatientController;
use HospitalManager\Controllers\Api\VisitationController;
use HospitalManager\Services\AccessPolicy;
use HospitalManager\Services\BillingService;
use HospitalManager\Services\LabResultService;
use HospitalManager\Services\RoleService;

/**
 * The cash desk (hospital_cashier) and the OPD (hospital_opd), which replaced
 * hospital_nurse and hospital_staff:
 *   - old roles and demo accounts move to the new ones;
 *   - cashiers bill and take payments, and see no clinical records;
 *   - booking, lab requests and registration add charges; cancelling voids them;
 *   - payments issue receipts (emailed), and lab tests paid in full tell the lab.
 */
class BillingTest extends TestCase
{
    private $cashier;
    private $opd;
    private $admin;
    private $doctor_user;
    private $doctor;
    private $patient_user;
    private $patient;
    private $lab_tech;

    public function setUp(): void
    {
        parent::setUp();
        $this->cashier = $this->createUserWithRole('hospital_cashier');
        $this->opd = $this->createUserWithRole('hospital_opd');
        $this->admin = $this->createUserWithRole('administrator');
        $this->doctor_user = $this->createUserWithRole('doctor');
        $this->doctor = $this->createTestDoctor(['user_id' => $this->doctor_user, 'first_name' => 'Ada', 'last_name' => 'Okafor', 'status' => 'active']);
        $this->patient_user = $this->createUserWithRole('patient');
        $this->patient = $this->createTestPatient(['user_id' => $this->patient_user, 'first_name' => 'Ngozi', 'last_name' => 'Eze']);
        $this->lab_tech = $this->createUserWithRole('lab_tech');
        delete_option(BillingService::FEES_OPTION);

        $GLOBALS['wp_rest_server'] = null;
        rest_get_server();
        $GLOBALS['wp_rest_server'] = new \Spy_REST_Server();
        foreach ([AppointmentController::class, BillingController::class, PatientController::class, VisitationController::class] as $controller) {
            (new $controller())->register_routes();
        }
    }

    public function tearDown(): void
    {
        wp_set_current_user(0);
        delete_option(BillingService::FEES_OPTION);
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

    private function inbox($user_id)
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT type, title, message, reference_id FROM {$wpdb->prefix}hm_notifications WHERE user_id = %d ORDER BY ID ASC", $user_id
        ), ARRAY_A);
    }

    private function flags($user_id)
    {
        return AccessPolicy::accessFlags(get_user_by('id', $user_id));
    }

    public function test_old_roles_and_demo_accounts_move_to_opd_and_cashier()
    {
        add_role('hospital_staff', 'Hospital Staff', ['read' => true]);
        add_role('hospital_nurse', 'Hospital Nurse', ['read' => true]);
        $staff = $this->factory->user->create(['role' => 'hospital_staff']);
        $nurse = $this->factory->user->create(['role' => 'hospital_nurse']);
        $demo = $this->factory->user->create(['user_login' => 'demo_hospital_staff', 'user_email' => 'hospital_staff@example.com', 'role' => 'hospital_staff']);

        RoleService::migrateLegacyRoles();

        $this->assertSame(['hospital_opd'], array_values(get_userdata($staff)->roles));
        $this->assertSame(['hospital_cashier'], array_values(get_userdata($nurse)->roles));
        $this->assertNull(get_role('hospital_staff'));
        $this->assertNull(get_role('hospital_nurse'));
        $renamed = get_userdata($demo);
        $this->assertSame('demo_hospital_opd', $renamed->user_login);
        $this->assertSame('hospital_opd@example.com', $renamed->user_email);
        $this->assertSame(['hospital_opd'], array_values($renamed->roles));

        RoleService::migrateLegacyRoles(); // again: nothing changes
        $this->assertSame('demo_hospital_opd', get_userdata($demo)->user_login);
    }

    public function test_cashiers_bill_and_see_no_clinical_records()
    {
        $cashier = $this->flags($this->cashier);
        $this->assertTrue($cashier['billing']);
        $this->assertTrue($cashier['cashier_dashboard']);
        $this->assertFalse($cashier['void_payments']);
        foreach (['patients', 'visitations', 'lab_dashboard', 'add_visitation', 'book_appointments', 'opd_dashboard', 'doctors', 'appointments'] as $flag) {
            $this->assertEmpty($cashier[$flag] ?? false, "cashier should not have {$flag}");
        }

        // The cash desk may register a patient who comes straight to pay
        $this->assertTrue($cashier['create_patients']);

        $opd = $this->flags($this->opd);
        $this->assertTrue($opd['opd_dashboard']);
        $this->assertTrue($opd['book_appointments']);
        $this->assertTrue($opd['create_patients']);
        $this->assertFalse($opd['billing']);

        $admin = $this->flags($this->admin);
        $this->assertTrue($admin['billing']);
        $this->assertTrue($admin['void_payments']);

        $this->assertSame(200, $this->as($this->cashier, 'GET', '/billing/summary')->get_status());
        $this->assertSame(403, $this->as($this->opd, 'GET', '/billing/summary')->get_status());
        $this->assertSame(403, $this->as($this->doctor_user, 'GET', '/billing/bills')->get_status());
        $this->assertSame(403, $this->as($this->patient_user, 'GET', '/billing/bills')->get_status());
        $this->assertSame(403, $this->as($this->cashier, 'GET', '/patients')->get_status());
        $this->assertSame(403, $this->as($this->cashier, 'GET', '/visitations')->get_status());
    }

    public function test_booking_charges_the_consultation_and_cancelling_voids_it()
    {
        BillingService::saveFees(['consultation_fee' => 5000]);

        // Booked ahead at the OPD: charged, and the booking screen is told the fee
        $response = $this->as($this->opd, 'POST', '/appointments', [
            'patient_id' => $this->patient->ID, 'doctor_id' => $this->doctor->ID,
            'appointment_date' => date('Y-m-d', strtotime('+3 days')), 'appointment_time' => '10:30', 'reason' => 'Fever',
        ]);
        $this->assertSame(201, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertEquals(5000, $response->get_data()['data']['consultation_fee']);
        $this->assertSame([], $this->inbox($this->cashier), 'not today: no need to alert the cash desk yet');
        $this->as($this->opd, 'PUT', '/appointments/' . (int) $response->get_data()['data']['ID'], ['status' => 'cancelled', 'notes' => 'Rebooking']);

        // Today's appointment
        $appointment_id = $this->todaysAppointment();
        wp_set_current_user($this->opd);
        $this->assertNotNull(BillingService::chargeAppointment($appointment_id));
        $this->assertNull(BillingService::chargeAppointment($appointment_id), 'charged once');

        $this->assertSame('unpaid', BillingService::appointmentPaymentStatus($appointment_id));
        $queue = BillingService::summary()['queue'];
        $this->assertCount(1, $queue);
        $this->assertSame('Ngozi Eze', $queue[0]['patient_name']);
        $this->assertEquals(5000, $queue[0]['balance']);
        $this->assertStringContainsString('Consultation — Dr Ada Okafor', $queue[0]['items_summary']);

        // Today's appointment: the cashier is told someone is coming to pay
        $note = $this->inbox($this->cashier);
        $this->assertSame('billing', $note[0]['type']);
        $this->assertSame((int) $queue[0]['id'], (int) $note[0]['reference_id']);

        $this->as($this->opd, 'PUT', "/appointments/{$appointment_id}", ['status' => 'cancelled', 'notes' => 'Patient left']);
        $this->assertNull(BillingService::appointmentPaymentStatus($appointment_id));
        $this->assertSame('void', BillingService::billRow($queue[0]['id'])->status);
        $this->assertSame([], BillingService::summary()['queue']);
    }

    private function todaysAppointment()
    {
        $a = $this->createTestAppointment($this->patient->ID, $this->doctor->ID, [
            'appointment_date' => current_time('Y-m-d'), 'appointment_time' => '09:00:00', 'status' => 'confirmed',
        ]);
        return is_object($a) ? (int) ($a->ID ?? $a->getAttributes()['ID']) : (int) $a;
    }

    public function test_no_fee_set_means_no_charge()
    {
        $id = $this->createTestAppointment($this->patient->ID, $this->doctor->ID);
        $id = is_object($id) ? $id->ID : $id;
        $this->assertNull(BillingService::chargeAppointment($id));
        $this->assertSame(0, BillingService::summary()['outstanding_bills']);
    }

    public function test_payments_part_and_full_with_receipts_and_voids()
    {
        wp_update_user(['ID' => $this->patient_user, 'user_email' => 'ngozi.eze@example.com']);

        $created = $this->as($this->cashier, 'POST', '/billing/bills', [
            'patient_id' => $this->patient->ID,
            'items' => [
                ['description' => 'Injection', 'quantity' => 2, 'unit_price' => 1500],
                ['description' => 'Dressing', 'quantity' => 1, 'unit_price' => 2000],
            ],
        ]);
        $this->assertSame(201, $created->get_status(), wp_json_encode($created->get_data()));
        $bill = $created->get_data();
        $this->assertEquals(5000, $bill['total']);
        $this->assertMatchesRegularExpression('/^INV-\d{6}$/', $bill['bill_number']);

        $bad = $this->as($this->cashier, 'POST', '/billing/bills', ['patient_id' => $this->patient->ID, 'items' => [['description' => 'Free', 'unit_price' => 0]]]);
        $this->assertSame(400, $bad->get_status());

        // More than the balance is refused
        $over = $this->as($this->cashier, 'POST', "/billing/bills/{$bill['id']}/payments", ['amount' => 6000, 'method' => 'cash', 'reference' => 'HR-0001']);
        $this->assertSame(400, $over->get_status());

        reset_phpmailer_instance();
        $part = $this->as($this->cashier, 'POST', "/billing/bills/{$bill['id']}/payments", ['amount' => 2000, 'method' => 'pos', 'reference' => 'POS-778']);
        $this->assertSame(201, $part->get_status(), wp_json_encode($part->get_data()));
        $this->assertSame('part_paid', $part->get_data()['bill']['status']);
        $this->assertEquals(3000, $part->get_data()['bill']['balance']);
        $this->assertMatchesRegularExpression('/^RCT-\d{6}$/', $part->get_data()['payment']['receipt_number']);
        $this->assertSame('sent', $part->get_data()['patient_email']);
        $mail = tests_retrieve_phpmailer_instance()->mock_sent;
        $this->assertCount(1, $mail);
        $this->assertSame('ngozi.eze@example.com', $mail[0]['to'][0][0]);
        $this->assertStringContainsString('Payment receipt RCT-', $mail[0]['subject']);
        $body = quoted_printable_decode($mail[0]['body']);
        $this->assertStringContainsString('A balance of', $body);

        $full = $this->as($this->cashier, 'POST', "/billing/bills/{$bill['id']}/payments", ['amount' => 3000, 'method' => 'cash', 'reference' => 'HR-0002']);
        $this->assertSame('paid', $full->get_data()['bill']['status']);

        // A paid charge can't be removed while the payment stands
        $items = $full->get_data()['bill']['items'];
        $this->assertSame(409, $this->as($this->cashier, 'DELETE', "/billing/bills/{$bill['id']}/items/{$items[0]['id']}")->get_status());
        $payment_id = $full->get_data()['payment']['id'];

        $receipt = $this->as($this->cashier, 'GET', "/billing/payments/{$payment_id}")->get_data();
        $this->assertEquals(3000, $receipt['payment']['amount']);
        $this->assertSame('Ngozi Eze', $receipt['bill']['patient_name']);
        $this->assertArrayHasKey('name', $receipt['hospital']);

        $summary = BillingService::summary();
        $this->assertEquals(5000, $summary['collected_today']);
        $this->assertSame(2, $summary['receipts_today']);
        $this->assertEquals(3000, $summary['by_method']['cash']['amount']);
        $this->assertEquals(2000, $summary['by_method']['pos']['amount']);
        $this->assertSame(1, $summary['bills_paid_today']);
        // Dashboard charts: last 7 days by day, method and service
        $trends = $summary['trends'];
        $this->assertCount(7, $trends['daily']);
        $this->assertSame(current_time('Y-m-d'), $trends['daily'][6]['date']);
        $this->assertEquals(5000, $trends['daily'][6]['amount']);
        $this->assertSame(2, $trends['daily'][6]['receipts']);
        $this->assertEquals(5000, $trends['total']);
        $this->assertEquals(2000, $trends['by_method']['pos']['amount']);
        $this->assertEquals(5000, $trends['by_service']['other']['amount']);
        $this->assertSame(2, $this->as($this->cashier, 'GET', '/billing/payments')->get_data()['count']);
        // Each dashboard tile opens its own list: settled bills, receipts, takings by method
        $today = current_time('Y-m-d');
        $settled = $this->as($this->cashier, 'GET', '/billing/bills', ['settled_on' => $today])->get_data();
        $this->assertSame(1, $settled['total']);
        $this->assertSame($bill['id'], $settled['bills'][0]['id']);
        $this->assertSame(0, $this->as($this->cashier, 'GET', '/billing/bills', ['settled_on' => '2020-01-01'])->get_data()['total']);
        $takings = $this->as($this->cashier, 'GET', '/billing/payments', ['date' => $today])->get_data();
        $this->assertEquals(3000, $takings['by_method']['cash']['amount']);
        $this->assertSame(1, $takings['by_method']['pos']['count']);
        $this->assertEquals(5000, $takings['total']);

        // Only administrators void payments, with a reason
        $this->assertSame(403, $this->as($this->cashier, 'POST', "/billing/payments/{$payment_id}/void", ['reason' => 'Oops'])->get_status());
        $this->assertSame(400, $this->as($this->admin, 'POST', "/billing/payments/{$payment_id}/void", ['reason' => ''])->get_status());
        $voided = $this->as($this->admin, 'POST', "/billing/payments/{$payment_id}/void", ['reason' => 'Entered twice']);
        $this->assertSame(200, $voided->get_status());
        $this->assertSame('part_paid', $voided->get_data()['bill']['status']);
        $this->assertEquals(2000, BillingService::summary()['collected_today']);
    }

    public function test_lab_requests_are_charged_and_the_lab_hears_when_paid()
    {
        global $wpdb;
        $test = $wpdb->get_row("SELECT ID, name FROM {$wpdb->prefix}hm_lab_test_definitions WHERE code = 'MP'");
        $this->assertNotNull($test, 'the malaria test ships with the catalogue');
        BillingService::saveLabPrices([['id' => $test->ID, 'price' => 2500]]);

        $lab = $this->createTestLabInvestigation(['patient_id' => $this->patient->ID, 'doctor_id' => $this->doctor->ID, 'test_type' => $test->name]);
        $lab_id = is_object($lab) ? (int) $lab->ID : (int) $lab;
        $items = BillingService::chargeLabRequests([$lab_id]);
        $this->assertCount(1, $items);
        $this->assertSame([], BillingService::chargeLabRequests([$lab_id]), 'charged once');

        $bill = BillingService::summary()['queue'][0];
        $this->assertEquals(2500, $bill['balance']);
        $this->assertSame('Lab tests to pay', $this->inbox($this->cashier)[0]['title']);

        wp_set_current_user($this->cashier);
        BillingService::recordPayment($bill['id'], 2500, 'cash', 'HR-0003');
        $lab_notes = array_values(array_filter($this->inbox($this->lab_tech), function ($n) { return $n['type'] === 'lab_paid'; }));
        $this->assertCount(1, $lab_notes);
        $this->assertStringContainsString('has paid for ' . $test->name, $lab_notes[0]['message']);

        // Cancelling a paid test leaves the charge (refund needed)
        $this->assertFalse(BillingService::voidChargeFor('lab', $lab_id));

        // An unpaid one is voided when the request is cancelled
        $lab2 = $this->createTestLabInvestigation(['patient_id' => $this->patient->ID, 'doctor_id' => $this->doctor->ID, 'test_type' => $test->name]);
        $lab2_id = is_object($lab2) ? (int) $lab2->ID : (int) $lab2;
        BillingService::chargeLabRequests([$lab2_id]);
        wp_set_current_user($this->lab_tech);
        LabResultService::updateStatus($lab2_id, 'cancelled', null, 'Sample not possible');
        $this->assertSame(0, BillingService::summary()['outstanding_bills']);
    }

    public function test_registration_fee_is_charged_for_new_patients()
    {
        BillingService::saveFees(['registration_fee' => 1000]);
        wp_set_current_user($this->opd);
        $patient = \HospitalManager\Services\PatientService::createPatient([
            'first_name' => 'Chidi', 'last_name' => 'Nnamdi', 'phone' => '08039998877', 'gender' => 'Male',
        ]);
        $queue = BillingService::summary()['queue'];
        $this->assertCount(1, $queue);
        $this->assertSame((int) $patient->getAttributes()['ID'], $queue[0]['patient_id']);
        $this->assertSame('Registration (patient card)', $queue[0]['items_summary']);
    }

    public function test_the_cash_desk_registers_a_patient_and_lands_on_the_registration_bill()
    {
        BillingService::saveFees(['registration_fee' => 1000]);
        $this->assertNotSame(403, $this->as($this->cashier, 'GET', '/hmos')->get_status()); // the form's HMO list (404 when none exist)
        $created = $this->as($this->cashier, 'POST', '/patients', [
            'first_name' => 'Ada', 'last_name' => 'Obi', 'phone' => '08031112233', 'gender' => 'Female', 'age' => 30,
        ]);
        $this->assertSame(201, $created->get_status(), wp_json_encode($created->get_data()));
        $data = $created->get_data()['data'];
        $this->assertNotEmpty($data['open_bill_id']);
        $bill = BillingService::bill($data['open_bill_id']);
        $this->assertEquals(1000, $bill['total']);
        // Still no patient list or records for the cashier
        $this->assertSame(403, $this->as($this->cashier, 'GET', '/patients')->get_status());
    }

    public function test_administrators_set_fees_and_lab_prices()
    {
        global $wpdb;
        $test_id = (int) $wpdb->get_var("SELECT ID FROM {$wpdb->prefix}hm_lab_test_definitions WHERE code = 'MP'");
        $this->assertSame(200, $this->as($this->cashier, 'GET', '/billing/prices')->get_status());
        $this->assertSame(403, $this->as($this->cashier, 'PUT', '/billing/prices', ['fees' => ['consultation_fee' => 1]])->get_status());
        $this->assertSame(400, $this->as($this->admin, 'PUT', '/billing/prices', ['fees' => ['consultation_fee' => -5]])->get_status());

        $saved = $this->as($this->admin, 'PUT', '/billing/prices', [
            'fees' => ['consultation_fee' => 7500, 'registration_fee' => 1000],
            'lab_tests' => [['id' => $test_id, 'price' => 3200]],
        ]);
        $this->assertSame(200, $saved->get_status(), wp_json_encode($saved->get_data()));
        $this->assertEquals(7500, BillingService::fees()['consultation_fee']);
        $this->assertEquals(3200, BillingService::labPrice('MP'));
    }

    public function test_the_opd_queue_shows_whether_the_consultation_is_paid()
    {
        BillingService::saveFees(['consultation_fee' => 4000]);
        $id = $this->todaysAppointment();
        BillingService::chargeAppointment($id);
        $row = function () use ($id) {
            foreach (\HospitalManager\Services\DashboardService::getOpdSummary()['queue'] as $a) {
                if ((int) $a['ID'] === $id) {
                    return $a;
                }
            }
            return null;
        };
        $this->assertSame('unpaid', $row()['payment_status']);
        wp_set_current_user($this->cashier);
        BillingService::recordPayment(BillingService::summary()['queue'][0]['id'], 4000, 'transfer', 'TRF-1');
        $this->assertSame('paid', $row()['payment_status']);
    }
}
