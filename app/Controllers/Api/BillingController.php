<?php

namespace HospitalManager\Controllers\Api;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use HospitalManager\Services\AccessPolicy;
use HospitalManager\Services\BillingService;
use HospitalManager\Services\MailService;
use HospitalManager\Services\PaymentProofService;

/**
 * The cash desk: bills, payments, receipts and today's takings (cashiers and
 * administrators), and fees & lab prices (administrators, under Settings).
 */
class BillingController
{
    const NS = 'hospital-manager/v1';

    public function register_routes()
    {
        $bill = [__CLASS__, 'can_bill'];
        $id = '(?P<id>\d+)';

        register_rest_route(self::NS, '/billing/summary', [
            'methods' => WP_REST_Server::READABLE, 'callback' => [$this, 'summary'], 'permission_callback' => $bill,
        ]);
        register_rest_route(self::NS, '/billing/bills', [
            ['methods' => WP_REST_Server::READABLE, 'callback' => [$this, 'list_bills'], 'permission_callback' => $bill],
            ['methods' => WP_REST_Server::CREATABLE, 'callback' => [$this, 'create_bill'], 'permission_callback' => $bill],
        ]);
        register_rest_route(self::NS, "/billing/bills/{$id}", [
            'methods' => WP_REST_Server::READABLE, 'callback' => [$this, 'get_bill'], 'permission_callback' => $bill,
        ]);
        register_rest_route(self::NS, "/billing/bills/{$id}/items", [
            'methods' => WP_REST_Server::CREATABLE, 'callback' => [$this, 'add_item'], 'permission_callback' => $bill,
        ]);
        register_rest_route(self::NS, "/billing/bills/{$id}/items/(?P<item>\d+)", [
            'methods' => WP_REST_Server::DELETABLE, 'callback' => [$this, 'void_item'], 'permission_callback' => $bill,
        ]);
        register_rest_route(self::NS, "/billing/bills/{$id}/payments", [
            'methods' => WP_REST_Server::CREATABLE, 'callback' => [$this, 'pay'], 'permission_callback' => $bill,
        ]);
        register_rest_route(self::NS, '/billing/payments', [
            'methods' => WP_REST_Server::READABLE, 'callback' => [$this, 'list_payments'], 'permission_callback' => $bill,
        ]);
        register_rest_route(self::NS, "/billing/payments/{$id}", [
            'methods' => WP_REST_Server::READABLE, 'callback' => [$this, 'receipt'], 'permission_callback' => $bill,
        ]);
        register_rest_route(self::NS, "/billing/payments/{$id}/void", [
            'methods' => WP_REST_Server::CREATABLE, 'callback' => [$this, 'void_payment'], 'permission_callback' => [__CLASS__, 'can_void'],
        ]);
        register_rest_route(self::NS, "/billing/payments/{$id}/proofs", [
            'methods' => WP_REST_Server::CREATABLE, 'callback' => [$this, 'add_proofs'], 'permission_callback' => $bill,
        ]);
        register_rest_route(self::NS, "/billing/proofs/{$id}", [
            ['methods' => WP_REST_Server::READABLE, 'callback' => [$this, 'get_proof'], 'permission_callback' => $bill],
            ['methods' => WP_REST_Server::DELETABLE, 'callback' => [$this, 'delete_proof'], 'permission_callback' => $bill],
        ]);
        // Check a receipt number (ours, or a POS / transfer / HMO number on a payment)
        register_rest_route(self::NS, '/billing/verify', [
            'methods' => WP_REST_Server::READABLE, 'callback' => [$this, 'verify'], 'permission_callback' => $bill,
        ]);
        register_rest_route(self::NS, '/billing/patients', [
            'methods' => WP_REST_Server::READABLE, 'callback' => [$this, 'patients'], 'permission_callback' => $bill,
        ]);
        // Fees and lab prices: everyone who bills reads them (charge picker); administrators change them
        register_rest_route(self::NS, '/billing/prices', [
            ['methods' => WP_REST_Server::READABLE, 'callback' => [$this, 'prices'], 'permission_callback' => [__CLASS__, 'can_read_prices']],
            ['methods' => WP_REST_Server::EDITABLE, 'callback' => [$this, 'save_prices'], 'permission_callback' => [SettingsController::class, 'can_manage']],
        ]);
    }

