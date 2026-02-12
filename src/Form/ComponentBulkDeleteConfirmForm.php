<?php

namespace Drupal\ccm\Form;

use Drupal\ccm\Batch\DeleteBatch;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ConfigManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\Core\Url;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a confirmation form for bulk deletion of components.
 */
class ComponentBulkDeleteConfirmForm extends ConfirmFormBase {

  /**
   * The config factory service.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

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
   * The temp store.
   *
   * @var \Drupal\Core\TempStore\PrivateTempStore
   */
  protected $tempStore;

  /**
   * The logger service.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * The component audit service.
   *
   * @var mixed
   */
  protected $componentAudit;

  /**
   * List of components queued for deletion.
   *
   * @var array
   */
  protected $componentsToDelete = [];

  /**
   * List of components that are in use and cannot be deleted.
   *
   * @var array
   */
  protected $componentsInUse = [];

  /**
   * Constructs a new ComponentBulkDeleteConfirmForm.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Config\ConfigManagerInterface $config_manager
   *   The config manager.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\TempStore\PrivateTempStoreFactory $temp_store_factory
   *   The temp store factory.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger service.
   * @param mixed $component_audit
   *   The component audit service.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    ConfigManagerInterface $config_manager,
    EntityTypeManagerInterface $entity_type_manager,
    PrivateTempStoreFactory $temp_store_factory,
    LoggerInterface $logger,
    $component_audit = NULL,
  ) {
    $this->configFactory = $config_factory;
    $this->configManager = $config_manager;
    $this->entityTypeManager = $entity_type_manager;
    $this->tempStore = $temp_store_factory->get('ccm_delete');
    $this->logger = $logger;
    $this->componentAudit = $component_audit;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    $audit_service = NULL;
    if ($container->has('Drupal\canvas\Audit\ComponentAudit')) {
      $audit_service = $container->get('Drupal\canvas\Audit\ComponentAudit');
    }
    elseif ($container->has('canvas.component_audit')) {
      $audit_service = $container->get('canvas.component_audit');
    }
    return new static(
      $container->get('config.factory'),
      $container->get('config.manager'),
      $container->get('entity_type.manager'),
      $container->get('tempstore.private'),
      $container->get('logger.channel.default'),
      $audit_service
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ccm_bulk_delete_confirm';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Delete these components?');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return new Url('ccm.form');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Delete');
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $selected = $this->tempStore->get('selected_components');
    if (empty($selected)) {
      return $this->redirect('ccm.form');
    }
    $this->componentsToDelete = [];
    $this->componentsInUse = [];
    $items = [];

    foreach ($selected as $name) {
      $config = $this->configFactory->get($name);
      if ($config->isNew()) {
        continue;
      }
      $usage = $this->calculateUsage($name);
      if ($usage['total'] > 0) {
        $this->componentsInUse[$name] = $config->get('label') . " (In use: " . $usage['details'] . ")";
      }
      else {
        $this->componentsToDelete[$name] = $config->get('label');
        $items[] = $config->get('label');
      }
    }
    $form = parent::buildForm($form, $form_state);
    if (!empty($this->componentsInUse)) {
      $form['in_use_warning'] = [
        '#theme' => 'item_list',
        '#title' => $this->t('In use (will NOT be deleted):'),
        '#items' => $this->componentsInUse,
        '#attributes' => ['class' => ['messages', 'messages--warning']],
      ];
    }
    $form['components_list'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('To be deleted:'),
      '#items' => $items,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $operations = [];
    foreach ($this->componentsToDelete as $name => $label) {
      $operations[] = [[DeleteBatch::class, 'deleteOperation'], [$name, $label]];
    }

    $batch = [
      'title' => $this->t('Deleting components'),
      'operations' => $operations,
      'finished' => [DeleteBatch::class, 'finished'],
    ];

    batch_set($batch);
    $this->tempStore->delete('selected_components');
    $form_state->setRedirect('ccm.form');
  }

  /**
   * Calculates usage for a component.
   */
  protected function calculateUsage($config_name) {
    $stats = ['total' => 0, 'details' => ''];
    if (!$this->componentAudit) {
      return $stats;
    }
    $entity_type = $this->configManager->getEntityTypeIdByName($config_name);
    if (!$entity_type) {
      return $stats;
    }
    try {
      $config = $this->configFactory->get($config_name);
      $entity = $this->entityTypeManager->getStorage($entity_type)->load($config->get('id'));
      if ($entity) {
        $content_count = 0;
        $config_count = 0;
        if (method_exists($this->componentAudit, 'getContentRevisionsUsingComponent')) {
          $objs = $this->componentAudit->getContentRevisionsUsingComponent($entity);
          if (is_array($objs)) {
            $content_count = count($objs);
          }
        }
        $types = ['canvas_content_template', 'canvas_master_template', 'canvas_pattern'];
        foreach ($types as $type_id) {
          if ($this->entityTypeManager->hasDefinition($type_id)) {
            $usage = $this->componentAudit->getConfigEntityDependenciesUsingComponent($entity, $type_id);
            if (is_array($usage)) {
              $c = count($usage, COUNT_RECURSIVE) - count($usage);
              $config_count += ($c <= 0) ? count($usage) : $c;
            }
          }
        }
        $stats['total'] = $content_count + $config_count;
        $parts = [];
        if ($content_count) {
          $parts[] = "$content_count Content";
        }
        if ($config_count) {
          $parts[] = "$config_count Config";
        }
        $stats['details'] = implode(', ', $parts);
      }
    }
    catch (\Throwable $e) {
    }
    return $stats;
  }

}
