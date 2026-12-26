<?php

namespace HospitalManager\Services;

use HospitalManager\Models\LabInvestigation;
use HospitalManager\Models\Patient;
use HospitalManager\Models\Doctor;

/**
 * Lab workflow side effects: results, status changes, who gets told, and the audit trail.
 *
 *   doctor requests ──▶ the lab is notified (the named technician, else every lab_tech)
 *   doctor edits    ──▶ audited with what changed; the lab is told what changed
 *   lab works on it ──▶ an unassigned request is assigned to whoever works on it first
 *   results saved   ──▶ the requesting doctor and the patient (if they have an account)
 *   cancelled       ──▶ the other side (the lab if the doctor cancelled, else the doctor)
 */
class LabResultService extends BaseService
{
    const PRIORITY_LABELS = ['routine' => 'Routine', 'urgent' => 'URGENT', 'stat' => 'STAT'];

    const FIELD_LABELS = [
        'test_type' => 'test',
        'sample_type' => 'sample type',
        'provisional_diagnosis' => 'provisional diagnosis',
        'priority' => 'priority',
        'request_notes' => 'request notes',
        'doctor_id' => 'requesting doctor',
        'lab_tech_id' => 'lab technician',
    ];

    // ------------------------------------------------------------------ results

    /**
     * Save results (status completed, or verified), notify the doctor and patient, audit.
     * Correcting earlier results is audited with the previous values.
     */
    public static function updateLabResults($labId, $results, $flags = null, $lab_notes = null, $status = 'completed')
    {
        $lab = LabInvestigation::find($labId);
        if (!$lab) {
            return false;
        }
        $before = $lab->getAttributes();
        $patient = Patient::find($before['patient_id']);

        self::assignToCurrentTech($lab);

        $success = $lab->updateResults(
            $results, $flags, $lab_notes, $status,
            $patient ? ($patient->getAttributes()['gender'] ?? null) : null,
            $patient ? ($patient->getAttributes()['age'] ?? null) : null
        );
        if (!$success) {
            return false;
        }
        LabInvestigationService::forget();

        $after = LabInvestigation::find($labId)->getAttributes();
        $correction = !empty($before['test_results']) && in_array($before['status'], ['completed', 'verified'], true);

        $changes = null;
        if ($correction && (string) $before['test_results'] !== (string) $after['test_results']) {
            $changes = ['test_results' => [
                'from' => json_decode((string) $before['test_results'], true),
                'to' => json_decode((string) $after['test_results'], true),
            ]];
        }
        if ($lab_notes !== null && (string) $before['lab_notes'] !== (string) $lab_notes) {
            $changes = (array) $changes + ['lab_notes' => ['from' => $before['lab_notes'], 'to' => $lab_notes]];
        }

        AuditLogger::log('update_lab_results', 'lab_investigation', (int) $labId, [
            'patient_id' => (int) $after['patient_id'],
            'sample_type' => $after['sample_type'] ?? 'Lab Test',
            'test_type' => $after['test_type'],
            'is_critical' => (int) ($after['is_critical'] ?? 0),
            'is_abnormal' => (int) ($after['is_abnormal'] ?? 0),
            'correction' => $correction,
            'updated_by' => get_current_user_id(),
        ], null, $changes);

        // Re-saving results already reported (e.g. verifying them) with nothing
        // changed isn't news: only a first report or a real correction notifies.
        if (!$correction || $changes) {
            self::sendResultNotifications($lab, $correction);
        }
        return true;
    }

    /** Notify the requesting doctor and the patient that results are ready. Doesn't modify the request. */
    public static function notifyResultsReady($labId)
    {
        $lab = LabInvestigation::find($labId);
        if (!$lab) {
            return false;
        }
        self::sendResultNotifications($lab);
        return true;
    }

