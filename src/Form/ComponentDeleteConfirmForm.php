<?php

namespace Drupal\ccm\Form;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\CloseModalDialogCommand;
use Drupal\Core\Ajax\RedirectCommand;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ConfigManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a confirmation form for deleting a single component.
 */
class ComponentDeleteConfirmForm extends ConfirmFormBase {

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
   * The ID of the component being deleted.
   *
   * @var string
   */
  protected $componentId;

  /**
   * Calculated usage data for the component.
   *
   * @var array
   */
  protected $usageData = [];

  /**
   * Constructs a new ComponentDeleteConfirmForm.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Config\ConfigManagerInterface $config_manager
   *   The config manager.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger service.
   * @param mixed $component_audit
   *   The component audit service.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    ConfigManagerInterface $config_manager,
    EntityTypeManagerInterface $entity_type_manager,
    LoggerInterface $logger,
    $component_audit = NULL,
  ) {
    $this->configFactory = $config_factory;
    $this->configManager = $config_manager;
    $this->entityTypeManager = $entity_type_manager;
    $this->logger = $logger;
    $this->componentAudit = $component_audit;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    $service_id = 'Drupal\canvas\Audit\ComponentAudit';
    $audit_service = NULL;
    if ($container->has($service_id)) {
      $audit_service = $container->get($service_id);
    }
    elseif ($container->has('canvas.component_audit')) {
      $audit_service = $container->get('canvas.component_audit');
    }
    return new static(
      $container->get('config.factory'),
      $container->get('config.manager'),
      $container->get('entity_type.manager'),
      $container->get('logger.channel.default'),
      $audit_service
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ccm_delete_confirm';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, $component_id = NULL) {
    $this->componentId = $component_id;
    $this->usageData = $this->calculateUsage($component_id);
    $form = parent::buildForm($form, $form_state);
    $form['#attached']['library'][] = 'core/drupal.dialog.ajax';
    if ($this->usageData['total'] > 0) {
      $form['warning'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['messages', 'messages--error']],
        'markup' => ['#markup' => $this->t('<strong>Cannot delete:</strong> Component in use (@details).', ['@details' => $this->usageData['details']])],
      ];
      unset($form['actions']['submit']);
    }
    else {
      $form['actions']['submit']['#ajax'] = [
        'callback' => '::ajaxSubmitCallback',
        'event' => 'click',
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    $config = $this->configFactory->get($this->componentId);
    $label = $config->get('label') ?: $this->componentId;
    return $this->t('Are you sure you want to delete the component %label?', ['%label' => $label]);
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
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $config = $this->configFactory->getEditable($this->componentId);
    if (!$config->isNew()) {
      $s = $config->get('source');
      $l = $config->get('source_local_id');
      $config->delete();
      if ($s && $l) {
        $code = $this->configFactory->getEditable("canvas.{$s}_component.{$l}");
        if (!$code->isNew()) {
          $code->delete();
        }
      }

      $this->logger->notice('Code component @id deleted by user @uid.', [
        '@id' => $this->componentId,
        '@uid' => $this->currentUser()->id(),
      ]);

      $this->messenger()->addStatus($this->t('Deleted successfully.'));
    }
    $form_state->setRedirect('ccm.form');
  }

  /**
   * AJAX callback to close the modal and redirect/refresh the overview page.
   */
  public function ajaxSubmitCallback(array &$form, FormStateInterface $form_state) {
    $response = new AjaxResponse();
    $response->addCommand(new CloseModalDialogCommand());
    $url = Url::fromRoute('ccm.form')->toString();
    $response->addCommand(new RedirectCommand($url));
    return $response;
  }

  /**
   * Calculates component usage.
   */
  protected function calculateUsage($config_name) {
    $stats = ['total' => 0, 'details' => ''];
    if (!$this->componentAudit) {
      return $stats;
    }
    $entity_type = $this->configManager->getEntityTypeIdByName($config_name);

    if ($entity_type) {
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
              $u = $this->componentAudit->getConfigEntityDependenciesUsingComponent($entity, $type_id);
              if (is_array($u)) {
                $c = count($u, COUNT_RECURSIVE) - count($u);
                $config_count += ($c <= 0) ? count($u) : $c;
              }
            }
          }
          $stats['total'] = $content_count + $config_count;
          $p = [];
          if ($content_count) {
            $p[] = "$content_count Content";
          }
          if ($config_count) {
            $p[] = "$config_count Config";
          }
          $stats['details'] = implode(', ', $p);
        }
      }
      catch (\Throwable $e) {
      }
    }
    return $stats;
  }

}
