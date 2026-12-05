<?php

namespace HospitalManager\Services;

use HospitalManager\Models\Visitation;
use HospitalManager\Models\Patient;
use HospitalManager\Models\Doctor;
use Exception;

/**
 * Service class for visitation-related business logic
 */
class VisitationService extends BaseService
{
    /**
     * Get visitations with enhanced filtering and pagination
     * 
     * @param array $query_params Query parameters including pagination, sorting, and filtering
     * @return array Visitation data with related information
     */
    public static function getVisitations(array $query_params = [])
    {
        return self::executeCached('getVisitations', $query_params, function() use ($query_params) {
            return self::getVisitationsUncached($query_params);
        });
    }

    /**
     * Get visitations without caching (internal method)
     * 
     * @param array $query_params Query parameters including pagination, sorting, and filtering
     * @return array Visitation data with related information
     */
    private static function getVisitationsUncached(array $query_params = [])
    {
        $wpdb = self::getWpdb();

        try {
            // Initialize parameters
            $params = $query_params['params'] ?? $query_params;
            \HospitalManager\Helpers\DebugLog::payload('VisitationService::getVisitations called with params', $params);
            
            // Default parameters
            $page = isset($params['page']) ? max(1, intval($params['page'])) : 1;
            $perPage = isset($params['per_page']) ? min(100, max(1, intval($params['per_page']))) : 20;
            
            // Initialize tables
            $visitations_table = $wpdb->prefix . 'hm_visitations';
            $patients_table = $wpdb->prefix . 'hm_patients';
            $doctors_table = $wpdb->prefix . 'hm_doctors';
            
            // Base query - join with patient and doctor tables to get names
            $query = "
                SELECT 
                    v.*,
                    CONCAT(p.first_name, ' ', p.last_name) as patient_name,
                    CONCAT(d.first_name, ' ', d.last_name) as doctor_name
                FROM {$visitations_table} v
                LEFT JOIN {$patients_table} p ON v.patient_id = p.ID
                LEFT JOIN {$doctors_table} d ON v.doctor_id = d.ID
                WHERE 1=1
            ";
            
            $countQuery = "SELECT COUNT(v.ID) FROM {$visitations_table} v WHERE 1=1";
            $values = [];
            
            // Apply role-based restrictions
            $user = wp_get_current_user();
            if (in_array('patient', $user->roles)) {
                // Patients can only see their own visitations
                $query .= " AND v.patient_id = %d";
                $countQuery .= " AND v.patient_id = %d";
                // A patient login without a patient record sees nothing (this used
                // to be a fatal "property on null").
                $own = Patient::findByUserId( $user->ID );
                $values[] = $own ? (int) $own->ID : 0;
                \HospitalManager\Helpers\DebugLog::line('VisitationService::getVisitations - Role restriction: patient can only see own visitations');
            }
            
            // Doctors: visits of patients in their appointment schedule (and their own visits)
            $scope = AccessPolicy::readScopeDoctorId($user, 'view_patient_records');
            if ($scope !== null) {
                $in = " AND v.patient_id IN (" . AccessPolicy::doctorPatientsSql($scope) . ")";
                $query .= $in;
                $countQuery .= $in;
            }

            if (!empty($params['doctor_id'])) {
                $query .= " AND v.doctor_id = %d";
                $countQuery .= " AND v.doctor_id = %d";
                $values[] = intval($params['doctor_id']);
                \HospitalManager\Helpers\DebugLog::line('VisitationService::getVisitations - Filter by doctor: ' . $params['doctor_id']);
            }
            
            if (!empty($params['date'])) {
                $query .= " AND DATE(v.date) = %s";
                $countQuery .= " AND DATE(v.date) = %s";
                $values[] = $params['date'];
                \HospitalManager\Helpers\DebugLog::line('VisitationService::getVisitations - Filter by exact date: ' . $params['date']);
            }
            
            // Handle date range filtering
            if (!empty($params['date_from'])) {
                $query .= " AND DATE(v.date) >= %s";
                $countQuery .= " AND DATE(v.date) >= %s";
                $values[] = sanitize_text_field($params['date_from']);
                \HospitalManager\Helpers\DebugLog::line('VisitationService::getVisitations - Filter by date from: ' . $params['date_from']);
            }
            
            if (!empty($params['date_to'])) {
                $query .= " AND DATE(v.date) <= %s";
                $countQuery .= " AND DATE(v.date) <= %s";
                $values[] = sanitize_text_field($params['date_to']);
                \HospitalManager\Helpers\DebugLog::line('VisitationService::getVisitations - Filter by date to: ' . $params['date_to']);
            }
            
            // Add search functionality
            if (!empty($params['search'])) {
                $search = '%' . $wpdb->esc_like($params['search']) . '%';
                $query .= " AND (
                    CONCAT(p.first_name, ' ', p.last_name) LIKE %s OR
                    CONCAT(d.first_name, ' ', d.last_name) LIKE %s 
                )";
                $countQuery .= " AND (
                    v.patient_id IN (SELECT ID FROM {$patients_table} WHERE CONCAT(first_name, ' ', last_name) LIKE %s) OR
                    v.doctor_id IN (SELECT ID FROM {$doctors_table} WHERE CONCAT(first_name, ' ', last_name) LIKE %s) 
                )";
                $values[] = $search;
                $values[] = $search;
                \HospitalManager\Helpers\DebugLog::payload('VisitationService::getVisitations - Filter by search', $params);
            }
            
