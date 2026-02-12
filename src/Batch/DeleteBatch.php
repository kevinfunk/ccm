<?php

namespace Drupal\ccm\Batch;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Batch operations for deleting Canvas code components.
 */
class DeleteBatch {

  /**
   * Batch operation to delete a single component.
   *
   * @param string $name
   *   The component config name.
   * @param string $label
   *   The component label.
   * @param array $context
   *   The batch context.
   */
  public static function deleteOperation($name, $label, &$context) {
    $config_factory = \Drupal::configFactory();
    $logger = \Drupal::logger('ccm');
    $user = \Drupal::currentUser();

    $config = $config_factory->getEditable($name);
    if (!$config->isNew()) {
      $s = $config->get('source');
      $l = $config->get('source_local_id');
      $config->delete();
      if ($s && $l) {
        $code = $config_factory->getEditable("canvas.{$s}_component.{$l}");
        if (!$code->isNew()) {
          $code->delete();
        }
      }

      $logger->notice('Canvas code component @id deleted by user @uid (Bulk Action).', [
        '@id' => $name,
        '@uid' => $user->id(),
      ]);

      $context['results'][] = $name;
      $context['message'] = new TranslatableMarkup('Deleted @label', ['@label' => $label]);
    }
  }

  /**
   * Batch finished callback.
   *
   * @param bool $success
   *   Whether the batch completed successfully.
   * @param array $results
   *   The batch results.
   * @param array $operations
   *   The operations that were processed.
   */
  public static function finished($success, $results, $operations) {
    if ($success) {
      \Drupal::messenger()->addStatus(new TranslatableMarkup('Deleted @count components.', ['@count' => count($results)]));
    }
    else {
      \Drupal::messenger()->addError(new TranslatableMarkup('An error occurred during deletion.'));
    }
  }

}
