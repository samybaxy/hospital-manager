<?php

namespace HospitalManager\Services;

class RoleService extends BaseService
{
    // Hospital roles
    const ROLE_ADMIN = 'administrator';
    const ROLE_DOCTOR = 'doctor';
    const ROLE_CASHIER = 'hospital_cashier';
    const ROLE_OPD = 'hospital_opd';

    /** Earlier role names, moved to their replacements by migrateLegacyRoles(). */
    const LEGACY_ROLES = ['hospital_staff' => 'hospital_opd', 'hospital_nurse' => 'hospital_cashier'];
    const LEGACY_DEMO_LOGINS = ['demo_hospital_staff' => 'demo_hospital_opd', 'demo_hospital_nurse' => 'demo_hospital_cashier'];
    const ROLE_PATIENT = 'patient';
    const ROLE_LAB_TECH = 'lab_tech';
    const ROLE_DESK_OFFICER = 'developer';
    const ROLE_INVENTORY_MANAGER = 'inventory_manager';
    const ROLE_PHARMACY = 'pharmacy_staff';

    // Grouped permissions for better organization
    const INVENTORY_PERMISSIONS = [
        'inventory_view',
        'inventory_create',
        'inventory_edit',
        'inventory_delete',
        'inventory_export',
        'inventory_reports',
        'inventory_bulk_operations',
        'inventory_critical_items',
    ];

    const ACCESS_PERMISSIONS = [
        'access_patients',
        'access_doctors',
        'access_departments',
        'access_appointments',
        'access_visitations',
        'access_chat',
        'access_notifications',
        'access_audit_log',
        'access_billing',
        'access_inventory',
        'access_reports',
        'access_statistics',
        'access_settings',
        'access_lab_dashboard',
    ];

    /**
     * Get all permissions for a role
     * 
     * @param string $role Role name
     * @return array Array of permissions
     */
    public static function getRolePermissions($role)
    {
        // Define action-specific capabilities
        $action_capabilities = [
            'create_patients',
            'edit_patients', 
            'delete_patients',
            'schedule_appointments',
            'add_visitation',
            'edit_visitation',
            'manage_medical_reports',
            'add_lab_results',
            'edit_lab_results',
            'delete_lab_results',
        ];

        $role_permissions = [
            self::ROLE_ADMIN => array_merge(
                self::INVENTORY_PERMISSIONS, 
                self::ACCESS_PERMISSIONS,
                // Admin gets all action capabilities EXCEPT schedule_appointments
                array_diff($action_capabilities, ['schedule_appointments'])
            ),
            self::ROLE_INVENTORY_MANAGER => array_merge(
                self::INVENTORY_PERMISSIONS,
                ['access_inventory', 'access_reports', 'access_notifications']
            ),
            self::ROLE_PHARMACY => array_merge(
                array_diff(self::INVENTORY_PERMISSIONS, ['inventory_delete', 'inventory_bulk_operations']),
                ['access_inventory', 'access_patients', 'access_reports', 'access_notifications']
            ),
            self::ROLE_DOCTOR => [
                'inventory_view',
                'inventory_reports', 
                'inventory_critical_items',
                'access_patients',
                'access_doctors',
                'access_departments',
                'access_appointments',
                'access_visitations',
                'access_chat',
                'access_notifications',
                'access_reports',
                'access_lab_dashboard',
                'create_patients',
                'edit_patients',
                'add_visitation',
                'edit_visitation',
                'add_lab_results',
                'edit_lab_results',
            ],
            // Takes payments: bills, receipts, today's takings. No clinical records.
            self::ROLE_CASHIER => [
                'access_billing',
                'access_notifications',
            ],
            self::ROLE_OPD => [
                'inventory_view',
                'access_patients',
                'access_doctors',
                'access_departments',
                'access_appointments',
                'access_visitations',
                'access_notifications',
                'access_reports',
                'access_lab_dashboard',
                'create_patients',
                'edit_patients',
                'schedule_appointments',
            ],
            self::ROLE_LAB_TECH => [
                'access_patients',
                'access_notifications',
                'access_lab_dashboard',
                'add_lab_results',
                'edit_lab_results',
            ],
            self::ROLE_DESK_OFFICER => [
                'access_patients',
                'access_doctors',
                'access_departments',
                'access_appointments',
                'access_visitations',
                'access_notifications',
                'access_reports',
                'access_lab_dashboard',
                'create_patients',
                'edit_patients',
            ],
            self::ROLE_PATIENT => [
                'access_doctors',
                'access_appointments',
                'access_visitations',
                'access_chat',
                'access_notifications',
                'access_reports',
                'access_lab_dashboard',
            ],
        ];

        return $role_permissions[$role] ?? [];
    }

