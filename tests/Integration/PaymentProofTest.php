<?php

namespace HospitalManager\Tests\Integration;

use HospitalManager\Tests\TestCase;
use HospitalManager\Controllers\Api\BillingController;
use HospitalManager\Services\BillingService;
use HospitalManager\Services\PaymentProofService;

/**
 * Cashiers validate non-cash payments: the slip/transfer/HMO number (never reused)
 * and/or a photo or PDF of it, stored privately. Any receipt can be checked.
 */
class PaymentProofTest extends TestCase
{
    private $cashier;
    private $cashier2;
    private $admin;
    private $opd;
    private $patient;
    private $tmp = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->cashier = $this->createUserWithRole('hospital_cashier');
        $this->cashier2 = $this->createUserWithRole('hospital_cashier');
        $this->admin = $this->createUserWithRole('administrator');
        $this->opd = $this->createUserWithRole('hospital_opd');
        $this->patient = $this->createTestPatient(['first_name' => 'Ngozi', 'last_name' => 'Eze']);
        add_filter('hospital_manager_allow_local_proof_file', '__return_true');

        $GLOBALS['wp_rest_server'] = null;
        rest_get_server();
        $GLOBALS['wp_rest_server'] = new \Spy_REST_Server();
        (new BillingController())->register_routes();
    }

    public function tearDown(): void
    {
        remove_filter('hospital_manager_allow_local_proof_file', '__return_true');
        foreach ($this->tmp as $file) {
            @unlink($file);
        }
        wp_set_current_user(0);
        $GLOBALS['wp_rest_server'] = null;
        parent::tearDown();
    }

    private function request($user_id, $method, $route, array $params = [], array $files = [])
    {
        wp_set_current_user($user_id);
        $request = new \WP_REST_Request($method, '/hospital-manager/v1' . $route);
        if ($method === 'GET') {
            $request->set_query_params($params);
        } else {
            $request->set_body_params($params);
        }
        if ($files) {
            $request->set_file_params($files);
        }
        return @rest_get_server()->dispatch($request);
    }

    private function bill($amount = 10000)
    {
        $id = BillingService::openBillFor($this->patient->ID);
        BillingService::addItem($id, 'other', null, 'Procedure', 1, $amount);
        return $id;
    }

    /** A real PNG (or junk with an image name) as an "uploaded" file. */
    private function file($name = 'slip.png', $junk = false)
    {
        $path = tempnam(sys_get_temp_dir(), 'proof');
        $this->tmp[] = $path;
        file_put_contents($path, $junk ? 'not an image at all' : base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
        ));
        return ['name' => $name, 'type' => 'image/png', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path)];
    }

    public function test_non_cash_needs_the_slip_number_or_a_photo()
    {
        $bill = $this->bill();
        $none = $this->request($this->cashier, 'POST', "/billing/bills/{$bill}/payments", ['amount' => 2000, 'method' => 'pos']);
        $this->assertSame(400, $none->get_status());
        $this->assertStringContainsString('POS slip', $none->get_data()['message']);

        // Cash needs the hospital receipt number; a photo doesn't replace it
        $cash = $this->request($this->cashier, 'POST', "/billing/bills/{$bill}/payments", ['amount' => 500, 'method' => 'cash']);
        $this->assertSame(400, $cash->get_status());
        $this->assertStringContainsString('hospital receipt', $cash->get_data()['message']);
        $this->assertSame(201, $this->request($this->cashier, 'POST', "/billing/bills/{$bill}/payments", ['amount' => 500, 'method' => 'cash', 'reference' => 'HR 1001'])->get_status());
        $again = $this->request($this->cashier, 'POST', "/billing/bills/{$bill}/payments", ['amount' => 500, 'method' => 'cash', 'reference' => 'hr 1001']);
        $this->assertSame(400, $again->get_status());
        $this->assertStringContainsString('hospital receipt number (HR 1001)', $again->get_data()['message']);

        // HMO cover is simply recorded
        $this->assertSame(201, $this->request($this->cashier, 'POST', "/billing/bills/{$bill}/payments", ['amount' => 1000, 'method' => 'hmo'])->get_status());

        // A photo alone is enough
        $photo = $this->request($this->cashier, 'POST', "/billing/bills/{$bill}/payments", ['amount' => 2000, 'method' => 'transfer'], ['proofs' => [
            'name' => ['alert.png'], 'type' => ['image/png'], 'tmp_name' => [$this->file()['tmp_name']], 'error' => [0], 'size' => [70],
        ]]);
        $this->assertSame(201, $photo->get_status(), wp_json_encode($photo->get_data()));
        $payment = $photo->get_data()['payment'];
        $this->assertCount(1, $payment['proofs']);
        $this->assertSame('alert.png', $payment['proofs'][0]['name']);
        $this->assertTrue($payment['proofs'][0]['is_image']);
    }

    public function test_a_slip_number_cannot_be_used_twice_until_its_payment_is_voided()
    {
        $bill = $this->bill();
        $first = $this->request($this->cashier, 'POST', "/billing/bills/{$bill}/payments", ['amount' => 2000, 'method' => 'pos', 'reference' => ' rrn 0042 ']);
        $this->assertSame(201, $first->get_status());
        $this->assertSame('RRN 0042', $first->get_data()['payment']['reference']);

        $again = $this->request($this->cashier, 'POST', "/billing/bills/{$bill}/payments", ['amount' => 2000, 'method' => 'pos', 'reference' => 'RRN  0042']);
        $this->assertSame(400, $again->get_status());
        $this->assertStringContainsString($first->get_data()['payment']['receipt_number'], $again->get_data()['message']);
        $this->assertStringContainsString('Ngozi Eze', $again->get_data()['message']);

        // The same number under another method is a different slip
        $this->assertSame(201, $this->request($this->cashier, 'POST', "/billing/bills/{$bill}/payments", ['amount' => 1000, 'method' => 'transfer', 'reference' => 'RRN 0042'])->get_status());

        // Voided (e.g. entered on the wrong bill): the number is free again
        $this->request($this->admin, 'POST', "/billing/payments/{$first->get_data()['payment']['id']}/void", ['reason' => 'Wrong bill']);
        $this->assertSame(201, $this->request($this->cashier, 'POST', "/billing/bills/{$bill}/payments", ['amount' => 2000, 'method' => 'pos', 'reference' => 'rrn 0042'])->get_status());
    }

    public function test_proofs_are_checked_private_and_removable_by_the_right_people()
    {
        $bill = $this->bill();
        $paid = $this->request($this->cashier, 'POST', "/billing/bills/{$bill}/payments", ['amount' => 2000, 'method' => 'pos', 'reference' => 'RRN-1']);
        $payment_id = $paid->get_data()['payment']['id'];

        // Not an image: refused
        $junk = $this->request($this->cashier, 'POST', "/billing/payments/{$payment_id}/proofs", [], ['proofs' => $this->file('slip.jpg', true)]);
        $this->assertSame(400, $junk->get_status());

        $added = $this->request($this->cashier, 'POST', "/billing/payments/{$payment_id}/proofs", [], ['proofs' => $this->file('slip.png')]);
        $this->assertSame(201, $added->get_status(), wp_json_encode($added->get_data()));
        $proof = $added->get_data()['proofs'][0];

        // Stored outside the media library, in a folder the web server refuses
        $dir = dirname(PaymentProofService::dir());
        $this->assertFileExists($dir . '/.htaccess');
        $this->assertStringContainsString('Require all denied', file_get_contents($dir . '/.htaccess'));
        $this->assertSame(0, (int) $GLOBALS['wpdb']->get_var("SELECT COUNT(*) FROM {$GLOBALS['wpdb']->posts} WHERE post_type = 'attachment'"));

        $content = $this->request($this->cashier2, 'GET', "/billing/proofs/{$proof['id']}");
        $this->assertSame(200, $content->get_status());
        $this->assertSame('image/png', $content->get_data()['mime_type']);
        $this->assertNotFalse(@getimagesizefromstring(base64_decode($content->get_data()['data'])));
        $this->assertSame(403, $this->request($this->opd, 'GET', "/billing/proofs/{$proof['id']}")->get_status());

        // Another cashier can't remove it; an administrator can
        $this->assertSame(403, $this->request($this->cashier2, 'DELETE', "/billing/proofs/{$proof['id']}")->get_status());
        $removed = $this->request($this->admin, 'DELETE', "/billing/proofs/{$proof['id']}");
        $this->assertSame(200, $removed->get_status());
        $this->assertSame([], $removed->get_data()['proofs']);

        // Shown on the bill and the receipt
        $this->request($this->cashier, 'POST', "/billing/payments/{$payment_id}/proofs", [], ['proofs' => $this->file('again.png')]);
        $this->assertCount(1, BillingService::bill($bill)['payments'][0]['proofs']);
        $this->assertCount(1, BillingService::receipt($payment_id)['payment']['proofs']);
    }

    public function test_any_receipt_can_be_checked()
    {
        $bill = $this->bill();
        $paid = $this->request($this->cashier, 'POST', "/billing/bills/{$bill}/payments", ['amount' => 2500, 'method' => 'transfer', 'reference' => 'TRF-99887']);
        $receipt = $paid->get_data()['payment']['receipt_number'];
        $digits = (int) preg_replace('/\D/', '', $receipt);

        foreach ([$receipt, strtolower($receipt), (string) $digits] as $number) {
            $found = $this->request($this->cashier, 'GET', '/billing/verify', ['number' => $number])->get_data()['matches'];
            $this->assertCount(1, $found, $number);
            $this->assertSame('receipt_number', $found[0]['matched_on']);
            $this->assertSame('valid', $found[0]['status']);
            $this->assertSame('Ngozi Eze', $found[0]['patient_name']);
        }
        $by_slip = $this->request($this->cashier, 'GET', '/billing/verify', ['number' => 'trf-99887'])->get_data()['matches'];
        $this->assertSame('reference', $by_slip[0]['matched_on']);

        $this->assertSame([], $this->request($this->cashier, 'GET', '/billing/verify', ['number' => 'RCT-999999'])->get_data()['matches']);
        $this->assertSame(400, $this->request($this->cashier, 'GET', '/billing/verify', ['number' => ' '])->get_status());
        $this->assertSame(403, $this->request($this->opd, 'GET', '/billing/verify', ['number' => $receipt])->get_status());

        $this->request($this->admin, 'POST', "/billing/payments/{$paid->get_data()['payment']['id']}/void", ['reason' => 'Bounced']);
        $this->assertSame('void', $this->request($this->cashier, 'GET', '/billing/verify', ['number' => $receipt])->get_data()['matches'][0]['status']);
    }
}
