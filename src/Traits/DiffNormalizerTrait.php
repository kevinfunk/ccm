<?php

namespace Drupal\ccm\Traits;

/**
 * Trait to normalize configuration arrays for diffing.
 */
trait DiffNormalizerTrait {

  /**
   * Normalizes data for cleaner diffs.
   */
  protected function normalizeForDiff(array $data) {
    unset(
      $data['_core'],
      $data['uuid'],
      $data['dependencies'],
      $data['langcode'],
      $data['status']
    );

    ksort($data);

    foreach ($data as $key => $value) {
      if (is_array($value)) {
        $data[$key] = $this->normalizeForDiff($value);
      }
      elseif (is_numeric($value)) {
        // Normalize 1 vs "1" to avoid false positives.
        $data[$key] = ((float) $value == (int) $value) ? (int) $value : (float) $value;
      }
    }

    return $data;
  }

}
