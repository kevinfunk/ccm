<?php

namespace Drupal\Tests\ccm\Functional;

use Drupal\Core\Serialization\Yaml;

/**
 * Tests the Import functionality with the Diff and Approve workflow.
 *
 * @group ccm
 */
class CcmImportTest extends CcmTestBase {

  /**
   * Tests importing from a source ZIP file.
   */
  public function testImportSource() {
    $this->drupalGet('/admin/config/development/ccm/import');
    $this->assertSession()->statusCodeEquals(200);

    $zip_filename = 'source_import.zip';
    $zip_path = $this->siteDirectory . '/files/simpletest/' . $zip_filename;
    $this->prepareFileDirectory($zip_path);

    $zip = new \ZipArchive();
    $zip->open($zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

    $meta = [
      'machineName' => 'source_btn',
      'name' => 'Source Button',
      'props' => ['properties' => []],
      'slots' => [],
    ];
    $zip->addFromString('source_btn/component.yml', Yaml::encode($meta));
    $zip->addFromString('source_btn/index.js', '// Source Code');
    $zip->close();

    $edit = ['files[archive]' => \Drupal::service('file_system')->realpath($zip_path)];
    $this->submitForm($edit, 'Review Import');

    $this->assertSession()->addressEquals('/admin/config/development/ccm/import/confirm');
    $this->assertSession()->pageTextContains('Review and Confirm Import');
    $this->assertSession()->pageTextContains('Component: source_btn');

    $this->submitForm([], 'Confirm');
    $this->assertSession()->pageTextContains('Successfully imported');
    $config = $this->config('canvas.component.js.source_btn');
    $this->assertEquals('Source Button', $config->get('label'));
  }

  /**
   * Tests importing from a config export ZIP file.
   */
  public function testImportConfig() {
    $this->drupalGet('/admin/config/development/ccm/import');

    $zip_filename = 'config_import.zip';
    $zip_path = $this->siteDirectory . '/files/simpletest/' . $zip_filename;
    $this->prepareFileDirectory($zip_path);

    $zip = new \ZipArchive();
    $zip->open($zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

    $comp_data = [
      'id' => 'js.config_btn',
      'label' => 'Config Button',
      'source' => 'js',
      'source_local_id' => 'config_btn',
      'status' => TRUE,
      'uuid' => '123-fixed-uuid',
      'active_version' => 'v1',
      'versioned_properties' => [
        'v1' => ['settings' => ['prop_field_definitions' => []]],
        'active' => ['settings' => ['prop_field_definitions' => []]],
      ],
    ];

    $code_data = [
      'machineName' => 'config_btn',
      'name' => 'Config Button',
      'js' => ['original' => '// Config Code'],
      'css' => ['original' => '', 'compiled' => ''],
      'dataDependencies' => [],
      'status' => TRUE,
    ];

    $zip->addFromString('canvas.component.js.config_btn.yml', Yaml::encode($comp_data));
    $zip->addFromString('canvas.js_component.config_btn.yml', Yaml::encode($code_data));
    $zip->close();

    $edit = ['files[archive]' => \Drupal::service('file_system')->realpath($zip_path)];
    $this->submitForm($edit, 'Review Import');

    $this->assertSession()->pageTextContains('Config: canvas.component.js.config_btn');

    $this->submitForm([], 'Confirm');
    $this->assertSession()->pageTextContains('Successfully imported');

    $config = $this->config('canvas.component.js.config_btn');
    $this->assertEquals('Config Button', $config->get('label'));
  }

  /**
   * Tests removing an item from the import confirmation screen.
   */
  public function testRemoveFromImport() {
    $zip_filename = 'multi_import.zip';
    $zip_path = $this->siteDirectory . '/files/simpletest/' . $zip_filename;
    $this->prepareFileDirectory($zip_path);

    $zip = new \ZipArchive();
    $zip->open($zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $code_a = ['machineName' => 'comp_a', 'status' => TRUE, 'css' => ['original' => ''], 'dataDependencies' => []];
    $code_b = ['machineName' => 'comp_b', 'status' => TRUE, 'css' => ['original' => ''], 'dataDependencies' => []];

    $zip->addFromString('canvas.js_component.comp_a.yml', Yaml::encode($code_a));
    $zip->addFromString('canvas.js_component.comp_b.yml', Yaml::encode($code_b));
    $zip->close();

    $this->drupalGet('/admin/config/development/ccm/import');
    $edit = ['files[archive]' => \Drupal::service('file_system')->realpath($zip_path)];
    $this->submitForm($edit, 'Review Import');

    $this->clickLink('Skip this component');

    $this->assertSession()->pageTextContains('Skipped import of canvas.js_component.comp_a');
    $this->assertSession()->pageTextNotContains('Config: canvas.js_component.comp_a');
    $this->assertSession()->pageTextContains('Config: canvas.js_component.comp_b');

    $this->submitForm([], 'Confirm');
    $this->assertNotEmpty($this->config('canvas.js_component.comp_b')->get('machineName'));
    $this->assertEmpty($this->config('canvas.js_component.comp_a')->get('machineName'));
  }

  /**
   * Tests that importing an unchanged component is skipped.
   */
  public function testNoChangesDetected() {
    $machine_name = 'no_change_test';
    $label = 'No Change Button';
    $this->createComponent($machine_name, $label);

    $component_id = "canvas.component.js.$machine_name";
    $active_config = $this->config($component_id)->getRawData();

    unset($active_config['_core']);

    $zip_filename = 'idempotent.zip';
    $zip_path = $this->siteDirectory . '/files/simpletest/' . $zip_filename;
    $this->prepareFileDirectory($zip_path);

    $zip = new \ZipArchive();
    $zip->open($zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $zip->addFromString("$component_id.yml", Yaml::encode($active_config));
    $zip->close();

    $this->drupalGet('/admin/config/development/ccm/import');
    $edit = ['files[archive]' => \Drupal::service('file_system')->realpath($zip_path)];
    $this->submitForm($edit, 'Review Import');

    $this->assertSession()->pageTextContains('No changes detected');

    // Now confirm the import and ensure it says "Skipped unchanged items".
    $this->submitForm([], 'Confirm');
    $this->assertSession()->pageTextContains('No changes to import. Skipped 1 unchanged items.');
  }

  /**
   * Tests that importing an existing component creates a new version.
   */
  public function testImportVersioning() {
    $machine_name = 'ver_test';
    $this->createComponent($machine_name, 'Version Test v1');

    $config_id = "canvas.component.js.$machine_name";
    $code_id = "canvas.js_component.$machine_name";

    $initial_config = $this->config($config_id);
    $v1_id = $initial_config->get('active_version');
    $this->assertNotEmpty($v1_id, 'Initial version ID found.');

    $update_data = [
      'id' => "js.$machine_name",
      'label' => 'Version Test v2',
      'source' => 'js',
      'source_local_id' => 'machine_name',
      'uuid' => $initial_config->get('uuid'),
      'status' => TRUE,
      'active_version' => 'v1',
      'versioned_properties' => [
        'v1' => [
          'settings' => ['prop_field_definitions' => []],
          'field_data' => [],
        ],
        'active' => [
          'settings' => ['prop_field_definitions' => []],
          'field_data' => [],
        ],
      ],
    ];

    $code_data = [
      'machineName' => $machine_name,
      'name' => 'Version Test v2',
      'js' => ['original' => '// v2 Code', 'compiled' => ''],
      'css' => ['original' => '', 'compiled' => ''],
      'dataDependencies' => [],
      'status' => TRUE,
    ];

    $zip_filename = 'version_update.zip';
    $zip_path = $this->siteDirectory . '/files/simpletest/' . $zip_filename;
    $this->prepareFileDirectory($zip_path);

    $zip = new \ZipArchive();
    $zip->open($zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $zip->addFromString("$config_id.yml", Yaml::encode($update_data));
    $zip->addFromString("$code_id.yml", Yaml::encode($code_data));
    $zip->close();

    $this->drupalGet('/admin/config/development/ccm/import');
    $edit = ['files[archive]' => \Drupal::service('file_system')->realpath($zip_path)];
    $this->submitForm($edit, 'Review Import');
    $this->submitForm([], 'Confirm');

    \Drupal::configFactory()->reset($config_id);
    $final_config = $this->config($config_id);

    $v2_id = $final_config->get('active_version');
    $history = $final_config->get('versioned_properties');

    $this->assertNotEquals($v1_id, $v2_id, 'Active version should have changed.');
    $this->assertArrayHasKey($v1_id, $history, 'Old version (v1) should still exist in history.');
    $this->assertEquals('Version Test v2', $final_config->get('label'), 'Label should be updated.');
    $this->assertNotEmpty($history['active'], 'Active data exists.');
  }

}