    /**
     * @param LabInvestigation $lab
     * @param bool             $correction results were changed after being reported
     */
    private static function sendResultNotifications($lab, $correction = false)
    {
        $row = $lab->getAttributes();
        $patient = Patient::find($row['patient_id']);
        $doctor = Doctor::find($row['doctor_id']);

        // Notifications go to WordPress users. Never fall back to the patient/doctor
        // *record* ID: that would notify whichever user happens to have that ID.
        $patient_user_id = $patient ? (int) $patient->user_id : 0;
        $doctor_user_id = $doctor ? (int) $doctor->user_id : 0;

        $critical = !empty($row['is_critical']);
        $abnormal = !empty($row['is_abnormal']);
        $test = $row['test_type'] ?: 'lab test';
        $meta = [
            'lab_result_id' => (int) $row['ID'],
            'patient_id' => (int) $row['patient_id'],
            'test_type' => $test,
            'sample_type' => $row['sample_type'] ?? 'Lab Test',
            'is_critical' => (int) $critical,
            'is_abnormal' => (int) $abnormal,
        ];

        if ($patient_user_id > 0) {
            NotificationService::create(
                $patient_user_id,
                'lab_results',
                $correction ? 'Lab Results Updated' : 'Lab Results Available',
                $correction
                    ? "Your {$test} results were updated by the lab."
                    : "Your {$test} results are now available.",
                $meta
            );
            WebSocketService::sendMessage('lab_results', $meta, $patient_user_id, false);
        }

        if ($doctor_user_id > 0) {
            $who = self::patientLabel($patient);
            if ($critical) {
                $title = 'CRITICAL Lab Results';
                $message = "CRITICAL: {$test} for {$who} needs immediate attention.";
            } elseif ($abnormal) {
                $title = 'Abnormal Lab Results';
                $message = "ABNORMAL: {$test} for {$who} is outside the normal range.";
            } else {
                $title = 'Lab Results Ready';
                $message = "{$test} results for {$who} are ready.";
            }
            if ($correction) {
                $title .= ' (updated)';
                $message .= ' The lab changed results it had already reported.';
            }
            NotificationService::create($doctor_user_id, 'lab_results', $title, $message, $meta);
            WebSocketService::sendMessage('lab_results', $meta, $doctor_user_id, false);
        }
    }

    // ------------------------------------------------------------------ requests

    /**
     * Tell the lab about new requests: the named technician, or every lab_tech.
     *
     * @param int|int[] $labIds requests made together (one notification for all of them)
     */
    public static function notifyLabRequest($labIds)
    {
        $rows = [];
        foreach ((array) $labIds as $id) {
            $lab = LabInvestigation::find($id);
            if ($lab && $lab->getAttributes()) {
                $rows[] = $lab->getAttributes();
            }
        }
        if (!$rows) {
            error_log('LabResultService::notifyLabRequest - lab investigation not found: ' . implode(',', (array) $labIds));
            return false;
        }

        $first = $rows[0];
        $patient = Patient::find($first['patient_id']);
        $doctor = Doctor::find($first['doctor_id']);
        $priority = $first['priority'] ?? 'routine';
        $tests = implode(', ', array_unique(array_column($rows, 'test_type')));
        $doctor_name = $doctor ? trim('Dr ' . $doctor->first_name . ' ' . $doctor->last_name) : 'A doctor';

        $title = $priority === 'routine' ? 'New Lab Request' : self::PRIORITY_LABELS[$priority] . ' Lab Request';
        $message = "{$doctor_name} requested {$tests} for " . self::patientLabel($patient) . '.';
        if (!empty($first['provisional_diagnosis'])) {
            $message .= ' Provisional diagnosis: ' . wp_trim_words($first['provisional_diagnosis'], 20) . '.';
        }

        $meta = [
            'lab_id' => (int) $first['ID'],
            'lab_ids' => array_map('intval', array_column($rows, 'ID')),
            'patient_id' => (int) $first['patient_id'],
            'priority' => $priority,
            'tests' => $tests,
        ];

        foreach (self::labRecipients($first) as $user_id) {
            NotificationService::create($user_id, 'lab_request', $title, $message, $meta);
            WebSocketService::sendMessage('lab_request', $meta, $user_id, false);
        }
        return true;
    }

