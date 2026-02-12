<?php

namespace Drupal\Tests\ccm\Functional;

use Drupal\Core\Serialization\Yaml;

/**
 * Tests permissions, validation, and edge cases.
 *
 * @group ccm
 */
class CcmRobustnessTest extends CcmTestBase {

  /**
   * Tests access control for the module routes.
   */
  public function testAccessControl() {
    $unprivileged_user = $this->drupalCreateUser(['access content']);
    $this->drupalLogin($unprivileged_user);

    $this->drupalGet('/admin/config/development/ccm');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalGet('/admin/config/development/ccm/import');
    $this->assertSession()->statusCodeEquals(403);

    $comp = $this->createComponent('access_test', 'Access Test');
    $this->drupalGet("/admin/config/development/ccm/delete/$comp");
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests validation for invalid file extensions.
   */
  public function testInvalidFileExtension() {
    $this->drupalGet('/admin/config/development/ccm/import');

    $txt_filename = 'invalid.txt';
    $txt_path = $this->siteDirectory . '/files/simpletest/' . $txt_filename;

    $this->prepareFileDirectory($txt_path);
    file_put_contents($txt_path, 'This is not a zip.');

    $edit = ['files[archive]' => \Drupal::service('file_system')->realpath($txt_path)];
    $this->submitForm($edit, 'Review Import');

    $this->assertSession()->pageTextContains('Only files with the following extensions are allowed: zip');
  }

  /**
   * Tests handling of empty or invalid zip content.
   */
  public function testEmptyZipContent() {
    $this->drupalGet('/admin/config/development/ccm/import');

    $zip_filename = 'empty_content.zip';
    $zip_path = $this->siteDirectory . '/files/simpletest/' . $zip_filename;
    $this->prepareFileDirectory($zip_path);

    $zip = new \ZipArchive();
    $zip->open($zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $zip->addFromString('readme.txt', 'Nothing to see here.');
    $zip->close();

    $edit = ['files[archive]' => \Drupal::service('file_system')->realpath($zip_path)];
    $this->submitForm($edit, 'Review Import');

    $this->assertSession()->pageTextContains('No valid component files found in archive');
  }

  /**
   * Tests that importing an unchanged component reports no changes.
   */
  public function testNoChangesDetected() {
    $machine_name = 'no_change_test';
    $label = 'No Change Button';
    $this->createComponent($machine_name, $label);

    // Load the ACTIVE configuration from the database.
    $component_id = "canvas.component.js.$machine_name";
    $active_config = $this->config($component_id)->getRawData();

    // Remove _core before zipping (simulating a clean export).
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
  }

}
