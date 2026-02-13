<?php

namespace Drupal\ccm\Form;

use Drupal\ccm\Batch\ImportBatch;
use Drupal\ccm\Traits\DiffNormalizerTrait;
use Drupal\Component\Diff\Diff;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ConfigManagerInterface;
use Drupal\Core\Diff\DiffFormatter;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Serialization\Yaml;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Provides a form to confirm the import of Code components.
 */
class ComponentImportConfirmForm extends ConfirmFormBase {

  use DiffNormalizerTrait;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The config manager.
   *
   * @var \Drupal\Core\Config\ConfigManagerInterface
   */
  protected $configManager;

  /**
   * The temp store.
   *
   * @var \Drupal\Core\TempStore\PrivateTempStore
   */
  protected $tempStore;

  /**
   * The diff formatter.
   *
   * @var \Drupal\Core\Diff\DiffFormatter
   */
  protected $diffFormatter;

  /**
   * The UUID service.
   *
   * @var \Drupal\Component\Uuid\UuidInterface
   */
  protected $uuidService;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Constructs a new ComponentImportConfirmForm.
   */
  public function __construct(ConfigFactoryInterface $config_factory, ConfigManagerInterface $config_manager, PrivateTempStoreFactory $temp_store_factory, DiffFormatter $diff_formatter, UuidInterface $uuid_service, EntityTypeManagerInterface $entity_type_manager) {
    $this->configFactory = $config_factory;
    $this->configManager = $config_manager;
    $this->tempStore = $temp_store_factory->get('canvas_import_diff');
    $this->diffFormatter = $diff_formatter;
    $this->uuidService = $uuid_service;
    $this->entityTypeManager = $entity_type_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('config.manager'),
      $container->get('tempstore.private'),
      $container->get('diff.formatter'),
      $container->get('uuid'),
      $container->get('entity_type.manager')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ccm_import_confirm';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Review and Confirm Import');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('Review the differences below. The <strong>Import Package</strong> column shows the new values that will overwrite your <strong>Current Site</strong> configuration.');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return new Url('ccm.import_form');
  }

  /**
   * Removes an item from the import queue.
   */
  public function removeItem($type, $key) {
    $staged = $this->tempStore->get('staged_import');
    if (isset($staged[$type][$key])) {
      unset($staged[$type][$key]);
      $this->tempStore->set('staged_import', $staged);
      $this->messenger()->addStatus($this->t('Skipped import of @key.', ['@key' => $key]));
    }
    return new RedirectResponse(Url::fromRoute('ccm.import_confirm')->setAbsolute()->toString());
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $staged = $this->tempStore->get('staged_import');
    if (!$staged || (empty($staged['configs']) && empty($staged['cli']))) {
      $this->messenger()->addWarning($this->t('No items left to import.'));
      return $this->redirect('ccm.import_form');
    }

    $form['diff_preview'] = [
      '#type' => 'container',
      '#attached' => ['library' => ['system/diff']],
    ];

    if (!empty($staged['configs'])) {
      foreach ($staged['configs'] as $name => $data) {
        $this->addDiffToForm($form, 'configs', $name, $data);
      }
    }
    if (!empty($staged['cli'])) {
      foreach ($staged['cli'] as $machine_name => $data) {
        $this->addCliDiffToForm($form, $machine_name, $data);
      }
    }
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $staged = $this->tempStore->get('staged_import');
    $operations = [];
    $skipped_count = 0;

    if (!empty($staged['configs'])) {
      foreach ($staged['configs'] as $name => $data) {
        $active = $this->configFactory->get($name)->getRawData();
        if ($this->normalizeForDiff($active) === $this->normalizeForDiff($data)) {
          $skipped_count++;
          continue;
        }
        $operations[] = [[ImportBatch::class, 'importConfig'], [$name, $data]];
      }
    }

    if (!empty($staged['cli'])) {
      foreach ($staged['cli'] as $machine_name => $data) {
        $new_js_data = $this->buildCliData($machine_name, $data);
        $js_name = "canvas.js_component.$machine_name";
        $active_js = $this->configFactory->get($js_name)->getRawData();

        if ($this->normalizeForDiff($active_js) === $this->normalizeForDiff($new_js_data)) {
          $skipped_count++;
          continue;
        }
        $operations[] = [[ImportBatch::class, 'importCli'], [$machine_name, $data]];
      }
    }

    $this->tempStore->delete('staged_import');

    if (empty($operations)) {
      if ($skipped_count > 0) {
        $this->messenger()->addStatus($this->t('No changes to import. Skipped @count unchanged items.', ['@count' => $skipped_count]));
      }
      else {
        $this->messenger()->addWarning($this->t('No valid items to import.'));
      }
      $form_state->setRedirect('ccm.form');
      return;
    }

    array_unshift($operations, [[ImportBatch::class, 'ensureIntegrity'], []]);

    $batch = [
      'title' => $this->t('Importing components...'),
      'operations' => $operations,
      'finished' => [ImportBatch::class, 'finished'],
    ];

    batch_set($batch);
    $form_state->setRedirect('ccm.form');
  }

  /**
   * Helper to build the comparison array for CLI items.
   */
  protected function buildCliData($machine_name, $staged_cli) {
    $meta = $staged_cli['meta'];

    $dependencies = [];
    if (preg_match_all('/from\s+[\'"]@\/components\/([a-zA-Z0-9_-]+)[\'"]/', $staged_cli['js_original'], $matches)) {
      foreach ($matches[1] as $component_name) {
        $dependencies[] = "canvas.js_component.$component_name";
      }
    }
    $dependencies = array_unique($dependencies);

    return [
      'machineName' => $machine_name,
      'name' => $meta['name'] ?? $machine_name,
      'props' => $meta['props']['properties'] ?? [],
      'required' => $meta['required'] ?? [],
      'slots' => $meta['slots'] ?? [],
      'js' => ['original' => $staged_cli['js_original'], 'compiled' => $staged_cli['js_compiled']],
      'css' => ['original' => $staged_cli['css_original'] ?? '', 'compiled' => $staged_cli['css_compiled'] ?? ''],
      'dependencies' => ['enforced' => ['config' => $dependencies]],
      'dataDependencies' => [],
      'status' => TRUE,
    ];
  }

  /**
   * Adds a diff preview to the form.
   */
  protected function addDiffToForm(&$form, $type, $name, $new_data) {
    $active = $this->configFactory->get($name)->getRawData();
    $active_norm = $this->normalizeForDiff($active);
    $new_norm = $this->normalizeForDiff($new_data);
    $has_changes = ($active_norm !== $new_norm);
    $label = empty($active) ? '[NEW] ' : ($has_changes ? '[UPDATED] ' : '[NO CHANGE] ');
    $is_update = !empty($active) && $has_changes;

    $form['diff_preview'][$name] = [
      '#type' => 'details',
      '#title' => $this->t('@status Config: @name', ['@status' => $label, '@name' => $name]),
      '#open' => $is_update,
    ];
    $form['diff_preview'][$name]['remove'] = [
      '#type' => 'link',
      '#title' => $this->t('Skip this component'),
      '#url' => Url::fromRoute('ccm.import_remove_item', ['type' => $type, 'key' => $name]),
      '#attributes' => ['class' => ['button', 'button--small']],
      '#suffix' => '<br><br>',
    ];

    if (empty($active)) {
      $form['diff_preview'][$name]['new'] = ['#markup' => '<em>' . $this->t('New configuration.') . '</em>'];
    }
    elseif (!$has_changes) {
      $form['diff_preview'][$name]['no_change'] = ['#markup' => '<div class="messages messages--status">No changes detected.</div>'];
    }
    else {
      $diff = new Diff(explode("\n", Yaml::encode($active_norm)), explode("\n", Yaml::encode($new_norm)));
      $form['diff_preview'][$name]['diff'] = [
        '#type' => 'table',
        '#header' => [
          ['data' => $this->t('Current Site (Active)'), 'colspan' => 2],
          ['data' => $this->t('Import Package (Incoming)'), 'colspan' => 2],
        ],
        '#rows' => $this->diffFormatter->format($diff),
        '#attributes' => ['class' => ['diff']],
      ];
    }
  }

  /**
   * Adds a CLI diff preview to the form.
   */
  protected function addCliDiffToForm(&$form, $machine_name, $staged_cli) {
    $js_name = "canvas.js_component.$machine_name";

    $new_js_data = $this->buildCliData($machine_name, $staged_cli);

    $active_js = $this->configFactory->get($js_name)->getRawData();
    $active_norm = $this->normalizeForDiff($active_js);
    $new_norm = $this->normalizeForDiff($new_js_data);
    $has_changes = ($active_norm !== $new_norm);
    $label = empty($active_js) ? '[NEW] ' : ($has_changes ? '[UPDATED] ' : '[NO CHANGE] ');
    $is_update = !empty($active_js) && $has_changes;

    $form['diff_preview']['cli_' . $machine_name] = [
      '#type' => 'details',
      '#title' => $this->t('@status Component: @name', ['@status' => $label, '@name' => $machine_name]),
      '#open' => $is_update,
    ];

    if (empty($staged_cli['js_compiled'])) {
      $form['diff_preview']['cli_' . $machine_name]['#open'] = TRUE;
      $form['diff_preview']['cli_' . $machine_name]['dist_warning'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['messages', 'messages--warning']],
        'markup' => ['#markup' => $this->t('<strong>Warning:</strong> The <code>dist/</code> folder is missing. This component will render as <code>[object Object]</code> until you edit it to trigger a recompile, or run <code>npx canvas build</code> locally and re-export.')],
        '#weight' => -100,
      ];
    }

    $form['diff_preview']['cli_' . $machine_name]['remove'] = [
      '#type' => 'link',
      '#title' => $this->t('Skip this component'),
      '#url' => Url::fromRoute('ccm.import_remove_item', ['type' => 'cli', 'key' => $machine_name]),
      '#attributes' => ['class' => ['button', 'button--small']],
      '#suffix' => '<br><br>',
    ];

    if (empty($active_js)) {
      $form['diff_preview']['cli_' . $machine_name]['new'] = ['#markup' => '<em>' . $this->t('New source code.') . '</em>'];
    }
    elseif (!$has_changes) {
      $form['diff_preview']['cli_' . $machine_name]['no_change'] = ['#markup' => '<div class="messages messages--status">No changes detected.</div>'];
    }
    else {
      $diff = new Diff(explode("\n", Yaml::encode($active_norm)), explode("\n", Yaml::encode($new_norm)));
      $form['diff_preview']['cli_' . $machine_name]['diff'] = [
        '#type' => 'table',
        '#header' => [
          ['data' => $this->t('Current Site (Active)'), 'colspan' => 2],
          ['data' => $this->t('Import Package (Incoming)'), 'colspan' => 2],
        ],
        '#rows' => $this->diffFormatter->format($diff),
        '#attributes' => ['class' => ['diff']],
      ];
    }
  }

}
