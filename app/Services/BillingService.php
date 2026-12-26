<?php
/**
 * Billing: the cashier's bills, payments and receipts.
 *
 * A bill groups one patient's charges for a day. Charges are added automatically
 * (consultation when an appointment is booked, lab tests when a doctor requests
 * them, the registration fee when the OPD registers a patient) and by hand at the
 * cash desk. Cancelling the appointment or lab request voids its unpaid charge.
 *
 * bill.total and bill.paid are recomputed from active items and valid payments
 * by recalc() after every change, and bill.status follows from them:
 *   unpaid, part_paid, paid, or void (nothing left to charge and nothing paid).
 *
 * Amounts are in the hospital's currency (Naira); fees and lab prices are set
 * by an administrator under Settings → Fees & prices.
 */

namespace HospitalManager\Services;

class BillingService
{
    const FEES_OPTION = 'hospital_manager_fees';
    const FEES = ['consultation_fee' => 0, 'registration_fee' => 0];

    /** What the payment's reference number is, by method. */
    const REFERENCE_LABELS = [
        'cash' => 'hospital receipt number',
        'pos' => 'POS slip number',
        'transfer' => 'transfer transaction number',
        'hmo' => 'HMO reference',
    ];

    const METHODS = ['cash' => 'Cash', 'pos' => 'POS / card', 'transfer' => 'Bank transfer', 'hmo' => 'HMO cover'];
    const ITEM_TYPES = ['consultation', 'lab', 'registration', 'other'];
    const OUTSTANDING = ['unpaid', 'part_paid'];

    // ------------------------------------------------------------------ fees & prices

    public static function fees()
    {
        $saved = get_option(self::FEES_OPTION, []);
        $fees = [];
        foreach (self::FEES as $key => $default) {
            $fees[$key] = isset($saved[$key]) ? round((float) $saved[$key], 2) : $default;
        }
        return $fees;
    }

    public static function saveFees(array $data)
    {
        $fees = self::fees();
        foreach (self::FEES as $key => $_) {
            if (array_key_exists($key, $data)) {
                $fees[$key] = max(0, round((float) $data[$key], 2));
            }
        }
        update_option(self::FEES_OPTION, $fees, false);
        return $fees;
    }

