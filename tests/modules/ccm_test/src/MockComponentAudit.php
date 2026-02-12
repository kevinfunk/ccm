<?php

namespace Drupal\ccm_test;

/**
 * Mock service to simulate component usage.
 */
class MockComponentAudit {

  /**
   * Mocks getContentRevisionsUsingComponent.
   */
  public function getContentRevisionsUsingComponent($entity) {
    // Simulate usage for ANY component whose ID contains "in_use".
    // This allows us to test bulk scenarios easily.
    if (strpos($entity->id(), 'in_use') !== FALSE) {
      // Return a dummy object to count as "1 Content Usage".
      return [(object) ['id' => 1]];
    }
    return [];
  }

  /**
   * Mock for config dependencies (required interface).
   */
  public function getConfigEntityDependenciesUsingComponent($entity, $type) {
    return [];
  }

  /**
   * Mock for ID-based revision checks (required interface).
   */
  public function getContentRevisionIdsUsingComponentIds($ids) {
    return [];
  }

}
