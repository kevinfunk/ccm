<?php

namespace Drupal\ccm\Form;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a form to manage and restore component revisions.
 */
class ComponentRevisionForm extends ConfirmFormBase {

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The component config ID.
   *
   * @var string
   */
  protected $componentId;

  /**
   * Constructs a new ComponentRevisionForm.
   */
  public function __construct(ConfigFactoryInterface $config_factory) {
    $this->configFactory = $config_factory;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ccm_revision_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Component Revisions');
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
  public function buildForm(array $form, FormStateInterface $form_state, $component_id = NULL) {
    $this->componentId = $component_id;
    $config = $this->configFactory->get($component_id);

    if ($config->isNew()) {
      return ['#markup' => $this->t('Component not found.')];
    }

    $form['#title'] = $this->t('Revisions for %label', ['%label' => $config->get('label')]);

    $versions = $config->get('versioned_properties') ?? [];
    $active_version = $config->get('active_version');

    $version_ids = array_keys($versions);
    $version_ids = array_filter($version_ids, fn($k) => $k !== 'active');

    if ($active_version && !in_array($active_version, $version_ids)) {
      $version_ids[] = $active_version;
    }

    $version_ids = array_reverse($version_ids);

    if ($active_version) {
      $version_ids = array_diff($version_ids, [$active_version]);
      array_unshift($version_ids, $active_version);
    }

    if (empty($version_ids)) {
      $form['message'] = [
        '#markup' => '<p>' . $this->t('There are no revisions available for this component.') . '</p>',
      ];
      return $form;
    }

    $form['revisions_table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Select'),
        $this->t('Version ID'),
        $this->t('Status'),
        $this->t('Operations'),
      ],
      '#empty' => $this->t('No revisions found.'),
    ];

    foreach ($version_ids as $vid) {
      $isActive = ($vid === $active_version);
      $version_exists = isset($versions[$vid]);

      if (!$version_exists && !($isActive && isset($versions['active']))) {
        continue;
      }

      $form['revisions_table'][$vid]['select'] = [
        '#type' => 'radio',
        '#title' => $this->t('Select @v', ['@v' => $vid]),
        '#title_display' => 'invisible',
        '#return_value' => $vid,
        '#parents' => ['target_version'],
        '#default_value' => $active_version,
      ];

      $form['revisions_table'][$vid]['version'] = [
        '#plain_text' => $vid,
      ];

      $form['revisions_table'][$vid]['status'] = [
        '#markup' => $isActive
          ? '<span class="marker is-active">' . $this->t('Active') . '</span>'
          : $this->t('Archived'),
      ];

      $links = [];
      if (!$isActive) {
        $links['diff'] = [
          'title' => $this->t('View Changes'),
          'url' => Url::fromRoute('ccm.revision_diff', [
            'component_id' => $component_id,
            'version_id' => $vid,
          ]),
          'attributes' => [
            'class' => ['use-ajax', 'button', 'button--small'],
            'data-dialog-type' => 'modal',
            'data-dialog-options' => Json::encode([
              'width' => 880,
              'title' => $this->t('Changes in @v', ['@v' => $vid]),
            ]),
          ],
        ];

        $links['delete'] = [
          'title' => $this->t('Delete'),
          'url' => Url::fromRoute('ccm.revision_delete', [
            'component_id' => $component_id,
            'version_id' => $vid,
          ]),
          'attributes' => [
            'class' => ['use-ajax', 'button', 'button--small', 'button--danger'],
            'data-dialog-type' => 'modal',
            'data-dialog-options' => Json::encode([
              'width' => 880,
              'title' => $this->t('Delete Revision'),
            ]),
          ],
        ];
      }

      $form['revisions_table'][$vid]['operations'] = [
        '#type' => 'operations',
        '#links' => $links,
      ];
    }

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Restore Selected'),
      '#button_type' => 'primary',
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#attributes' => ['class' => ['button', 'button--small']],
      '#url' => $this->getCancelUrl(),
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $target_version = $form_state->getValue('target_version');

    if (!$target_version) {
      $this->messenger()->addError($this->t('No revision selected.'));
      return;
    }

    $config = $this->configFactory->getEditable($this->componentId);

    if ($target_version === $config->get('active_version')) {
      $this->messenger()->addWarning($this->t('Version @v is already active.', ['@v' => $target_version]));
      return;
    }

    $versions = $config->get('versioned_properties');
    $target_data = $versions[$target_version] ?? ($target_version === $config->get('active_version') ? $versions['active'] : NULL);

    if ($target_data) {
      $config->set('active_version', $target_version);

      $versions[$target_version] = $target_data;
      $versions['active'] = $target_data;

      $config->set('versioned_properties', $versions);
      $config->save();

      $this->messenger()->addStatus($this->t('Restored revision @ver.', ['@ver' => $target_version]));
      // FIX: Updated route name.
      $form_state->setRedirect('ccm.form');
    }
    else {
      $this->messenger()->addError($this->t('Selected revision data is missing.'));
    }
  }

}
