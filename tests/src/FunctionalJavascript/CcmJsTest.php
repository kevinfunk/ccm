<?php

namespace Drupal\Tests\ccm\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\WebDriverTestBase;

/**
 * Tests the JS-driven Usage Checker.
 *
 * @group ccm
 */
class CcmJsTest extends WebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ccm',
    'ccm_test',
    'canvas',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    try {
      parent::setUp();
    }
    catch (\Exception $e) {
      $this->markTestSkipped('Selenium/WebDriver not available. Skipping JS tests. Error: ' . $e->getMessage());
    }

    $user = $this->drupalCreateUser([
      'administer ccm',
      'administer site configuration',
    ]);
    $this->drupalLogin($user);
  }

  /**
   * Tests that the usage checker correctly updates the UI via AJAX.
   */
  public function testUsageChecker() {
    $machine_name = 'js_in_use';
    $version_id = 'v1';
    $default_settings = ['prop_field_definitions' => []];

    $this->config("canvas.component.js.$machine_name")
      ->set('id', "js.$machine_name")
      ->set('label', 'JS In Use')
      ->set('source', 'js')
      ->set('source_local_id', $machine_name)
      ->set('status', TRUE)
      ->set('active_version', $version_id)
      ->set("versioned_properties.$version_id", ['settings' => $default_settings])
      ->set("versioned_properties.active", ['settings' => $default_settings])
      ->save();

    $this->drupalGet('/admin/config/development/ccm');

    $page = $this->getSession()->getPage();
    $placeholder = $page->find('css', ".canvas-usage-placeholder[data-component-id='canvas.component.js.$machine_name']");

    $this->assertNotNull($placeholder, 'Placeholder element found.');

    $result = $this->getSession()->wait(5000, "jQuery('.use-ajax').length > 0");

    if (!$result) {
      $this->fail('Timeout: AJAX usage checker did not load within 5 seconds.');
    }

    $this->assertSession()->pageTextContains('In use');
  }

}
