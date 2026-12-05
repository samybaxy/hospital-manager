<?php

namespace HospitalManager\Services;

use HospitalManager\Models\LabInvestigation;

/**
 * Lab worklist queries.
 *
 * Lists and single requests are read live. They used to be cached for 5 and 20
 * minutes and never cleared, so a status change or new result didn't show until
 * the cache ran out: a lab tech marking a sample collected saw the old status.
 *
 * Lab-only users (no view_patient_records) get what a request carries and nothing
 * more of the patient: name, age, sex, provisional diagnosis.
 */
class LabInvestigationService extends BaseService
{
    const OUTSTANDING = ['requested', 'sample_collected', 'in_progress'];

    /** Columns every caller gets. Patient details beyond these are for clinical staff only. */
    const LAB_FIELDS = [
        'ID', 'visitation_id', 'patient_id', 'doctor_id', 'lab_tech_id', 'test_type', 'sample_type',
        'provisional_diagnosis', 'priority', 'request_notes', 'lab_notes', 'test_results', 'flags',
        'is_abnormal', 'is_critical', 'status', 'results_at', 'created_at', 'updated_at',
        'patient_name', 'patient_first_name', 'patient_last_name', 'patient_age', 'patient_gender',
        'doctor_name', 'doctor_presence', 'doctor_away', 'lab_tech_name',
    ];

    /** Drop cached lab figures (LabResultService's dashboard counts) after a change. */
    public static function forget()
    {
        self::invalidateServiceCache(self::class);
        self::invalidateServiceCache(LabResultService::class);
    }

    /**
     * @param array $filters patient_id, doctor_id, lab_tech_id, status (or "outstanding"),
     *                       priority, test_type, search, date_from, date_to (Y-m-d),
     *                       date_field (auto|requested|resulted)
     * @param int   $page
     * @param int   $per_page
     * @param bool  $full_patient_details false for lab-only users
     * @return array{data: array, pagination: array}
     * @throws \InvalidArgumentException for a malformed date
     */
    public static function getInvestigationsWithPagination($filters = [], $page = 1, $per_page = 20, $full_patient_details = true)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'hm_lab_investigations';

        $page = max(1, (int) $page);
        $per_page = min(100, max(1, (int) $per_page));
        $offset = ($page - 1) * $per_page;

        $where = ['1=1'];
        $values = [];

        foreach (['patient_id', 'doctor_id', 'lab_tech_id'] as $column) {
            if (!empty($filters[$column])) {
                $where[] = "l.{$column} = %d";
                $values[] = (int) $filters[$column];
            }
        }

        // Doctors: their own requests and those for patients in their appointment schedule
        if (!empty($filters['scope_doctor_id'])) {
            $where[] = '(l.doctor_id = %d OR l.patient_id IN (' . AccessPolicy::doctorPatientsSql((int) $filters['scope_doctor_id']) . '))';
            $values[] = (int) $filters['scope_doctor_id'];
        }

        $status = $filters['status'] ?? '';
        if ($status === 'outstanding') {
            $where[] = "l.status IN ('requested', 'sample_collected', 'in_progress')";
        } elseif ($status !== '') {
            $where[] = 'l.status = %s';
            $values[] = $status;
        }

        if (!empty($filters['priority'])) {
            $where[] = 'l.priority = %s';
            $values[] = $filters['priority'];
        }

        if (!empty($filters['test_type'])) {
            $where[] = 'l.test_type = %s';
            $values[] = $filters['test_type'];
        }

        if (!empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            // "#123" or "123": a request number or patient number
            if (preg_match('/^#?(\d+)$/', $term, $m)) {
                $where[] = '(l.ID = %d OR l.patient_id = %d)';
                $values[] = (int) $m[1];
                $values[] = (int) $m[1];
            } else {
                $like = '%' . $wpdb->esc_like($term) . '%';
                $where[] = "(CONCAT_WS(' ', p.first_name, p.last_name) LIKE %s OR CONCAT_WS(' ', p.last_name, p.first_name) LIKE %s"
                    . ' OR l.test_type LIKE %s OR l.sample_type LIKE %s OR l.provisional_diagnosis LIKE %s)';
                array_push($values, $like, $like, $like, $like, $like);
            }
        }

