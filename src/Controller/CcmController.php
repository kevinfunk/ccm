<?php

namespace Drupal\ccm\Controller;

use Drupal\ccm\Traits\DiffNormalizerTrait;
use Drupal\Component\Diff\Diff;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ConfigManagerInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Diff\DiffFormatter;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Serialization\Yaml;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Controller for component actions and API endpoints.
 */
class CcmController extends ControllerBase {

  use DiffNormalizerTrait;

  /**
   * The config factory service.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The file system service.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected $fileSystem;

  /**
   * The config manager service.
   *
   * @var \Drupal\Core\Config\ConfigManagerInterface
   */
  protected $configManager;

  /**
   * The entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The component audit service.
   *
   * @var mixed
   */
  protected $componentAudit;

  /**
   * The diff formatter service.
   *
   * @var \Drupal\Core\Diff\DiffFormatter
   */
  protected $diffFormatter;

  /**
   * Constructs a new CcmController.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    FileSystemInterface $file_system,
    ConfigManagerInterface $config_manager,
    EntityTypeManagerInterface $entity_type_manager,
    $component_audit = NULL,
    ?DiffFormatter $diff_formatter = NULL,
  ) {
    $this->configFactory = $config_factory;
    $this->fileSystem = $file_system;
    $this->configManager = $config_manager;
    $this->entityTypeManager = $entity_type_manager;
    $this->componentAudit = $component_audit;
    $this->diffFormatter = $diff_formatter;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    $audit_service = NULL;
    if ($container->has('Drupal\canvas\Audit\ComponentAudit')) {
      $audit_service = $container->get('Drupal\canvas\Audit\ComponentAudit');
    }
    elseif ($container->has('ccm.component_audit')) {
      $audit_service = $container->get('ccm.component_audit');
    }
    return new static(
      $container->get('config.factory'),
      $container->get('file_system'),
      $container->get('config.manager'),
      $container->get('entity_type.manager'),
      $audit_service,
      $container->get('diff.formatter')
    );
  }

  /**
   * Displays the main overview page (placeholder).
   */
  public function overview() {
    return [
      '#markup' => $this->t('Canvas Component Manager Overview'),
    ];
  }

  /**
   * Displays a diff between a specific version and the active version.
   */
  public function diffRevisions($component_id, $version_id) {
    $config = $this->configFactory->get($component_id);
    if ($config->isNew()) {
      return ['#markup' => $this->t('Component not found.')];
    }

    $active_version = $config->get('active_version');
    $versions = $config->get('versioned_properties');

    if (!isset($versions[$version_id]) || !isset($versions['active'])) {
      return ['#markup' => $this->t('Version data missing.')];
    }

    $active_data = $versions['active'];
    $target_data = $versions[$version_id];

    $active_norm = $this->normalizeForDiff($active_data);
    $target_norm = $this->normalizeForDiff($target_data);

    $diff = new Diff(
      explode("\n", Yaml::encode($target_norm)),
      explode("\n", Yaml::encode($active_norm))
    );

    if ($this->diffFormatter) {
      $this->diffFormatter->show_header = FALSE;
      $rows = $this->diffFormatter->format($diff);
    }
    else {
      $rows = [];
    }

    $build = [];
    $build['title'] = [
      '#markup' => '<h3>' . $this->t('Changes: @target (Old) vs Active (New)', [
        '@target' => $version_id,
      ]) . '</h3>',
    ];

    $build['diff_table'] = [
      '#type' => 'table',
      '#header' => [
        ['data' => $this->t('Revision @v', ['@v' => $version_id]), 'colspan' => '2'],
        ['data' => $this->t('Active Version'), 'colspan' => '2'],
      ],
      '#rows' => $rows,
      '#attributes' => ['class' => ['diff']],
      '#attached' => ['library' => ['system/diff']],
    ];

    return $build;
  }

  /**
   * Checks the usage of a specific component.
   */
  public function checkUsage($component_id) {
    $config = $this->configFactory->get($component_id);
    if ($config->isNew()) {
      return new JsonResponse(['error' => 'Component not found'], 404);
    }
    $id = $config->get('id');
    $usage_stats = $this->calculateUsage($component_id, $id);

    return new JsonResponse([
      'in_use' => $usage_stats['total'] > 0,
      'details' => $usage_stats['details'],
      'audit_url' => Url::fromUri('base:/admin/appearance/component/' . $id . '/audit')->toString(),
    ]);
  }

  /**
   * Checks usage for multiple components (Batch).
   */
  public function checkUsageBatch(Request $request) {
    $content = json_decode($request->getContent(), TRUE);

    if (!is_array($content)) {
      return new JsonResponse(['error' => 'Invalid JSON'], 400);
    }

    $component_ids = $content['components'] ?? [];

    $results = [];
    foreach ($component_ids as $component_id) {
      $config = $this->configFactory->get($component_id);
      if ($config->isNew()) {
        continue;
      }
      $id = $config->get('id');
      $usage_stats = $this->calculateUsage($component_id, $id);

      $results[$component_id] = [
        'in_use' => $usage_stats['total'] > 0,
        'details' => $usage_stats['details'],
        'audit_url' => Url::fromUri('base:/admin/appearance/component/' . $id . '/audit')->toString(),
      ];
    }

    return new JsonResponse($results);
  }

