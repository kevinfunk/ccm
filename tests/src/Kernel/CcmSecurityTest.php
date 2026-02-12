<?php

namespace Drupal\Tests\ccm\Kernel;

use Drupal\ccm\Batch\ImportBatch;
use Drupal\KernelTests\KernelTestBase;

/**
 * Tests security validations and hardening.
 *
 * @group ccm
 */
class CcmSecurityTest extends KernelTestBase {

  /**
   * Disable strict config schema checking.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ccm', 'system', 'user', 'file', 'canvas'];

  /**
   * Tests that path traversal attempts in machine names are blocked.
   */
  public function testPathTraversalBlock() {
    // Malicious metadata attempting to write to the parent directory.
    $malicious_meta = [
      'machineName' => '../evil_script',
      'name' => 'Evil Component',
      'props' => [],
    ];

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('Invalid machine name');

    // This should throw an exception immediately.
    ImportBatch::createFromCliSource(
      $malicious_meta,
      'console.log("hacked");',
      '',
      '',
      ''
    );
  }

  /**
   * Tests that valid machine names are allowed.
   */
  public function testValidMachineName() {
    $valid_meta = [
      'machineName' => 'good_component_1',
      'name' => 'Good Component',
      'props' => [],
    ];

    try {
      ImportBatch::createFromCliSource(
        $valid_meta,
        'console.log("ok");',
        '',
        '',
        ''
      );
      // If we reach here, no exception was thrown.
      $this->assertTrue(TRUE);
    }
    catch (\Exception $e) {
      $this->fail('Valid machine name should not throw exception: ' . $e->getMessage());
    }
  }

}
