<?php

namespace Drupal\Tests\ccm\Functional;

/**
 * Tests the Overview page (Listing, Export, Delete, Edit).
 *
 * @group ccm
 */
class CcmOverviewTest extends CcmTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->user = $this->drupalCreateUser([
      'administer site configuration',
      'administer ccm',
      'access content',
    ]);
    $this->drupalLogin($this->user);
  }

  /**
   * Test Single Component Export via Direct Link (Headers Only).
   */
  public function testSingleExport() {
    $comp1 = $this->createComponent('btn_single', 'Single Button');

    $this->config('ccm.settings')
      ->set('export_format', 'source')
      ->save();

    $this->drupalGet('/admin/config/development/ccm/export/' . $comp1);

    $this->assertSession()->statusCodeEquals(200);
    $headers = $this->getSession()->getResponseHeaders();
    $this->assertStringContainsString('application/zip', $headers['Content-Type'][0] ?? '');

    $this->assertStringContainsString(
      'canvas_btn_single_source_bundle.zip',
      $headers['Content-Disposition'][0] ?? ''
    );
  }

  /**
   * Test Bulk Export (Form Submission) and verify ZIP content.
   */
  public function testBulkExport() {
    $comp1 = $this->createComponent('export_1', 'Export One');
    $comp2 = $this->createComponent('export_2', 'Export Two');

    $this->config('ccm.settings')
      ->set('export_format', 'source')
      ->save();

    $this->drupalGet('/admin/config/development/ccm');
    $this->assertSession()->pageTextContains('Export One');

    $edit = [
      "components[$comp1]" => $comp1,
      "components[$comp2]" => $comp2,
    ];

    $this->submitForm($edit, 'Export');

    $this->assertSession()->statusCodeEquals(200);

    $expected = [
      'export_1/component.yml',
      'export_1/index.jsx',
      'export_2/component.yml',
      'export_2/index.jsx',
    ];
    $this->verifyExportArchiveFromResponse($expected);
  }

  /**
   * Tests that the exported ZIP actually contains the expected files.
   */
  public function testExportContentIntegrity() {
    $machine_name = 'integrity_test';
    $component_id = $this->createComponent($machine_name, 'Integrity Component');

    // Set format to Config (Flat YAML).
    $this->config('ccm.settings')
      ->set('export_format', 'config')
      ->save();

    $this->drupalGet('/admin/config/development/ccm');

    $edit = [
      "components[$component_id]" => $component_id,
    ];

    $this->submitForm($edit, 'Export');

    $this->assertSession()->statusCodeEquals(200);

    // Verify contents from response.
    $expected = [
      "canvas.component.js.$machine_name.yml",
      "canvas.js_component.$machine_name.yml",
    ];
    $this->verifyExportArchiveFromResponse($expected);
  }

  /**
   * Tests that dependencies are recursively exported.
   */
  public function testRecursiveDependencyExport() {
    // Create Parent and Child components.
    $parent_machine_name = 'parent_comp';
    $child_machine_name = 'child_comp';

    $parent_id = $this->createComponent($parent_machine_name, 'Parent Component');
    $child_id = $this->createComponent($child_machine_name, 'Child Component');

    $this->config("canvas.js_component.$parent_machine_name")
      ->set('dependencies.config', ["canvas.js_component.$child_machine_name"])
      ->save();

    $this->config('ccm.settings')
      ->set('export_format', 'source')
      ->save();

    $this->drupalGet('/admin/config/development/ccm');

    $edit = [
      "components[$parent_id]" => $parent_id,
    ];

    $this->submitForm($edit, 'Export');

    $this->assertSession()->statusCodeEquals(200);

    $expected = [
      "$parent_machine_name/component.yml",
      "$child_machine_name/component.yml",
    ];
    $this->verifyExportArchiveFromResponse($expected);
  }

  /**
   * Test Edit Link generation.
   */
  public function testEditLink() {
    $machine_name = 'edit_link_test';
    $this->createComponent($machine_name, 'Edit Test Component');

    $this->drupalGet('/admin/config/development/ccm');
    $this->assertSession()->statusCodeEquals(200);

    $this->assertSession()->linkExists('Edit Code');
  }

  /**
   * Test Single Delete (Success - Not In Use).
   */
  public function testSingleDeleteSuccess() {
    $config_name = $this->createComponent('delete_me', 'Delete Me');

    $this->drupalGet("/admin/config/development/ccm/delete/$config_name");
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->buttonExists('Delete');

    $this->submitForm([], 'Delete');

    $this->assertSession()->pageTextContains('Deleted successfully.');
    $this->assertEmpty($this->config($config_name)->get('id'));
  }

  /**
   * Test Single Delete (Blocked - In Use).
   */
  public function testSingleInUseDelete() {
    $config_name = $this->createComponent('single_in_use', 'In Use Component');

    $this->drupalGet("/admin/config/development/ccm/delete/$config_name");

    $this->assertSession()->pageTextContains('Cannot delete');
    $this->assertSession()->buttonNotExists('Delete');
    $this->assertSession()->linkExists('Cancel');
  }

  /**
   * Test Bulk Delete (Success - Not In Use).
   */
  public function testBulkDeleteSuccess() {
    $comp1 = $this->createComponent('bulk_del_1', 'Bulk Delete One');
    $comp2 = $this->createComponent('bulk_del_2', 'Bulk Delete Two');

    $this->drupalGet('/admin/config/development/ccm');
    $edit = [
      "components[$comp1]" => $comp1,
      "components[$comp2]" => $comp2,
    ];
    $this->submitForm($edit, 'Delete');

    $this->assertSession()->pageTextContains('Delete these components?');
    $this->submitForm([], 'Delete');

    $this->assertSession()->pageTextContains('Deleted 2 components');
    $this->assertEmpty($this->config($comp1)->get('id'));
  }

  /**
   * Test Bulk Delete (Blocked - In Use).
   */
  public function testBulkDeleteInUse() {
    $comp1 = $this->createComponent('bulk_in_use_1', 'In Use One');
    $comp2 = $this->createComponent('bulk_in_use_2', 'In Use Two');

    $this->drupalGet('/admin/config/development/ccm');
    $edit = [
      "components[$comp1]" => $comp1,
      "components[$comp2]" => $comp2,
    ];
    $this->submitForm($edit, 'Delete');

    $this->assertSession()->pageTextContains('In use (will NOT be deleted):');
  }

  /**
   * Helper: Verifies the exported ZIP from the response content.
   *
   * Since the controller deletes the file after sending, we must capture
   * the binary response body, write it to a temp file, and inspect it.
   *
   * @param array $expected_paths
   *   List of file paths expected inside the ZIP.
   */
  protected function verifyExportArchiveFromResponse(array $expected_paths) {
    $headers = $this->getSession()->getResponseHeaders();
    $this->assertStringContainsString('application/zip', $headers['Content-Type'][0] ?? '', 'Response should be a ZIP file.');

    $content = $this->getSession()->getDriver()->getContent();
    $this->assertNotEmpty($content, 'Downloaded file should not be empty.');

    $sys_temp = sys_get_temp_dir();
    $temp_file = tempnam($sys_temp, 'test_export_verify_');
    file_put_contents($temp_file, $content);

    $zip = new \ZipArchive();
    $res = $zip->open($temp_file);
    $this->assertTrue($res === TRUE, 'Valid ZIP archive captured from response.');

    $found_files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
      $found_files[] = $zip->getNameIndex($i);
    }
    $zip->close();

    @unlink($temp_file);

    foreach ($expected_paths as $path) {
      $this->assertTrue(
        in_array($path, $found_files),
        "Archive should contain: $path. Found: " . implode(', ', $found_files)
      );
    }
  }

}