  /**
   * Calculates usage statistics for a component.
   */
  protected function calculateUsage($config_name, $id) {
    $stats = ['total' => 0, 'details' => ''];
    if (!$this->componentAudit) {
      return $stats;
    }
    $entity_type = $this->configManager->getEntityTypeIdByName($config_name);

    if ($entity_type) {
      try {
        $entity = $this->entityTypeManager->getStorage($entity_type)->load($id);
        if ($entity) {
          $content_count = 0;
          $config_count = 0;
          if (method_exists($this->componentAudit, 'getContentRevisionsUsingComponent')) {
            $objs = $this->componentAudit->getContentRevisionsUsingComponent($entity);
            if (is_array($objs)) {
              $content_count = count($objs);
            }
          }
          $types_to_check = ['canvas_content_template', 'canvas_master_template', 'canvas_pattern'];
          if (method_exists($this->componentAudit, 'getConfigEntityDependenciesUsingComponent')) {
            foreach ($types_to_check as $type_id) {
              if ($this->entityTypeManager->hasDefinition($type_id)) {
                $usage = $this->componentAudit->getConfigEntityDependenciesUsingComponent($entity, $type_id);
                if (is_array($usage)) {
                  $c = count($usage, COUNT_RECURSIVE) - count($usage);
                  $config_count += ($c <= 0) ? count($usage) : $c;
                }
              }
            }
          }
          $stats['total'] = $content_count + $config_count;
        }
      }
      catch (\Throwable $e) {
      }
    }
    return $stats;
  }

  /**
   * Exports the source code of a single component.
   */
  public function exportSingleSource($component_id) {
    return $this->exportSingle($component_id, 'source');
  }

  /**
   * Exports a single component.
   */
  public function exportSingle($component_id, $format = NULL) {
    if (!$format) {
      $config = $this->config('ccm.settings');
      $format = $config->get('export_format') ?? 'source';
    }

    $initial_config = $this->configFactory->get($component_id);
    if ($initial_config->isNew()) {
      throw new NotFoundHttpException();
    }

    $initial_data = $initial_config->getRawData();
    $local_id = $initial_data['source_local_id'] ?? 'component';
    $suffix = ($format === 'source') ? '_source' : '';

    $filename = 'canvas_' . uniqid() . '.zip';

    $temp_dir = $this->fileSystem->realpath('temporary://');
    if (!$temp_dir) {
      $temp_dir = sys_get_temp_dir();
    }
    $path = $temp_dir . '/' . $filename;

    $zip = new \ZipArchive();
    if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== TRUE) {
      $this->messenger()->addError($this->t('Could not create export file.'));
      return $this->redirect('ccm.form');
    }

    $queue = [$component_id];
    $processed = [];

    while (!empty($queue)) {
      $current_id = array_shift($queue);

      if (isset($processed[$current_id])) {
        continue;
      }
      $processed[$current_id] = TRUE;

      $config = $this->configFactory->get($current_id);
      if ($config->isNew()) {
        continue;
      }

      $data = $config->getRawData();

      if ($format === 'config') {
        $zip->addFromString($current_id . '.yml', Yaml::encode($data));
      }
      elseif ($format === 'source' && str_starts_with($current_id, 'canvas.js_component.')) {
        $this->addSourceFilesToZip($zip, $config);
      }

      if (str_starts_with($current_id, 'canvas.component.')) {
        $source = $data['source'] ?? NULL;
        $s_local_id = $data['source_local_id'] ?? NULL;
        if ($source && $s_local_id) {
          $code_id = "canvas.{$source}_component.{$s_local_id}";
          if (!isset($processed[$code_id])) {
            $queue[] = $code_id;
          }
        }
      }

      if (str_starts_with($current_id, 'canvas.js_component.')) {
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
            $machine_name = substr($dep_id, strlen('canvas.js_component.'));
            $parent_id = "canvas.component.js.$machine_name";
            if (!isset($processed[$parent_id])) {
              $queue[] = $parent_id;
            }
          }
        }
      }
    }

    $zip->close();

    $response = new BinaryFileResponse($path);
    $response->setContentDisposition(
      ResponseHeaderBag::DISPOSITION_ATTACHMENT,
      'canvas_' . $local_id . $suffix . '_bundle.zip'
    );
    $response->deleteFileAfterSend(TRUE);

    return $response;
  }

  /**
   * Adds source files to the ZIP archive.
   */
  protected function addSourceFilesToZip(\ZipArchive $zip, Config $config) {
    $data = $config->getRawData();
    $machine_name = $data['machineName'];

    $meta = [
      'name' => $data['name'] ?? $machine_name,
      'machineName' => $machine_name,
      'props' => ['properties' => $data['props'] ?? []],
      'slots' => $data['slots'] ?? [],
      'required' => $data['required'] ?? [],
    ];
    $zip->addFromString("$machine_name/component.yml", Yaml::encode($meta));
    $zip->addFromString("$machine_name/index.jsx", $data['js']['original'] ?? '');

    if (!empty($data['js']['compiled'])) {
      $zip->addFromString("$machine_name/dist/index.js", $data['js']['compiled']);
    }
    if (!empty($data['css']['compiled'])) {
      $zip->addFromString("$machine_name/dist/index.css", $data['css']['compiled']);
    }
  }

  /**
   * Serves the batch-generated export file.
   */
  public function downloadExport($filename) {
    if (!preg_match('/^canvas_export_[a-zA-Z0-9_\-\.]+\.zip$/', $filename)) {
      throw new NotFoundHttpException();
    }

    $filename = basename($filename);
    $uri = 'temporary://' . $filename;

    if (!file_exists($uri)) {
      throw new NotFoundHttpException();
    }

    $path = $this->fileSystem->realpath($uri);

    $response = new BinaryFileResponse($path);
    $response->setContentDisposition(
      ResponseHeaderBag::DISPOSITION_ATTACHMENT,
      $filename
    );

    return $response;
  }

}
