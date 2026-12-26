<?php

namespace HospitalManager\Services;

/**
 * Branded HTML emails (with a plain-text part for clients that don't show HTML).
 *
 * Hospital details come from Settings → Hospital details in the app (blank
 * fields fall back to the site name and admin email). Code can still change
 * them with the `hospital_manager_email_hospital` filter, e.g.:
 *
 *   add_filter('hospital_manager_email_hospital', function ($h) {
 *       $h['address'] = '12 Hospital Road, Asaba';
 *       $h['phone'] = '+234 800 000 0000';
 *       return $h;
 *   });
 */
class MailService
{
    const BRAND = '#1d4ed8';

    /**
     * The appointment's booking confirmation to the patient.
     *
     * @return string 'sent', 'no_email' (no portal account / address on file) or 'failed'
     */
    public static function sendAppointmentBooked($appointment_id, $booked_by_staff = false)
    {
        [$row, $user] = self::appointmentFor($appointment_id);
        if (!$user) {
            return 'no_email'; // No portal account, so no email address on file
        }

        $hospital = self::hospital();
        $patient = trim($row['first_name'] . ' ' . $row['last_name']);
        $doctor = trim(($row['doctor_first'] ?? '') . ' ' . ($row['doctor_last'] ?? ''));
        $date = date_i18n('l, j F Y', strtotime($row['appointment_date']));
        $time = $row['appointment_time'] ? date_i18n('g:i A', strtotime($row['appointment_time'])) : '';

        $booking = array_filter([
            'Date' => $date,
            'Time' => $time,
            'Doctor' => $doctor ? 'Dr. ' . $doctor : null,
            'Specialty' => $row['specialty'] ?: null,
            'Where' => $row['office'] ?: null,
            'Reason for visit' => $row['reason'] ?: null,
            'Booking reference' => '#' . $row['ID'],
            'Booked' => $booked_by_staff ? 'At the hospital front desk (OPD)' : 'Online, by you',
        ]);
        $bio = array_filter([
            'Name' => $patient,
            'Patient number' => '#' . $row['patient_id'],
            'Gender' => $row['gender'] ?: null,
            'Age' => $row['age'] ? $row['age'] . ' years' : null,
            'Marital status' => $row['marital_status'] ? ucfirst($row['marital_status']) : null,
            'Phone' => $row['phone'] ?: null,
            'Address' => implode(', ', array_filter([$row['address'], $row['city'], $row['state']])) ?: null,
            'HMO number' => $row['hmo_designated_id'] ?: null,
        ]);

        $subject = sprintf('Appointment booked: %s%s, %s', $doctor ? "Dr. {$doctor}, " : '', $date, $time);
        $intro = $booked_by_staff
            ? "You have been booked to see a doctor at {$hospital['name']}. Your appointment details are below."
            : "Your appointment at {$hospital['name']} is booked. Your appointment details are below.";

        $html = self::layout($hospital, 'Your appointment is booked', [
            self::paragraph('Hello ' . esc_html($row['first_name'] ?: $patient) . ','),
            self::paragraph(esc_html($intro)),
            self::highlight($date, $time, $doctor ? 'with Dr. ' . $doctor : ''),
            self::table('Appointment', $booking),
            self::table('Your details', $bio),
            self::notice('Please arrive 15 minutes early and bring a valid ID'
                . (!empty($row['hmo_designated_id']) ? ', your HMO card' : '')
                . ' and any previous results or medicines you are taking. If any of your details above are wrong, let the front desk know when you arrive.'),
            self::button($hospital['app_url'], 'View my appointments'),
            self::paragraph('Need to change or cancel? Sign in to the patient portal'
                . ($hospital['phone'] ? ' or call us on ' . esc_html($hospital['phone']) : '') . '.', true),
        ]);

        $text = "Hello {$patient},\n\n{$intro}\n\n"
            . self::textTable('APPOINTMENT', $booking) . "\n"
            . self::textTable('YOUR DETAILS', $bio) . "\n"
            . "Please arrive 15 minutes early and bring a valid ID and any previous results or medicines.\n\n"
            . "View your appointments: {$hospital['app_url']}\n\n{$hospital['name']}\n";

        return self::send($user->user_email, $subject, $html, $text) ? 'sent' : 'failed';
    }