    /**
     * Initialize all custom roles for the hospital management system
     */
    public static function initializeRoles()
    {
        self::add_roles();
        self::migrateLegacyRoles();
        self::initializeInventoryRoles();
        
        // Sync all role capabilities to ensure consistency
        self::syncRoleCapabilities();
    }

    /**
     * hospital_staff became hospital_opd (OPD officer) and hospital_nurse became
     * hospital_cashier. Move users on the old roles to the new ones, drop the old
     * roles, and rename the demo accounts (staging) to match. Safe to run again.
     */
    public static function migrateLegacyRoles()
    {
        global $wpdb;
        foreach (self::LEGACY_ROLES as $old => $new) {
            if (!get_role($new)) {
                continue;
            }
            foreach (get_users(['role' => $old]) as $user) {
                $user->add_role($new);
                $user->remove_role($old);
            }
            if (get_role($old)) {
                remove_role($old);
            }
        }
        foreach (self::LEGACY_DEMO_LOGINS as $old => $new) {
            $id = username_exists($old);
            if (!$id || username_exists($new)) {
                continue;
            }
            $changes = ['user_login' => $new, 'user_nicename' => sanitize_title($new)];
            $old_email = str_replace('demo_', '', $old) . '@example.com';
            $user = get_userdata($id);
            if ($user && $user->user_email === $old_email && !email_exists(str_replace('demo_', '', $new) . '@example.com')) {
                $changes['user_email'] = str_replace('demo_', '', $new) . '@example.com';
            }
            $wpdb->update($wpdb->users, $changes, ['ID' => $id]);
            clean_user_cache($id);
        }
    }

