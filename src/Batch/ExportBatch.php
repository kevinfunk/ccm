<?php

namespace Drupal\ccm\Batch;

use Drupal\Core\Config\Config;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Serialization\Yaml;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Batch operations for exporting Canvas Code components.
 */
class ExportBatch {

  /**
   * Expands a list of component IDs to include all recursive dependencies.
   *
   * @param array $component_ids
   *   A list of config names (e.g., ['canvas.component.js.my_comp']).
   *
   * @return array
   *   The complete list of config names including all dependencies.
   */
  public static function expandComponentList(array $component_ids) {
    $config_factory = \Drupal::configFactory();
    $queue = array_values($component_ids);
    $processed = [];
    $results = [];

    while (!empty($queue)) {
      $current_id = array_shift($queue);

      if (isset($processed[$current_id])) {
        continue;
      }
      $processed[$current_id] = TRUE;
      $results[] = $current_id;

      $config = $config_factory->get($current_id);
      if ($config->isNew()) {
        continue;
      }

      $data = $config->getRawData();

      if (str_starts_with($current_id, 'canvas.component.')) {
        $source = $data['source'] ?? NULL;
        $local_id = $data['source_local_id'] ?? NULL;
        if ($source && $local_id) {
          $code_id = "canvas.{$source}_component.{$local_id}";
          if (!isset($processed[$code_id])) {
            $queue[] = $code_id;
          }
        }
      }

      if (str_starts_with($current_id, 'canvas.js_component.')) {
        $machine_name = $data['machineName'] ?? substr($current_id, strlen('canvas.js_component.'));
        $parent_id = "canvas.component.js.$machine_name";
        if (!isset($processed[$parent_id])) {
          $queue[] = $parent_id;
        }

        $dependencies = [];
        if (isset($data['dependencies']['enforced']['config'])) {
          $dependencies = array_merge($dependencies, $data['dependencies']['enforced']['config']);
        }
        if (isset($data['dependencies']['config'])) {
          $dependencies = array_merge($dependencies, $data['dependencies']['config']);
        }

        foreach ($dependencies as $dep_id) {
          if (str_starts_with($dep_id, 'canvas.js_component.') && !isset($processed[$dep_id])) {
            $queue[] = $dep_id;
          }
        }
      }
    }

    return array_unique($results);
  }

  /**
   * Writes component files to a temporary directory.
   */
  public static function exportOperation(array $config_names, $directory, $format, &$context) {
    $file_system = \Drupal::service('file_system');
    $file_system->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);

    $config_factory = \Drupal::configFactory();

    foreach ($config_names as $name) {
      $config = $config_factory->get($name);
      if ($config->isNew()) {
        continue;
      }
      $data = $config->getRawData();

      if ($format === 'config') {
        $file_system->saveData(
          Yaml::encode($data),
          $directory . '/' . $name . '.yml',
          FileSystemInterface::EXISTS_REPLACE
        );
      }
      elseif ($format === 'source' && str_starts_with($name, 'canvas.js_component.')) {
        self::writeSourceFilesToDirectory($directory, $config, $file_system);
      }
    }

    $context['message'] = new TranslatableMarkup('Processed @count items.', ['@count' => count($config_names)]);
  }

  /**
   * Compresses the temporary directory into a ZIP.
   */
  public static function compress($source_folder, &$context) {
    /** @var \Drupal\Core\File\FileSystemInterface $file_system */
    $file_system = \Drupal::service('file_system');
    $wrapper = 'temporary://';
    $file_system->prepareDirectory($wrapper, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);

    $zip_filename = 'canvas_export_' . date('Y-m-d_Hi') . '_' . uniqid() . '.zip';
    $destination_uri = $wrapper . $zip_filename;

    $sys_temp = sys_get_temp_dir();
    $zip_path = $file_system->tempnam($sys_temp, 'canvas_export_');

    $zip = new \ZipArchive();

    if ($zip->open($zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === TRUE) {
      $real_folder = $file_system->realpath($source_folder);

      if ($real_folder) {
        $files = new \RecursiveIteratorIterator(
          new \RecursiveDirectoryIterator($real_folder, \RecursiveDirectoryIterator::SKIP_DOTS),
          \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($files as $file) {
          if (!$file->isFile()) {
            continue;
          }
          $local_path = substr($file->getPathname(), strlen($real_folder) + 1);
          $zip->addFile($file->getPathname(), $local_path);
        }
      }
      $zip->close();

      try {
        $file_system->move($zip_path, $destination_uri, FileSystemInterface::EXISTS_REPLACE);
        $context['results']['zip_filename'] = $zip_filename;
        $context['results']['zip_uri'] = $destination_uri;
      }
      catch (\Exception $e) {
        if (@copy($zip_path, $destination_uri)) {
          $context['results']['zip_filename'] = $zip_filename;
          $context['results']['zip_uri'] = $destination_uri;
          @unlink($zip_path);
        }
        else {
          $context['results']['error'] = 'Failed to move ZIP file: ' . $e->getMessage();
          @unlink($zip_path);
        }
      }
    }
    else {
      $context['results']['error'] = 'Could not open Zip archive for writing.';
    }

    try {
      $file_system->deleteRecursive($source_folder);
    }
    catch (\Exception $e) {
      \Drupal::logger('ccm')->warning('Failed to delete temp folder: @msg', ['@msg' => $e->getMessage()]);
    }
  }

  /**
   * Batch finished callback.
   */
  public static function finished($success, $results, $operations) {
    if ($success && !empty($results['zip_filename'])) {
      \Drupal::request()->getSession()->set('ccm_download', $results['zip_filename']);

      $url = Url::fromRoute('ccm.download_export', ['filename' => $results['zip_filename']])->toString();
      \Drupal::messenger()->addStatus(new TranslatableMarkup(
        'Export complete. Your download should start automatically. <a href=":url">Click here to download manually</a>.',
        [':url' => $url]
      ));
    }
    else {
      $error = $results['error'] ?? 'Unknown error';
      \Drupal::messenger()->addError(new TranslatableMarkup('Export failed: @error', ['@error' => $error]));
    }
  }

  /**
   * Write source component files to the directory structure.
   */
  public static function writeSourceFilesToDirectory($directory, Config $config, FileSystemInterface $file_system) {
    $data = $config->getRawData();
    $machine_name = $data['machineName'];

    $comp_dir = $directory . '/' . $machine_name;
    $file_system->prepareDirectory($comp_dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);

    $meta = [
      'name' => $data['name'] ?? $machine_name,
      'machineName' => $machine_name,
      'props' => ['properties' => $data['props'] ?? []],
      'slots' => $data['slots'] ?? [],
      'required' => $data['required'] ?? [],
    ];

    $file_system->saveData(Yaml::encode($meta), $comp_dir . '/component.yml', FileSystemInterface::EXISTS_REPLACE);
    $file_system->saveData($data['js']['original'] ?? '', $comp_dir . '/index.jsx', FileSystemInterface::EXISTS_REPLACE);

    if (!empty($data['js']['compiled']) || !empty($data['css']['compiled'])) {
      $dist_dir = $comp_dir . '/dist';
      $file_system->prepareDirectory($dist_dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);

      if (!empty($data['js']['compiled'])) {
        $file_system->saveData($data['js']['compiled'], $dist_dir . '/index.js', FileSystemInterface::EXISTS_REPLACE);
      }
      if (!empty($data['css']['compiled'])) {
        $file_system->saveData($data['css']['compiled'], $dist_dir . '/index.css', FileSystemInterface::EXISTS_REPLACE);
      }
    }
  }

}
