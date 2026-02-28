<?php

namespace Drupal\ccm\Form;

use Drupal\ccm\Batch\ExportBatch;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides the overview form for managing Code components.
 */
class ComponentOverviewForm extends FormBase {

  /**
   * The config factory service.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The temp store factory.
   *
   * @var \Drupal\Core\TempStore\PrivateTempStoreFactory
   */
  protected $tempStoreFactory;

  /**
   * The file system service.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected $fileSystem;

  /**
   * Constructs a new ComponentOverviewForm.
   */
  public function __construct(ConfigFactoryInterface $config_factory, ?PrivateTempStoreFactory $temp_store_factory = NULL, ?FileSystemInterface $file_system = NULL) {
    $this->configFactory = $config_factory;
    $this->tempStoreFactory = $temp_store_factory;
    $this->fileSystem = $file_system ?: \Drupal::service('file_system');
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('tempstore.private'),
      $container->get('file_system')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ccm_overview_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['#attached']['library'][] = 'core/drupal.dialog.ajax';
    $form['#attached']['library'][] = 'ccm/usage_checker';
    $form['#attached']['drupalSettings']['ccm']['batchUsageUrl'] = Url::fromRoute('ccm.check_usage_batch')->toString();

    $options = [];
    $names = $this->configFactory->listAll('canvas.component.');
    $configs = $this->configFactory->loadMultiple($names);

    foreach ($configs as $name => $config) {
      if ($config->get('source') !== 'js') {
        continue;
      }

      $label = $config->get('label') ?: $name;
      $id = $config->get('id');
      $local_id = $config->get('source_local_id');

      $links = [];
      if ($local_id) {
        $links['edit'] = [
          'title' => $this->t('Edit Code'),
          'url' => Url::fromUri('base:canvas/code-editor/component/' . $local_id),
        ];
      }

      $links['revisions'] = [
        'title' => $this->t('Revisions'),
        'url' => Url::fromRoute('ccm.revisions', ['component_id' => $name]),
      ];

      $links['export'] = [
        'title' => $this->t('Export'),
        'url' => Url::fromRoute('ccm.export_single', ['component_id' => $name]),
      ];

      $links['delete'] = [
        'title' => $this->t('Delete'),
        'url' => Url::fromRoute('ccm.delete_single', ['component_id' => $name]),
        'attributes' => [
          'class' => ['use-ajax'],
          'data-dialog-type' => 'modal',
          'data-dialog-options' => Json::encode([
            'width' => 880,
            'title' => $this->t('Are you sure you want to delete the component @label?', ['@label' => $label]),
          ]),
        ],
      ];

      $options[$name] = [
        'label' => $label,
        'id' => $id,
        'usage' => [
          'data' => [
            '#markup' => '<span class="canvas-usage-placeholder" data-component-id="' . $name . '">Checking...</span>',
          ],
        ],
        'operations' => [
          'data' => [
            '#type' => 'operations',
            '#links' => $links,
          ],
        ],
      ];
    }

    uasort($options, function ($a, $b) {
      return strnatcasecmp($a['label'], $b['label']);
    });

    $form['components'] = [
      '#type' => 'tableselect',
      '#header' => [
        'label' => $this->t('Title'),
        'id' => $this->t('ID'),
        'usage' => $this->t('Usage'),
        'operations' => $this->t('Operations'),
      ],
      '#options' => $options,
      '#empty' => $this->t('No Code components found.'),
    ];

    $form['actions'] = ['#type' => 'actions'];

    $form['actions']['submit_export'] = [
      '#type' => 'submit',
      '#value' => $this->t('Export'),
      '#button_type' => 'primary',
      '#name' => 'export',
      '#submit' => ['::submitForm'],
    ];

    $form['actions']['delete'] = [
      '#type' => 'submit',
      '#value' => $this->t('Delete'),
      '#button_type' => 'danger',
      '#name' => 'delete',
      '#submit' => ['::submitDelete'],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $config = $this->configFactory->get('ccm.settings');
    $format = $config->get('export_format') ?? 'source';

    $this->handleExport($form_state, $format);
  }

  /**
   * Submits the delete action.
   */
  public function submitDelete(array &$form, FormStateInterface $form_state) {
    $selected = array_filter($form_state->getValue('components'));
    if (empty($selected)) {
      $this->messenger()->addWarning($this->t('No components selected for deletion.'));
      return;
    }
    $this->tempStoreFactory->get('ccm_delete')->set('selected_components', $selected);
    $form_state->setRedirect('ccm.delete_bulk');
  }

  /**
   * Handles the export logic with Batch API.
   */
  protected function handleExport(FormStateInterface $form_state, $format) {
    $selected = array_filter($form_state->getValue('components'));
    if (empty($selected)) {
      $this->messenger()->addWarning($this->t('No components selected.'));
      return;
    }

    $folder = 'temporary://canvas_export_' . uniqid();
    $this->fileSystem->prepareDirectory($folder, FileSystemInterface::CREATE_DIRECTORY);

    $export_list = ExportBatch::expandComponentList(array_values($selected));

    $chunks = array_chunk($export_list, 10);
    $operations = [];
    foreach ($chunks as $chunk) {
      $operations[] = [
        [ExportBatch::class, 'exportOperation'],
        [$chunk, $folder, $format],
      ];
    }

    $operations[] = [
      [ExportBatch::class, 'compress'],
      [$folder],
    ];

    $batch = [
      'title' => $this->t('Exporting components...'),
      'operations' => $operations,
      'finished' => [ExportBatch::class, 'finished'],
    ];

    batch_set($batch);
    $form_state->setRedirect('ccm.form');
  }

}