    /**
     * Add all hospital-specific roles
     */
    private static function add_roles()
    {
        // Define common route access capabilities
        $route_capabilities = [
            'access_patients' => 'Access to patients page',
            'access_doctors' => 'Access to doctors page',
            'access_departments' => 'Access to departments page',
            'access_appointments' => 'Access to appointments page',
            'access_visitations' => 'Access to visitations page',
            'access_chat' => 'Access to chat feature',
            'access_notifications' => 'Access to notifications',
            'access_audit_log' => 'Access to audit logs',
            'access_billing' => 'Access to billing system',
            'access_inventory' => 'Access to inventory management',
            'access_reports' => 'Access to reports',
            'access_statistics' => 'Access to statistics',
            'access_settings' => 'Access to system settings',
            'access_lab_dashboard' => 'Access to laboratory dashboard',
        ];

        // Register all capabilities with WordPress
        foreach ($route_capabilities as $capability => $description) {
            if (!get_role('administrator')->has_cap($capability)) {
                // Only add if the capability doesn't exist already
                add_role('temp_role', 'Temporary Role', [$capability => true]);
                remove_role('temp_role');
            }
        }

        // Update existing administrator role with hospital capabilities
        $admin_role = get_role('administrator');
        if ($admin_role) {
            $admin_capabilities = [
                'read' => true,
                'access_hospital_manager' => true,
                'view_patients' => true,
                'create_patients' => true,  // Fixed: Admin should be able to create patients
                'edit_patients' => true,   // Fixed: Admin should be able to edit patients
                'delete_patients' => true,
                'schedule_appointments' => false, // Fixed: Admin should be able to schedule appointments
                'add_visitation' => true,
                'edit_visitation' => true,
                'manage_medical_reports' => true,
                'add_lab_results' => true,
                'edit_lab_results' => true,
                'delete_lab_results' => true,
                // Grant all route access capabilities to administrators
                'access_patients' => true,
                'access_doctors' => true,
                'access_departments' => true,
                'access_appointments' => false,
                'access_visitations' => true,
                'access_chat' => true,
                'access_notifications' => true,
                'access_audit_log' => true,
                'access_billing' => true,
                'access_inventory' => true,
                'access_reports' => true,
                'access_statistics' => true,
                'access_settings' => true,
                'access_lab_dashboard' => true,
            ];
            
            foreach ($admin_capabilities as $cap => $enabled) {
                $admin_role->add_cap($cap, $enabled);
            }
        }

        // Add Doctor role
        add_role('doctor', 'Doctor', [
            'read' => true,
            'access_hospital_manager' => true,
            'create_patients' => false, // patients are registered by the OPD
            'edit_patient' => false,
            'delete_patients' => false,
            'edit_doctors' => false,
            'add_lab_results' => false,
            'edit_lab_results' => false,
            'delete_lab_results' => false,
            'schedule_appointments' => false,
            'add_visitation' => true,
            'edit_visitation' => true,
            'access_own_records' => true,
            'access_patients' => true,
            'access_doctors' => true,
            'access_departments' => true,
            'access_appointments' => true,
            'access_visitations' => true,
            'access_chat' => true,
            'access_notifications' => true,
            'access_audit_log' => false,
            'access_billing' => false,
            'access_inventory' => false,
            'access_reports' => true,
            'access_statistics' => true,
            'access_settings' => false,
            'access_lab_dashboard' => true,
        ]);

        // Add Patient role
        add_role('patient', 'Patient', [
            'read' => true,
            'access_hospital_manager' => true,
            'create_patients' => false,
            'edit_patients' => false,
            'edit_doctors' => false,
            'delete_patients' => false,
            'add_lab_results' => false,
            'edit_lab_results' => false,
            'delete_lab_results' => false,
            'access_own_records' => true,
            'access_patients' => false,
            'access_doctors' => true,
            'access_departments' => false,
            'access_appointments' => true,
            'access_visitations' => true,
            'access_chat' => true,
            'access_notifications' => true,
            'access_audit_log' => false,
            'access_billing' => false,
            'access_inventory' => false,
            'access_reports' => true,
            'access_statistics' => false,
            'access_settings' => false,
            'access_lab_dashboard' => true,
        ]);

        // Add Lab Technician role
        add_role('lab_tech', 'Lab Technician', [
            'read' => true,
            'access_hospital_manager' => true,
            'manage_medical_reports' => false,
            'create_patients' => false,
            'edit_patients' => false,
            'edit_doctors' => false,
            'delete_patients' => false,
            'add_lab_results' => false,
            'edit_lab_results' => false,
            'delete_lab_results' => false,
            'access_patients' => true,
            'access_doctors' => false,
            'access_departments' => false,
            'access_appointments' => false,
            'access_visitations' => false,
            'access_chat' => false,
            'access_notifications' => true,
            'access_audit_log' => false,
            'access_billing' => false,
            'access_inventory' => false,
            'access_reports' => false,
            'access_statistics' => false,
            'access_settings' => false,
            'access_lab_dashboard' => true,
        ]);

        // Add Developer role
        add_role('developer', 'Developer', [
            'read' => true,
            'access_hospital_manager' => true,
            'create_patients' => true,
            'edit_patients' => true,
            'edit_doctors' => false,
            'delete_patients' => false,
            'schedule_appointments' => false,
            'add_lab_results' => false,
            'edit_lab_results' => false,
            'delete_lab_results' => false,
            'access_patients' => true,
            'access_doctors' => true,
            'access_departments' => true,
            'access_appointments' => true,
            'access_visitations' => true,
            'access_chat' => false,
            'access_notifications' => true,
            'access_audit_log' => false,
            'access_billing' => false,
            'access_inventory' => false,
            'access_reports' => true,
            'access_statistics' => false,
            'access_settings' => false,
            'access_lab_dashboard' => true,
        ]);
        
        // Cashier: takes payments (Billing). No clinical records.
        add_role('hospital_cashier', 'Cashier', [
            'read' => true,
            'access_hospital_manager' => true,
            'access_billing' => true,
            'access_notifications' => true,
        ]);

        // OPD officer: runs the outpatient department (registration, booking, the day's queue)
        add_role('hospital_opd', 'OPD Officer', [
            'read' => true,
            'access_hospital_manager' => true,
            'create_patients' => true,
            'edit_patients' => true,
            'edit_doctors' => false,
            'delete_patients' => false,
            'schedule_appointments' => true,
            'add_lab_results' => false,
            'edit_lab_results' => false,
            'delete_lab_results' => false,
            'access_patients' => true,
            'access_doctors' => true,
            'access_departments' => true,
            'access_appointments' => true,
            'access_visitations' => false,
            'access_chat' => true,
            'access_notifications' => true,
            'access_audit_log' => false,
            'access_billing' => true,
            'access_inventory' => false,
            'access_reports' => true,
            'access_statistics' => true,
            'access_settings' => false,
            'access_lab_dashboard' => false,
        ]);
    }