    /**
     * The patient was told their appointment is cancelled (by the hospital or by
     * themselves), with what was cancelled and how to book again.
     *
     * @return string 'sent', 'no_email' or 'failed'
     */
    public static function sendAppointmentCancelled($appointment_id, $by_patient = false, $note = '')
    {
        [$row, $user] = self::appointmentFor($appointment_id);
        if (!$user) {
            return 'no_email';
        }

        $hospital = self::hospital();
        $patient = trim($row['first_name'] . ' ' . $row['last_name']);
        $doctor = trim(($row['doctor_first'] ?? '') . ' ' . ($row['doctor_last'] ?? ''));
        $date = date_i18n('l, j F Y', strtotime($row['appointment_date']));
        $time = $row['appointment_time'] ? date_i18n('g:i A', strtotime($row['appointment_time'])) : '';
        $note = trim(wp_strip_all_tags((string) $note));
        if (strcasecmp($note, 'No reason provided') === 0) {
            $note = ''; // The Appointments page's placeholder when no reason was typed
        }

        $details = array_filter([
            'Date' => $date,
            'Time' => $time,
            'Doctor' => $doctor ? 'Dr. ' . $doctor : null,
            'Specialty' => $row['specialty'] ?: null,
            'Reason for visit' => $row['reason'] ?: null,
            'Booking reference' => '#' . $row['ID'],
            'Patient' => $patient . ' (#' . $row['patient_id'] . ')',
            'Cancelled' => $by_patient ? 'By you' : 'By the hospital',
            'Note' => $note !== '' ? wp_trim_words($note, 60) : null,
        ]);

        $subject = sprintf('Appointment cancelled: %s%s, %s', $doctor ? "Dr. {$doctor}, " : '', $date, $time);
        $intro = $by_patient
            ? "As you asked, your appointment at {$hospital['name']} has been cancelled."
            : "We're sorry, your appointment at {$hospital['name']} has been cancelled by the hospital.";
        $next = $by_patient
            ? 'If you still need to see a doctor, you can book a new appointment at any time.'
            : 'Please book a new appointment at a time that suits you, or contact us and we will help you rebook.';

        $html = self::layout($hospital, 'Your appointment is cancelled', [
            self::paragraph('Hello ' . esc_html($row['first_name'] ?: $patient) . ','),
            self::paragraph(esc_html($intro)),
            self::highlight($date, $time, ($doctor ? 'with Dr. ' . $doctor . ' · ' : '') . 'Cancelled', true),
            self::table('Cancelled appointment', $details),
            self::paragraph(esc_html($next)),
            self::button($hospital['app_url'], 'Book a new appointment'),
            self::paragraph('Questions? '
                . ($hospital['phone'] ? 'Call us on ' . esc_html($hospital['phone']) . ' or sign in to the patient portal.' : 'Sign in to the patient portal or contact the front desk.'), true),
        ]);

        $text = "Hello {$patient},\n\n{$intro}\n\n"
            . self::textTable('CANCELLED APPOINTMENT', $details) . "\n"
            . "{$next}\n\nBook a new appointment: {$hospital['app_url']}\n\n{$hospital['name']}\n";

        return self::send($user->user_email, $subject, $html, $text) ? 'sent' : 'failed';
    }

