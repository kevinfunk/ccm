<?php

namespace Drupal\ccm\Form;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configure Canvas Component Manager settings.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * The module handler.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * Constructs the SettingsForm.
   *
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler.
   */
  public function __construct(ModuleHandlerInterface $module_handler) {
    $this->moduleHandler = $module_handler;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('module_handler')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ccm_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return ['ccm.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('ccm.settings');

    $form['export_format'] = [
      '#type' => 'radios',
      '#title' => $this->t('Preferred Export Format'),
      '#options' => [
        'source' => $this->t('Source Code'),
        'config' => $this->t('Configuration'),
      ],
      '#description' => $this->t('<strong>Source Code:</strong><br>Exports raw files (component.yml, index.jsx, dist) in directories. Best for sharing between different sites.<br><strong>Configuration:</strong><br>Exports strict Drupal config YAML files. Best for deployments within the same project.'),
      '#default_value' => $config->get('export_format') ?? 'source',
    ];

    $form['default_content_integration'] = [
      '#type' => 'details',
      '#title' => $this->t('Default Content UI Integration'),
      '#open' => TRUE,
    ];

    $module_active = $this->moduleHandler->moduleExists('default_content_ui');

    $form['default_content_integration']['default_content_export_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Auto-export Canvas Code Components'),
      '#description' => $this->t('When exporting content (Nodes, etc.) via Default Content UI, automatically recursively find and export referenced Canvas Components using the <strong>Preferred Export Format</strong> selected above.'),
      '#default_value' => $config->get('default_content_export_enabled') ?? TRUE,
      '#disabled' => !$module_active,
    ];

    if (!$module_active) {
      $form['default_content_integration']['help_text'] = [
        '#theme' => 'status_messages',
        '#message_list' => [
          'warning' => [
            $this->t('The <strong>Default Content UI</strong> module is not installed. This setting is disabled.'),
          ],
        ],
        '#status_headings' => [
          'warning' => $this->t('Integration Unavailable'),
        ],
      ];

    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $config = $this->config('ccm.settings');

    $config->set('export_format', $form_state->getValue('export_format'));

    if ($this->moduleHandler->moduleExists('default_content_ui')) {
      $config->set('default_content_export_enabled', $form_state->getValue('default_content_export_enabled'));
    }

    $config->save();

    parent::submitForm($form, $form_state);
  }

}
