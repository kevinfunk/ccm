<?php

namespace Drupal\ccm\Hook;

use Drupal\ccm\Batch\ExportBatch;
use Drupal\ccm\Batch\ImportBatch;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ConfigManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Serialization\Yaml;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Hook implementations for Canvas Component Manager.
 */
class CcmHooks {

  use StringTranslationTrait;

  /**
   * Constructs a new CcmHooks object.
   */
  public function __construct(
    protected RequestStack $requestStack,
    protected FileSystemInterface $fileSystem,
    protected ModuleExtensionList $moduleExtensionList,
    protected ConfigManagerInterface $configManager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Implements hook_default_content_ui_pre_import().
   */
  #[Hook('default_content_ui_pre_import')]
  public function defaultContentUiPreImport($folder) {
    $config = $this->configFactory->get('ccm.settings');
    if (!$config->get('default_content_export_enabled')) {
      return;
    }

    $component_dir = $folder . '/components';

    if (!is_dir($component_dir)) {
      return;
    }

    $items = scandir($component_dir);
    $imported_count = 0;

    foreach ($items as $item) {
      if ($item === '.' || $item === '..') {
        continue;
      }

      $full_path = $component_dir . '/' . $item;

      if (is_dir($full_path) && file_exists($full_path . '/component.yml')) {
        try {
          $this->importComponentFromDirectory($full_path);
          $imported_count++;
        }
        catch (\Exception $e) {
          \Drupal::logger('ccm')->error('Failed to import source component @comp: @msg', [
            '@comp' => $item,
            '@msg' => $e->getMessage(),
          ]);
        }
      }

      elseif (is_file($full_path) && pathinfo($item, PATHINFO_EXTENSION) === 'yml') {
        if (str_starts_with($item, 'canvas.component.') || str_starts_with($item, 'canvas.js_component.')) {
          try {
            $content = file_get_contents($full_path);
            $data = Yaml::decode($content);
            $config_name = pathinfo($item, PATHINFO_FILENAME);
            $context = [];
            ImportBatch::importConfig($config_name, $data, $context);
            $imported_count++;
          }
          catch (\Exception $e) {
            \Drupal::logger('ccm')->error('Failed to import config component @comp: @msg', [
              '@comp' => $item,
              '@msg' => $e->getMessage(),
            ]);
          }
        }
      }
    }

    if ($imported_count > 0) {
      \Drupal::messenger()->addStatus($this->t('Imported @count Code components from package.', [
        '@count' => $imported_count,
      ]));
    }
  }

  /**
   * Implements hook_default_content_ui_export_entity().
   */
  #[Hook('default_content_ui_export_entity')]
  public function defaultContentUiExportEntity(EntityInterface $entity, $folder) {
    $config = $this->configFactory->get('ccm.settings');
    if (!$config->get('default_content_export_enabled')) {
      return;
    }

    if ($entity->getEntityType()->getGroup() !== 'content') {
      return;
    }

    $serialized = json_encode($entity->toArray());
    $component_names = $this->configFactory->listAll('canvas.component.js.');
    $found_components = [];

    if (!empty($component_names)) {
      $ids = array_map(fn($name) => substr($name, strlen('canvas.component.')), $component_names);
      // Sort by length descending to match longest possible IDs first.
      usort($ids, fn($a, $b) => strlen($b) <=> strlen($a));
      $quoted_ids = array_map(fn($id) => preg_quote($id, '/'), $ids);
      $regex = '/' . implode('|', $quoted_ids) . '/';
      if (preg_match_all($regex, $serialized, $matches)) {
        $found_components = array_unique($matches[0]);
      }
    }

    if (empty($found_components)) {
      return;
    }

    $processed = [];
    $components_export_dir = dirname($folder) . '/components';
    $this->fileSystem->prepareDirectory($components_export_dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);

    $export_type = $config->get('export_format') ?? 'source';

    foreach ($found_components as $component_id) {
      $this->exportComponentRecursive($component_id, $components_export_dir, $processed, $export_type);
    }
  }

  /**
   * Recursively exports a component and its dependencies.
   */
  protected function exportComponentRecursive($component_id, $components_dir, array &$processed, $export_type) {
    if (!str_starts_with($component_id, 'js.')) {
      $component_id = 'js.' . $component_id;
    }

    if (isset($processed[$component_id])) {
      return;
    }
    $processed[$component_id] = TRUE;

    $def_config_name = 'canvas.component.' . $component_id;
    $entity_type_id = $this->configManager->getEntityTypeIdByName($def_config_name);

    if (!$entity_type_id) {
      return;
    }

    $definition_entity = $this->entityTypeManager->getStorage($entity_type_id)->load($component_id);
    if (!$definition_entity) {
      return;
    }

    try {
      $machine_name = $definition_entity->get('source_local_id');
      if (!$machine_name) {
        return;
      }

      $code_config_name = "canvas.js_component.$machine_name";
      $code_config = $this->configFactory->get($code_config_name);

      if ($code_config->isNew()) {
        return;
      }

      if ($export_type === 'config') {
        $this->writeConfigToFolder($definition_entity, $components_dir);

        $code_entity_type = $this->configManager->getEntityTypeIdByName($code_config_name);
        if ($code_entity_type) {
          $code_entity = $this->entityTypeManager->getStorage($code_entity_type)->load($machine_name);
          if ($code_entity) {
            $this->writeConfigToFolder($code_entity, $components_dir);
          }
        }
      }
      else {
        ExportBatch::writeSourceFilesToDirectory($components_dir, $code_config, $this->fileSystem);
      }

      $data = $code_config->getRawData();
      $dependencies = [];
      if (isset($data['dependencies']['config'])) {
        $dependencies = array_merge($dependencies, $data['dependencies']['config']);
      }
      if (isset($data['dependencies']['enforced']['config'])) {
        $dependencies = array_merge($dependencies, $data['dependencies']['enforced']['config']);
      }

      foreach ($dependencies as $dep_name) {
        if (str_starts_with($dep_name, 'canvas.js_component.')) {
          $dep_machine_name = substr($dep_name, strlen('canvas.js_component.'));
          $this->exportComponentRecursive("js.$dep_machine_name", $components_dir, $processed, $export_type);
        }
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('ccm')->warning('Error exporting component @id: @msg', [
        '@id' => $component_id,
        '@msg' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Helper to write a Config Entity to the export folder as YAML.
   */
  protected function writeConfigToFolder($entity, $folder) {
    $name = $entity->getConfigDependencyName();
    $data = $entity->toArray();

    if (isset($data['_core'])) {
      unset($data['_core']);
    }

    $filename = $folder . '/' . $name . '.yml';
    $this->fileSystem->saveData(
      Yaml::encode($data),
      $filename,
      FileSystemInterface::EXISTS_REPLACE
    );
  }

  /**
   * Imports a single component from a directory.
   */
  protected function importComponentFromDirectory($directory) {
    $meta_file = $directory . '/component.yml';
    $meta_content = file_get_contents($meta_file);
    $meta = Yaml::decode($meta_content);

    if (empty($meta['machineName'])) {
      return;
    }

    $js_original = '';
    if (file_exists($directory . '/index.js')) {
      $js_original = file_get_contents($directory . '/index.js');
    }
    elseif (file_exists($directory . '/index.jsx')) {
      $js_original = file_get_contents($directory . '/index.jsx');
    }

    $js_compiled = '';
    if (file_exists($directory . '/dist/index.js')) {
      $js_compiled = file_get_contents($directory . '/dist/index.js');
    }

    $css_original = '';
    $css_compiled = '';
    if (file_exists($directory . '/dist/index.css')) {
      $css_compiled = file_get_contents($directory . '/dist/index.css');
    }

    ImportBatch::createFromCliSource(
      $meta,
      $js_original,
      $js_compiled,
      $css_original,
      $css_compiled
    );
  }

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help($route_name, RouteMatchInterface $route_match) {
    switch ($route_name) {
      case 'help.page.ccm':
        $output = '';
        $output .= '<h3>' . $this->t('About') . '</h3>';
        $output .= '<p>' . $this->t('The Canvas Compoment Manager module provides a graphical interface (UI) to export, import, and audit Canvas code component configurations. It streamlines the workflow for developers moving components between environments or distributing them in modules.') . '</p>';

        $output .= '<h3>' . $this->t('Features') . '</h3>';
        $output .= '<ul>';
        $output .= '<li>' . $this->t('<strong>Dashboard UI</strong>: A central hub to view all JS components, check their status, and perform bulk operations.') . '</li>';
        $output .= '<li>' . $this->t('<strong>Usage Auditing</strong>: Integration with the Canvas Audit service to prevent accidental deletion of components currently in use.') . '</li>';
        $output .= '<li>' . $this->t('<strong>Smart Import</strong>: Automatically detects and imports components from uploaded ZIP archives.') . '</li>';
        $output .= '<li>' . $this->t('<strong>Auto-Import</strong>: Scans installed modules for a <code>js_components</code> directory and imports them automatically.') . '</li>';
        $output .= '</ul>';

        $output .= '<h3>' . $this->t('Why two export types?') . '</h3>';
        $output .= '<p>' . $this->t('Canvas components exist as both Configuration (Drupal entities) and Code (JS/CSS). This module provides two methods to handle different scenarios:') . '</p>';
        $output .= '<dl>';
        $output .= '<dt>' . $this->t('1. Source Export (UUID-Agnostic)') . '</dt>';
        $output .= '<dd>' . $this->t('<strong>Best for:</strong> Sharing components between unrelated sites (e.g., Sandbox to Client).') . '</dd>';
        $output .= '<dd>' . $this->t('<strong>Why:</strong> It strips unique identifiers (UUIDs), forcing the target site to create a <em>fresh</em> instance of the component. This avoids ID conflicts.') . '</dd>';
        $output .= '<dt>' . $this->t('2. Config Export (UUID-Preserving)') . '</dt>';
        $output .= '<dd>' . $this->t('<strong>Best for:</strong> Deployments, Recipes, and CI/CD pipelines.') . '</dd>';
        $output .= '<dd>' . $this->t('<strong>Why:</strong> It preserves exact UUIDs, ensuring that Drupal updates the <em>same</em> component rather than creating a duplicate.') . '</dd>';
        $output .= '</dl>';

        $output .= '<h3>' . $this->t('Uses') . '</h3>';
        $output .= '<dl>';
        $output .= '<dt>' . $this->t('Exporting Components') . '</dt>';
        $output .= '<dd>' . $this->t('Use the <a href=":url">Overview page</a> to select components and export them as either "Source" or "Config".', [':url' => Url::fromRoute('ccm.form')->toString()]) . '</dd>';
        $output .= '<dt>' . $this->t('Importing Components') . '</dt>';
        $output .= '<dd>' . $this->t('Navigate to the Import tab to upload a ZIP file containing component definitions. You can review changes ("Diff") before confirming the import.') . '</dd>';
        $output .= '</dl>';

        return ['#markup' => $output];
    }
  }

  /**
   * Implements hook_page_attachments().
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments) {
    $request = $this->requestStack->getCurrentRequest();
    if (!$request || !$request->hasSession()) {
      return;
    }
    $session = $request->getSession();

    if ($session->has('ccm_download')) {
      $filename = $session->get('ccm_download');
      $session->remove('ccm_download');

      if ($filename && is_string($filename)) {
        $url_string = Url::fromRoute('ccm.download_export', ['filename' => $filename])->toString();

        $attachments['#attached']['html_head'][] = [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'http-equiv' => 'refresh',
              'content' => '0;url=' . $url_string,
            ],
          ],
          'ccm_auto_download',
        ];
      }
    }
  }

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron() {
    $dir = 'temporary://';
    $files = $this->fileSystem->scanDirectory($dir, '/^canvas_export_[a-zA-Z0-9_\-\.]+\.zip$/', ['recurse' => FALSE]);

    foreach ($files as $file) {
      if (file_exists($file->uri) && (time() - filemtime($file->uri) > 3600)) {
        try {
          $this->fileSystem->delete($file->uri);
        }
        catch (\Exception $e) {
          \Drupal::logger('ccm')->warning('Failed to delete temporary export file: @message', [
            '@message' => $e->getMessage(),
          ]);
        }
      }
    }
  }

  /**
   * Implements hook_modules_installed().
   */
  #[Hook('modules_installed')]
  public function modulesInstalled($modules) {
    $root = \Drupal::root();
    foreach ($modules as $module) {
      $path = $this->moduleExtensionList->getPath($module);
      $dir = $root . '/' . $path . '/js_components';
      if (is_dir($dir)) {
        foreach (scandir($dir) as $item) {
          if ($item !== '.' && $item !== '..' && is_dir($dir . '/' . $item)) {
            $this->importComponentFromDirectory($dir . '/' . $item);
          }
        }
      }
    }
  }

}