    /**
     * Initialize hospital-specific roles and capabilities for inventory
     */
    private static function initializeInventoryRoles()
    {
        // Remove default roles if needed and add hospital-specific roles
        $roles = [
            self::ROLE_ADMIN => [
                'display_name' => 'Hospital Administrator',
                'capabilities' => array_merge(
                    get_role('administrator')->capabilities ?? [],
                    array_fill_keys(self::getRolePermissions(self::ROLE_ADMIN), true)
                )
            ],
            self::ROLE_INVENTORY_MANAGER => [
                'display_name' => 'Inventory Manager',
                'capabilities' => array_fill_keys(self::getRolePermissions(self::ROLE_INVENTORY_MANAGER), true)
            ],
            self::ROLE_PHARMACY => [
                'display_name' => 'Pharmacy Staff',
                'capabilities' => array_fill_keys(self::getRolePermissions(self::ROLE_PHARMACY), true)
            ],
        ];

        foreach ($roles as $role_name => $role_data) {
            // Remove existing role to update capabilities
            remove_role($role_name);
            
            // Add role with updated capabilities
            add_role($role_name, $role_data['display_name'], $role_data['capabilities']);
        }

        // Grant inventory permissions to existing roles
        self::updateExistingRolesWithInventoryPermissions();

        // Grant inventory permissions to WordPress admin
        $admin_role = get_role('administrator');
        if ($admin_role) {
            foreach (self::getRolePermissions(self::ROLE_ADMIN) as $capability) {
                $admin_role->add_cap($capability);
            }
        }
    }

    /**
     * Update existing roles with inventory permissions
     */
    private static function updateExistingRolesWithInventoryPermissions()
    {
        $existing_roles = [
            'doctor' => self::getRolePermissions(self::ROLE_DOCTOR),
            'patient' => self::getRolePermissions(self::ROLE_PATIENT),
            'lab_tech' => self::getRolePermissions(self::ROLE_LAB_TECH),
            'developer' => self::getRolePermissions(self::ROLE_DESK_OFFICER),
        ];

        $existing_roles['hospital_cashier'] = self::getRolePermissions(self::ROLE_CASHIER);
        $existing_roles['hospital_opd'] = self::getRolePermissions(self::ROLE_OPD);
        
        foreach ($existing_roles as $role_name => $permissions) {
            $role = get_role($role_name);
            if ($role) {
                foreach ($permissions as $permission) {
                    $role->add_cap($permission);
                }
            }
        }
    }

