<?php

namespace Drupal\Tests\ccm\Functional;

use Drupal\Tests\BrowserTestBase;

/**
 * Base class for Canvas Component Manager tests.
 */
abstract class CcmTestBase extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ccm',
    'ccm_test',
    'system',
    'user',
    'file',
    'canvas',
  ];

  /**
   * The test user.
   *
   * @var \Drupal\user\UserInterface
   */
  protected $user;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->user = $this->drupalCreateUser([
      'administer site configuration',
      // FIX: Permission name updated.
      'administer ccm',
    ]);
    $this->drupalLogin($this->user);
  }

  /**
   * Helper to ensure directory exists.
   */
  protected function prepareFileDirectory($path) {
    $dirname = dirname($path);
    if (!is_dir($dirname)) {
      mkdir($dirname, 0777, TRUE);
    }
  }

  /**
   * Helper to create a dummy component in the active config.
   */
  protected function createComponent($id_suffix, $label) {
    $machine_name = $id_suffix;
    $component_id = "canvas.component.js.$machine_name";
    $code_id = "canvas.js_component.$machine_name";
    $version_id = 'v1';

    $default_settings = [
      'prop_field_definitions' => [],
    ];

    // Component Definition.
    $this->config($component_id)
      ->set('id', "js.$machine_name")
      ->set('label', $label)
      ->set('source', 'js')
      ->set('source_local_id', $machine_name)
      ->set('uuid', \Drupal::service('uuid')->generate())
      ->set('status', TRUE)
      ->set('active_version', $version_id)
      ->set("versioned_properties.$version_id", ['settings' => $default_settings])
      ->set("versioned_properties.active", ['settings' => $default_settings])
      ->save();

    // Code Storage.
    $this->config($code_id)
      ->set('machineName', $machine_name)
      ->set('uuid', \Drupal::service('uuid')->generate())
      ->set('status', TRUE)
      ->set('js.original', 'console.log("Test");')
      ->set('css.original', '')
      ->set('css.compiled', '')
      ->set('dataDependencies', [])
      ->save();

    return $component_id;
  }

}