    /** Active lab tests with their prices, for Settings and the add-charge picker. */
    public static function labPrices()
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT ID, code, name, cost FROM {$wpdb->prefix}hm_lab_test_definitions
             WHERE status = 'active' ORDER BY name",
            ARRAY_A
        ) ?: [];
        return array_map(function ($r) {
            return ['id' => (int) $r['ID'], 'code' => $r['code'], 'name' => $r['name'], 'price' => round((float) $r['cost'], 2)];
        }, $rows);
    }

    /** @param array $prices [{id, price}] */
    public static function saveLabPrices(array $prices)
    {
        global $wpdb;
        $updated = 0;
        foreach ($prices as $p) {
            $id = (int) ($p['id'] ?? 0);
            if ($id && isset($p['price']) && is_numeric($p['price'])) {
                $updated += (int) $wpdb->update(
                    $wpdb->prefix . 'hm_lab_test_definitions',
                    ['cost' => max(0, round((float) $p['price'], 2))],
                    ['ID' => $id]
                );
            }
        }
        return $updated;
    }

    /** Price of a requested test (lab requests store the test's name, or its code). */
    public static function labPrice($test_type)
    {
        global $wpdb;
        return round((float) $wpdb->get_var($wpdb->prepare(
            "SELECT cost FROM {$wpdb->prefix}hm_lab_test_definitions WHERE name = %s OR code = %s ORDER BY status = 'active' DESC LIMIT 1",
            $test_type, $test_type
        )), 2);
    }

    // ------------------------------------------------------------------ automatic charges

    /** Consultation fee for an appointment (once). Returns the item ID or null. */
    public static function chargeAppointment($appointment_id)
    {
        global $wpdb;
        $fee = self::fees()['consultation_fee'];
        if ($fee <= 0 || self::activeItem('consultation', $appointment_id)) {
            return null;
        }
        $a = $wpdb->get_row($wpdb->prepare(
            "SELECT a.patient_id, a.appointment_date, d.first_name, d.last_name
             FROM {$wpdb->prefix}hm_appointments a LEFT JOIN {$wpdb->prefix}hm_doctors d ON d.ID = a.doctor_id
             WHERE a.ID = %d", (int) $appointment_id
        ));
        if (!$a) {
            return null;
        }
        $doctor = trim($a->first_name . ' ' . $a->last_name);
        $desc = 'Consultation' . ($doctor ? " — Dr {$doctor}" : '') . ' (' . mysql2date('j M Y', $a->appointment_date) . ')';
        $bill_id = self::openBillFor((int) $a->patient_id);
        $item = self::addItem($bill_id, 'consultation', (int) $appointment_id, $desc, 1, $fee);

        if ($a->appointment_date === current_time('Y-m-d')) {
            self::notifyCashiers($bill_id, 'Consultation to pay', $desc);
        }
        return $item;
    }

    /** Lab test prices for new requests (one charge per request). Returns item IDs. */
    public static function chargeLabRequests($lab_ids)
    {
        global $wpdb;
        $items = [];
        $bill_id = null;
        $names = [];
        foreach ((array) $lab_ids as $lab_id) {
            $lab = $wpdb->get_row($wpdb->prepare(
                "SELECT ID, patient_id, test_type FROM {$wpdb->prefix}hm_lab_investigations WHERE ID = %d", (int) $lab_id
            ));
            if (!$lab || self::activeItem('lab', $lab->ID)) {
                continue;
            }
            $price = self::labPrice($lab->test_type);
            if ($price <= 0) {
                continue;
            }
            $bill_id = $bill_id ?: self::openBillFor((int) $lab->patient_id);
            $items[] = self::addItem($bill_id, 'lab', (int) $lab->ID, 'Lab test: ' . $lab->test_type, 1, $price);
            $names[] = $lab->test_type;
        }
        if ($bill_id) {
            self::notifyCashiers($bill_id, 'Lab tests to pay', implode(', ', $names));
        }
        return $items;
    }

    /** Registration (card) fee for a newly registered patient. */
    public static function chargeRegistration($patient_id)
    {
        $fee = self::fees()['registration_fee'];
        if ($fee <= 0 || self::activeItem('registration', $patient_id)) {
            return null;
        }
        $bill_id = self::openBillFor((int) $patient_id);
        $item = self::addItem($bill_id, 'registration', (int) $patient_id, 'Registration (patient card)', 1, $fee);
        self::notifyCashiers($bill_id, 'Registration fee to pay', 'Registration (patient card)');
        return $item;
    }

    /**
     * The appointment or lab request was cancelled: void its charge if that leaves
     * the bill covering what was already paid. A paid charge stays (it needs a refund).
     */
    public static function voidChargeFor($item_type, $reference_id, $reason = '')
    {
        $item = self::activeItem($item_type, $reference_id);
        if (!$item) {
            return false;
        }
        $result = self::voidItem((int) $item->ID, $reason ?: ucfirst($item_type) . ' cancelled');
        return $result === true;
    }

    // ------------------------------------------------------------------ bills & items

    /** Today's open bill for the patient, or a new one. */
    /** Today's unpaid or part-paid bill for the patient, without creating one. */
    public static function todaysOpenBillId($patient_id)
    {
        global $wpdb;
        $id = $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->prefix}hm_bills WHERE patient_id = %d AND status IN ('unpaid','part_paid') AND DATE(created_at) = %s
             ORDER BY ID DESC LIMIT 1",
            (int) $patient_id, current_time('Y-m-d')
        ));
        return $id ? (int) $id : null;
    }

    public static function openBillFor($patient_id, $notes = null)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'hm_bills';
        $id = $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$table} WHERE patient_id = %d AND status IN ('unpaid','part_paid','void') AND DATE(created_at) = %s
             ORDER BY ID DESC LIMIT 1",
            (int) $patient_id, current_time('Y-m-d')
        ));
        if ($id) {
            return (int) $id;
        }
        $now = current_time('mysql');
        $wpdb->insert($table, [
            'bill_number' => 'TMP-' . wp_generate_password(12, false),
            'patient_id' => (int) $patient_id,
            'status' => 'unpaid',
            'notes' => $notes,
            'created_by' => get_current_user_id(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $id = (int) $wpdb->insert_id;
        $wpdb->update($table, ['bill_number' => sprintf('INV-%06d', $id)], ['ID' => $id]);
        return $id;
    }

    public static function addItem($bill_id, $type, $reference_id, $description, $quantity, $unit_price)
    {
        global $wpdb;
        $quantity = max(1, (int) $quantity);
        $unit_price = max(0, round((float) $unit_price, 2));
        $wpdb->insert($wpdb->prefix . 'hm_bill_items', [
            'bill_id' => (int) $bill_id,
            'item_type' => in_array($type, self::ITEM_TYPES, true) ? $type : 'other',
            'reference_id' => $reference_id ? (int) $reference_id : null,
            'description' => mb_substr(sanitize_text_field($description), 0, 255),
            'quantity' => $quantity,
            'unit_price' => $unit_price,
            'amount' => round($quantity * $unit_price, 2),
            'status' => 'active',
            'created_by' => get_current_user_id(),
            'created_at' => current_time('mysql'),
        ]);
        $item_id = (int) $wpdb->insert_id;
        self::recalc($bill_id);
        return $item_id;
    }

    /** @return true|string true, or why the item can't be removed */
    public static function voidItem($item_id, $reason = '')
    {
        global $wpdb;
        $item = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}hm_bill_items WHERE ID = %d", (int) $item_id));
        if (!$item || $item->status !== 'active') {
            return 'That charge was not found or was already removed.';
        }
        $bill = self::billRow($item->bill_id);
        if ($bill && round((float) $bill->total - (float) $item->amount, 2) < round((float) $bill->paid, 2)) {
            return 'This charge has been paid. Void the payment first (administrators) or issue a refund.';
        }
        $wpdb->update($wpdb->prefix . 'hm_bill_items', ['status' => 'void'], ['ID' => (int) $item_id]);
        self::recalc($item->bill_id);
        AuditLogger::log('void_bill_item', 'bill', (int) $item->bill_id, [
            'item_id' => (int) $item_id,
            'description' => $item->description,
            'amount' => (float) $item->amount,
            'reason' => $reason ?: null,
        ]);
        return true;
    }

    /** Recompute total, paid and status from the items and payments. */
    public static function recalc($bill_id)
    {
        global $wpdb;
        $total = (float) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM {$wpdb->prefix}hm_bill_items WHERE bill_id = %d AND status = 'active'", (int) $bill_id
        ));
        $paid = (float) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM {$wpdb->prefix}hm_payments WHERE bill_id = %d AND status = 'valid'", (int) $bill_id
        ));
        $total = round($total, 2);
        $paid = round($paid, 2);
        if ($total <= 0 && $paid <= 0) {
            $status = 'void';
        } elseif ($paid >= $total) {
            $status = 'paid';
        } elseif ($paid > 0) {
            $status = 'part_paid';
        } else {
            $status = 'unpaid';
        }
        $wpdb->update($wpdb->prefix . 'hm_bills', [
            'total' => $total, 'paid' => $paid, 'status' => $status, 'updated_at' => current_time('mysql'),
        ], ['ID' => (int) $bill_id]);
        return $status;
    }

    // ------------------------------------------------------------------ payments

    /**
     * @return array|string the payment row, or why it was refused
     */
    public static function recordPayment($bill_id, $amount, $method, $reference = '', $notes = '', $has_proof = false)
    {
        global $wpdb;
        $bill = self::billRow($bill_id);
        if (!$bill) {
            return 'Bill not found.';
        }
        if (!isset(self::METHODS[$method])) {
            return 'Choose how the patient paid.';
        }
        $amount = round((float) $amount, 2);
        $balance = round((float) $bill->total - (float) $bill->paid, 2);
        if ($amount <= 0) {
            return 'Enter the amount received.';
        }
        if ($balance <= 0) {
            return 'This bill is already fully paid.';
        }
        if ($amount > $balance) {
            return 'The amount is more than the balance of ' . self::money($balance) . '.';
        }
        $reference = self::normaliseReference($reference);
        // Cash: the number on the hospital's own receipt. POS and transfer: the slip's
        // number or a photo of it. HMO cover is simply recorded.
        if ($method === 'cash' && $reference === '') {
            return 'Enter the number on the hospital receipt given to the patient.';
        }
        if (in_array($method, ['pos', 'transfer'], true) && $reference === '' && !$has_proof) {
            return 'Enter the receipt or transaction number from the ' . ($method === 'pos' ? 'POS slip' : 'transfer receipt') . ', or attach a photo of it.';
        }
        if ($reference !== '' && ($used = self::referenceUsed($method, $reference))) {
            return sprintf(
                'That %s (%s) was already recorded on %s for %s on %s. Check it: each number can only be used once.',
                self::REFERENCE_LABELS[$method], $reference, $used->receipt_number,
                trim($used->first_name . ' ' . $used->last_name), mysql2date('j M Y', $used->received_at)
            );
        }

        $table = $wpdb->prefix . 'hm_payments';
        $wpdb->insert($table, [
            'receipt_number' => 'TMP-' . wp_generate_password(12, false),
            'bill_id' => (int) $bill->ID,
            'patient_id' => (int) $bill->patient_id,
            'amount' => $amount,
            'method' => $method,
            'reference' => $reference !== '' ? $reference : null,
            'notes' => sanitize_textarea_field((string) $notes) ?: null,
            'status' => 'valid',
            'received_by' => get_current_user_id(),
            'received_at' => current_time('mysql'),
        ]);
        $id = (int) $wpdb->insert_id;
        if (!$id) {
            return 'The payment could not be saved.';
        }
        $wpdb->update($table, ['receipt_number' => sprintf('RCT-%06d', $id)], ['ID' => $id]);
        $before = $bill->status;
        $status = self::recalc($bill->ID);

        AuditLogger::log('record_payment', 'bill', (int) $bill->ID, [
            'payment_id' => $id,
            'patient_id' => (int) $bill->patient_id,
            'amount' => $amount,
            'method' => $method,
            'bill_status' => $status,
        ]);

        if ($status === 'paid' && $before !== 'paid') {
            self::notifyLabOfPayment((int) $bill->ID);
        }
        return self::payment($id);
    }

    /** "  pos-0012 " -> "POS-0012": compare and store slip numbers the same way. */
    public static function normaliseReference($reference)
    {
        $reference = preg_replace('/\s+/', ' ', trim(sanitize_text_field((string) $reference)));
        return mb_strtoupper(mb_substr($reference, 0, 100));
    }

    /** A valid payment that already used this slip/transfer/authorisation number. */
    public static function referenceUsed($method, $reference)
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT pay.receipt_number, pay.received_at, pt.first_name, pt.last_name FROM {$wpdb->prefix}hm_payments pay
             JOIN {$wpdb->prefix}hm_patients pt ON pt.ID = pay.patient_id
             WHERE pay.method = %s AND pay.reference = %s AND pay.status = 'valid' LIMIT 1",
            $method, $reference
        ));
    }

    /**
     * Check a receipt: one of ours (RCT-000123) or a POS/transfer/HMO number
     * recorded on a payment. Returns every match, voided ones included.
     */
    public static function findReceipts($number)
    {
        global $wpdb;
        $number = self::normaliseReference($number);
        if ($number === '') {
            return [];
        }
        $digits = preg_replace('/\D/', '', $number);
        $ours = preg_match('/^(RCT-?)?0*\d+$/', $number) && $digits !== '' ? sprintf('RCT-%06d', (int) $digits) : $number;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT pay.*, pt.first_name, pt.last_name, b.bill_number FROM {$wpdb->prefix}hm_payments pay
             JOIN {$wpdb->prefix}hm_patients pt ON pt.ID = pay.patient_id
             JOIN {$wpdb->prefix}hm_bills b ON b.ID = pay.bill_id
             WHERE pay.receipt_number = %s OR pay.reference = %s ORDER BY pay.ID DESC LIMIT 10",
            $ours, $number
        ), ARRAY_A) ?: [];
        return array_map(function ($r) use ($ours) {
            $shaped = self::shapePayment($r);
            $shaped['patient_name'] = trim($r['first_name'] . ' ' . $r['last_name']);
            $shaped['bill_number'] = $r['bill_number'];
            $shaped['matched_on'] = $r['receipt_number'] === $ours ? 'receipt_number' : 'reference';
            return $shaped;
        }, $rows);
    }

    /** Administrators: void a payment (wrong amount, wrong bill). */
    public static function voidPayment($payment_id, $reason)
    {
        global $wpdb;
        $payment = self::payment($payment_id);
        if (!$payment || $payment['status'] !== 'valid') {
            return 'Payment not found or already voided.';
        }
        $reason = trim(sanitize_textarea_field((string) $reason));
        if ($reason === '') {
            return 'Give a reason for voiding the payment.';
        }
        $wpdb->update($wpdb->prefix . 'hm_payments', [
            'status' => 'void',
            'void_reason' => $reason,
            'voided_by' => get_current_user_id(),
            'voided_at' => current_time('mysql'),
        ], ['ID' => (int) $payment_id]);
        self::recalc($payment['bill_id']);
        AuditLogger::log('void_payment', 'bill', (int) $payment['bill_id'], [
            'payment_id' => (int) $payment_id,
            'receipt_number' => $payment['receipt_number'],
            'amount' => $payment['amount'],
            'reason' => $reason,
        ]);
        return true;
    }

    // ------------------------------------------------------------------ reads

    public static function billRow($bill_id)
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}hm_bills WHERE ID = %d", (int) $bill_id));
    }

    /** A bill with its patient, items and payments. */
    public static function bill($bill_id)
    {
        global $wpdb;
        $bill = $wpdb->get_row($wpdb->prepare(
            "SELECT b.*, " . self::PATIENT_COLUMNS . "
             FROM {$wpdb->prefix}hm_bills b
             JOIN {$wpdb->prefix}hm_patients p ON p.ID = b.patient_id
             LEFT JOIN {$wpdb->prefix}hm_hmos h ON h.ID = p.hmo_id
             WHERE b.ID = %d", (int) $bill_id
        ), ARRAY_A);
        if (!$bill) {
            return null;
        }
        $bill = self::shapeBill($bill);
        $bill['items'] = array_map(function ($i) {
            return [
                'id' => (int) $i['ID'],
                'item_type' => $i['item_type'],
                'reference_id' => $i['reference_id'] ? (int) $i['reference_id'] : null,
                'description' => $i['description'],
                'quantity' => (int) $i['quantity'],
                'unit_price' => (float) $i['unit_price'],
                'amount' => (float) $i['amount'],
                'status' => $i['status'],
                'created_at' => $i['created_at'],
            ];
        }, $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}hm_bill_items WHERE bill_id = %d ORDER BY ID", (int) $bill_id
        ), ARRAY_A) ?: []);
        $bill['payments'] = array_map(function ($row) {
            $payment = self::shapePayment($row);
            $payment['proofs'] = PaymentProofService::forPayment($payment['id']);
            return $payment;
        }, $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}hm_payments WHERE bill_id = %d ORDER BY ID", (int) $bill_id
        ), ARRAY_A) ?: []);
        return $bill;
    }

    public static function payment($payment_id)
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}hm_payments WHERE ID = %d", (int) $payment_id), ARRAY_A);
        return $row ? self::shapePayment($row) : null;
    }

    /** Everything a printed receipt shows. */
    public static function receipt($payment_id)
    {
        $payment = self::payment($payment_id);
        if (!$payment) {
            return null;
        }
        $payment['proofs'] = PaymentProofService::forPayment($payment['id']);
        return [
            'payment' => $payment,
            'bill' => self::bill($payment['bill_id']),
            'hospital' => MailService::hospital(),
        ];
    }

    /**
     * @param array $args status (outstanding|paid|void|all), search, from, to, page, per_page
     */
    public static function listBills(array $args = [])
    {
        global $wpdb;
        $where = ['1=1'];
        $params = [];
        $status = !empty($args['settled_on']) ? 'paid' : ($args['status'] ?? 'outstanding');
        if ($status === 'outstanding') {
            $where[] = "b.status IN ('unpaid','part_paid')";
        } elseif (in_array($status, ['paid', 'void', 'unpaid', 'part_paid'], true)) {
            $where[] = 'b.status = %s';
            $params[] = $status;
        } else {
            $where[] = "b.status <> 'void'";
        }
        if (!empty($args['settled_on'])) {
            // Paid in full, with a payment taken that day (the dashboard's "Bills settled today")
            $where[] = "b.status = 'paid' AND EXISTS (SELECT 1 FROM {$wpdb->prefix}hm_payments sp
                        WHERE sp.bill_id = b.ID AND sp.status = 'valid' AND DATE(sp.received_at) = %s)";
            $params[] = $args['settled_on'];
        }
        if (!empty($args['from'])) {
            $where[] = 'DATE(b.created_at) >= %s';
            $params[] = $args['from'];
        }
        if (!empty($args['to'])) {
            $where[] = 'DATE(b.created_at) <= %s';
            $params[] = $args['to'];
        }
        $search = trim((string) ($args['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $digits = preg_replace('/\D/', '', $search);
            $where[] = "(CONCAT(p.first_name, ' ', p.last_name) LIKE %s OR p.phone LIKE %s OR b.bill_number LIKE %s OR p.ID = %d)";
            array_push($params, $like, $like, $like, $digits !== '' && ltrim($search, '#') === $digits ? (int) $digits : 0);
        }
        $per_page = max(1, min(100, (int) ($args['per_page'] ?? 25)));
        $page = max(1, (int) ($args['page'] ?? 1));
        $order = $status === 'outstanding' ? 'b.created_at ASC' : 'b.updated_at DESC';

        $from = "FROM {$wpdb->prefix}hm_bills b
                 JOIN {$wpdb->prefix}hm_patients p ON p.ID = b.patient_id
                 LEFT JOIN {$wpdb->prefix}hm_hmos h ON h.ID = p.hmo_id
                 WHERE " . implode(' AND ', $where);
        $count_sql = "SELECT COUNT(*) {$from}";
        $sql = "SELECT b.*, " . self::PATIENT_COLUMNS . ",
                    (SELECT GROUP_CONCAT(i.description ORDER BY i.ID SEPARATOR ' · ') FROM {$wpdb->prefix}hm_bill_items i
                     WHERE i.bill_id = b.ID AND i.status = 'active') AS items_summary
                {$from} ORDER BY {$order} LIMIT %d OFFSET %d";

        $total = (int) $wpdb->get_var($params ? $wpdb->prepare($count_sql, $params) : $count_sql);
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge($params, [$per_page, ($page - 1) * $per_page])), ARRAY_A) ?: [];
        return [
            'bills' => array_map([self::class, 'shapeBill'], $rows),
            'total' => $total,
            'page' => $page,
            'per_page' => $per_page,
            'pages' => (int) ceil($total / $per_page),
        ];
    }

    /** Payments received on a day (receipts), newest first, with the day's totals. */
    public static function listPayments($date)
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT pay.*, pt.first_name, pt.last_name, b.bill_number FROM {$wpdb->prefix}hm_payments pay
             JOIN {$wpdb->prefix}hm_patients pt ON pt.ID = pay.patient_id
             JOIN {$wpdb->prefix}hm_bills b ON b.ID = pay.bill_id
             WHERE DATE(pay.received_at) = %s ORDER BY pay.ID DESC", $date
        ), ARRAY_A) ?: [];
        $payments = array_map(function ($r) {
            $shaped = self::shapePayment($r);
            $shaped['patient_name'] = trim($r['first_name'] . ' ' . $r['last_name']);
            $shaped['bill_number'] = $r['bill_number'];
            return $shaped;
        }, $rows);
        $valid = array_filter($payments, function ($p) { return $p['status'] === 'valid'; });
        $by_method = [];
        foreach (self::METHODS as $key => $label) {
            $by_method[$key] = ['label' => $label, 'amount' => 0.0, 'count' => 0];
        }
        foreach ($valid as $pay) {
            if (isset($by_method[$pay['method']])) {
                $by_method[$pay['method']]['amount'] = round($by_method[$pay['method']]['amount'] + $pay['amount'], 2);
                $by_method[$pay['method']]['count']++;
            }
        }
        return [
            'date' => $date,
            'by_method' => $by_method,
            'payments' => $payments,
            'count' => count($valid),
            'total' => round(array_sum(array_column($valid, 'amount')), 2),
        ];
    }

    /** The cash desk at a glance: today's takings and who is waiting to pay. */
    public static function summary()
    {
        global $wpdb;
        $today = current_time('Y-m-d');
        $p = $wpdb->prefix;

        $outstanding = $wpdb->get_row(
            "SELECT COUNT(*) AS bills, COALESCE(SUM(total - paid), 0) AS amount FROM {$p}hm_bills WHERE status IN ('unpaid','part_paid')"
        );
        $takings = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS receipts, COALESCE(SUM(amount), 0) AS amount FROM {$p}hm_payments
             WHERE status = 'valid' AND DATE(received_at) = %s", $today
        ));
        $by_method = [];
        foreach (self::METHODS as $key => $label) {
            $by_method[$key] = ['label' => $label, 'amount' => 0.0, 'count' => 0];
        }
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT method, COUNT(*) AS n, SUM(amount) AS amount FROM {$p}hm_payments
             WHERE status = 'valid' AND DATE(received_at) = %s GROUP BY method", $today
        )) ?: [] as $row) {
            if (isset($by_method[$row->method])) {
                $by_method[$row->method]['amount'] = round((float) $row->amount, 2);
                $by_method[$row->method]['count'] = (int) $row->n;
            }
        }
        $paid_today = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT bill_id) FROM {$p}hm_payments p JOIN {$p}hm_bills b ON b.ID = p.bill_id
             WHERE p.status = 'valid' AND b.status = 'paid' AND DATE(p.received_at) = %s", $today
        ));

        $recent = $wpdb->get_results($wpdb->prepare(
            "SELECT pay.*, pt.first_name, pt.last_name FROM {$p}hm_payments pay
             JOIN {$p}hm_patients pt ON pt.ID = pay.patient_id
             WHERE DATE(pay.received_at) = %s ORDER BY pay.ID DESC LIMIT 10", $today
        ), ARRAY_A) ?: [];

        $trends = self::trends(7);
        return [
            'date' => $today,
            'trends' => $trends,
            'outstanding_bills' => (int) $outstanding->bills,
            'outstanding_amount' => round((float) $outstanding->amount, 2),
            'collected_today' => round((float) $takings->amount, 2),
            'receipts_today' => (int) $takings->receipts,
            'bills_paid_today' => $paid_today,
            'by_method' => $by_method,
            'queue' => self::listBills(['status' => 'outstanding', 'per_page' => 50])['bills'],
            'recent_payments' => array_map(function ($r) {
                $shaped = self::shapePayment($r);
                $shaped['patient_name'] = trim($r['first_name'] . ' ' . $r['last_name']);
                return $shaped;
            }, $recent),
        ];
    }

    /**
     * The last N days for the cash desk charts: money collected per day, the split by
     * payment method, and what was billed by service (consultation, lab, registration,
     * desk charges). Voided payments, items and bills are left out.
     */
    public static function trends($days = 7)
    {
        global $wpdb;
        $p = $wpdb->prefix;
        $days = max(1, min(31, (int) $days));
        $end = current_time('Y-m-d');
        $start = gmdate('Y-m-d', strtotime($end . ' -' . ($days - 1) . ' days'));

        $daily = [];
        for ($i = 0; $i < $days; $i++) {
            $d = gmdate('Y-m-d', strtotime($start . " +{$i} days"));
            $daily[$d] = ['date' => $d, 'amount' => 0.0, 'receipts' => 0];
        }
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT DATE(received_at) AS d, COUNT(*) AS n, SUM(amount) AS amount FROM {$p}hm_payments
             WHERE status = 'valid' AND DATE(received_at) BETWEEN %s AND %s GROUP BY DATE(received_at)", $start, $end
        )) ?: [] as $row) {
            if (isset($daily[$row->d])) {
                $daily[$row->d]['amount'] = round((float) $row->amount, 2);
                $daily[$row->d]['receipts'] = (int) $row->n;
            }
        }

        $by_method = [];
        foreach (self::METHODS as $key => $label) {
            $by_method[$key] = ['label' => $label, 'amount' => 0.0, 'count' => 0];
        }
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT method, COUNT(*) AS n, SUM(amount) AS amount FROM {$p}hm_payments
             WHERE status = 'valid' AND DATE(received_at) BETWEEN %s AND %s GROUP BY method", $start, $end
        )) ?: [] as $row) {
            if (isset($by_method[$row->method])) {
                $by_method[$row->method]['amount'] = round((float) $row->amount, 2);
                $by_method[$row->method]['count'] = (int) $row->n;
            }
        }

        $services = [
            'consultation' => 'Consultations', 'lab' => 'Lab tests',
            'registration' => 'Registration', 'other' => 'Desk charges',
        ];
        $by_service = [];
        foreach ($services as $key => $label) {
            $by_service[$key] = ['label' => $label, 'amount' => 0.0, 'count' => 0];
        }
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT i.item_type, COUNT(*) AS n, SUM(i.amount) AS amount FROM {$p}hm_bill_items i
             JOIN {$p}hm_bills b ON b.ID = i.bill_id
             WHERE i.status = 'active' AND b.status <> 'void' AND DATE(i.created_at) BETWEEN %s AND %s
             GROUP BY i.item_type", $start, $end
        )) ?: [] as $row) {
            $key = isset($by_service[$row->item_type]) ? $row->item_type : 'other';
            $by_service[$key]['amount'] = round($by_service[$key]['amount'] + (float) $row->amount, 2);
            $by_service[$key]['count'] += (int) $row->n;
        }

        return [
            'from' => $start,
            'to' => $end,
            'days' => $days,
            'total' => round(array_sum(array_column($daily, 'amount')), 2),
            'daily' => array_values($daily),
            'by_method' => $by_method,
            'by_service' => $by_service,
        ];
    }

    /** Patient lookup for a new bill: name, phone, patient number, HMO. */
    public static function searchPatients($search)
    {
        global $wpdb;
        $search = trim((string) $search);
        if ($search === '') {
            return [];
        }
        $like = '%' . $wpdb->esc_like($search) . '%';
        $digits = ltrim($search, '#');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.first_name, p.last_name, p.phone, p.gender, p.age, p.hmo_designated_id, h.name AS hmo_name
             FROM {$wpdb->prefix}hm_patients p LEFT JOIN {$wpdb->prefix}hm_hmos h ON h.ID = p.hmo_id
             WHERE CONCAT(p.first_name, ' ', p.last_name) LIKE %s OR p.phone LIKE %s OR p.ID = %d
             ORDER BY p.first_name, p.last_name LIMIT 15",
            $like, $like, ctype_digit($digits) ? (int) $digits : 0
        ), ARRAY_A) ?: [];
        return array_map(function ($r) {
            return [
                'id' => (int) $r['ID'],
                'name' => trim($r['first_name'] . ' ' . $r['last_name']),
                'phone' => $r['phone'],
                'gender' => $r['gender'],
                'age' => $r['age'] !== null ? (int) $r['age'] : null,
                'hmo_name' => $r['hmo_name'],
                'hmo_number' => $r['hmo_designated_id'],
            ];
        }, $rows);
    }

    /** Charge status of an appointment's consultation: paid|part_paid|unpaid|null (no charge). */
    public static function appointmentPaymentStatus($appointment_id)
    {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare(
            "SELECT b.status FROM {$wpdb->prefix}hm_bill_items i JOIN {$wpdb->prefix}hm_bills b ON b.ID = i.bill_id
             WHERE i.item_type = 'consultation' AND i.reference_id = %d AND i.status = 'active' LIMIT 1",
            (int) $appointment_id
        )) ?: null;
    }

    public static function money($amount)
    {
        return '₦' . number_format((float) $amount, 2);
    }

    // ------------------------------------------------------------------ internals

    const PATIENT_COLUMNS = "p.first_name, p.last_name, p.phone, p.gender, p.age, p.user_id AS patient_user_id,
                             p.hmo_designated_id, h.name AS hmo_name";

    private static function activeItem($type, $reference_id)
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}hm_bill_items WHERE item_type = %s AND reference_id = %d AND status = 'active' LIMIT 1",
            $type, (int) $reference_id
        ));
    }

    private static function shapeBill(array $b)
    {
        $out = [
            'id' => (int) $b['ID'],
            'bill_number' => $b['bill_number'],
            'patient_id' => (int) $b['patient_id'],
            'patient_name' => trim(($b['first_name'] ?? '') . ' ' . ($b['last_name'] ?? '')),
            'patient_phone' => $b['phone'] ?? null,
            'patient_user_id' => isset($b['patient_user_id']) ? (int) $b['patient_user_id'] : null,
            'patient_gender' => $b['gender'] ?? null,
            'patient_age' => isset($b['age']) && $b['age'] !== null ? (int) $b['age'] : null,
            'hmo_name' => $b['hmo_name'] ?? null,
            'hmo_number' => $b['hmo_designated_id'] ?? null,
            'status' => $b['status'],
            'total' => (float) $b['total'],
            'paid' => (float) $b['paid'],
            'balance' => round((float) $b['total'] - (float) $b['paid'], 2),
            'notes' => $b['notes'],
            'created_at' => $b['created_at'],
            'updated_at' => $b['updated_at'],
        ];
        if (array_key_exists('items_summary', $b)) {
            $out['items_summary'] = $b['items_summary'];
        }
        return $out;
    }

    private static function shapePayment(array $r)
    {
        $by = get_userdata((int) $r['received_by']);
        return [
            'id' => (int) $r['ID'],
            'receipt_number' => $r['receipt_number'],
            'bill_id' => (int) $r['bill_id'],
            'patient_id' => (int) $r['patient_id'],
            'amount' => (float) $r['amount'],
            'method' => $r['method'],
            'method_label' => self::METHODS[$r['method']] ?? $r['method'],
            'reference' => $r['reference'],
            'notes' => $r['notes'],
            'status' => $r['status'],
            'received_by' => (int) $r['received_by'],
            'received_by_name' => $by ? $by->display_name : '',
            'received_at' => $r['received_at'],
            'void_reason' => $r['void_reason'],
            'voided_at' => $r['voided_at'],
            'proof_count' => PaymentProofService::countFor((int) $r['ID']),
        ];
    }

    /** New charges to collect: tell the cashiers (not whoever added them). */
    private static function notifyCashiers($bill_id, $title, $what)
    {
        $bill = self::bill($bill_id);
        if (!$bill) {
            return;
        }
        $message = "{$bill['patient_name']}: {$what}. Balance due " . self::money($bill['balance']) . " on {$bill['bill_number']}.";
        foreach (get_users(['role' => 'hospital_cashier', 'fields' => 'ID']) as $user_id) {
            if ((int) $user_id === get_current_user_id()) {
                continue;
            }
            NotificationService::create((int) $user_id, 'billing', $title, $message, [
                'reference_id' => (int) $bill_id,
                'bill_id' => (int) $bill_id,
                'patient_id' => $bill['patient_id'],
            ]);
        }
    }

    /** A bill with lab tests is paid: the lab can take the sample. */
    private static function notifyLabOfPayment($bill_id)
    {
        global $wpdb;
        $labs = $wpdb->get_results($wpdb->prepare(
            "SELECT l.* FROM {$wpdb->prefix}hm_bill_items i JOIN {$wpdb->prefix}hm_lab_investigations l ON l.ID = i.reference_id
             WHERE i.bill_id = %d AND i.item_type = 'lab' AND i.status = 'active' AND l.status = 'requested'", (int) $bill_id
        ), ARRAY_A) ?: [];
        if (!$labs) {
            return;
        }
        $patient = $wpdb->get_row($wpdb->prepare(
            "SELECT first_name, last_name FROM {$wpdb->prefix}hm_patients WHERE ID = %d", (int) $labs[0]['patient_id']
        ));
        $tests = implode(', ', array_unique(array_column($labs, 'test_type')));
        $name = $patient ? trim($patient->first_name . ' ' . $patient->last_name) : 'The patient';
        $meta = ['lab_id' => (int) $labs[0]['ID'], 'lab_ids' => array_map('intval', array_column($labs, 'ID')), 'bill_id' => (int) $bill_id];
        $recipients = [];
        foreach ($labs as $lab) {
            $recipients = array_merge($recipients, LabResultService::labRecipients($lab));
        }
        foreach (array_unique($recipients) as $user_id) {
            NotificationService::create($user_id, 'lab_paid', 'Lab Tests Paid', "{$name} has paid for {$tests}. The sample can be taken.", $meta);
        }
    }
}
