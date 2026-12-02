<?php

namespace HospitalManager\Services;

class DashboardService extends BaseService
{
    /**
     * Get comprehensive dashboard statistics for admin dashboard
     * 
     * @return array Dashboard statistics
     * @throws \Exception If database error occurs
     */
    public static function getDashboardStats()
    {
        try {
            return [
                'patients_count' => self::getPatientsCount(),
                'doctors_count' => self::getDoctorsCount(),
                'appointments_count' => self::getAppointmentsCount(),
                'departments_count' => self::getDepartmentsCount(),
                'inventory_summary' => self::getInventorySummary(),
                'recent_activities' => self::getRecentActivities(),
                'upcoming_appointments' => self::getUpcomingAppointments(),
            ];
            
        } catch (\Exception $e) {
            self::logError('DashboardService', 'getDashboardStats', $e->getMessage());
            throw $e;
        }
    }

    /**
     * A doctor's own figures for their dashboard: their visits, the lab requests they
     * sent, their appointments, and lab results that came back recently (most
     * serious first) so nothing abnormal goes unseen.
     *
     * @param int $doctor_id hm_doctors.ID (not the WordPress user ID)
     * @param int $days how far back "recent results" go
     */
    public static function getDoctorSummary($doctor_id, $days = 7)
    {
        global $wpdb;
        $doctor_id = (int) $doctor_id;
        $labs = $wpdb->prefix . 'hm_lab_investigations';
        $since = gmdate('Y-m-d H:i:s', current_time('timestamp') - $days * DAY_IN_SECONDS);

        $lab_counts = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(status IN ('requested','sample_collected','in_progress')) AS outstanding,
                    SUM(status IN ('completed','verified')) AS resulted,
                    SUM(status IN ('completed','verified') AND COALESCE(results_at, updated_at) >= %s) AS recent,
                    SUM(status IN ('completed','verified') AND COALESCE(results_at, updated_at) >= %s AND (is_abnormal = 1 OR is_critical = 1)) AS recent_abnormal,
                    SUM(status IN ('completed','verified') AND COALESCE(results_at, updated_at) >= %s AND is_critical = 1) AS recent_critical
             FROM {$labs} WHERE doctor_id = %d",
            $since, $since, $since, $doctor_id
        ), ARRAY_A) ?: [];

        $recent_results = $wpdb->get_results($wpdb->prepare(
            "SELECT l.ID, l.patient_id, l.test_type, l.status, l.priority, l.is_abnormal, l.is_critical,
                    COALESCE(l.results_at, l.updated_at) AS results_at,
                    CONCAT(p.first_name, ' ', p.last_name) AS patient_name
             FROM {$labs} l
             LEFT JOIN {$wpdb->prefix}hm_patients p ON p.ID = l.patient_id
             WHERE l.doctor_id = %d AND l.status IN ('completed','verified')
               AND COALESCE(l.results_at, l.updated_at) >= %s
             ORDER BY l.is_critical DESC, l.is_abnormal DESC, COALESCE(l.results_at, l.updated_at) DESC
             LIMIT 6",
            $doctor_id, $since
        ), ARRAY_A) ?: [];

        $visits = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(date >= %s) AS this_month,
                    COUNT(DISTINCT patient_id) AS patients
             FROM {$wpdb->prefix}hm_visitations WHERE doctor_id = %d",
            current_time('Y-m-01'), $doctor_id
        ), ARRAY_A) ?: [];

        $appointments = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hm_appointments
             WHERE doctor_id = %d AND appointment_date >= %s AND status NOT IN ('cancelled','completed','no_show')",
            $doctor_id, current_time('Y-m-d')
        ));

        return [
            'visitations_count' => (int) ($visits['total'] ?? 0),
            'visitations_this_month' => (int) ($visits['this_month'] ?? 0),
            'patients_seen' => (int) ($visits['patients'] ?? 0),
            'upcoming_appointments_count' => $appointments,
            'lab_requests' => [
                'total' => (int) ($lab_counts['total'] ?? 0),
                'outstanding' => (int) ($lab_counts['outstanding'] ?? 0),
                'resulted' => (int) ($lab_counts['resulted'] ?? 0),
            ],
            'recent_results' => [
                'days' => (int) $days,
                'count' => (int) ($lab_counts['recent'] ?? 0),
                'abnormal' => (int) ($lab_counts['recent_abnormal'] ?? 0),
                'critical' => (int) ($lab_counts['recent_critical'] ?? 0),
                'items' => array_map(function ($row) {
                    $row['ID'] = (int) $row['ID'];
                    $row['is_abnormal'] = (bool) $row['is_abnormal'];
                    $row['is_critical'] = (bool) $row['is_critical'];
                    return $row;
                }, $recent_results),
            ],
        ];
    }

    /**
     * Get total number of patients
     * 
     * @return int Number of patients
     */
    public static function getPatientsCount()
    {
        // Check if patients table exists
        if (!self::tableExists('hm_patients')) {
            return 0;
        }
        
        $wpdb = self::getWpdb();
        $count = self::getVar("SELECT COUNT(*) FROM {$wpdb->prefix}hm_patients");
        
        return (int) ($count ?: 0);
    }

    /**
     * Get total number of doctors
     * 
     * @return int Number of doctors
     */
    public static function getDoctorsCount()
    {
        $doctors = get_users(['role' => 'doctor']);
        return count($doctors);
    }

    /**
     * Get total number of appointments
     * 
     * @return int Number of appointments
     */
    public static function getAppointmentsCount()
    {
        // Check if appointments table exists
        if (!self::tableExists('hm_appointments')) {
            return 0;
        }
        
        $wpdb = self::getWpdb();
        $count = self::getVar("SELECT COUNT(*) FROM {$wpdb->prefix}hm_appointments");
        
        return (int) ($count ?: 0);
    }

    /**
     * Get total number of departments
     * 
     * @return int Number of departments
     */
    public static function getDepartmentsCount()
    {
        // Check if departments table exists
        if (!self::tableExists('hm_departments')) {
            return 0;
        }
        
        $wpdb = self::getWpdb();
        $count = self::getVar("SELECT COUNT(*) FROM {$wpdb->prefix}hm_departments");
        
        return (int) ($count ?: 0);
    }

    /**
     * Get inventory summary statistics
     * 
     * @return array Inventory summary data
     */
    public static function getInventorySummary()
    {
        $default_summary = [
            'total_items' => 0,
            'critical_items' => 0,
            'expiring_soon' => 0,
            'expired_items' => 0,
            'out_of_stock' => 0,
            'total_value' => 0
        ];
        
        // Check if inventory table exists
        if (!self::tableExists('hm_inventory')) {
            return $default_summary;
        }
        
        $wpdb = self::getWpdb();
        $inventory_summary = $wpdb->get_row("
            SELECT 
                COUNT(*) as total_items,
                COUNT(CASE WHEN quantity <= reorder_level THEN 1 END) as critical_items,
                COUNT(CASE WHEN expiry_date IS NOT NULL AND expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY) AND expiry_date >= CURDATE() THEN 1 END) as expiring_soon,
                COUNT(CASE WHEN expiry_date IS NOT NULL AND expiry_date < CURDATE() THEN 1 END) as expired_items,
                COUNT(CASE WHEN status = 'Out of Stock' THEN 1 END) as out_of_stock,
                SUM(quantity * COALESCE(cost, 0)) as total_value
            FROM {$wpdb->prefix}hm_inventory
        ", ARRAY_A);
        
        if ($wpdb->last_error) {
            self::logError('DashboardService', 'getInventorySummary', $wpdb->last_error);
            return $default_summary;
        }
        
        return $inventory_summary ?: $default_summary;
    }

    /**
     * Get recent activities from audit logs
     * 
     * @param int $limit Number of activities to return
     * @return array Recent activities
     */
    public static function getRecentActivities($limit = 5)
    {
        global $wpdb;
        
        // Check if audit logs table exists
        if (!self::tableExists('hm_audit_logs')) {
            return [];
        }
        
        $activities = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}hm_audit_logs 
                ORDER BY created_at DESC 
                LIMIT %d",
                $limit
            )
        );
        
        if ($wpdb->last_error) {
            error_log('DashboardService::getRecentActivities error: ' . $wpdb->last_error);
            return [];
        }
        
        $formatted_activities = [];
        if ($activities) {
            foreach ($activities as $activity) {
                $activity->created_at = mysql2date('F j, Y g:i a', $activity->created_at);
                $formatted_activities[] = $activity;
            }
        }
        
        return $formatted_activities;
    }

    /**
     * Get upcoming appointments with patient and doctor details
     * 
     * @param int $limit Number of appointments to return
     * @param int|null $doctor_id only this doctor's (hm_doctors.ID), not yet cancelled or done
     * @return array Upcoming appointments
     */
    public static function getUpcomingAppointments($limit = 5, $doctor_id = null)
    {
        global $wpdb;
        
        // Check if required tables exist
        if (!self::tableExists('hm_appointments')) {
            return [];
        }
        
        $appointments = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT a.*, 
                        p.first_name, p.last_name,
                        d.first_name as doctor_first_name, d.last_name as doctor_last_name,
                        CONCAT(d.first_name, ' ', d.last_name) as doctor_name
                FROM {$wpdb->prefix}hm_appointments a
                LEFT JOIN {$wpdb->prefix}hm_patients p ON a.patient_id = p.ID
                LEFT JOIN {$wpdb->prefix}hm_doctors d ON a.doctor_id = d.ID
                WHERE a.appointment_date >= CURDATE()" . ($doctor_id ? $wpdb->prepare(" AND a.doctor_id = %d AND a.status NOT IN ('cancelled','completed','no_show')", $doctor_id) : '') . "
                ORDER BY a.appointment_date ASC, a.appointment_time ASC
                LIMIT %d",
                $limit
            )
        );

        if ($wpdb->last_error) {
            error_log('DashboardService::getUpcomingAppointments error: ' . $wpdb->last_error);
            return [];
        }
        
        $formatted_appointments = [];
        if ($appointments) {
            foreach ($appointments as $appointment) {
                if (isset($appointment->appointment_date)) {
                    $appointment->formatted_date = mysql2date('F j, Y', $appointment->appointment_date);
                }
                $formatted_appointments[] = $appointment;
            }
        }
        
        return $formatted_appointments;
    }

    /**
     * Get default stats structure with zero values for error cases
     * 
     * @return array Default dashboard statistics
     */
    public static function getDefaultStats()
    {
        return [
            'patients_count' => 0,
            'doctors_count' => 0,
            'appointments_count' => 0,
            'departments_count' => 0,
            'inventory_summary' => [
                'total_items' => 0,
                'critical_items' => 0,
                'expiring_soon' => 0,
                'expired_items' => 0,
                'out_of_stock' => 0,
                'total_value' => 0
            ],
            'recent_activities' => [],
            'upcoming_appointments' => [],
        ];
    }
}
