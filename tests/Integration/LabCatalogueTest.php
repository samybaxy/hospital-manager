<?php

namespace HospitalManager\Tests\Integration;

use HospitalManager\Tests\TestCase;
use HospitalManager\Models\LabInvestigation;

require_once dirname(__DIR__, 2) . '/database/migrations/lab_catalogue.php';

/**
 * Malaria tests are part of every install: the schema upgrade adds them to sites
 * that were set up (or seeded) before they existed, without touching a lab's edits.
 */
class LabCatalogueTest extends TestCase
{
    private function catalogueRow($code)
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT t.*, c.name AS category FROM {$wpdb->prefix}hm_lab_test_definitions t
             LEFT JOIN {$wpdb->prefix}hm_lab_categories c ON c.ID = t.category_id WHERE t.code = %s",
            $code
        ), ARRAY_A);
    }

    public function test_the_schema_upgrade_adds_the_malaria_tests_once()
    {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}hm_lab_test_definitions WHERE code IN ('MP', 'MRDT')");

        \CreateHospitalTables::up();

        $film = $this->catalogueRow('MP');
        $this->assertSame('Malaria Parasite (Blood Film)', $film['name']);
        $this->assertSame('Parasitology', $film['category']);
        $this->assertSame('active', $film['status']);
        $params = json_decode($film['test_parameters'], true)['parameters'];
        $this->assertSame(['Not seen', 'Seen'], $params[0]['options']);
        $this->assertSame('Malaria Rapid Diagnostic Test', $this->catalogueRow('MRDT')['name']);

        // Running again adds nothing
        $this->assertSame(0, \HospitalManagerLabCatalogue::ensure());
        $this->assertSame('1', (string) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}hm_lab_test_definitions WHERE code = 'MP'"));
        $this->assertSame('1', (string) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}hm_lab_categories WHERE name = 'Parasitology'"));
    }

    public function test_a_labs_own_changes_are_kept()
    {
        global $wpdb;
        \HospitalManagerLabCatalogue::ensure();
        $wpdb->update($wpdb->prefix . 'hm_lab_test_definitions', ['cost' => 1500, 'status' => 'inactive'], ['code' => 'MRDT']);

        \HospitalManagerLabCatalogue::ensure();

        $row = $this->catalogueRow('MRDT');
        $this->assertEquals(1500, $row['cost']);
        $this->assertSame('inactive', $row['status']);
    }

    public function test_the_malaria_tests_are_offered_to_doctors()
    {
        \HospitalManagerLabCatalogue::ensure();
        $names = array_column(\HospitalManager\Models\LabTestDefinition::getActive(), 'name');
        $this->assertContains('Malaria Parasite (Blood Film)', $names);
        $this->assertContains('Malaria Rapid Diagnostic Test', $names);
    }

    public function test_pick_list_results_are_flagged_against_their_normal_values()
    {
        \HospitalManagerLabCatalogue::ensure();
        $params = json_decode($this->catalogueRow('MP')['test_parameters'], true)['parameters'];
        $value = function ($name, $value) use ($params) {
            $param = current(array_filter($params, function ($p) use ($name) { return $p['name'] === $name; }));
            return array_merge($param, ['value' => $value]);
        };

        $flagged = (new LabInvestigation())->flagResults(['parameters' => [
            $value('Malaria parasites', 'Seen'),
            $value('Species', 'P. falciparum'),
            $value('Parasite density', '250000'),
        ]]);
        $this->assertSame('A', $flagged['parameters'][0]['flag']);
        $this->assertTrue($flagged['parameters'][0]['is_abnormal']);
        $this->assertSame('A', $flagged['parameters'][1]['flag']);
        $this->assertSame('HH', $flagged['parameters'][2]['flag'], 'hyperparasitaemia is critical');
        $this->assertTrue($flagged['parameters'][2]['is_critical']);

        $negative = (new LabInvestigation())->flagResults(['parameters' => [
            $value('Malaria parasites', 'not seen'),
            $value('Species', 'Not applicable'),
        ]]);
        $this->assertSame('N', $negative['parameters'][0]['flag']);
        $this->assertFalse($negative['parameters'][0]['is_abnormal']);
        $this->assertFalse($negative['parameters'][1]['is_abnormal']);
    }
}
