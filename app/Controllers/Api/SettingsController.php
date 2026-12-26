<?php

namespace HospitalManager\Controllers\Api;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use HospitalManager\Services\MailService;

/**
 * Hospital details shown in emails (name, phone, address, contact email), and a
 * test email so administrators can check the site's mail is delivered.
 * Administrators (and developers) only.
 */
class SettingsController
{
    const OPTION = 'hospital_manager_hospital';
    const FIELDS = ['name', 'phone', 'address', 'email'];

    public function register_routes()
    {
        register_rest_route('hospital-manager/v1', '/settings/hospital', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'get_hospital'],
                'permission_callback' => [__CLASS__, 'can_manage'],
            ],
            [
                'methods' => WP_REST_Server::EDITABLE,
                'callback' => [$this, 'update_hospital'],
                'permission_callback' => [__CLASS__, 'can_manage'],
            ],
        ]);
        register_rest_route('hospital-manager/v1', '/settings/test-email', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this, 'send_test_email'],
            'permission_callback' => [__CLASS__, 'can_manage'],
        ]);
    }

    public static function can_manage()
    {
        return self::can_manage_user(wp_get_current_user());
    }

    public static function can_manage_user($user)
    {
        return $user && $user->ID
            && (user_can($user, 'manage_options') || in_array('developer', (array) $user->roles, true));
    }

    /** The saved values (blank = use the site's), plus what emails will actually show. */
    public function get_hospital()
    {
        return new WP_REST_Response([
            'saved' => self::saved(),
            'effective' => MailService::hospital(),
            'defaults' => ['name' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES), 'email' => get_option('admin_email')],
            'last_mail_error' => get_option('hospital_manager_last_mail_error') ?: null,
        ], 200);
    }

    public function update_hospital(WP_REST_Request $request)
    {
        $values = self::saved();
        foreach (self::FIELDS as $field) {
            $value = $request->get_param($field);
            if ($value === null) {
                continue;
            }
            $value = $field === 'address' ? sanitize_textarea_field($value) : sanitize_text_field($value);
            if ($field === 'email' && $value !== '' && !is_email($value)) {
                return new WP_Error('invalid_email', 'Enter a valid contact email address, or leave it blank.', ['status' => 400]);
            }
            if (mb_strlen($value) > 300) {
                return new WP_Error('too_long', ucfirst($field) . ' is too long.', ['status' => 400]);
            }
            $values[$field] = $value;
        }
        update_option(self::OPTION, $values, false);
        return $this->get_hospital();
    }

    /** Send a sample of the patient emails to the signed-in administrator. */
    public function send_test_email()
    {
        $user = wp_get_current_user();
        $sent = MailService::sendTest($user->user_email);
        if (!$sent) {
            $error = get_option('hospital_manager_last_mail_error');
            return new WP_Error(
                'email_failed',
                'The test email could not be sent' . (!empty($error['error']) ? ': ' . $error['error'] : '.') . ' Check the site\'s mail (SMTP) settings.',
                ['status' => 500]
            );
        }
        return new WP_REST_Response(['sent' => true, 'to' => $user->user_email], 200);
    }

    /** @return array{name:string,phone:string,address:string,email:string} */
    public static function saved()
    {
        $saved = get_option(self::OPTION, []);
        $saved = is_array($saved) ? $saved : [];
        $out = [];
        foreach (self::FIELDS as $field) {
            $out[$field] = isset($saved[$field]) ? (string) $saved[$field] : '';
        }
        return $out;
    }
}
