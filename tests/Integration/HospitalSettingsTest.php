<?php

namespace HospitalManager\Tests\Integration;

use HospitalManager\Tests\TestCase;
use HospitalManager\Controllers\Api\SettingsController;
use HospitalManager\Services\AccessPolicy;
use HospitalManager\Services\MailService;

/** Settings → Hospital details (shown in patient emails) and the test email: administrators only. */
class HospitalSettingsTest extends TestCase
{
    private $admin;

    public function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createUserWithRole('administrator');
        wp_update_user(['ID' => $this->admin, 'user_email' => 'admin.test@example.com']);
        delete_option(SettingsController::OPTION);
        delete_option('hospital_manager_last_mail_error');
        reset_phpmailer_instance();

        $GLOBALS['wp_rest_server'] = null;
        rest_get_server();
        $GLOBALS['wp_rest_server'] = new \Spy_REST_Server();
        (new SettingsController())->register_routes();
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

    public function test_only_administrators_can_read_change_or_test()
    {
        foreach (['hospital_staff', 'doctor', 'patient', 'lab_tech', 'hospital_nurse'] as $role) {
            $user = $this->createUserWithRole($role);
            $this->assertSame(403, $this->as($user, 'GET', '/settings/hospital')->get_status(), $role);
            $this->assertSame(403, $this->as($user, 'PUT', '/settings/hospital', ['phone' => '1'])->get_status(), $role);
            $this->assertSame(403, $this->as($user, 'POST', '/settings/test-email')->get_status(), $role);
            $this->assertFalse(AccessPolicy::accessFlags(get_user_by('id', $user))['hospital_settings'], $role);
        }
        $this->assertSame(401, $this->as(0, 'GET', '/settings/hospital')->get_status());
        $this->assertTrue(AccessPolicy::accessFlags(get_user_by('id', $this->admin))['hospital_settings']);
    }

    public function test_saved_details_are_used_in_emails_and_blanks_fall_back()
    {
        update_option('blogname', 'Site Title');
        $this->assertSame('Site Title', MailService::hospital()['name']);

        $response = $this->as($this->admin, 'PUT', '/settings/hospital', [
            'name' => 'Anioma Hospital', 'phone' => '+234 800 000 0000',
            'address' => "14 Nnebisi Road\nAsaba, Delta", 'email' => 'info@example.com',
        ]);
        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $hospital = MailService::hospital();
        $this->assertSame('Anioma Hospital', $hospital['name']);
        $this->assertSame('+234 800 000 0000', $hospital['phone']);
        $this->assertSame('info@example.com', $hospital['email']);

        // Shown in the test email (and every patient email, which uses the same layout)
        $this->assertSame(200, $this->as($this->admin, 'POST', '/settings/test-email')->get_status());
        $mail = tests_retrieve_phpmailer_instance()->mock_sent;
        $this->assertCount(1, $mail);
        $this->assertSame('admin.test@example.com', $mail[0]['to'][0][0]);
        $body = quoted_printable_decode($mail[0]['body']);
        $this->assertStringContainsString('+234 800 000 0000', $body);
        $this->assertStringContainsString('14 Nnebisi Road, Asaba, Delta', $body, 'the address is on one line in the footer');

        // Blank again: back to the site's
        $this->as($this->admin, 'PUT', '/settings/hospital', ['name' => '', 'email' => '']);
        $this->assertSame('Site Title', MailService::hospital()['name']);
        $this->assertSame(get_option('admin_email'), MailService::hospital()['email']);
        $this->assertSame('+234 800 000 0000', MailService::hospital()['phone'], 'fields not sent are kept');
    }

    public function test_invalid_contact_email_is_refused()
    {
        $response = $this->as($this->admin, 'PUT', '/settings/hospital', ['email' => 'not-an-email']);
        $this->assertSame(400, $response->get_status());
        $this->assertSame('', SettingsController::saved()['email']);
    }

    public function test_a_failed_test_email_says_why()
    {
        add_filter('pre_wp_mail', function () {
            do_action('wp_mail_failed', new \WP_Error('wp_mail_failed', 'SMTP connect() failed.'));
            return false;
        });
        $response = $this->as($this->admin, 'POST', '/settings/test-email');
        $this->assertSame(500, $response->get_status());
        $this->assertStringContainsString('SMTP connect() failed.', $response->get_data()['message']);
        $this->assertSame('SMTP connect() failed.', $this->as($this->admin, 'GET', '/settings/hospital')->get_data()['last_mail_error']['error']);
    }
}
