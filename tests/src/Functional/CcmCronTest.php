<?php

namespace Drupal\Tests\ccm\Functional;

/**
 * Tests the Cron cleanup functionality.
 *
 * @group ccm
 */
class CcmCronTest extends CcmTestBase {

  /**
   * Tests that old temporary export files are cleaned up.
   */
  public function testExportFileCleanup() {
    /** @var \Drupal\Core\File\FileSystemInterface $file_system */
    $file_system = \Drupal::service('file_system');
    $wrapper = 'temporary://';

    $old_filename = 'canvas_export_test_old.zip';
    $old_filepath = $wrapper . $old_filename;
    file_put_contents($old_filepath, 'dummy content');
    // Set modification time to 2 hours ago.
    touch($old_filepath, time() - 7200);

    $new_filename = 'canvas_export_test_new.zip';
    $new_filepath = $wrapper . $new_filename;
    file_put_contents($new_filepath, 'dummy content');

    // Unrelated file (Should be kept)
    $other_filename = 'other_file_old.zip';
    $other_filepath = $wrapper . $other_filename;
    file_put_contents($other_filepath, 'dummy content');
    touch($other_filepath, time() - 7200);

    $this->assertFileExists($old_filepath);
    $this->assertFileExists($new_filepath);
    $this->assertFileExists($other_filepath);
    $this->container->get('cron')->run();
    $this->assertFileDoesNotExist($old_filepath, 'Old export file should be deleted by cron.');
    $this->assertFileExists($new_filepath, 'New export file should remain.');
    $this->assertFileExists($other_filepath, 'Unrelated files should not be touched.');
  }

}