        [$from, $to] = self::dateRange($filters['date_from'] ?? null, $filters['date_to'] ?? null);
        if ($from || $to) {
            $column = self::dateColumn($filters['date_field'] ?? 'auto', $status);
            if ($from) {
                $where[] = "{$column} >= %s";
                $values[] = $from . ' 00:00:00';
            }
            if ($to) {
                $where[] = "{$column} <= %s";
                $values[] = $to . ' 23:59:59';
            }
        }

        $where_clause = implode(' AND ', $where);
        $joins = "LEFT JOIN {$wpdb->prefix}hm_patients p ON l.patient_id = p.ID
                  LEFT JOIN {$wpdb->prefix}hm_doctors d ON l.doctor_id = d.ID
                  LEFT JOIN {$wpdb->users} lt ON l.lab_tech_id = lt.ID";

        $total = (int) $wpdb->get_var(self::prepareIf(
            "SELECT COUNT(*) FROM {$table} l {$joins} WHERE {$where_clause}",
            $values
        ));

        // Work still to do comes first: most urgent, then longest waiting.
        // Anything else: newest first.
        $order = $status === 'outstanding' || in_array($status, self::OUTSTANDING, true)
            ? "FIELD(l.priority, 'stat', 'urgent', 'routine'), l.created_at ASC"
            : "(l.status IN ('requested', 'sample_collected', 'in_progress')) DESC, l.created_at DESC";

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT l.*,
                    p.first_name AS patient_first_name, p.last_name AS patient_last_name,
                    p.gender AS patient_gender, p.age AS patient_age,
                    d.first_name AS doctor_first_name, d.last_name AS doctor_last_name,
                    lt.display_name AS lab_tech_name
             FROM {$table} l {$joins}
             WHERE {$where_clause}
             ORDER BY {$order}, l.ID DESC
             LIMIT %d OFFSET %d",
            array_merge($values, [$per_page, $offset])
        ), ARRAY_A);

        if ($wpdb->last_error) {
            self::logError('LabInvestigationService', 'getInvestigationsWithPagination', $wpdb->last_error);
            throw new \Exception('Database query error: ' . $wpdb->last_error);
        }

        $data = array_map(function ($row) use ($full_patient_details) {
            return self::formatInvestigationResult($row, $full_patient_details);
        }, DoctorPresence::attach($rows ?: []));

        return [
            'data' => $data,
            'pagination' => [
                'total' => $total,
                'total_pages' => (int) ceil($total / $per_page),
                'current_page' => $page,
                'per_page' => $per_page,
            ],
            // Newest request ID overall (whatever the filters): the lab page marks
            // requests above the value it first saw as "New"
            'latest_id' => (int) $wpdb->get_var("SELECT MAX(ID) FROM {$table}"),
            'filters' => [
                'date_from' => $from,
                'date_to' => $to,
                'date_field' => ($from || $to) ? (self::dateColumn($filters['date_field'] ?? 'auto', $status) === 'l.created_at' ? 'requested' : 'resulted') : null,
            ],
        ];
    }

    /**
     * Validate a date range, swapping the ends if they were given the wrong way round.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function dateRange($from, $to)
    {
        $check = function ($date) {
            if ($date === null || $date === '') {
                return null;
            }
            $parsed = \DateTime::createFromFormat('!Y-m-d', (string) $date);
            if (!$parsed || $parsed->format('Y-m-d') !== $date) {
                throw new \InvalidArgumentException("Dates must look like 2026-01-31 (got '{$date}')");
            }
            return $date;
        };
        $from = $check($from);
        $to = $check($to);
        if ($from && $to && $from > $to) {
            [$from, $to] = [$to, $from];
        }
        return [$from, $to];
    }

    /**
     * Which date a range filters on. "auto": finished work by when results came out,
     * everything else by when it was requested.
     */
    public static function dateColumn($field, $status)
    {
        if ($field === 'requested') {
            return 'l.created_at';
        }
        if ($field === 'resulted' || ($field !== 'requested' && in_array($status, ['completed', 'verified'], true))) {
            return 'COALESCE(l.results_at, l.updated_at)';
        }
        return 'l.created_at';
    }

    /**
     * @param array $investigation Row with the joined patient/doctor columns
     * @param bool  $full_patient_details
     * @return array
     */
    public static function formatInvestigationResult($investigation, $full_patient_details = true)
    {
        foreach (['test_results', 'flags'] as $json) {
            if (!empty($investigation[$json]) && is_string($investigation[$json])) {
                $investigation[$json] = json_decode($investigation[$json], true);
            }
        }

        $investigation['patient_name'] = trim(($investigation['patient_first_name'] ?? '') . ' ' . ($investigation['patient_last_name'] ?? ''));
        $investigation['doctor_name'] = trim(($investigation['doctor_first_name'] ?? '') . ' ' . ($investigation['doctor_last_name'] ?? ''));
        $investigation['priority'] = $investigation['priority'] ?? 'routine';
        unset($investigation['doctor_first_name'], $investigation['doctor_last_name']);

        if (!$full_patient_details) {
            $investigation = array_intersect_key($investigation, array_flip(self::LAB_FIELDS));
        }

        return $investigation;
    }

    /**
     * @param int  $investigation_id
     * @param bool $full_patient_details
     * @return array|null
     */
    public static function getInvestigationWithDetails($investigation_id, $full_patient_details = true)
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT l.*,
                    p.first_name AS patient_first_name, p.last_name AS patient_last_name,
                    p.gender AS patient_gender, p.age AS patient_age,
                    d.first_name AS doctor_first_name, d.last_name AS doctor_last_name,
                    lt.display_name AS lab_tech_name
             FROM {$wpdb->prefix}hm_lab_investigations l
             LEFT JOIN {$wpdb->prefix}hm_patients p ON l.patient_id = p.ID
             LEFT JOIN {$wpdb->prefix}hm_doctors d ON l.doctor_id = d.ID
             LEFT JOIN {$wpdb->users} lt ON l.lab_tech_id = lt.ID
             WHERE l.ID = %d",
            $investigation_id
        ), ARRAY_A);

        return $row ? self::formatInvestigationResult(DoctorPresence::attach([$row])[0], $full_patient_details) : null;
    }

    /**
     * @param array $filters date_from, date_to
     * @return array
     */
    public static function getInvestigationStatistics($filters = [])
    {
        global $wpdb;
        $table = $wpdb->prefix . 'hm_lab_investigations';

        $where = ['1=1'];
        $values = [];
        if (!empty($filters['date_from'])) {
            $where[] = 'DATE(created_at) >= %s';
            $values[] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $where[] = 'DATE(created_at) <= %s';
            $values[] = $filters['date_to'];
        }

        $stats = $wpdb->get_row(self::prepareIf(
            "SELECT
                COUNT(*) AS total_investigations,
                COUNT(CASE WHEN status IN ('requested', 'sample_collected') THEN 1 END) AS pending,
                COUNT(CASE WHEN status = 'in_progress' THEN 1 END) AS in_progress,
                COUNT(CASE WHEN status IN ('completed', 'verified') THEN 1 END) AS completed,
                COUNT(CASE WHEN status = 'cancelled' THEN 1 END) AS cancelled,
                COUNT(DISTINCT patient_id) AS unique_patients,
                COUNT(DISTINCT NULLIF(lab_tech_id, 0)) AS active_technicians
             FROM {$table}
             WHERE " . implode(' AND ', $where),
            $values
        ), ARRAY_A);

        $keys = ['total_investigations', 'pending', 'in_progress', 'completed', 'cancelled', 'unique_patients', 'active_technicians'];
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = (int) ($stats[$key] ?? 0);
        }
        return $out;
    }
}
