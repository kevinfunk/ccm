<?php

namespace Drupal\ccm\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a confirmation form for deleting a single component revision.
 */
class ComponentRevisionDeleteForm extends ConfirmFormBase {

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The component ID.
   *
   * @var string
   */
  protected $componentId;

  /**
   * The version ID to delete.
   *
   * @var string
   */
  protected $versionId;

  /**
   * Constructs a new ComponentRevisionDeleteForm.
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
    return 'ccm_revision_delete';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Are you sure you want to delete revision %version?', ['%version' => $this->versionId]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('This action cannot be undone.');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return new Url('ccm.revisions', ['component_id' => $this->componentId]);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, $component_id = NULL, $version_id = NULL) {
    $this->componentId = $component_id;
    $this->versionId = $version_id;

    $config = $this->configFactory->get($component_id);
    if ($config->isNew()) {
      return ['#markup' => $this->t('Component not found.')];
    }

    if ($config->get('active_version') === $version_id) {
      return ['#markup' => $this->t('<strong>Error:</strong> You cannot delete the currently active revision.')];
    }

    $form = parent::buildForm($form, $form_state);

    $form['actions']['cancel']['#attributes']['class'][] = 'button';

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $config = $this->configFactory->getEditable($this->componentId);
    $versions = $config->get('versioned_properties');

    if (isset($versions[$this->versionId])) {
      unset($versions[$this->versionId]);
      $config->set('versioned_properties', $versions);
      $config->save();

      $this->messenger()->addStatus($this->t('Revision @v has been deleted.', ['@v' => $this->versionId]));
    }
    else {
      $this->messenger()->addError($this->t('Revision not found.'));
    }

    $form_state->setRedirect('ccm.revisions', ['component_id' => $this->componentId]);
  }

}