    /**
     * Get route access map based on user role
     * 
     * @param string $user_role User role name
     * @return array Route access map with route keys and boolean values
     */
    public static function getRouteAccessMap($user_role)
    {
        if (!$user_role) {
            return [];
        }
        
        $role = get_role($user_role);
        
        if (!$role) {
            return [];
        }
        
        // Get all capabilities for this role
        $capabilities = $role->capabilities;
        
        // Map route access capabilities to route names
        $route_access_map = [
            // Route access capabilities
            'patients' => isset($capabilities['access_patients']) ? $capabilities['access_patients'] : false,
            'doctors' => isset($capabilities['access_doctors']) ? $capabilities['access_doctors'] : false,
            'departments' => isset($capabilities['access_departments']) ? $capabilities['access_departments'] : false,
            'appointments' => isset($capabilities['access_appointments']) ? $capabilities['access_appointments'] : false,
            'visitations' => isset($capabilities['access_visitations']) ? $capabilities['access_visitations'] : false,
            'chat' => isset($capabilities['access_chat']) ? $capabilities['access_chat'] : false,
            'notifications' => isset($capabilities['access_notifications']) ? $capabilities['access_notifications'] : false,
            'audit_log' => isset($capabilities['access_audit_log']) ? $capabilities['access_audit_log'] : false,
            'billing' => isset($capabilities['access_billing']) ? $capabilities['access_billing'] : false,
            'inventory' => isset($capabilities['access_inventory']) ? $capabilities['access_inventory'] : false,
            'reports' => isset($capabilities['access_reports']) ? $capabilities['access_reports'] : false,
            'statistics' => isset($capabilities['access_statistics']) ? $capabilities['access_statistics'] : false,
            'settings' => isset($capabilities['access_settings']) ? $capabilities['access_settings'] : false,
            'lab_dashboard' => isset($capabilities['access_lab_dashboard']) ? $capabilities['access_lab_dashboard'] : false,
            
            // Action-specific capabilities - these are crucial for proper access control
            'create_patients' => isset($capabilities['create_patients']) ? $capabilities['create_patients'] : false,
            'edit_patients' => isset($capabilities['edit_patients']) ? $capabilities['edit_patients'] : false,
            'delete_patients' => isset($capabilities['delete_patients']) ? $capabilities['delete_patients'] : false,
            'schedule_appointments' => isset($capabilities['schedule_appointments']) ? $capabilities['schedule_appointments'] : false,
            'add_visitation' => isset($capabilities['add_visitation']) ? $capabilities['add_visitation'] : false,
            'edit_visitation' => isset($capabilities['edit_visitation']) ? $capabilities['edit_visitation'] : false,
            'manage_medical_reports' => isset($capabilities['manage_medical_reports']) ? $capabilities['manage_medical_reports'] : false,
            'add_lab_results' => isset($capabilities['add_lab_results']) ? $capabilities['add_lab_results'] : false,
            'edit_lab_results' => isset($capabilities['edit_lab_results']) ? $capabilities['edit_lab_results'] : false,
            'delete_lab_results' => isset($capabilities['delete_lab_results']) ? $capabilities['delete_lab_results'] : false,
        ];
        
        return $route_access_map;
    }

    /**
     * Check if current user has specific inventory permission
     */
    public static function hasPermission($permission)
    {
        return current_user_can($permission);
    }

    /**
     * The roles hold inventory_view, inventory_create, ... (INVENTORY_PERMISSIONS).
     * These checks used to ask for manage_inventory / view_inventory, which no role
     * has, so only WordPress administrators (manage_options) could use inventory.
     */
    private static function hasInventoryCap($capability)
    {
        return current_user_can($capability) || current_user_can('manage_options');
    }

    /**
     * Check if user can view inventory
     *
     * @return bool
     */
    public static function canViewInventory()
    {
        return self::hasInventoryCap('inventory_view');
    }

    /**
     * Check if user can create inventory items
     *
     * @return bool
     */
    public static function canCreateInventory()
    {
        return self::hasInventoryCap('inventory_create');
    }

    /**
     * Check if user can edit inventory items
     *
     * @return bool
     */
    public static function canEditInventory()
    {
        return self::hasInventoryCap('inventory_edit');
    }

    /**
     * Check if user can delete inventory items
     *
     * @return bool
     */
    public static function canDeleteInventory()
    {
        return self::hasInventoryCap('inventory_delete');
    }

    /**
     * Check if user can view critical items
     *
     * @return bool
     */
    public static function canViewCriticalItems()
    {
        return self::hasInventoryCap('inventory_critical_items');
    }

    /**
     * Check if user can view reports
     *
     * @return bool
     */
    public static function canViewReports()
    {
        return self::hasInventoryCap('inventory_reports');
    }

    /**
     * Check if user can perform bulk operations
     *
     * @return bool
     */
    public static function canPerformBulkOperations()
    {
        return self::hasInventoryCap('inventory_bulk_operations');
    }

    /**
     * Check if user can export inventory
     *
     * @return bool
     */
    public static function canExportInventory()
    {
        return self::hasInventoryCap('inventory_export');
    }

    /**
     * Get user's inventory permissions
     *
     * @return array
     */
    public static function getUserInventoryPermissions()
    {
        return [
            'view' => self::canViewInventory(),
            'create' => self::canCreateInventory(),
            'edit' => self::canEditInventory(),
            'delete' => self::canDeleteInventory(),
            'export' => self::canExportInventory(),
            'reports' => self::canViewReports(),
            'bulk_operations' => self::canPerformBulkOperations(),
            'critical_items' => self::canViewCriticalItems(),
        ];
    }

