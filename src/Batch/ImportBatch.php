<?php

namespace Drupal\ccm\Batch;

use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Batch operations for importing Canvas code components.
 */
class ImportBatch {

  /**
   * Import Config.
   */
  public static function importConfig($name, array $data, &$context) {
    $is_component_def = str_starts_with($name, 'canvas.component.');

    if ($is_component_def) {
      self::ensureChildComponentExists($name);

      if (str_starts_with($name, 'canvas.component.js.')) {
        $data = self::mergeAsNewVersion($name, $data);
      }
    }

    self::cleanAndRepairData($name, $data, $is_component_def);

    self::saveConfigWithAssetRegeneration($name, $data);

    if (str_starts_with($name, 'canvas.js_component.')) {
      self::ensureParentComponentExists($name, $data);
    }

    $context['results'][] = $name;
    $context['message'] = new TranslatableMarkup('Imported @name', ['@name' => $name]);
    \Drupal::logger('ccm')->notice('Imported Canvas configuration @name via Batch.', ['@name' => $name]);
  }

  /**
   * Import CLI Source.
   */
  public static function importCli($machine_name, array $data, &$context) {
    try {
      self::createFromCliSource(
        $data['meta'],
        $data['js_original'],
        $data['js_compiled'],
        $data['css_original'] ?? '',
        $data['css_compiled'] ?? ''
      );
      $context['results'][] = $machine_name;
      $context['message'] = new TranslatableMarkup('Imported source for @name', ['@name' => $machine_name]);
      \Drupal::logger('ccm')->notice('Imported Canvas component source @name via Batch.', ['@name' => $machine_name]);
    }
    catch (\Exception $e) {
      // Log the specific security or validation error.
      \Drupal::logger('ccm')->error('Failed to import CLI source @name: @message', [
        '@name' => $machine_name,
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Ensures data integrity.
   */
  public static function ensureIntegrity(&$context) {
    $limit = 10;
    $config_factory = \Drupal::configFactory();

    if (!isset($context['sandbox']['progress'])) {
      $context['sandbox']['progress'] = 0;
      $context['sandbox']['items'] = $config_factory->listAll('canvas.js_component.');
      $context['sandbox']['max'] = count($context['sandbox']['items']);
      $context['message'] = new TranslatableMarkup('Checking component integrity...');
    }

    $current_batch = array_slice($context['sandbox']['items'], $context['sandbox']['progress'], $limit);

    foreach ($current_batch as $name) {
      $config = $config_factory->getEditable($name);
      $data = $config->getRawData();
      $changed = FALSE;

      if (!isset($data['js']) || !is_array($data['js'])) {
        $data['js'] = ['original' => '', 'compiled' => ''];
        $changed = TRUE;
      }
      if (!isset($data['css']) || !is_array($data['css'])) {
        $data['css'] = ['original' => '', 'compiled' => ''];
        $changed = TRUE;
      }
      if (empty($data['uuid'])) {
        $data['uuid'] = \Drupal::service('uuid')->generate();
        $changed = TRUE;
      }

      if ($changed) {
        self::saveConfigWithAssetRegeneration($name, $data);
      }

      $context['sandbox']['progress']++;
    }

    if ($context['sandbox']['max'] > 0) {
      $context['finished'] = $context['sandbox']['progress'] / $context['sandbox']['max'];
      $context['message'] = new TranslatableMarkup('Checked @current of @max components...', [
        '@current' => $context['sandbox']['progress'],
        '@max' => $context['sandbox']['max'],
      ]);
    }
    else {
      $context['finished'] = 1;
    }
  }

  /**
   * Batch finished callback.
   */
  public static function finished($success, $results, $operations) {
    if ($success) {
      if (\Drupal::hasService('plugin.manager.canvas.component')) {
        \Drupal::service('plugin.manager.canvas.component')->clearCachedDefinitions();
      }
      \Drupal::service('cache.render')->invalidateAll();
      \Drupal::messenger()->addStatus(new TranslatableMarkup('Successfully imported @count items. Assets regenerated and cache cleared.', ['@count' => count($results)]));
    }
    else {
      \Drupal::messenger()->addError(new TranslatableMarkup('Import finished with errors.'));
    }
  }

  /**
   * Merges imported config as a new version into existing history.
   */
  protected static function mergeAsNewVersion($name, array $incoming) {
    $existing = \Drupal::configFactory()->getEditable($name);

    if ($existing->isNew()) {
      return $incoming;
    }

    $current = $existing->getRawData();

    $inc_active_key = $incoming['active_version'] ?? 'active';
    $new_props_data = $incoming['versioned_properties'][$inc_active_key]
                      ?? $incoming['versioned_properties']['active']
                      ?? (isset($incoming['versioned_properties']) ? reset($incoming['versioned_properties']) : []);

    if (empty($new_props_data)) {
      return $incoming;
    }

    $final = $current;

    if (!empty($incoming['label'])) {
      $final['label'] = $incoming['label'];
    }
    if (isset($incoming['status'])) {
      $final['status'] = $incoming['status'];
    }

    $new_version_id = substr(md5(uniqid('', TRUE)), 0, 16);

    if (!isset($final['versioned_properties'])) {
      $final['versioned_properties'] = [];
    }

    $final['active_version'] = $new_version_id;
    $final['versioned_properties'][$new_version_id] = $new_props_data;
    $final['versioned_properties']['active'] = $new_props_data;

    return $final;
  }

  /**
   * Saves Config directly, then triggers Entity hooks for Assets.
   */
  protected static function saveConfigWithAssetRegeneration($name, array $data) {
    $config_factory = \Drupal::configFactory();
    $config = $config_factory->getEditable($name);
    unset($data['_core']);
    $config->setData($data)->save();

    // Load the entity we just saved and call save() again.
    // This fires the hooks needed to generate JS files (Astro Islands).
    $config_manager = \Drupal::service('config.manager');
    $entity_type_manager = \Drupal::entityTypeManager();
    $entity_type_id = $config_manager->getEntityTypeIdByName($name);

    if ($entity_type_id) {
      $storage = $entity_type_manager->getStorage($entity_type_id);

      // Determine Entity ID.
      if ($storage instanceof ConfigEntityStorageInterface) {
        $entity_type_def = $entity_type_manager->getDefinition($entity_type_id);
        $config_prefix = $entity_type_def->getConfigPrefix();
        $entity_id = substr($name, strlen($config_prefix) + 1);
      }
      else {
        $entity_id = $data['id'] ?? NULL;
      }

      if ($entity_id) {
        // Reset cache to make sure we load the data we just wrote to DB.
        $storage->resetCache([$entity_id]);
        $entity = $storage->load($entity_id);

        if ($entity) {
          try {
            // Triggers the Canvas hooks to write JS files to disk.
            $entity->save();
          }
          catch (\Exception $e) {
            \Drupal::logger('ccm')->warning('Config saved, but asset generation encountered an issue: @msg', [
              '@msg' => $e->getMessage(),
            ]);
          }
        }
      }
    }
  }

  /**
   * Ensure Child (Code) Component Exists.
   */
  protected static function ensureChildComponentExists($parent_config_name) {
    if (!str_starts_with($parent_config_name, 'canvas.component.js.')) {
      return;
    }
    $machine_name = substr($parent_config_name, 20);
    $code_config_name = "canvas.js_component.$machine_name";

    $config_factory = \Drupal::configFactory();
    $code_config = $config_factory->get($code_config_name);

    if ($code_config->isNew()) {
      $uuid_service = \Drupal::service('uuid');
      $data = [
        'machineName' => $machine_name,
        'name' => ucfirst(str_replace('_', ' ', $machine_name)),
        'uuid' => $uuid_service->generate(),
        'status' => TRUE,
        'js' => ['original' => '', 'compiled' => ''],
        'css' => ['original' => '', 'compiled' => ''],
        'props' => [],
        'required' => [],
        'slots' => [],
        'dependencies' => [],
        'dataDependencies' => [],
      ];

      self::saveConfigWithAssetRegeneration($code_config_name, $data);

      if (\Drupal::hasService('plugin.manager.canvas.component')) {
        \Drupal::service('plugin.manager.canvas.component')->clearCachedDefinitions();
      }
    }
  }

  /**
   * Universal Helper: Cleans and Repairs Data.
   */
  protected static function cleanAndRepairData($config_name, array &$data, $is_component_def = FALSE) {
    self::sanitizeMediaBundles($data);

    if (empty($data['uuid']) || !is_string($data['uuid'])) {
      $existing = \Drupal::configFactory()->get($config_name);
      if (!$existing->isNew() && $existing->get('uuid')) {
        $data['uuid'] = $existing->get('uuid');
      }
      else {
        $data['uuid'] = \Drupal::service('uuid')->generate();
      }
    }

    $data['uuid'] = (string) $data['uuid'];

    if ($is_component_def && isset($data['versioned_properties']) && is_array($data['versioned_properties'])) {
      foreach ($data['versioned_properties'] as &$version_data) {
        if (isset($version_data['settings']['prop_field_definitions']) && is_array($version_data['settings']['prop_field_definitions'])) {
          foreach ($version_data['settings']['prop_field_definitions'] as &$field_def) {
            if (isset($field_def['expression']) && is_string($field_def['expression'])) {
              if (strpos($field_def['expression'], 'processed') !== FALSE) {
                $field_def['expression'] = str_replace('processed', 'value', $field_def['expression']);
              }
            }
          }
        }
      }
    }

    if ($is_component_def) {
      if (isset($data['active_version']) && isset($data['versioned_properties']['active'])) {
        $av = (string) $data['active_version'];
        if (!isset($data['versioned_properties'][$av])) {
          $data['versioned_properties'][$av] = $data['versioned_properties']['active'];
        }
      }

      $keys_map = [];
      if (isset($data['versioned_properties']) && is_array($data['versioned_properties'])) {
        $new_props = [];
        foreach ($data['versioned_properties'] as $k => $v) {
          if (is_int($k) || ctype_digit((string) $k)) {
            $new_key = 'v' . $k;
            if (strlen((string) $k) > 10) {
              $new_key = 'v' . substr(md5((string) $k), 0, 8);
            }
            $new_props[$new_key] = $v;
            $keys_map[$k] = $new_key;
          }
          else {
            $new_props[$k] = $v;
          }
        }
        $data['versioned_properties'] = $new_props;
      }

      if (isset($data['active_version'])) {
        $av = $data['active_version'];
        if (isset($keys_map[$av])) {
          $data['active_version'] = $keys_map[$av];
        }
      }
    }

    if ($is_component_def && !isset($data['provider'])) {
      $data['provider'] = 'canvas';
    }

    unset($data['_core']);
  }

  /**
   * Creates components from CLI source.
   */
  public static function createFromCliSource(array $meta, string $js_original, string $js_compiled, string $css_original, string $css_compiled) {

    if (empty($meta['machineName']) || !preg_match('/^[a-z0-9_]+$/', $meta['machineName'])) {
      throw new \Exception('Invalid machine name provided in component definition. Only lowercase alphanumeric characters and underscores are allowed.');
    }

    $machine_name = $meta['machineName'];
    $label = $meta['name'] ?? $machine_name;
    $raw_props = $meta['props']['properties'] ?? [];
    $required_fields = $meta['required'] ?? [];

    $dependencies = [];
    if (preg_match_all('/from\s+[\'"]@\/components\/([a-zA-Z0-9_-]+)[\'"]/', $js_original, $matches)) {
      foreach ($matches[1] as $component_name) {
        $dependencies[] = "canvas.js_component.$component_name";
      }
    }
    $dependencies = array_unique($dependencies);

    $code_config_name = "canvas.js_component.$machine_name";
    $js_data = [
      'machineName' => $machine_name,
      'name' => $label,
      'props' => $raw_props,
      'required' => $required_fields,
      'slots' => $meta['slots'] ?? [],
      'js' => ['original' => $js_original, 'compiled' => $js_compiled],
      'css' => ['original' => $css_original, 'compiled' => $css_compiled],
      'dependencies' => ['enforced' => ['config' => $dependencies]],
      'dataDependencies' => [],
      'status' => TRUE,
    ];
    self::cleanAndRepairData($code_config_name, $js_data, FALSE);
    self::saveConfigWithAssetRegeneration($code_config_name, $js_data);

    $config_comp_name = "canvas.component.js.$machine_name";
    $config_factory = \Drupal::configFactory();
    $main_config = $config_factory->getEditable($config_comp_name);
    $uuid_service = \Drupal::service('uuid');

    $existing_definitions = [];
    if (!$main_config->isNew()) {
      $existing_data = $main_config->getRawData();
      $active_v = $existing_data['active_version'] ?? 'active';
      if (isset($existing_data['versioned_properties'][$active_v]['settings']['prop_field_definitions'])) {
        $existing_definitions = $existing_data['versioned_properties'][$active_v]['settings']['prop_field_definitions'];
      }
      elseif (isset($existing_data['versioned_properties']['active']['settings']['prop_field_definitions'])) {
        $existing_definitions = $existing_data['versioned_properties']['active']['settings']['prop_field_definitions'];
      }
    }

    $component_uuid = ($main_config->isNew() || !$main_config->get('uuid')) ? $uuid_service->generate() : $main_config->get('uuid');

    $prop_definitions = self::scaffoldFieldDefinitions($raw_props, $required_fields, $component_uuid, $existing_definitions);

    $version_id = substr(md5(uniqid('', TRUE)), 0, 16);

    $main_data = [
      'id' => "js.$machine_name",
      'label' => $label,
      'source' => 'js',
      'source_local_id' => $machine_name,
      'status' => TRUE,
      'uuid' => $component_uuid,
      'provider' => 'canvas',
    ];

    if ($main_config->isNew()) {
      $main_data['active_version'] = $version_id;
      $main_data['versioned_properties'] = [
        $version_id => ['settings' => ['prop_field_definitions' => $prop_definitions], 'field_data' => []],
        'active' => ['settings' => ['prop_field_definitions' => $prop_definitions], 'field_data' => []],
      ];
    }
    else {
      $existing = $main_config->getRawData();
      $main_data['uuid'] = $existing['uuid'] ?? $component_uuid;

      $main_data['active_version'] = $version_id;

      $v_props = $existing['versioned_properties'] ?? [];
      $v_props[$version_id] = ['settings' => ['prop_field_definitions' => $prop_definitions], 'field_data' => []];
      $v_props['active'] = $v_props[$version_id];
      $main_data['versioned_properties'] = $v_props;
    }

    self::cleanAndRepairData($config_comp_name, $main_data, TRUE);
    self::saveConfigWithAssetRegeneration($config_comp_name, $main_data);
  }

  /**
   * Scaffolds field definitions from props.
   */
  protected static function scaffoldFieldDefinitions(array $props, array $required_fields, string $component_uuid, array $existing_definitions = []) {
    $config_factory = \Drupal::configFactory();
    $entity_type_manager = \Drupal::entityTypeManager();
    $definitions = [];
    $static_source_prefix = "\u{2139}\u{FE0E}";
    $separator = "\u{241F}";
    $map_key_sep = "\u{219D}";
    $source_sep = "\u{241C}\u{241C}";
    $part_sep = "\u{241D}";
    $bundle_sep = "|";
    $media_bundles = [];
    $media_fields = [];

    if ($entity_type_manager->hasDefinition('media_type')) {
      try {
        $all_bundles = $entity_type_manager->getStorage('media_type')->loadMultiple();
        foreach ($all_bundles as $bundle_id => $media_type) {
          $source = $media_type->getSource();
          $source_field = $source->getSourceFieldDefinition($media_type);

          if ($source_field) {
            $type = $source_field->getType();
            if (strpos($type, 'image') !== FALSE || strpos($type, 'file') !== FALSE || strpos($type, 'asset') !== FALSE) {
              $media_bundles[] = $bundle_id;
              $media_fields[] = $source_field->getName();
            }
          }
        }
      }
      catch (\Exception $e) {
      }
    }

    if (empty($media_bundles)) {
      $media_bundles = ['image'];
      $media_fields = ['field_media_image'];
    }

    $bundle_str = implode($bundle_sep, $media_bundles);
    $field_str = implode($bundle_sep, $media_fields);
    $target_bundles_map = array_combine($media_bundles, $media_bundles);

    foreach ($props as $key => $prop) {
      if (isset($existing_definitions[$key])) {
        $definitions[$key] = $existing_definitions[$key];
        $definitions[$key]['required'] = in_array($key, $required_fields);
        $definitions[$key]['label'] = $prop['title'] ?? ucfirst($key);
        if (!empty($prop['description'])) {
          $definitions[$key]['description'] = $prop['description'];
        }
        continue;
      }

      $schema_type = $prop['type'] ?? 'string';
      $is_complex = FALSE;
      $is_image = FALSE;
      $field_type = 'string';
      $widget = 'string_textfield';
      $expression_type = 'string';

      if (isset($prop['$ref']) || $schema_type === 'object') {
        $is_complex = TRUE;
        $field_type = 'entity_reference';
        $widget = 'media_library_widget';
        $expression_type = 'entity_reference';
        if ((isset($prop['$ref']) && strpos($prop['$ref'], 'image') !== FALSE) || stripos($key, 'image') !== FALSE) {
          $is_image = TRUE;
        }
      }
      elseif (isset($prop['enum'])) {
        $field_type = 'list_string';
        $widget = 'options_select';
        $expression_type = 'list_string';
      }
      elseif (isset($prop['contentMediaType']) && stripos($prop['contentMediaType'], 'html') !== FALSE) {
        $field_type = 'text_long';
        $widget = 'text_textarea';
        $expression_type = 'text_long';
      }
      else {
        switch ($schema_type) {
          case 'boolean':
            $field_type = 'boolean';
            $widget = 'boolean_checkbox';
            $expression_type = 'boolean';
            break;

          case 'integer':
          case 'number':
            $field_type = 'integer';
            $widget = 'number';
            $expression_type = 'integer';
            break;

          default:
            $field_type = 'string';
            $widget = 'string_textfield';
            $expression_type = 'string';
        }
      }

      $is_required = in_array($key, $required_fields);

      $definitions[$key] = [
        'field_type' => $field_type,
        'field_widget' => $widget,
        'expression' => $static_source_prefix . $expression_type . $separator . 'value',
        'label' => $prop['title'] ?? ucfirst($key),
        'description' => $prop['description'] ?? '',
        'field_storage_settings' => [],
        'field_instance_settings' => [],
        'validation' => [],
        'required' => $is_required,
        'default_value' => [
          ['value' => ($prop['examples'][0] ?? $prop['enum'][0] ?? '')],
        ],
      ];

      if ($is_complex) {
        $definitions[$key]['default_value'] = [];
        $definitions[$key]['field_storage_settings']['target_type'] = 'media';
        if ($is_image) {
          $entity_selector = "entity:media:{$bundle_str}{$part_sep}image{$part_sep}{$field_str}";

          $definitions[$key]['field_instance_settings']['handler'] = 'default:media';
          $definitions[$key]['field_instance_settings']['handler_settings']['target_bundles'] = $target_bundles_map;

          $build_map = function ($mapKey, $token) use ($map_key_sep, $source_sep, $part_sep, $separator, $entity_selector) {
            $end_sep = "";
            return $mapKey . $map_key_sep . 'entity' . $source_sep . $entity_selector . $end_sep . $separator . $token;
          };
          $map_parts = [];
          $map_parts[] = $build_map('src', 'src_with_alternate_widths');
          $map_parts[] = $build_map('alt', 'alt');
          $map_parts[] = $build_map('width', 'width');
          $map_parts[] = $build_map('height', 'height');
          $mapping_string = '{' . implode(',', $map_parts) . '}';
          $definitions[$key]['expression'] = $static_source_prefix . 'entity_reference' . $separator . $mapping_string;
        }
        else {
          $definitions[$key]['expression'] = $static_source_prefix . 'entity_reference' . $separator . 'entity';
        }
      }
      elseif ($field_type === 'list_string') {
        $definitions[$key]['field_storage_settings']['allowed_values_function'] = 'canvas_load_allowed_values_for_component_prop';
      }
    }
    return $definitions;
  }

  /**
   * Sanitizes media bundles in the import data.
   */
  protected static function sanitizeMediaBundles(array &$data) {
    $entity_type_manager = \Drupal::entityTypeManager();
    $valid_bundles = [];
    if ($entity_type_manager->hasDefinition('media_type')) {
      try {
        $valid_bundles = array_keys($entity_type_manager->getStorage('media_type')->loadMultiple());
        $valid_bundles = array_flip($valid_bundles);
      }
      catch (\Exception $e) {
      }
    }

    self::recursiveBundleClean($data, $valid_bundles);

    if (isset($data['dependencies']['config']) && is_array($data['dependencies']['config'])) {
      $data['dependencies']['config'] = array_values(array_filter($data['dependencies']['config'], function ($dep) use ($valid_bundles) {
        if (str_starts_with($dep, 'media.type.')) {
          return isset($valid_bundles[substr($dep, 11)]);
        }
        return TRUE;
      }));
    }

    if (isset($data['dependencies']['enforced']['config']) && is_array($data['dependencies']['enforced']['config'])) {
      $data['dependencies']['enforced']['config'] = array_values(array_filter($data['dependencies']['enforced']['config'], function ($dep) use ($valid_bundles) {
        if (str_starts_with($dep, 'media.type.')) {
          return isset($valid_bundles[substr($dep, 11)]);
        }
        return TRUE;
      }));
    }
  }

  /**
   * Recursively cleans invalid bundles from data.
   */
  protected static function recursiveBundleClean(array &$data, array $valid_bundles) {
    foreach ($data as $key => &$value) {
      if ($key === 'target_bundles' && is_array($value)) {
        $cleaned = [];
        foreach ($value as $bundle_id) {
          if (isset($valid_bundles[$bundle_id])) {
            $cleaned[$bundle_id] = $bundle_id;
          }
        }
        if (count($cleaned) !== count($value)) {
          $value = empty($cleaned) ? NULL : $cleaned;
        }
      }
      elseif (is_array($value)) {
        self::recursiveBundleClean($value, $valid_bundles);
        if (is_array($value) && array_key_exists('target_bundles', $value) && $value['target_bundles'] === NULL) {
          unset($value['target_bundles']);
        }
      }
    }
  }

  /**
   * Ensures that the parent component definition exists.
   */
  protected static function ensureParentComponentExists($js_config_name, array $js_data) {
    $config_factory = \Drupal::configFactory();
    $uuid_service = \Drupal::service('uuid');
    $machine_name = $js_data['machineName'] ?? substr($js_config_name, strlen('canvas.js_component.'));
    $parent_name = "canvas.component.js.$machine_name";
    $parent = $config_factory->getEditable($parent_name);
    if ($parent->isNew()) {
      $uuid = $uuid_service->generate();
      $ver = 'v1';
      $label = $js_data['name'] ?? $machine_name;
      $data = [
        'id' => "js.$machine_name",
        'label' => $label,
        'source' => 'js',
        'source_local_id' => $machine_name,
        'uuid' => $uuid,
        'status' => TRUE,
        'provider' => 'canvas',
        'active_version' => $ver,
        'versioned_properties' => [
          $ver => ['settings' => ['prop_field_definitions' => []], 'field_data' => []],
          'active' => ['settings' => ['prop_field_definitions' => []], 'field_data' => []],
        ],
      ];
      self::cleanAndRepairData($parent_name, $data, TRUE);
      self::saveConfigWithAssetRegeneration($parent_name, $data);
    }
  }

}