    /**
     * The appointment moved to a new date/time: the new time up front, the old
     * one struck through, the full appointment and what to do if it doesn't suit.
     *
     * @return string 'sent', 'no_email' or 'failed'
     */
    public static function sendAppointmentRescheduled($appointment_id, $old_date, $old_time, $note = '')
    {
        [$row, $user] = self::appointmentFor($appointment_id);
        if (!$user) {
            return 'no_email';
        }

        $hospital = self::hospital();
        $patient = trim($row['first_name'] . ' ' . $row['last_name']);
        $doctor = trim(($row['doctor_first'] ?? '') . ' ' . ($row['doctor_last'] ?? ''));
        $date = date_i18n('l, j F Y', strtotime($row['appointment_date']));
        $time = $row['appointment_time'] ? date_i18n('g:i A', strtotime($row['appointment_time'])) : '';
        $was = date_i18n('l, j F Y', strtotime($old_date)) . ($old_time ? ', ' . date_i18n('g:i A', strtotime($old_time)) : '');
        $note = trim(wp_strip_all_tags((string) $note));

        $details = array_filter([
            'New date' => $date,
            'New time' => $time,
            'Was' => $was,
            'Doctor' => $doctor ? 'Dr. ' . $doctor : null,
            'Specialty' => $row['specialty'] ?: null,
            'Where' => $row['office'] ?: null,
            'Reason for visit' => $row['reason'] ?: null,
            'Booking reference' => '#' . $row['ID'],
            'Patient' => $patient . ' (#' . $row['patient_id'] . ')',
            'Note' => $note !== '' ? wp_trim_words($note, 60) : null,
        ]);

        $subject = sprintf('Appointment rescheduled: %s%s, %s', $doctor ? "Dr. {$doctor}, " : '', $date, $time);
        $intro = "Your appointment at {$hospital['name']} has been moved to a new time. Please note the new date and time below.";

        $html = self::layout($hospital, 'Your appointment has moved', [
            self::paragraph('Hello ' . esc_html($row['first_name'] ?: $patient) . ','),
            self::paragraph(esc_html($intro)),
            self::highlight($date, $time, $doctor ? 'with Dr. ' . $doctor : ''),
            '<p style="margin:-12px 0 20px;text-align:center;font-size:14px;color:#6b7280;">Was <span style="text-decoration:line-through;">'
                . esc_html($was) . '</span></p>',
            self::table('Appointment', $details),
            self::notice('Please arrive 15 minutes early and bring a valid ID'
                . (!empty($row['hmo_designated_id']) ? ', your HMO card' : '')
                . ' and any previous results or medicines you are taking.'),
            self::button($hospital['app_url'], 'View my appointments'),
            self::paragraph("Can't make the new time? "
                . ($hospital['phone'] ? 'Call us on ' . esc_html($hospital['phone']) . ' or sign in to the patient portal.' : 'Sign in to the patient portal or contact the front desk.'), true),
        ]);

        $text = "Hello {$patient},\n\n{$intro}\n\n"
            . self::textTable('APPOINTMENT', $details) . "\n"
            . "Please arrive 15 minutes early and bring a valid ID.\n\nView your appointments: {$hospital['app_url']}\n\n{$hospital['name']}\n";

        return self::send($user->user_email, $subject, $html, $text) ? 'sent' : 'failed';
    }