    /**
     * Get user's role display name
     *
     * @return string
     */
    public static function getUserRoleDisplayName()
    {
        $user = wp_get_current_user();
        if (empty($user->roles)) {
            return 'No Role';
        }
        
        $role = $user->roles[0];
        $wp_roles = wp_roles();
        
        return isset($wp_roles->role_names[$role]) ? $wp_roles->role_names[$role] : ucfirst($role);
    }

    /**
     * Get all available hospital roles
     */
    public static function getAvailableRoles()
    {
        return [
            self::ROLE_ADMIN => 'Hospital Administrator',
            self::ROLE_INVENTORY_MANAGER => 'Inventory Manager',
            self::ROLE_PHARMACY => 'Pharmacy Staff',
            self::ROLE_DOCTOR => 'Doctor',
            self::ROLE_CASHIER => 'Cashier',
            self::ROLE_OPD => 'OPD Officer',
            self::ROLE_LAB_TECH => 'Lab Technician',
            self::ROLE_DESK_OFFICER => 'Developer',
            self::ROLE_PATIENT => 'Patient',
        ];
    }

    /**
     * Cleanup roles on plugin deactivation
     */
    public static function cleanupRoles()
    {
        $hospital_roles = [
            self::ROLE_INVENTORY_MANAGER,
            self::ROLE_PHARMACY,
            self::ROLE_DOCTOR,
            self::ROLE_CASHIER,
            self::ROLE_OPD,
            self::ROLE_LAB_TECH,
            self::ROLE_DESK_OFFICER,
            self::ROLE_PATIENT,
        ];

        foreach ($hospital_roles as $role) {
            remove_role($role);
        }
    }

    /**
     * Sync all role capabilities based on the central getRolePermissions method
     * This ensures consistency between role definitions and actual WordPress capabilities
     */
    public static function syncRoleCapabilities()
    {
        $all_roles = [
            self::ROLE_ADMIN,
            self::ROLE_DOCTOR,
            self::ROLE_CASHIER,
            self::ROLE_OPD,
            self::ROLE_PATIENT,
            self::ROLE_LAB_TECH,
            self::ROLE_DESK_OFFICER,
            self::ROLE_INVENTORY_MANAGER,
            self::ROLE_PHARMACY,
        ];

        foreach ($all_roles as $role_name) {
            $role = get_role($role_name);
            if (!$role && $role_name !== self::ROLE_ADMIN) {
                // Role doesn't exist, skip it
                continue;
            }

            // Get the permissions for this role from our central method
            $permissions = self::getRolePermissions($role_name);
            
            if ($role_name === self::ROLE_ADMIN) {
                // Handle administrator role specially
                $role = get_role('administrator');
                if ($role) {
                    // Clear existing hospital capabilities first for admin too
                    $all_hospital_capabilities = array_merge(
                        self::INVENTORY_PERMISSIONS,
                        self::ACCESS_PERMISSIONS,
                        [
                            'create_patients',
                            'edit_patients', 
                            'delete_patients',
                            'schedule_appointments',
                            'add_visitation',
                            'edit_visitation',
                            'manage_medical_reports',
                            'add_lab_results',
                            'edit_lab_results',
                            'delete_lab_results',
                        ]
                    );

                    // Remove all hospital capabilities first
                    foreach ($all_hospital_capabilities as $cap) {
                        $role->remove_cap($cap);
                    }

                    // Add the correct capabilities for administrator
                    foreach ($permissions as $permission) {
                        $role->add_cap($permission, true);
                    }
                }
            } else {
                // For other roles, sync their capabilities
                if ($role) {
                    // Clear existing hospital capabilities first
                    $all_hospital_capabilities = array_merge(
                        self::INVENTORY_PERMISSIONS,
                        self::ACCESS_PERMISSIONS,
                        [
                            'create_patients',
                            'edit_patients', 
                            'delete_patients',
                            'schedule_appointments',
                            'add_visitation',
                            'edit_visitation',
                            'manage_medical_reports',
                            'add_lab_results',
                            'edit_lab_results',
                            'delete_lab_results',
                        ]
                    );

                    // Remove all hospital capabilities first
                    foreach ($all_hospital_capabilities as $cap) {
                        $role->remove_cap($cap);
                    }

                    // Add the correct capabilities for this role
                    foreach ($permissions as $permission) {
                        $role->add_cap($permission, true);
                    }
                }
            }
        }

        error_log("Hospital Manager: Role capabilities synchronized successfully");
    }
}
