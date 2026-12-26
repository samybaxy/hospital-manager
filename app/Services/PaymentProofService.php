<?php
/**
 * Proof of payment: photos (or PDFs) of POS slips, transfer receipts and HMO
 * authorisations, attached to a payment by the cashier, from a file or straight
 * from a phone's camera.
 *
 * Files are private: they live outside the media library, in
 * uploads/hospital-manager-private/payment-proofs/, with random names and a
 * deny-all .htaccess, and are only served through the Billing API
 * (GET /billing/proofs/{id}) to users who may bill.
 */

namespace HospitalManager\Services;

class PaymentProofService
{
    const MAX_BYTES = 10 * 1024 * 1024;
    const MAX_PER_PAYMENT = 5;
    const MIMES = [
        'jpg|jpeg|jpe' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'pdf' => 'application/pdf',
    ];

    /**
     * Normalise $_FILES-style input (one file, or name[] arrays) into a list.
     */
    public static function filesFrom($files)
    {
        if (!$files || !is_array($files)) {
            return [];
        }
        if (isset($files['tmp_name']) && is_array($files['tmp_name'])) {
            $list = [];
            foreach ($files['tmp_name'] as $i => $tmp) {
                $list[] = [
                    'name' => $files['name'][$i] ?? 'proof',
                    'type' => $files['type'][$i] ?? '',
                    'tmp_name' => $tmp,
                    'error' => $files['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                    'size' => $files['size'][$i] ?? 0,
                ];
            }
            return array_values(array_filter($list, function ($f) { return $f['error'] !== UPLOAD_ERR_NO_FILE; }));
        }
        if (isset($files['tmp_name'])) {
            return ($files['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE ? [] : [$files];
        }
        $list = [];
        foreach ($files as $file) {
            $list = array_merge($list, self::filesFrom($file));
        }
        return $list;
    }

    /** @return array|string the checked file (with its real mime type), or what's wrong */
    public static function check(array $file)
    {
        $name = sanitize_file_name((string) ($file['name'] ?? 'proof'));
        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            return in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? "\"{$name}\" is too large."
                : "\"{$name}\" did not upload. Please try again.";
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if (!$tmp || !file_exists($tmp) || !(is_uploaded_file($tmp) || apply_filters('hospital_manager_allow_local_proof_file', false, $tmp))) {
            return "\"{$name}\" did not upload. Please try again.";
        }
        $size = (int) filesize($tmp);
        if ($size <= 0 || $size > self::MAX_BYTES) {
            return "\"{$name}\" must be smaller than 10 MB.";
        }
        $type = wp_check_filetype_and_ext($tmp, $name, self::MIMES);
        $mime = $type['type'] ?: '';
        if (!$mime) {
            return "\"{$name}\" isn't a photo (JPG, PNG, WebP) or PDF.";
        }
        if ($mime === 'application/pdf') {
            $head = (string) file_get_contents($tmp, false, null, 0, 5);
            if ($head !== '%PDF-') {
                return "\"{$name}\" isn't a valid PDF.";
            }
        } elseif (!@getimagesize($tmp)) {
            return "\"{$name}\" isn't a valid image.";
        }
        return ['name' => $name, 'tmp_name' => $tmp, 'mime' => $mime, 'size' => $size, 'ext' => $type['ext']];
    }

    /** Save a checked file against a payment. @return array|string the proof, or what went wrong */
    public static function store($payment_id, array $checked)
    {
        global $wpdb;
        $count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hm_payment_proofs WHERE payment_id = %d", (int) $payment_id
        ));
        if ($count >= self::MAX_PER_PAYMENT) {
            return 'A payment can have at most ' . self::MAX_PER_PAYMENT . ' proof files.';
        }
        $sub = current_time('Y/m');
        $dir = self::dir() . '/' . $sub;
        if (!wp_mkdir_p($dir)) {
            return 'The proof could not be saved (storage folder not writable).';
        }
        $file = wp_generate_password(32, false) . '.' . $checked['ext'];
        $path = $dir . '/' . $file;
        $moved = is_uploaded_file($checked['tmp_name']) ? @move_uploaded_file($checked['tmp_name'], $path) : @copy($checked['tmp_name'], $path);
        if (!$moved) {
            return 'The proof could not be saved.';
        }
        @chmod($path, 0640);
        $wpdb->insert($wpdb->prefix . 'hm_payment_proofs', [
            'payment_id' => (int) $payment_id,
            'file_path' => $sub . '/' . $file,
            'original_name' => mb_substr($checked['name'], 0, 190),
            'mime_type' => $checked['mime'],
            'file_size' => $checked['size'],
            'uploaded_by' => get_current_user_id(),
            'created_at' => current_time('mysql'),
        ]);
        $id = (int) $wpdb->insert_id;
        AuditLogger::log('add_payment_proof', 'payment', (int) $payment_id, ['proof_id' => $id, 'file' => $checked['name']]);
        return self::proof($id);
    }

    public static function forPayment($payment_id)
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}hm_payment_proofs WHERE payment_id = %d ORDER BY ID", (int) $payment_id
        ), ARRAY_A) ?: [];
        return array_map([self::class, 'shape'], $rows);
    }

    public static function countFor($payment_id)
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hm_payment_proofs WHERE payment_id = %d", (int) $payment_id
        ));
    }

    public static function proof($proof_id)
    {
        $row = self::row($proof_id);
        return $row ? self::shape($row) : null;
    }

    /** The file as base64, for the app to show (img data URL) or open (PDF). */
    public static function content($proof_id)
    {
        $row = self::row($proof_id);
        if (!$row) {
            return null;
        }
        $path = self::dir() . '/' . $row['file_path'];
        if (!is_readable($path)) {
            return null;
        }
        return array_merge(self::shape($row), ['data' => base64_encode((string) file_get_contents($path))]);
    }

    /**
     * Remove a proof: whoever attached it, on the same day, or an administrator.
     * @return true|string
     */
    public static function delete($proof_id)
    {
        global $wpdb;
        $row = self::row($proof_id);
        if (!$row) {
            return 'Proof not found.';
        }
        $user = wp_get_current_user();
        $is_admin = in_array('administrator', (array) $user->roles, true);
        $own_today = (int) $row['uploaded_by'] === (int) $user->ID && substr($row['created_at'], 0, 10) === current_time('Y-m-d');
        if (!$is_admin && !$own_today) {
            return 'Only an administrator can remove this proof (it was attached by someone else or on an earlier day).';
        }
        $wpdb->delete($wpdb->prefix . 'hm_payment_proofs', ['ID' => (int) $proof_id]);
        @unlink(self::dir() . '/' . $row['file_path']);
        AuditLogger::log('remove_payment_proof', 'payment', (int) $row['payment_id'], ['proof_id' => (int) $proof_id, 'file' => $row['original_name']]);
        return true;
    }

    /** The private folder, created with a deny-all .htaccess and an empty index. */
    public static function dir()
    {
        $base = trailingslashit(wp_upload_dir()['basedir']) . 'hospital-manager-private';
        $dir = $base . '/payment-proofs';
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        if (!file_exists($base . '/.htaccess')) {
            @file_put_contents($base . '/.htaccess', "# Hospital Manager: private files, served only through the app\n"
                . "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        }
        if (!file_exists($base . '/index.php')) {
            @file_put_contents($base . '/index.php', "<?php // Silence is golden.\n");
        }
        return $dir;
    }

    private static function row($proof_id)
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}hm_payment_proofs WHERE ID = %d", (int) $proof_id
        ), ARRAY_A);
    }

    private static function shape(array $r)
    {
        $by = get_userdata((int) $r['uploaded_by']);
        return [
            'id' => (int) $r['ID'],
            'payment_id' => (int) $r['payment_id'],
            'name' => $r['original_name'],
            'mime_type' => $r['mime_type'],
            'size' => (int) $r['file_size'],
            'is_image' => strpos($r['mime_type'], 'image/') === 0,
            'uploaded_by' => (int) $r['uploaded_by'],
            'uploaded_by_name' => $by ? $by->display_name : '',
            'created_at' => $r['created_at'],
        ];
    }
}