    public static function can_bill()
    {
        return AccessPolicy::canBill(wp_get_current_user());
    }

    public static function can_void()
    {
        $user = wp_get_current_user();
        return $user && $user->ID && (in_array('administrator', (array) $user->roles, true) || !empty($user->caps['void_payments']));
    }

    public static function can_read_prices()
    {
        return self::can_bill() || SettingsController::can_manage();
    }

    public function summary()
    {
        return new WP_REST_Response(BillingService::summary(), 200);
    }

    public function list_bills(WP_REST_Request $r)
    {
        $date = function ($v) {
            return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
        };
        return new WP_REST_Response(BillingService::listBills([
            'status' => sanitize_key((string) ($r->get_param('status') ?: 'outstanding')),
            'search' => sanitize_text_field((string) $r->get_param('search')),
            'settled_on' => $date($r->get_param('settled_on')),
            'from' => $date($r->get_param('from')),
            'to' => $date($r->get_param('to')),
            'page' => (int) $r->get_param('page'),
            'per_page' => (int) ($r->get_param('per_page') ?: 25),
        ]), 200);
    }

    public function get_bill(WP_REST_Request $r)
    {
        $bill = BillingService::bill((int) $r['id']);
        return $bill ? new WP_REST_Response($bill, 200) : $this->error('Bill not found.', 404);
    }