    /**
     * The appointment with its patient and doctor, and the patient's WordPress
     * user (null when they have no portal account or no valid email).
     *
     * @return array{0: ?array, 1: ?\WP_User}
     */
    /**
     * Payment receipt: amount and receipt number up front, what was paid for,
     * and what is still owed.
     *
     * @return string 'sent', 'no_email' or 'failed'
     */
    public static function sendReceipt($payment_id)
    {
        $receipt = BillingService::receipt($payment_id);
        if (!$receipt || !$receipt['bill']) {
            return 'failed';
        }
        $pay = $receipt['payment'];
        $bill = $receipt['bill'];
        $user = !empty($bill['patient_user_id']) ? get_userdata((int) $bill['patient_user_id']) : null;
        if (!$user || !is_email($user->user_email)) {
            return 'no_email';
        }

        $hospital = $receipt['hospital'];
        $money = [BillingService::class, 'money'];
        $when = date_i18n('j F Y, g:i A', strtotime($pay['received_at']));
        $first = strtok($bill['patient_name'], ' ') ?: $bill['patient_name'];

        $details = array_filter([
            'Receipt number' => $pay['receipt_number'],
            'Date' => $when,
            'Amount paid' => $money($pay['amount']),
            'Paid by' => $pay['method_label'] . ($pay['reference'] ? ' (' . $pay['reference'] . ')' : ''),
            'Patient' => $bill['patient_name'] . ' (#' . $bill['patient_id'] . ')',
            'Bill' => $bill['bill_number'],
            'Received by' => $pay['received_by_name'] ?: null,
        ]);
        $items = [];
        foreach ($bill['items'] as $item) {
            if ($item['status'] === 'active') {
                $items[$item['description'] . ($item['quantity'] > 1 ? ' × ' . $item['quantity'] : '')] = $money($item['amount']);
            }
        }
        $items['Total'] = $money($bill['total']);
        $items['Paid so far'] = $money($bill['paid']);
        $items['Balance'] = $bill['balance'] > 0 ? $money($bill['balance']) : 'Fully paid';

        $subject = sprintf('Payment receipt %s: %s', $pay['receipt_number'], $money($pay['amount']));
        $html = self::layout($hospital, 'Payment received', [
            self::paragraph('Hello ' . esc_html($first) . ','),
            self::paragraph('Thank you. We received your payment at ' . esc_html($hospital['name']) . '. Keep this email as your receipt.'),
            self::highlight($money($pay['amount']), '', $pay['receipt_number'] . ' · ' . $pay['method_label']),
            self::table('Receipt', $details),
            self::table('Charges on ' . $bill['bill_number'], $items),
            $bill['balance'] > 0
                ? self::notice('A balance of ' . $money($bill['balance']) . ' is still due on this bill. Please pay it at the cash desk.')
                : '',
            self::paragraph('Questions about this payment? '
                . ($hospital['phone'] ? 'Call us on ' . esc_html($hospital['phone']) . ' and quote ' . esc_html($pay['receipt_number']) . '.' : 'Ask at the cash desk and quote ' . esc_html($pay['receipt_number']) . '.'), true),
        ]);
        $text = "Hello {$first},\n\nThank you. We received your payment at {$hospital['name']}.\n\n"
            . self::textTable('RECEIPT', $details) . "\n"
            . self::textTable('CHARGES ON ' . $bill['bill_number'], $items) . "\n{$hospital['name']}\n";

        return self::send($user->user_email, $subject, $html, $text) ? 'sent' : 'failed';
    }

