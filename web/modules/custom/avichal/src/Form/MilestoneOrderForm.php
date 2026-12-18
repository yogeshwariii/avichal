<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\CalendarDate;
use Drupal\avichal\Enum\MilestoneStatus;
use Drupal\avichal\Service\GoalService;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

/**
 * Lists the milestones of a goal and lets the user reorder them.
 */
class MilestoneOrderForm extends FormBase {

  public function __construct(
    protected GoalService $goalService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_milestone_order_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $goal = NULL): array {
    $form_state->set('goal_id', $goal);
    $milestones = $this->goalService->getMilestones((int) $goal, (int) $this->currentUser()->id());

    $form['milestones'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Milestone'),
        $this->t('Status'),
        $this->t('Order'),
        $this->t('Actions'),
      ],
      '#tabledrag' => [
        [
          'action' => 'order',
          'relationship' => 'sibling',
          'group' => 'avichal-milestone-weight',
        ],
      ],
    ];
    foreach ($milestones as $id => $milestone) {
      $parameters = ['goal' => $goal, 'milestone' => $id];
      $name = ['@title' => $milestone->title];
      $form['milestones'][$id] = [
        '#attributes' => ['class' => ['draggable']],
        'title' => [
          '#type' => 'inline_template',
          '#template' => '<div class="avichal-milestone"><strong>{{ title }}</strong>{% if target %}<span class="avichal-meta">{{ "Target: @date"|t({"@date": target}) }}</span>{% endif %}{% if criteria %}<span class="avichal-meta">{{ "Done when: @criteria"|t({"@criteria": criteria}) }}</span>{% endif %}</div>',
          '#context' => [
            'title' => $milestone->title,
            'target' => CalendarDate::display($milestone->target_date),
            'criteria' => $milestone->success_criteria,
          ],
        ],
        'status' => [
          '#plain_text' => MilestoneStatus::from($milestone->status)->label(),
        ],
        'weight' => [
          '#type' => 'weight',
          '#title' => $this->t('Order of @title', $name),
          '#title_display' => 'invisible',
          '#default_value' => $milestone->weight,
          '#delta' => max(10, count($milestones), (int) $milestone->weight),
          '#attributes' => ['class' => ['avichal-milestone-weight']],
        ],
        'actions' => [
          'edit' => [
            '#type' => 'link',
            '#title' => $this->t('Edit<span class="visually-hidden"> @title</span>', $name),
            '#url' => Url::fromRoute('avichal.milestone_edit', $parameters),
          ],
          'separator' => ['#plain_text' => ' '],
          'delete' => [
            '#type' => 'link',
            '#title' => $this->t('Delete<span class="visually-hidden"> @title</span>', $name),
            '#url' => Url::fromRoute('avichal.milestone_delete', $parameters),
          ],
        ],
      ];
    }

    $form['actions'] = ['#type' => 'actions', '#access' => count($milestones) > 1];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save order'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $weights = array_map(
      fn (array $row): int => (int) $row['weight'],
      $form_state->getValue('milestones') ?: [],
    );
    $this->goalService->reorderMilestones((int) $form_state->get('goal_id'), (int) $this->currentUser()->id(), $weights);
    $this->messenger()->addStatus($this->t('The new order is saved.'));
  }

}
