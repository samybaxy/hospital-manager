<?php
/**
 * A doctor's "available / away" status, set by the doctor from their dashboard
 * and shown wherever other staff pick or see doctors (OPD, booking, lab worklist,
 * doctor directory). Kept in user meta: it changes often and is not part of the
 * doctor's record. Default: available.
 */

namespace HospitalManager\Services;

class DoctorPresence
{
    const META = 'hm_presence';
    const STATUSES = ['available', 'away'];

    /** @return array{status: string, note: string, since: ?string} */
    public static function get($user_id)
    {
        $raw = $user_id ? get_user_meta((int) $user_id, self::META, true) : null;
        return self::normalize(is_array($raw) ? $raw : []);
    }

    /**
     * @param int    $user_id
     * @param string $status available|away
     * @param string $note   optional, e.g. "In theatre until 2pm"
     * @return array|\WP_Error the saved presence
     */
    public static function set($user_id, $status, $note = '')
    {
        if (!in_array($status, self::STATUSES, true)) {
            return new \WP_Error('invalid_status', 'Status must be "available" or "away".', ['status' => 400]);
        }
        $presence = [
            'status' => $status,
            // A note only makes sense while away
            'note' => $status === 'away' ? mb_substr(sanitize_text_field((string) $note), 0, 120) : '',
            'since' => current_time('mysql'),
        ];
        update_user_meta((int) $user_id, self::META, $presence);
        // Cached doctor lists include presence: make them fetch again
        BaseService::bumpDataGeneration();
        return $presence;
    }

    /**
     * Presence for several doctor records at once.
     *
     * @param int[] $doctor_ids hm_doctors.ID values
     * @return array<int, array> doctor ID => presence
     */
    public static function forDoctors(array $doctor_ids)
    {
        global $wpdb;
        $ids = array_values(array_unique(array_filter(array_map('intval', $doctor_ids))));
        if (!$ids) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT d.ID, m.meta_value
             FROM {$wpdb->prefix}hm_doctors d
             LEFT JOIN {$wpdb->usermeta} m ON m.user_id = d.user_id AND m.meta_key = %s
             WHERE d.ID IN ({$placeholders})",
            array_merge([self::META], $ids)
        ), ARRAY_A) ?: [];

        $out = [];
        foreach ($rows as $row) {
            $value = $row['meta_value'] !== null ? maybe_unserialize($row['meta_value']) : [];
            $out[(int) $row['ID']] = self::normalize(is_array($value) ? $value : []);
        }
        foreach ($ids as $id) {
            if (!isset($out[$id])) {
                $out[$id] = self::normalize([]);
            }
        }
        return $out;
    }

    /**
     * Add "doctor_presence" (and "doctor_away" for quick checks) to rows that carry
     * a doctor ID.
     *
     * @param array  $rows   list of associative arrays
     * @param string $column the row key holding the hm_doctors ID
     */
    public static function attach(array $rows, $column = 'doctor_id')
    {
        $map = self::forDoctors(array_column($rows, $column));
        foreach ($rows as &$row) {
            $presence = $map[(int) ($row[$column] ?? 0)] ?? self::normalize([]);
            $row['doctor_presence'] = $presence;
            $row['doctor_away'] = $presence['status'] === 'away';
        }
        unset($row);
        return $rows;
    }

    private static function normalize(array $raw)
    {
        $status = in_array($raw['status'] ?? '', self::STATUSES, true) ? $raw['status'] : 'available';
        return [
            'status' => $status,
            'note' => $status === 'away' ? (string) ($raw['note'] ?? '') : '',
            'since' => $raw['since'] ?? null,
        ];
    }
}