    /**
     * Tell the lab a request it has was edited, and what changed.
     *
     * @param int    $labId
     * @param array  $changes field => ['from' => ..., 'to' => ...]
     * @param string $reason  optional, from the doctor
     */
    public static function notifyRequestChanged($labId, array $changes, $reason = '')
    {
        $lab = LabInvestigation::find($labId);
        if (!$lab || !$changes) {
            return false;
        }
        $row = $lab->getAttributes();
        $patient = Patient::find($row['patient_id']);

        $parts = [];
        foreach ($changes as $field => $change) {
            $label = self::FIELD_LABELS[$field] ?? str_replace('_', ' ', $field);
            if (in_array($field, ['test_type', 'priority', 'sample_type'], true)) {
                $parts[] = "{$label} " . self::shown($change['from']) . ' → ' . self::shown($change['to']);
            } else {
                $parts[] = "{$label} changed";
            }
        }
        $message = "Request #{$row['ID']} ({$row['test_type']}) for " . self::patientLabel($patient) . ' was edited: '
            . implode('; ', $parts) . '.';
        if ($reason) {
            $message .= ' Reason: ' . wp_trim_words($reason, 25);
        }

        $meta = ['lab_id' => (int) $row['ID'], 'patient_id' => (int) $row['patient_id'], 'fields' => array_keys($changes)];
        foreach (self::labRecipients($row) as $user_id) {
            NotificationService::create($user_id, 'lab_request', 'Lab Request Changed', $message, $meta);
            WebSocketService::sendMessage('lab_request', $meta, $user_id, false);
        }
        return true;
    }

    /**
     * Change the status (audited with the old and new status). Lab work on an
     * unassigned request assigns it to the technician doing it.
     */
    public static function updateStatus($labId, $status, $lab_notes = null, $reason = '')
    {
        $lab = LabInvestigation::find($labId);
        if (!$lab) {
            return false;
        }
        $before = $lab->getAttributes();
        $old_status = $before['status'] ?? 'unknown';

        if ($status !== 'cancelled') {
            self::assignToCurrentTech($lab);
        }

        $updates = ['status' => $status];
        if ($lab_notes !== null && (string) $lab_notes !== (string) $before['lab_notes']) {
            $updates['lab_notes'] = $lab_notes;
        }
        if ($lab->update($updates) === false) {
            return false;
        }
        LabInvestigationService::forget();

        $changes = [];
        if ($old_status !== $status) {
            $changes['status'] = ['from' => $old_status, 'to' => $status];
        }
        if (isset($updates['lab_notes'])) {
            $changes['lab_notes'] = ['from' => $before['lab_notes'], 'to' => $updates['lab_notes']];
        }

        AuditLogger::log('update_lab_status', 'lab_investigation', (int) $labId, array_filter([
            'old_status' => $old_status,
            'new_status' => $status,
            'patient_id' => (int) $before['patient_id'],
            'updated_by' => get_current_user_id(),
            'reason' => $reason ?: null,
        ], function ($value) { return $value !== null; }), null, $changes ?: null);

        if ($status === 'cancelled' && $old_status !== 'cancelled') {
            try {
                BillingService::voidChargeFor('lab', (int) $labId, 'Lab request cancelled');
            } catch (\Throwable $e) {
                error_log('LabResultService::updateStatus - voiding the lab charge failed: ' . $e->getMessage());
            }
            self::notifyCancelled($lab->getAttributes(), $reason);
        }
        return true;
    }

    /** The lab cancelled: tell the doctor. The doctor cancelled: tell the lab. */
    private static function notifyCancelled(array $row, $reason)
    {
        $patient = Patient::find($row['patient_id']);
        $doctor = Doctor::find($row['doctor_id']);
        $doctor_user_id = $doctor ? (int) $doctor->user_id : 0;
        $by_doctor = $doctor_user_id && $doctor_user_id === get_current_user_id();

        $message = "Request #{$row['ID']} ({$row['test_type']}) for " . self::patientLabel($patient) . ' was cancelled'
            . ($by_doctor ? ' by the requesting doctor.' : ' by the lab.');
        if ($reason) {
            $message .= ' Reason: ' . wp_trim_words($reason, 25);
        }
        $meta = ['lab_id' => (int) $row['ID'], 'patient_id' => (int) $row['patient_id']];

        $recipients = $by_doctor ? self::labRecipients($row) : ($doctor_user_id ? [$doctor_user_id] : []);
        foreach ($recipients as $user_id) {
            if ($user_id === get_current_user_id()) {
                continue;
            }
            NotificationService::create($user_id, 'lab_request', 'Lab Request Cancelled', $message, $meta);
        }
    }