    /** New bill for a patient, with the charges entered at the desk. */
    public function create_bill(WP_REST_Request $r)
    {
        global $wpdb;
        $patient_id = (int) $r->get_param('patient_id');
        if (!$patient_id || !$wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->prefix}hm_patients WHERE ID = %d", $patient_id))) {
            return $this->error('Choose a registered patient.', 400);
        }
        $items = (array) $r->get_param('items');
        $clean = [];
        foreach ($items as $item) {
            $checked = $this->checkItem((array) $item);
            if (is_string($checked)) {
                return $this->error($checked, 400);
            }
            $clean[] = $checked;
        }
        if (!$clean) {
            return $this->error('Add at least one charge.', 400);
        }
        $bill_id = BillingService::openBillFor($patient_id, sanitize_textarea_field((string) $r->get_param('notes')) ?: null);
        foreach ($clean as $item) {
            BillingService::addItem($bill_id, $item['type'], $item['reference_id'], $item['description'], $item['quantity'], $item['unit_price']);
        }
        \HospitalManager\Services\AuditLogger::log('create_bill', 'bill', $bill_id, ['patient_id' => $patient_id, 'items' => count($clean)]);
        return new WP_REST_Response(BillingService::bill($bill_id), 201);
    }

    public function add_item(WP_REST_Request $r)
    {
        $bill = BillingService::billRow((int) $r['id']);
        if (!$bill) {
            return $this->error('Bill not found.', 404);
        }
        $item = $this->checkItem($r->get_params());
        if (is_string($item)) {
            return $this->error($item, 400);
        }
        BillingService::addItem($bill->ID, $item['type'], $item['reference_id'], $item['description'], $item['quantity'], $item['unit_price']);
        \HospitalManager\Services\AuditLogger::log('add_bill_item', 'bill', (int) $bill->ID, [
            'description' => $item['description'], 'amount' => $item['quantity'] * $item['unit_price'],
        ]);
        return new WP_REST_Response(BillingService::bill($bill->ID), 201);
    }

    public function void_item(WP_REST_Request $r)
    {
        global $wpdb;
        $belongs = $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->prefix}hm_bill_items WHERE ID = %d AND bill_id = %d", (int) $r['item'], (int) $r['id']
        ));
        if (!$belongs) {
            return $this->error('Charge not found on this bill.', 404);
        }
        $result = BillingService::voidItem((int) $r['item'], sanitize_text_field((string) $r->get_param('reason')));
        if ($result !== true) {
            return $this->error($result, 409);
        }
        return new WP_REST_Response(BillingService::bill((int) $r['id']), 200);
    }

    /**
     * Take a payment. JSON, or multipart with proof photos/PDFs in "proofs[]" (a POS
     * slip, transfer receipt or HMO authorisation, from a file or the phone camera).
     * Non-cash payments need the slip's number or a proof; a number can't be reused.
     */
    public function pay(WP_REST_Request $r)
    {
        $checked = [];
        foreach (PaymentProofService::filesFrom($r->get_file_params()['proofs'] ?? null) as $file) {
            $result = PaymentProofService::check($file);
            if (is_string($result)) {
                return $this->error($result, 400);
            }
            $checked[] = $result;
        }
        if (count($checked) > PaymentProofService::MAX_PER_PAYMENT) {
            return $this->error('Attach at most ' . PaymentProofService::MAX_PER_PAYMENT . ' proof files.', 400);
        }
        $payment = BillingService::recordPayment(
            (int) $r['id'],
            $r->get_param('amount'),
            sanitize_key((string) $r->get_param('method')),
            (string) $r->get_param('reference'),
            (string) $r->get_param('notes'),
            (bool) $checked
        );
        if (is_string($payment)) {
            return $this->error($payment, $payment === 'Bill not found.' ? 404 : 400);
        }
        $proof_errors = [];
        foreach ($checked as $file) {
            $stored = PaymentProofService::store($payment['id'], $file);
            if (is_string($stored)) {
                $proof_errors[] = $stored;
            }
        }
        $payment['proofs'] = PaymentProofService::forPayment($payment['id']);
        $payment['proof_count'] = count($payment['proofs']);
        $email = $r->get_param('email_receipt') === false || $r->get_param('email_receipt') === 'false'
            ? 'skipped'
            : MailService::sendReceipt($payment['id']);
        return new WP_REST_Response([
            'payment' => $payment,
            'bill' => BillingService::bill((int) $r['id']),
            'patient_email' => $email,
            'proof_errors' => $proof_errors,
        ], 201);
    }

    /** Attach proof to a payment afterwards (e.g. the transfer alert came later). */
    public function add_proofs(WP_REST_Request $r)
    {
        $payment = BillingService::payment((int) $r['id']);
        if (!$payment) {
            return $this->error('Payment not found.', 404);
        }
        if ($payment['status'] !== 'valid') {
            return $this->error('This payment was voided.', 409);
        }
        $files = PaymentProofService::filesFrom($r->get_file_params()['proofs'] ?? ($r->get_file_params()['proof'] ?? null));
        if (!$files) {
            return $this->error('Choose a photo or PDF of the receipt.', 400);
        }
        $checked = [];
        foreach ($files as $file) {
            $result = PaymentProofService::check($file);
            if (is_string($result)) {
                return $this->error($result, 400);
            }
            $checked[] = $result;
        }
        foreach ($checked as $file) {
            $stored = PaymentProofService::store($payment['id'], $file);
            if (is_string($stored)) {
                return $this->error($stored, 400);
            }
        }
        return new WP_REST_Response(['proofs' => PaymentProofService::forPayment($payment['id'])], 201);
    }

    public function get_proof(WP_REST_Request $r)
    {
        $proof = PaymentProofService::content((int) $r['id']);
        return $proof ? new WP_REST_Response($proof, 200) : $this->error('Proof not found.', 404);
    }

    public function delete_proof(WP_REST_Request $r)
    {
        $proof = PaymentProofService::proof((int) $r['id']);
        if (!$proof) {
            return $this->error('Proof not found.', 404);
        }
        $result = PaymentProofService::delete((int) $r['id']);
        if ($result !== true) {
            return $this->error($result, 403);
        }
        return new WP_REST_Response(['proofs' => PaymentProofService::forPayment($proof['payment_id'])], 200);
    }

    public function verify(WP_REST_Request $r)
    {
        $number = (string) $r->get_param('number');
        if (trim($number) === '') {
            return $this->error('Enter a receipt number.', 400);
        }
        return new WP_REST_Response(['number' => BillingService::normaliseReference($number), 'matches' => BillingService::findReceipts($number)], 200);
    }

    public function list_payments(WP_REST_Request $r)
    {
        $date = (string) $r->get_param('date');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = current_time('Y-m-d');
        }
        return new WP_REST_Response(BillingService::listPayments($date), 200);
    }

    public function receipt(WP_REST_Request $r)
    {
        $receipt = BillingService::receipt((int) $r['id']);
        return $receipt ? new WP_REST_Response($receipt, 200) : $this->error('Receipt not found.', 404);
    }

    public function void_payment(WP_REST_Request $r)
    {
        $result = BillingService::voidPayment((int) $r['id'], (string) $r->get_param('reason'));
        if ($result !== true) {
            return $this->error($result, 400);
        }
        $payment = BillingService::payment((int) $r['id']);
        return new WP_REST_Response(['payment' => $payment, 'bill' => BillingService::bill($payment['bill_id'])], 200);
    }

    public function patients(WP_REST_Request $r)
    {
        return new WP_REST_Response(BillingService::searchPatients(sanitize_text_field((string) $r->get_param('search'))), 200);
    }

    public function prices()
    {
        return new WP_REST_Response([
            'fees' => BillingService::fees(),
            'lab_tests' => BillingService::labPrices(),
            'methods' => BillingService::METHODS,
        ], 200);
    }

    public function save_prices(WP_REST_Request $r)
    {
        $fees = (array) $r->get_param('fees');
        foreach ($fees as $key => $value) {
            if ($value !== '' && $value !== null && (!is_numeric($value) || $value < 0)) {
                return $this->error('Fees must be amounts of 0 or more.', 400);
            }
        }
        foreach ((array) $r->get_param('lab_tests') as $test) {
            if (!isset($test['price']) || !is_numeric($test['price']) || $test['price'] < 0) {
                return $this->error('Lab prices must be amounts of 0 or more.', 400);
            }
        }
        BillingService::saveFees($fees);
        BillingService::saveLabPrices((array) $r->get_param('lab_tests'));
        \HospitalManager\Services\AuditLogger::log('update_prices', 'settings', 0, ['fees' => BillingService::fees()]);
        return $this->prices();
    }

    /** @return array|string a clean charge, or what's wrong with it */
    private function checkItem(array $item)
    {
        global $wpdb;
        $type = sanitize_key((string) ($item['item_type'] ?? 'other'));
        $type = in_array($type, BillingService::ITEM_TYPES, true) ? $type : 'other';
        $reference_id = null;
        $description = trim(sanitize_text_field((string) ($item['description'] ?? '')));
        $quantity = (int) ($item['quantity'] ?? 1);
        $price = $item['unit_price'] ?? null;

        // A lab test picked from the catalogue: its catalogue name and price
        if (!empty($item['lab_test_id'])) {
            $test = $wpdb->get_row($wpdb->prepare(
                "SELECT name, cost FROM {$wpdb->prefix}hm_lab_test_definitions WHERE ID = %d", (int) $item['lab_test_id']
            ));
            if (!$test) {
                return 'That lab test was not found.';
            }
            $type = 'lab';
            $description = $description ?: 'Lab test: ' . $test->name;
            $price = $price === null || $price === '' ? (float) $test->cost : $price;
        }
        if ($type === 'lab' && empty($item['lab_test_id'])) {
            $type = 'other';
        }
        if (in_array($type, ['consultation', 'registration'], true)) {
            $type = 'other'; // automatic charges carry a reference; hand-entered ones don't
        }
        if ($description === '') {
            return 'Describe the charge.';
        }
        if ($quantity < 1 || $quantity > 1000) {
            return 'Quantity must be between 1 and 1000.';
        }
        if (!is_numeric($price) || (float) $price <= 0) {
            return 'Enter a price above 0 for "' . $description . '".';
        }
        return ['type' => $type, 'reference_id' => $reference_id, 'description' => $description, 'quantity' => $quantity, 'unit_price' => (float) $price];
    }

    private function error($message, $status)
    {
        return new WP_Error('billing_error', $message, ['status' => $status]);
    }
}
