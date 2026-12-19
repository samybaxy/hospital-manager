<?php

namespace HospitalManager\Tests\Integration;

use HospitalManager\Tests\TestCase;
use HospitalManager\Services\PatientService;

/**
 * New logins get a random password nobody sees, so the person must be emailed
 * a set-password link. Patients registered without an email get no login and no mail.
 */
class AccountEmailsTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();
        reset_phpmailer_instance();
    }

    public function test_a_patient_registered_with_an_email_is_sent_a_set_password_link()
    {
        $patient = PatientService::createPatient([
            'first_name' => 'Amaka', 'last_name' => 'Obi', 'phone' => '08031112222', 'gender' => 'Female',
            'email' => 'amaka.obi@example.com',
        ]);

        $this->assertGreaterThan(0, (int) $patient->user_id);
        $mail = tests_retrieve_phpmailer_instance()->mock_sent;
        $this->assertCount(1, $mail);
        $this->assertSame('amaka.obi@example.com', $mail[0]['to'][0][0]);
        $this->assertStringContainsString('Login Details', $mail[0]['subject']);
        $this->assertStringContainsString('action=rp', $mail[0]['body'], 'The email should hold the set-password link');
    }

    public function test_a_patient_without_an_email_gets_no_login_and_no_mail()
    {
        $patient = PatientService::createPatient([
            'first_name' => 'Uche', 'last_name' => 'Eze', 'phone' => '08034445555', 'gender' => 'Male',
        ]);

        $this->assertSame(0, (int) $patient->user_id);
        $this->assertEmpty(tests_retrieve_phpmailer_instance()->mock_sent);
    }
}