            // Handle status filtering if applicable
            if (!empty($params['status'])) {
                $query .= " AND v.status = %s";
                $countQuery .= " AND v.status = %s";
                $values[] = sanitize_text_field($params['status']);
                \HospitalManager\Helpers\DebugLog::line('VisitationService::getVisitations - Filter by status: ' . $params['status']);
            }
            
            // Get total count for pagination
            $count_values = $values; // Copy values for count query
            $prepared_count = self::prepareIf($countQuery, $count_values);
            $total = (int)$wpdb->get_var($prepared_count);
            
            // Apply sorting
            $sortField = !empty($params['sort_by']) ? $params['sort_by'] : 'date';
            $sortOrder = !empty($params['sort_order']) && strtolower($params['sort_order']) === 'asc' ? 'ASC' : 'DESC';
            
            // Validate sort field to prevent SQL injection
            $allowed_sort_fields = ['date', 'patient_name', 'doctor_name', 'complaint', 'diagnosis', 'created_at'];
            if (!in_array($sortField, $allowed_sort_fields)) {
                $sortField = 'date'; // Default to date if invalid sort field
            }
            
            // Special case for patient name sorting
            if ($sortField === 'patient_name') {
                $query .= " ORDER BY patient_name {$sortOrder}, v.date DESC";
            } 
            // Special case for doctor name sorting
            else if ($sortField === 'doctor_name') {
                $query .= " ORDER BY doctor_name {$sortOrder}, v.date DESC";
            }
            // Standard field sorting
            else {
                // Add 'v.' prefix if the field is from the main visitations table
                $prefix = in_array($sortField, ['date', 'complaint', 'diagnosis', 'created_at']) ? 'v.' : '';
                $query .= " ORDER BY {$prefix}{$sortField} {$sortOrder}";
            }
            
            // Apply pagination
            $offset = ($page - 1) * $perPage;
            $query .= " LIMIT %d OFFSET %d";
            $values[] = $perPage;
            $values[] = $offset;
            
            // Execute query
            $prepared_query = $wpdb->prepare($query, $values);
            $items = $wpdb->get_results($prepared_query);
            \HospitalManager\Helpers\DebugLog::line('Query returned ' . count($items) . ' visitations');
            
            // Process results
            $visitations = [];
            if ($items) {
                foreach ($items as $item) {
                    $visitationArray = (array)$item;
                    
                    // Ensure numeric values are properly typed
                    $visitationArray['ID'] = (int) $visitationArray['ID'];
                    $visitationArray['patient_id'] = (int) $visitationArray['patient_id'];
                    $visitationArray['doctor_id'] = (int) $visitationArray['doctor_id'];
                    
                    // Handle nullable or empty fields with defaults
                    $visitationArray['time'] = $visitationArray['time'] ?? null;
                    $visitationArray['complaint'] = $visitationArray['complaint'] ?? '';
                    $visitationArray['diagnosis'] = $visitationArray['diagnosis'] ?? '';
                    $visitationArray['treatment'] = $visitationArray['treatment'] ?? '';
                    $visitationArray['notes'] = $visitationArray['notes'] ?? '';
                    $visitationArray['status'] = $visitationArray['status'] ?? '';
                    
                    // Handle JSON fields if needed
                    if (!empty($visitationArray['vital_signs']) && is_string($visitationArray['vital_signs'])) {
                        $decoded = json_decode($visitationArray['vital_signs'], true);
                        if (json_last_error() === JSON_ERROR_NONE) {
                            $visitationArray['vital_signs'] = $decoded;
                        }
                    } else {
                        $visitationArray['vital_signs'] = null;
                    }
                    
                    $visitations[] = $visitationArray;
                }
            }
            
            // Calculate pagination info
            $last_page = ceil($total / $perPage);
            
            // Handle database errors
            if ($wpdb->last_error) {
                \HospitalManager\Helpers\DebugLog::line('Database error in VisitationService::getVisitations: ' . $wpdb->last_error);
                \HospitalManager\Helpers\DebugLog::payload('VisitationService::getVisitations - Query', $wpdb->last_query);
                throw new Exception('Database query failed');
            }
            
