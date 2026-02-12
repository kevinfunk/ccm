<?php

namespace Drupal\Tests\ccm\Kernel;

use Drupal\KernelTests\KernelTestBase;

/**
 * Tests the auto-import functionality on module install.
 *
 * @group ccm
 */
class CcmAutoImportTest extends KernelTestBase {

  /**
   * Disable strict config schema checking.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'canvas',
    'ccm',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['ccm']);
  }

  /**
   * Tests that components are imported when a module is installed.
   */
  public function testAutoImportOnInstall() {
    $machine_name = 'auto_test';
    $js_config_name = "canvas.js_component.$machine_name";
    $def_config_name = "canvas.component.js.$machine_name";

    $this->assertNull(
      $this->config($js_config_name)->get('machineName'),
      'Component should not exist before module install.'
    );

    $this->container->get('module_installer')->install(['canvas_source_import_test']);

    $js_config = $this->config($js_config_name);
    $this->assertEquals($machine_name, $js_config->get('machineName'));

    $this->assertStringContainsString('text = "Auto Test"', $js_config->get('js.original'));
    $this->assertTrue($js_config->get('status'));

    $def_config = $this->config($def_config_name);

    $this->assertEquals('Auto Test', $def_config->get('label'));
    $this->assertEquals("js.$machine_name", $def_config->get('id'));

    $version = $def_config->get('active_version');
    $props = $def_config->get("versioned_properties.$version.settings.prop_field_definitions");

    $this->assertArrayHasKey('exampleProp', $props, 'Props should be scaffolded from YAML.');
    $this->assertEquals('example_prop', $props['exampleProp']['label']);
  }

}