    /**
     * Older entry point (no controller uses it): create a request and notify the lab.
     */
    public static function requestLabInvestigation($data)
    {
        $lab = LabInvestigation::create($data);
        if (!$lab) {
            return false;
        }
        AuditLogger::log('create_lab_request', 'lab_investigation', $lab->getAttributes()['ID'], [
            'patient_id' => $data['patient_id'],
            'doctor_id' => $data['doctor_id'] ?? null,
            'test_type' => $data['test_type'] ?? null,
        ]);
        self::notifyLabRequest($lab->getAttributes()['ID']);
        return $lab;
    }

    // ------------------------------------------------------------------ worklist figures

    public static function getPendingInvestigations($techId = null, $page = 1, $perPage = 20)
    {
        return LabInvestigation::getPendingForTech($techId, $perPage);
    }

    public static function getPatientResults($patientId, $page = 1, $perPage = 20)
    {
        return LabInvestigation::getForPatient($patientId, $perPage);
    }

    public static function getDashboardStats($techId = null)
    {
        $wpdb = self::getWpdb();
        $table = $wpdb->prefix . 'hm_lab_investigations';
        $where_tech = $techId ? $wpdb->prepare(' AND lab_tech_id = %d', $techId) : '';

        return [
            'pending' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status IN ('requested', 'sample_collected') {$where_tech}"),
            'in_progress' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status = 'in_progress' {$where_tech}"),
            'urgent_waiting' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE priority IN ('urgent', 'stat') AND status IN ('requested', 'sample_collected', 'in_progress') {$where_tech}"),
            'completed_today' => (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE status IN ('completed', 'verified') AND DATE(COALESCE(results_at, updated_at)) = %s {$where_tech}",
                current_time('Y-m-d')
            )),
            'critical_results' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE is_critical = 1 AND status IN ('completed', 'verified') {$where_tech}"),
            'abnormal_results' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE is_abnormal = 1 AND status IN ('completed', 'verified') {$where_tech}"),
        ];
    }

    // ------------------------------------------------------------------ helpers

    /** The named technician, else every lab_tech user. */
    public static function labRecipients(array $row)
    {
        if (!empty($row['lab_tech_id']) && get_userdata((int) $row['lab_tech_id'])) {
            return [(int) $row['lab_tech_id']];
        }
        return array_map('intval', get_users(['role' => 'lab_tech', 'fields' => 'ID']));
    }

    /** Unassigned work goes to the lab technician who picks it up. */
    private static function assignToCurrentTech(LabInvestigation $lab)
    {
        $user = wp_get_current_user();
        if (empty($lab->getAttributes()['lab_tech_id']) && $user && in_array('lab_tech', (array) $user->roles, true)) {
            $lab->update(['lab_tech_id' => (int) $user->ID]);
        }
    }

    /** "Ada Obi (34y, F)" — what the lab needs to identify the patient. */
    private static function patientLabel($patient)
    {
        if (!$patient) {
            return 'a patient';
        }
        $p = $patient->getAttributes();
        $name = trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? '')) ?: 'a patient';
        $bits = [];
        if (!empty($p['age'])) {
            $bits[] = (int) $p['age'] . 'y';
        }
        if (!empty($p['gender'])) {
            $bits[] = strtoupper(substr($p['gender'], 0, 1));
        }
        return $bits ? "{$name} (" . implode(', ', $bits) . ')' : $name;
    }

    private static function shown($value)
    {
        $value = (string) $value;
        return $value === '' ? '(none)' : (self::PRIORITY_LABELS[$value] ?? $value);
    }
}