            // Debug logging
            \HospitalManager\Helpers\DebugLog::line('VisitationService::getVisitations executed: Found ' . count($visitations) . ' visitations, Total: ' . $total);
            
            // Return data in a format consistent with existing API
            return [
                'visitations' => (object)[
                    'items' => $visitations,
                    'currentPage' => (int)$page,
                    'lastPage' => $last_page,
                    'perPage' => (int)$perPage,
                    'total' => (int)$total
                ],
                'meta' => [
                    'current_page' => (int)$page,
                    'last_page' => $last_page,
                    'per_page' => (int)$perPage,
                    'total' => (int)$total
                ]
            ];

        } catch (\Exception $e) {
            error_log('Exception in VisitationService::getVisitations: ' . $e->getMessage());
            \HospitalManager\Helpers\DebugLog::line('Stack trace: ' . $e->getTraceAsString());
            throw new Exception('Failed to retrieve visitations: ' . $e->getMessage());
        }
    }
    
    /**
     * Get a single visitation record by ID with related information
     * 
     * @param int $id The visitation ID
     * @return array|false Visitation data with related information, or false if not found
     * @throws Exception If there's a database error
     */
    public static function getVisitation(int $id)
    {
        return self::executeCached('getVisitation', ['id' => $id], function() use ($id) {
            return self::getVisitationUncached($id);
        }, 1800); // Cache for 30 minutes
    }

    /**
     * Get a single visitation record without caching (internal method)
     * 
     * @param int $id The visitation ID
     * @return array|false Visitation data with related information, or false if not found
     * @throws Exception If there's a database error
     */
    private static function getVisitationUncached(int $id)
    {
        $wpdb = self::getWpdb();

        try {
            // Initialize tables
            $visitations_table = $wpdb->prefix . 'hm_visitations';
            $patients_table = $wpdb->prefix . 'hm_patients';
            $doctors_table = $wpdb->prefix . 'hm_doctors';
            
            // Query to get visitation with patient and doctor information
            $query = "
                SELECT 
                    v.*,
                    CONCAT(p.first_name, ' ', p.last_name) as patient_name,
                    CONCAT(d.first_name, ' ', d.last_name) as doctor_name
                FROM {$visitations_table} v
                LEFT JOIN {$patients_table} p ON v.patient_id = p.ID
                LEFT JOIN {$doctors_table} d ON v.doctor_id = d.ID
                WHERE v.ID = %d
                LIMIT 1
            ";
            
            $prepared_query = $wpdb->prepare($query, $id);
            $visitation = $wpdb->get_row($prepared_query);
            
            // Check if visitation exists
            if (!$visitation) {
                return false;
            }
            
            // Convert to array
            $visitationArray = (array)$visitation;
            
            // Ensure numeric values are properly typed
            $visitationArray['ID'] = (int) $visitationArray['ID'];
            $visitationArray['patient_id'] = (int) $visitationArray['patient_id'];
            $visitationArray['doctor_id'] = (int) $visitationArray['doctor_id'];
            
            // Handle nullable or empty fields with defaults
            $visitationArray['time'] = $visitationArray['time'] ?? null;
            $visitationArray['complaint'] = $visitationArray['complaint'] ?? '';
            $visitationArray['diagnosis'] = $visitationArray['diagnosis'] ?? '';
            $visitationArray['treatment'] = $visitationArray['treatment'] ?? '';
            $visitationArray['notes'] = $visitationArray['notes'] ?? '';
            $visitationArray['status'] = $visitationArray['status'] ?? '';
            
            // Handle JSON fields if needed
            if (!empty($visitationArray['vital_signs']) && is_string($visitationArray['vital_signs'])) {
                $decoded = json_decode($visitationArray['vital_signs'], true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $visitationArray['vital_signs'] = $decoded;
                }
            } else {
                $visitationArray['vital_signs'] = null;
            }
            
            // Check user permission to view this visitation
            $user = wp_get_current_user();
            if (in_array('patient', $user->roles) && (int) $visitationArray['patient_id'] !== Patient::get_pid_from_wp($user->ID)) {
                // Patients can only see their own visitations
                \HospitalManager\Helpers\DebugLog::line('VisitationService::getVisitation - Permission denied: patient attempted to view another patient\'s visitation');
                return false;
            }
            
            // Log successful retrieval
            \HospitalManager\Helpers\DebugLog::line('VisitationService::getVisitation - Successfully retrieved visitation #' . $id);
            
            return $visitationArray;
            
        } catch (\Exception $e) {
            error_log('Exception in VisitationService::getVisitation: ' . $e->getMessage());
            \HospitalManager\Helpers\DebugLog::line('Stack trace: ' . $e->getTraceAsString());
            throw new Exception('Failed to retrieve visitation: ' . $e->getMessage());
        }
    }
}