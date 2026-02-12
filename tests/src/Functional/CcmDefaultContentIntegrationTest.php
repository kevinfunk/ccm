<?php

namespace Drupal\Tests\ccm\Functional;

/**
 * Tests integration with the Default Content UI module.
 *
 * @group ccm
 */
class CcmDefaultContentIntegrationTest extends CcmTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'file',
    'user',
    'system',
    'canvas',
    'ccm',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // If default_content_ui is not present in the filesystem, skip this test.
    $module_handler = $this->container->get('extension.list.module');
    if (!$module_handler->exists('default_content_ui')) {
      $this->markTestSkipped('The Default Content UI module is not available.');
    }

    // Install Default Content UI.
    $this->container->get('module_installer')->install(['default_content_ui']);
    $this->rebuildContainer();

    // Create a Content Type.
    $this->drupalCreateContentType(['type' => 'page', 'name' => 'Basic page']);

    // Update the test user with Default Content permissions.
    $this->user = $this->drupalCreateUser([
      'administer site configuration',
      'administer ccm',
      'default content export',
      'default content import',
      'access content',
      'bypass node access',
    ]);
    $this->drupalLogin($this->user);
  }

  /**
   * Tests recursive export in SOURCE mode (Directories).
   */
  public function testRecursiveExportSourceMode() {
    // Configure for SOURCE export.
    $this->config('ccm.settings')
      ->set('export_format', 'source')
      ->set('default_content_export_enabled', TRUE)
      ->save();

    // Setup Components and Node.
    $node = $this->setupExportScenario('source_parent', 'source_child');

    // Trigger Export.
    $export_url = $node->toUrl('canonical')->toString() . '/default-content-export';
    $this->drupalGet($export_url);
    $this->assertSession()->statusCodeEquals(200);

    // Verify SOURCE Structure (Folders).
    $expected_files = [
      'content/node/' . $node->uuid() . '.yml',
      'components/source_parent/component.yml',
      'components/source_parent/index.jsx',
      'components/source_child/component.yml',
      'components/source_child/index.jsx',
    ];

    $this->verifyExportArchive($expected_files);
  }

  /**
   * Tests recursive export in CONFIG mode (Flat YAML).
   */
  public function testRecursiveExportConfigMode() {
    // Configure for CONFIG export.
    $this->config('ccm.settings')
      ->set('export_format', 'config')
      ->set('default_content_export_enabled', TRUE)
      ->save();

    // Setup Components and Node.
    $node = $this->setupExportScenario('config_parent', 'config_child');

    // Trigger Export.
    $export_url = $node->toUrl('canonical')->toString() . '/default-content-export';
    $this->drupalGet($export_url);
    $this->assertSession()->statusCodeEquals(200);

    // Verify CONFIG Structure (Flat YAML files).
    $expected_files = [
      'content/node/' . $node->uuid() . '.yml',
      'components/canvas.component.js.config_parent.yml',
      'components/canvas.js_component.config_parent.yml',
      'components/canvas.component.js.config_child.yml',
      'components/canvas.js_component.config_child.yml',
    ];

    $this->verifyExportArchive($expected_files);
  }

  /**
   * Sets up two components (parent -> child) and a node referencing them.
   */
  protected function setupExportScenario($parent_machine_name, $child_machine_name) {
    // Create Child Component.
    $this->createComponent($child_machine_name, 'Child Component');

    // Create Parent Component.
    $this->createComponent($parent_machine_name, 'Parent Component');

    // Add dependency (Parent depends on Child).
    $parent_code_config = "canvas.js_component.$parent_machine_name";
    $child_code_config = "canvas.js_component.$child_machine_name";

    $this->config($parent_code_config)
      ->set('dependencies.config', [$child_code_config])
      ->save();

    // Create Node referencing Parent.
    return $this->drupalCreateNode([
      'type' => 'page',
      'title' => 'Page with Canvas Component',
      'body' => [
        'value' => 'Ref: js.' . $parent_machine_name,
        'format' => 'plain_text',
      ],
    ]);
  }

  /**
   * Finds the latest export in temporary:// and verifies contents.
   */
  protected function verifyExportArchive(array $expected_paths) {
    $file_system = \Drupal::service('file_system');
    $temp_dir = $file_system->realpath('temporary://');
    $files = glob($temp_dir . '/*.zip');
    $this->assertNotEmpty($files, 'No ZIP export file found.');

    // Sort new to old.
    usort($files, fn($a, $b) => filemtime($b) - filemtime($a));

    $zip = new \ZipArchive();
    $zip->open($files[0]);

    $found_files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
      $found_files[] = $zip->getNameIndex($i);
    }
    $zip->close();

    foreach ($expected_paths as $path) {
      $this->assertTrue(in_array($path, $found_files), "Missing expected file: $path. Found: " . implode(', ', $found_files));
    }
  }

}