    private static function appointmentFor($appointment_id)
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT a.ID, a.appointment_date, a.appointment_time, a.reason, a.status,
                    p.ID AS patient_id, p.user_id AS patient_user_id, p.first_name, p.last_name, p.phone, p.gender, p.age,
                    p.marital_status, p.address, p.city, p.state, p.hmo_designated_id,
                    d.first_name AS doctor_first, d.last_name AS doctor_last, d.specialty, d.office
             FROM {$wpdb->prefix}hm_appointments a
             JOIN {$wpdb->prefix}hm_patients p ON p.ID = a.patient_id
             LEFT JOIN {$wpdb->prefix}hm_doctors d ON d.ID = a.doctor_id
             WHERE a.ID = %d",
            (int) $appointment_id
        ), ARRAY_A);
        if (!$row || empty($row['patient_user_id'])) {
            return [$row, null];
        }
        $user = get_userdata((int) $row['patient_user_id']);
        return [$row, $user && is_email($user->user_email) ? $user : null];
    }

    /** A short sample in the same design, so an administrator can check delivery. */
    public static function sendTest($to)
    {
        if (!is_email($to)) {
            return false;
        }
        $hospital = self::hospital();
        $html = self::layout($hospital, 'Test email', [
            self::paragraph('This is a test email from ' . esc_html($hospital['name']) . '.'),
            self::paragraph('If you are reading this, the site can send email. Patients get their appointment confirmations in this same design.'),
            self::table('Shown in emails', array_filter([
                'Hospital name' => $hospital['name'],
                'Phone' => $hospital['phone'] ?: '(not set)',
                'Address' => $hospital['address'] ?: '(not set)',
                'Contact email' => $hospital['email'],
            ])),
            self::button($hospital['app_url'], 'Open the app'),
        ]);
        $text = "This is a test email from {$hospital['name']}. If you are reading this, the site can send email.\n";
        return self::send($to, "Test email from {$hospital['name']}", $html, $text);
    }

    // ------------------------------------------------------------------ sending

    /**
     * Send an HTML email with a plain-text alternative. Failures are logged
     * (and kept in the hospital_manager_last_mail_error option) instead of thrown.
     */
    public static function send($to, $subject, $html, $text = '')
    {
        $set_alt = function ($phpmailer) use ($text) {
            $phpmailer->AltBody = $text;
        };
        $failed = function ($error) use ($to, $subject) {
            $message = is_wp_error($error) ? $error->get_error_message() : 'unknown error';
            error_log("Hospital Manager: email to {$to} ({$subject}) failed: {$message}");
            update_option('hospital_manager_last_mail_error', [
                'time' => current_time('mysql'), 'to' => $to, 'subject' => $subject, 'error' => $message,
            ], false);
        };
        if ($text !== '') {
            add_action('phpmailer_init', $set_alt);
        }
        add_action('wp_mail_failed', $failed);

        try {
            $sent = wp_mail($to, $subject, $html, ['Content-Type: text/html; charset=UTF-8']);
        } catch (\Throwable $e) {
            $failed(new \WP_Error('mail_exception', $e->getMessage()));
            $sent = false;
        } finally {
            remove_action('phpmailer_init', $set_alt);
            remove_action('wp_mail_failed', $failed);
        }
        return (bool) $sent;
    }

    /** Name, URLs and contact details shown in emails. */
    public static function hospital()
    {
        global $wpdb;
        $page_id = $wpdb->get_var(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish'
             AND post_content LIKE '%[hospital_manager%' ORDER BY ID ASC LIMIT 1"
        );
        $logo_id = get_theme_mod('custom_logo');
        // Settings → Hospital details; blank fields fall back to the site's
        $saved = \HospitalManager\Controllers\Api\SettingsController::saved();
        return apply_filters('hospital_manager_email_hospital', [
            'name' => $saved['name'] ?: (wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES) ?: 'Our hospital'),
            'site_url' => home_url('/'),
            'app_url' => apply_filters('hospital_manager_app_url', $page_id ? get_permalink($page_id) : home_url('/hospital-manager/')),
            'logo' => $logo_id ? wp_get_attachment_image_url($logo_id, 'medium') : '',
            'email' => $saved['email'] ?: get_option('admin_email'),
            'phone' => $saved['phone'],
            'address' => $saved['address'],
        ]);
    }

    // ------------------------------------------------------------------ template parts
    // Tables and inline styles only: that is what email clients (Gmail, Outlook) render reliably.

    private static function layout(array $h, $title, array $blocks)
    {
        $brand = self::BRAND;
        $name = esc_html($h['name']);
        $logo = $h['logo']
            ? '<img src="' . esc_url($h['logo']) . '" alt="' . $name . '" height="40" style="display:block;height:40px;max-width:200px;border:0;margin:0 auto 10px;">'
            : '';
        $contact = implode(' &middot; ', array_filter([
            $h['address'] ? esc_html(preg_replace('/\\s*\\R\\s*/', ', ', $h['address'])) : '',
            $h['phone'] ? esc_html($h['phone']) : '',
            $h['email'] ? '<a href="mailto:' . esc_attr($h['email']) . '" style="color:#6b7280;">' . esc_html($h['email']) . '</a>' : '',
        ]));

        return '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . esc_html($title) . '</title></head>'
            . '<body style="margin:0;padding:0;background:#f3f4f6;font-family:Arial,Helvetica,sans-serif;color:#111827;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f6;padding:24px 12px;"><tr><td align="center">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:10px;overflow:hidden;border:1px solid #e5e7eb;">'
            . '<tr><td style="background:' . $brand . ';padding:24px;text-align:center;color:#ffffff;">' . $logo
            . '<div style="font-size:14px;letter-spacing:0.5px;text-transform:uppercase;opacity:0.85;">' . $name . '</div>'
            . '<div style="font-size:22px;font-weight:bold;margin-top:6px;">' . esc_html($title) . '</div></td></tr>'
            . '<tr><td style="padding:24px;">' . implode('', $blocks) . '</td></tr>'
            . '<tr><td style="background:#f9fafb;padding:16px 24px;text-align:center;font-size:12px;line-height:18px;color:#6b7280;border-top:1px solid #e5e7eb;">'
            . '<strong style="color:#374151;">' . $name . '</strong><br>' . ($contact ? $contact . '<br>' : '')
            . 'This is an automated message about your care. Please don\'t reply to it.'
            . '</td></tr></table></td></tr></table></body></html>';
    }

    private static function paragraph($html, $muted = false)
    {
        return '<p style="margin:0 0 16px;font-size:15px;line-height:22px;color:' . ($muted ? '#6b7280' : '#111827') . ';">' . $html . '</p>';
    }

    /** The date and time in large type, so it can't be missed (struck through and red when cancelled). */
    private static function highlight($date, $time, $with, $cancelled = false)
    {
        $bg = $cancelled ? '#fef2f2' : '#eff6ff';
        $border = $cancelled ? '#fecaca' : '#bfdbfe';
        $dark = $cancelled ? '#7f1d1d' : '#1e3a8a';
        $main = $cancelled ? '#b91c1c' : self::BRAND;
        $strike = $cancelled ? 'text-decoration:line-through;' : '';
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 20px;background:' . $bg . ';border:1px solid ' . $border . ';border-radius:8px;">'
            . '<tr><td style="padding:16px;text-align:center;">'
            . '<div style="font-size:18px;font-weight:bold;color:' . $dark . ';' . $strike . '">' . esc_html($date) . '</div>'
            . ($time ? '<div style="font-size:28px;font-weight:bold;color:' . $main . ';margin-top:4px;' . $strike . '">' . esc_html($time) . '</div>' : '')
            . ($with ? '<div style="font-size:15px;color:' . ($cancelled ? $main : '#374151') . ';margin-top:4px;' . ($cancelled ? 'font-weight:bold;' : '') . '">' . esc_html($with) . '</div>' : '')
            . '</td></tr></table>';
    }

    private static function table($heading, array $rows)
    {
        $out = '<div style="font-size:13px;font-weight:bold;text-transform:uppercase;letter-spacing:0.5px;color:#6b7280;margin:0 0 8px;">' . esc_html($heading) . '</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 20px;border:1px solid #e5e7eb;border-radius:8px;border-collapse:separate;">';
        $i = 0;
        foreach ($rows as $label => $value) {
            $border = $i++ ? 'border-top:1px solid #f3f4f6;' : '';
            $out .= '<tr>'
                . '<td style="' . $border . 'padding:10px 12px;font-size:14px;color:#6b7280;width:40%;vertical-align:top;">' . esc_html($label) . '</td>'
                . '<td style="' . $border . 'padding:10px 12px;font-size:14px;color:#111827;font-weight:bold;vertical-align:top;">' . esc_html($value) . '</td>'
                . '</tr>';
        }
        return $out . '</table>';
    }

    private static function notice($text)
    {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 20px;"><tr>'
            . '<td style="background:#fffbeb;border-left:4px solid #f59e0b;padding:12px 14px;font-size:14px;line-height:20px;color:#78350f;">'
            . esc_html($text) . '</td></tr></table>';
    }

    private static function button($url, $label)
    {
        return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 auto 20px;"><tr>'
            . '<td style="background:' . self::BRAND . ';border-radius:6px;">'
            . '<a href="' . esc_url($url) . '" style="display:inline-block;padding:12px 24px;font-size:15px;font-weight:bold;color:#ffffff;text-decoration:none;">'
            . esc_html($label) . '</a></td></tr></table>';
    }

    private static function textTable($heading, array $rows)
    {
        $out = $heading . "\n";
        foreach ($rows as $label => $value) {
            $out .= "  {$label}: {$value}\n";
        }
        return $out;
    }
}
