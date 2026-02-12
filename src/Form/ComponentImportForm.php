<?php

namespace Drupal\ccm\Form;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Serialization\Yaml;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\file\Entity\File;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a form to upload and stage Code components for import.
 */
class ComponentImportForm extends FormBase {

  /**
   * The config factory.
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
   * The UUID service.
   *
   * @var \Drupal\Component\Uuid\UuidInterface
   */
  protected $uuidService;

  /**
   * The private temp store.
   *
   * @var \Drupal\Core\TempStore\PrivateTempStore
   */
  protected $tempStore;

  /**
   * Constructs the object.
   */
  public function __construct(ConfigFactoryInterface $config_factory, FileSystemInterface $file_system, UuidInterface $uuid_service, PrivateTempStoreFactory $temp_store_factory) {
    $this->configFactory = $config_factory;
    $this->fileSystem = $file_system;
    $this->uuidService = $uuid_service;
    $this->tempStore = $temp_store_factory->get('canvas_import_diff');
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('file_system'),
      $container->get('uuid'),
      $container->get('tempstore.private')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ccm_import_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $module_handler = \Drupal::moduleHandler();
    if ($module_handler->moduleExists('config_readonly')) {
      $form['readonly_warning'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['messages', 'messages--error']],
        'markup' => [
          '#markup' => $this->t('<strong>Configuration is Read-Only.</strong> Imports are disabled on this environment to prevent configuration conflicts.'),
        ],
        '#weight' => -200,
      ];
    }

    $form['active_config_warning'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['messages', 'messages--warning']],
      'markup' => [
        '#markup' => $this->t('<strong>Note:</strong> Imported components are saved directly to the <strong>Active Configuration</strong>. Remember to run <code>drush cex</code> to export these changes to your codebase.'),
      ],
      '#weight' => -100,
    ];

    $form['archive'] = [
      '#type' => 'managed_file',
      '#title' => $this->t('Upload ZIP Archive'),
      '#description' => $this->t('<strong>Format:</strong> .zip<br><strong>Structure:</strong> The archive supports a Canvas CLI export and Config Export.'),
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'zip'],
        'FileSizeLimit' => ['fileLimit' => 50 * 1024 * 1024],
      ],
      '#required' => TRUE,
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Review Import'),
      '#button_type' => 'primary',
    ];

    if (isset($form['readonly_warning'])) {
      $form['actions']['submit']['#disabled'] = TRUE;
      $form['archive']['#disabled'] = TRUE;
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $fids = $form_state->getValue('archive');
    if (empty($fids)) {
      $this->messenger()->addError($this->t('File not found.'));
      return;
    }

    $file = File::load(reset($fids));
    if (!$file) {
      $this->messenger()->addError($this->t('File could not be loaded.'));
      return;
    }

    $zip_path = $this->fileSystem->realpath($file->getFileUri());
    $zip = new \ZipArchive();

    if ($zip->open($zip_path) !== TRUE) {
      $this->messenger()->addError($this->t('Failed to open Zip.'));
      return;
    }

    $staged_import = ['configs' => [], 'cli' => []];

    for ($i = 0; $i < $zip->numFiles; $i++) {
      $filename = $zip->getNameIndex($i);
      if (str_starts_with($filename, '__MACOSX')) {
        continue;
      }

      if (preg_match('/^canvas\.(component|js_component)\..+\.yml$/', basename($filename))) {
        $staged_import['configs'][basename($filename, '.yml')] = Yaml::decode($zip->getFromName($filename));
      }

      if (str_ends_with($filename, 'component.yml')) {
        $base_path = str_replace('component.yml', '', $filename);
        $meta = Yaml::decode($zip->getFromName($filename));

        if (!empty($meta['machineName'])) {
          $js_path = $zip->locateName($base_path . 'index.js') !== FALSE ? $base_path . 'index.js' : $base_path . 'index.jsx';

          $js_original = $zip->getFromName($js_path) ?: '';
          $js_compiled = $zip->getFromName($base_path . 'dist/index.js') ?: '';

          $css_original = '';
          $css_compiled = $zip->getFromName($base_path . 'dist/index.css') ?: '';

          $staged_import['cli'][$meta['machineName']] = [
            'meta' => $meta,
            'js_original' => $js_original,
            'js_compiled' => $js_compiled,
            'css_original' => $css_original,
            'css_compiled' => $css_compiled,
          ];
        }
      }
    }

    $zip->close();

    $file->delete();

    if (empty($staged_import['configs']) && empty($staged_import['cli'])) {
      $this->messenger()->addError($this->t('No valid component files found in archive.'));
      return;
    }

    $this->tempStore->set('staged_import', $staged_import);
    $form_state->setRedirect('ccm.import_confirm');
  }

}
