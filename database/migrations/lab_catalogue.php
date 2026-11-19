<?php
/**
 * Lab tests every install should offer, added by the schema upgrade
 * (CreateHospitalTables::up()) as well as by the demo seeders.
 *
 * Only missing tests are added (matched by code), so a lab's own edits to an entry,
 * or an entry it switched off, are never overwritten.
 *
 * Parameter keys used by the results form and LabInvestigation::flagResults():
 *   options        pick-list of values the lab chooses from
 *   normal_values  values that are normal; any other value is flagged abnormal (A)
 *   reference_range / critical_range  numeric {min, max}, as elsewhere
 */
class HospitalManagerLabCatalogue
{
    const CATEGORIES = [
        'Parasitology' => 'Detection and identification of parasites, including malaria',
    ];

    public static function tests()
    {
        return [
            [
                'category' => 'Parasitology',
                'code' => 'MP',
                'name' => 'Malaria Parasite (Blood Film)',
                'description' => 'Giemsa-stained thick and thin blood films for malaria parasites, species and density',
                'sample_type' => 'Whole Blood',
                'container' => 'EDTA Tube (Purple Top)',
                'sample_volume' => '2 mL',
                'turnaround_time' => '1 hour',
                'test_parameters' => [
                    'parameters' => [
                        [
                            'id' => 'MP',
                            'name' => 'Malaria parasites',
                            'unit' => '',
                            'options' => ['Not seen', 'Seen'],
                            'normal_values' => ['Not seen'],
                            'reference_range' => null,
                            'critical_range' => null,
                        ],
                        [
                            'id' => 'MP_SPECIES',
                            'name' => 'Species',
                            'unit' => '',
                            'options' => ['Not applicable', 'P. falciparum', 'P. malariae', 'P. ovale', 'P. vivax', 'Mixed infection'],
                            'normal_values' => ['Not applicable'],
                            'reference_range' => null,
                            'critical_range' => null,
                        ],
                        [
                            'id' => 'MP_DENSITY',
                            'name' => 'Parasite density',
                            'unit' => 'parasites/µL',
                            'reference_range' => null,
                            // Hyperparasitaemia: a marker of severe malaria
                            'critical_range' => ['min' => 0, 'max' => 100000],
                        ],
                        [
                            'id' => 'MP_STAGES',
                            'name' => 'Stages seen',
                            'unit' => '',
                            'options' => ['Not applicable', 'Trophozoites', 'Trophozoites and gametocytes', 'Gametocytes only', 'Schizonts present'],
                            'normal_values' => ['Not applicable'],
                            'reference_range' => null,
                            'critical_range' => null,
                        ],
                    ],
                ],
                'specimen_requirements' => 'Venous or capillary blood in EDTA; ideally before antimalarial treatment',
                'preparation_instructions' => 'No special preparation required. Note any antimalarials already taken.',
                'methodology' => 'Giemsa-stained thick and thin film microscopy',
                'cost' => 8.00,
                'is_panel' => 0,
                'status' => 'active',
            ],
            [
                'category' => 'Parasitology',
                'code' => 'MRDT',
                'name' => 'Malaria Rapid Diagnostic Test',
                'description' => 'Rapid antigen test for P. falciparum (HRP2) and other Plasmodium species (pLDH)',
                'sample_type' => 'Whole Blood',
                'container' => 'Capillary (finger prick) or EDTA Tube',
                'sample_volume' => '5 µL',
                'turnaround_time' => '20 minutes',
                'test_parameters' => [
                    'parameters' => [
                        [
                            'id' => 'MRDT_HRP2',
                            'name' => 'P. falciparum (HRP2)',
                            'unit' => '',
                            'options' => ['Negative', 'Positive', 'Invalid'],
                            'normal_values' => ['Negative'],
                            'reference_range' => null,
                            'critical_range' => null,
                        ],
                        [
                            'id' => 'MRDT_PAN',
                            'name' => 'Pan-Plasmodium (pLDH)',
                            'unit' => '',
                            'options' => ['Negative', 'Positive', 'Invalid'],
                            'normal_values' => ['Negative'],
                            'reference_range' => null,
                            'critical_range' => null,
                        ],
                    ],
                ],
                'specimen_requirements' => 'Fresh capillary or venous blood',
                'preparation_instructions' => 'No special preparation required. HRP2 can stay positive for weeks after treatment.',
                'methodology' => 'Immunochromatographic antigen detection',
                'cost' => 3.00,
                'is_panel' => 0,
                'status' => 'active',
            ],
        ];
    }

    /**
     * Add any missing categories and tests.
     *
     * @return int number of tests added
     */
    public static function ensure()
    {
        global $wpdb;
        $categories = $wpdb->prefix . 'hm_lab_categories';
        $definitions = $wpdb->prefix . 'hm_lab_test_definitions';
        $now = current_time('mysql');

        $category_ids = [];
        foreach (self::CATEGORIES as $name => $description) {
            $id = $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$categories} WHERE name = %s", $name));
            if (!$id) {
                $order = (int) $wpdb->get_var("SELECT COALESCE(MAX(display_order), 0) FROM {$categories}") + 1;
                $wpdb->insert($categories, [
                    'name' => $name,
                    'description' => $description,
                    'display_order' => $order,
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $id = $wpdb->insert_id;
            }
            $category_ids[$name] = (int) $id;
        }

        $added = 0;
        foreach (self::tests() as $test) {
            if ($wpdb->get_var($wpdb->prepare("SELECT ID FROM {$definitions} WHERE code = %s", $test['code']))) {
                continue;
            }
            $row = $test;
            unset($row['category']);
            $row['category_id'] = $category_ids[$test['category']];
            $row['test_parameters'] = wp_json_encode($test['test_parameters']);
            $row['created_at'] = $now;
            $row['updated_at'] = $now;
            if ($wpdb->insert($definitions, $row) !== false) {
                $added++;
            }
        }
        return $added;
    }
}
