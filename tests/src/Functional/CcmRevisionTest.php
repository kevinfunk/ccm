<?php

namespace Drupal\Tests\ccm\Functional;

use Drupal\Core\Url;

/**
 * Tests the Revisions, Restore, and Delete functionality.
 *
 * @group ccm
 */
class CcmRevisionTest extends CcmTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The ID of the test component (machine name).
   *
   * @var string
   */
  protected $componentId;

  /**
   * The Config ID (full string).
   *
   * @var string
   */
  protected $configName;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // 1. Place blocks to ensure content and messages render.
    $this->drupalPlaceBlock('system_messages_block', ['region' => 'content']);
    $this->drupalPlaceBlock('system_main_block', ['region' => 'content']);
    $this->drupalPlaceBlock('page_title_block', ['region' => 'content']);
    $this->drupalPlaceBlock('local_tasks_block', ['region' => 'content']);

    // 2. Create a base component.
    $machine_name = 'rev_test';
    $this->createComponent($machine_name, 'Revision Test Component');
    $this->componentId = $machine_name;
    $this->configName = "canvas.component.js.$machine_name";

    // 3. Setup realistic Hash-based History.
    $config = $this->config($this->configName);
    $data = $config->getRawData();

    $hash_original = 'hash_original_1111';
    $hash_new = 'hash_new_2222';

    $v1_data = [
      'settings' => ['prop_field_definitions' => ['field_1' => ['label' => 'Original Field']]],
      'field_data' => [],
    ];

    $v2_data = [
      'settings' => ['prop_field_definitions' => ['field_1' => ['label' => 'New Field']]],
      'field_data' => [],
    ];

    $data['versioned_properties'] = [
      $hash_original => $v1_data,
      $hash_new => $v2_data,
      'active' => $v2_data,
    ];

    $data['active_version'] = $hash_new;

    $this->container->get('config.factory')->getEditable($this->configName)->setData($data)->save();
  }

  /**
   * Tests that the Revisions page lists versions and Restore works.
   */
  public function testRevisionRestore() {
    $this->drupalGet('/admin/config/development/ccm');
    $this->clickLink('Revisions');

    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Revisions for Revision Test Component');

    // Identify the inactive version ID (hash_original_1111).
    $config = $this->config($this->configName);
    $all_versions = array_keys($config->get('versioned_properties'));
    // hash_new_2222.
    $active_id = $config->get('active_version');

    $inactive_ids = array_filter($all_versions, fn($k) => $k !== 'active' && $k !== $active_id);
    $target_restore_id = reset($inactive_ids);

    $this->assertEquals('hash_original_1111', $target_restore_id);

    // Select the inactive version and restore it.
    $edit = [
      'target_version' => $target_restore_id,
    ];
    $this->submitForm($edit, 'Restore Selected');

    // Verify success message and config change.
    $this->assertSession()->addressEquals('/admin/config/development/ccm');
    $this->assertSession()->pageTextContains("Restored revision $target_restore_id");

    $this->rebuildContainer();
    $new_active = $this->config($this->configName)->get('active_version');
    $this->assertEquals($target_restore_id, $new_active, 'Active version config should update to the restored ID.');
  }

  /**
   * Tests deleting a revision.
   */
  public function testRevisionDelete() {
    $config = $this->config($this->configName);
    $all_versions = array_keys($config->get('versioned_properties'));
    $active_id = $config->get('active_version');

    $inactive_ids = array_filter($all_versions, fn($k) => $k !== 'active' && $k !== $active_id);
    $target_delete_id = reset($inactive_ids);

    $url = Url::fromRoute('ccm.revision_delete', [
      'component_id' => $this->configName,
      'version_id' => $target_delete_id,
    ]);
    $this->drupalGet($url);

    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains("Are you sure you want to delete revision $target_delete_id?");

    $this->submitForm([], 'Confirm');

    $expected_url = Url::fromRoute('ccm.revisions', ['component_id' => $this->configName])->toString();
    $this->assertSession()->addressEquals($expected_url);
    $this->assertSession()->pageTextContains("Revision $target_delete_id has been deleted");

    $this->rebuildContainer();
    $versions = $this->config($this->configName)->get('versioned_properties');
    $this->assertArrayNotHasKey($target_delete_id, $versions, 'Deleted version should be gone from config.');
    $this->assertArrayHasKey($active_id, $versions, 'Active version should still exist.');
  }

  /**
   * Tests that the Diff viewer endpoint works.
   */
  public function testDiffAccess() {
    $config = $this->config($this->configName);
    $all_versions = array_keys($config->get('versioned_properties'));
    $active_id = $config->get('active_version');
    $inactive_ids = array_filter($all_versions, fn($k) => $k !== 'active' && $k !== $active_id);
    $compare_id = reset($inactive_ids);

    $url = Url::fromRoute('ccm.revision_diff', [
      'component_id' => $this->configName,
      'version_id' => $compare_id,
    ]);

    $this->drupalGet($url);
    $this->assertSession()->statusCodeEquals(200);

    $this->assertSession()->pageTextContains("Revision $compare_id");
    $this->assertSession()->pageTextContains("Active Version");
  }

  /**
   * Tests attempting to delete the active version is blocked.
   */
  public function testDeleteActiveBlocked() {
    $active_id = $this->config($this->configName)->get('active_version');

    $url = Url::fromRoute('ccm.revision_delete', [
      'component_id' => $this->configName,
      'version_id' => $active_id,
    ]);
    $this->drupalGet($url);

    $this->assertSession()->pageTextContains('You cannot delete the currently active revision');
    $this->assertSession()->buttonNotExists('Confirm');
  }

}
