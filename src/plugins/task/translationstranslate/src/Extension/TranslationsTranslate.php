<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  Task.TranslationsTranslate
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Plugin\Task\TranslationsTranslate\Extension;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Extension\ComponentInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Factory\MVCFactoryServiceInterface;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\Component\Translations\Administrator\Association\LostTranslations;
use Joomla\Component\Translations\Administrator\Association\OrphanedTranslations;
use Joomla\Component\Translations\Administrator\Helper\RunResult;
use Joomla\Component\Translations\Administrator\Helper\TimeBudget;
use Joomla\Component\Translations\Administrator\Model\TranslationModel;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\SubscriberInterface;

/**
 * Task plugin that works through the translation queue on a schedule.
 *
 * A thin trigger: it boots the Translations component and translates a batch of the items
 * waiting on a translation per execution, for as long as the run's time budget allows,
 * resuming until the queue is drained. The translating itself lives in the component.
 *
 * @since  0.11.0
 */
final class TranslationsTranslate extends CMSPlugin implements SubscriberInterface
{
    use TaskPluginTrait;

    /**
     * The task routines this plugin offers.
     *
     * @var    string[][]
     * @since  0.11.0
     */
    protected const TASKS_MAP = [
        'translationstranslate.translate' => [
            'langConstPrefix' => 'PLG_TASK_TRANSLATIONSTRANSLATE',
            'form'            => 'translate',
            'method'          => 'translate',
        ],
        'translationstranslate.resetfailed' => [
            'langConstPrefix' => 'PLG_TASK_TRANSLATIONSTRANSLATE_RESETFAILED',
            'method'          => 'resetFailed',
        ],
        'translationstranslate.align' => [
            'langConstPrefix' => 'PLG_TASK_TRANSLATIONSTRANSLATE_ALIGN',
            'form'            => 'align',
            'method'          => 'align',
        ],
        'translationstranslate.reassociate' => [
            'langConstPrefix' => 'PLG_TASK_TRANSLATIONSTRANSLATE_REASSOCIATE',
            'form'            => 'reassociate',
            'method'          => 'reassociate',
        ],
        'translationstranslate.orphans' => [
            'langConstPrefix' => 'PLG_TASK_TRANSLATIONSTRANSLATE_ORPHANS',
            'form'            => 'orphans',
            'method'          => 'trashOrphans',
        ],
        'translationstranslate.titles' => [
            'langConstPrefix' => 'PLG_TASK_TRANSLATIONSTRANSLATE_TITLES',
            'form'            => 'titles',
            'method'          => 'takeOverTitles',
        ],
    ];

    /**
     * The parts of bringing translated menus in line with their source, by their switch in the form.
     *
     * @var    string[]
     * @since  2.0.0
     */
    private const ALIGN_PARTS = ['order', 'homes', 'params', 'links', 'modules'];

    /**
     * How many articles one run lists in the log; writing a line takes time as well.
     *
     * @var    integer
     * @since  4.2.0
     */
    private const LIST_MAX = 200;

    /**
     * Load the plugin language files automatically.
     *
     * @var    boolean
     * @since  0.11.0
     */
    protected $autoloadLanguage = true;

    /**
     * Returns the events this subscriber listens to.
     *
     * @return  array
     *
     * @since   0.11.0
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'onTaskOptionsList'    => 'advertiseRoutines',
            'onExecuteTask'        => 'standardRoutineHandler',
            'onContentPrepareForm' => 'enhanceTaskItemForm',
        ];
    }

    /**
     * Translate a batch of the items waiting on a translation, until the run's time budget is used up.
     *
     * @param   ExecuteTaskEvent  $event  The onExecuteTask event.
     *
     * @return  integer  The task exit status.
     *
     * @since   0.11.0
     */
    protected function translate(ExecuteTaskEvent $event): int
    {
        $params      = $event->getArgument('params');
        $batchSize   = max(1, (int) ($params->batch ?? 5));
        $budget      = new TimeBudget((int) ($params->time_budget ?? 0));
        $application = $this->getApplication();
        $language    = $application->getLanguage();

        try {
            $result = $this->translationModel()->translateBatch($batchSize, $application, $budget);
        } catch (\Throwable $e) {
            return $this->knockout($e->getMessage());
        }

        if ($result->busy) {
            $this->logTask($language->_('PLG_TASK_TRANSLATIONSTRANSLATE_LOG_BUSY'));

            return Status::OK;
        }

        // "Nothing is waiting" only when nothing is: a run that took up no item while items are
        // still waiting says so, as on guide.joomla.org, where 1366 were waiting.
        if ($result->tookUpNothing()) {
            if ($result->remaining > 0) {
                $this->logTask(
                    \sprintf($language->_('PLG_TASK_TRANSLATIONSTRANSLATE_LOG_NOTHING_TAKEN'), $result->remaining),
                    'warning'
                );
            } else {
                $this->logTask($language->_('PLG_TASK_TRANSLATIONSTRANSLATE_LOG_NONE'));
            }

            return Status::OK;
        }

        if ($result->unfinished > 0) {
            $this->logTask(
                \sprintf(
                    $language->_('PLG_TASK_TRANSLATIONSTRANSLATE_LOG_UNFINISHED'),
                    $result->unfinished,
                    $result->remaining
                ),
                'warning'
            );
        }

        // A long item takes several runs, so say what was got through even when no item finished.
        if ($result->advanced > 0) {
            $this->logTask(
                \sprintf($language->_('PLG_TASK_TRANSLATIONSTRANSLATE_LOG_ADVANCED'), $result->advanced)
            );
        }

        if ($result->processed > 0) {
            $this->logTask(
                \sprintf(
                    $language->_('PLG_TASK_TRANSLATIONSTRANSLATE_LOG_TRANSLATED'),
                    $result->processed,
                    $result->remaining
                )
            );
        }

        if ($result->failed > 0) {
            $this->logTask(
                \sprintf(
                    $language->_('PLG_TASK_TRANSLATIONSTRANSLATE_LOG_FAILED'),
                    $result->failed,
                    $result->quarantined,
                    $result->lastError
                ),
                'warning'
            );
        }

        // Resume only after progress: an item that fails every time must not be retried run after run.
        switch ($result->outcome()) {
            case RunResult::RESUME:
                return Status::WILL_RESUME;

            case RunResult::ERROR:
                return $this->knockout($result->lastError);

            default:
                return Status::OK;
        }
    }

    /**
     * Give the translations that were set aside as failed a new set of attempts.
     *
     * @param   ExecuteTaskEvent  $event  The onExecuteTask event.
     *
     * @return  integer  The task exit status.
     *
     * @since   1.3.0
     */
    protected function resetFailed(ExecuteTaskEvent $event): int
    {
        try {
            $reset = $this->translationModel()->resetFailed();
        } catch (\Throwable $e) {
            return $this->knockout($e->getMessage());
        }

        $this->logTask(\sprintf($this->getApplication()->getLanguage()->_('PLG_TASK_TRANSLATIONSTRANSLATE_RESETFAILED_LOG'), $reset));

        return Status::OK;
    }

    /**
     * Bring the translated menus of a site in line with their source, once.
     *
     * For a site whose translations were made before Translator Feedback was used: it does for
     * them what a translation made here gets when it is made. A part switched off in the task's
     * form is left alone.
     *
     * @param   ExecuteTaskEvent  $event  The onExecuteTask event.
     *
     * @return  integer  The task exit status.
     *
     * @since   2.0.0
     */
    protected function align(ExecuteTaskEvent $event): int
    {
        $params = $event->getArgument('params');
        $parts  = array_values(array_filter(self::ALIGN_PARTS, static fn (string $part): bool => (int) ($params->$part ?? 1) === 1));

        try {
            $done = $this->translationModel()->alignWithSource($parts, $this->getApplication());
        } catch (\Throwable $e) {
            return $this->knockout($e->getMessage());
        }

        $language = $this->getApplication()->getLanguage();

        foreach ($done as $part => $count) {
            $this->logTask(\sprintf($language->_('PLG_TASK_TRANSLATIONSTRANSLATE_ALIGN_LOG_' . strtoupper($part)), $count));
        }

        return Status::OK;
    }

    /**
     * Find the translations that lost their association with their source, and associate them again.
     *
     * A dry run, the default, only reports what it would associate. A translation that cannot be
     * told for sure - no item or several carry its title - is reported, with the ids to choose
     * from, for a person to associate.
     *
     * @param   ExecuteTaskEvent  $event  The onExecuteTask event.
     *
     * @return  integer  The task exit status.
     *
     * @since   4.0.0
     */
    protected function reassociate(ExecuteTaskEvent $event): int
    {
        $dryRun   = (int) ($event->getArgument('params')->dry_run ?? 1) === 1;
        $language = $this->getApplication()->getLanguage();
        $prefix   = $dryRun ? $language->_('PLG_TASK_TRANSLATIONSTRANSLATE_REASSOCIATE_LOG_DRY_RUN') : '';

        try {
            $found = $this->translationModel()->restoreLostTranslations($dryRun);
        } catch (\Throwable $e) {
            return $this->knockout($e->getMessage());
        }

        $associated = 0;

        foreach ($found as $lost) {
            $associated += $lost['outcome'] === LostTranslations::ASSOCIATED ? 1 : 0;

            $this->logTask(
                $prefix . \sprintf(
                    $language->_('PLG_TASK_TRANSLATIONSTRANSLATE_REASSOCIATE_LOG_' . strtoupper($lost['outcome'])),
                    $lost['type'],
                    $lost['source'],
                    $lost['title'],
                    $lost['language'],
                    $lost['draftTitle'],
                    implode(', ', $lost['ids'])
                ),
                $lost['outcome'] === LostTranslations::ASSOCIATED ? 'info' : 'warning'
            );
        }

        $this->logTask($prefix . \sprintf($language->_('PLG_TASK_TRANSLATIONSTRANSLATE_REASSOCIATE_LOG_DONE'), $associated, \count($found) - $associated));

        if (!$dryRun && $associated > 0) {
            $this->logTask($language->_('PLG_TASK_TRANSLATIONSTRANSLATE_REASSOCIATE_LOG_NEXT'));
        }

        return Status::OK;
    }

    /**
     * Put the translated articles whose original is gone in the trash.
     *
     * A dry run, the default, only lists them. Nothing is deleted for good. The articles left when the
     * time is up are done in the next run; one in the trash is not found again, so nothing is remembered.
     *
     * @param   ExecuteTaskEvent  $event  The onExecuteTask event.
     *
     * @return  integer  The task exit status.
     *
     * @since   4.2.0
     */
    protected function trashOrphans(ExecuteTaskEvent $event): int
    {
        $params   = $event->getArgument('params');
        $dryRun   = (int) ($params->dry_run ?? 1) === 1;
        $budget   = new TimeBudget((int) ($params->time_budget ?? 0));
        $language = $this->getApplication()->getLanguage();
        $key      = 'PLG_TASK_TRANSLATIONSTRANSLATE_ORPHANS_LOG_';
        $prefix   = $dryRun ? $language->_($key . 'DRY_RUN') : '';
        $trashed  = 0;
        $refused  = 0;

        try {
            $source   = (string) ComponentHelper::getParams('com_translations')->get('source_language', 'en-GB');
            $articles = new OrphanedTranslations(Factory::getContainer()->get(DatabaseInterface::class), $source);
            $found    = $articles->find();
            $orphans  = $found[OrphanedTranslations::ORPHAN];

            foreach ($orphans as $index => $orphan) {
                if ($dryRun) {
                    if ($index < self::LIST_MAX) {
                        $this->logTask($prefix . \sprintf($language->_($key . 'ORPHAN'), $orphan['id'], $orphan['title'], $orphan['language']));
                    }

                    continue;
                }

                // Refused articles come up again in every run, so they never use up the run by themselves.
                if ($trashed > 0 && !$budget->allowsAnother()) {
                    break;
                }

                $budget->startRequest();
                $done = $this->trashArticle($orphan['id'], $articles);
                $budget->endRequest();

                $trashed += $done ? 1 : 0;
                $refused += $done ? 0 : 1;

                $this->logTask(
                    \sprintf($language->_($key . ($done ? 'TRASHED' : 'REFUSED')), $orphan['id'], $orphan['title'], $orphan['language']),
                    $done ? 'info' : 'warning'
                );
            }
        } catch (\Throwable $e) {
            return $this->knockout($e->getMessage());
        }

        $left = \count($orphans) - $trashed - $refused;

        // Only a run that got somewhere asks for another, so refused articles cannot keep it going.
        if (!$dryRun && $left > 0 && $trashed > 0) {
            $this->logTask(\sprintf($language->_($key . 'LEFT'), $trashed, $left));

            return Status::WILL_RESUME;
        }

        foreach ([OrphanedTranslations::LOST, OrphanedTranslations::ALONE] as $outcome) {
            if ($found[$outcome] !== []) {
                $ids = array_column($found[$outcome], 'id');
                $this->logTask(
                    $prefix . \sprintf(
                        $language->_($key . strtoupper($outcome)),
                        \count($ids),
                        implode(', ', \array_slice($ids, 0, self::LIST_MAX)) . (\count($ids) > self::LIST_MAX ? ', ...' : '')
                    ),
                    'warning'
                );
            }
        }

        $this->logTask(
            $dryRun
                ? $prefix . \sprintf($language->_($key . 'FOUND'), \count($orphans))
                : \sprintf($language->_($key . 'DONE'), $trashed, $refused)
        );

        return Status::OK;
    }

    /**
     * Give translated articles with an untranslated title the title of their menu item.
     *
     * A dry run, the default, only lists them. The articles left when the time is up are done in the
     * next run; one that has its title is not found again, so nothing is remembered.
     *
     * @param   ExecuteTaskEvent  $event  The onExecuteTask event.
     *
     * @return  integer  The task exit status.
     *
     * @since   4.3.0
     */
    protected function takeOverTitles(ExecuteTaskEvent $event): int
    {
        $params   = $event->getArgument('params');
        $dryRun   = (int) ($params->dry_run ?? 1) === 1;
        $leaveOut = preg_split('/\R/u', (string) ($params->leave_out ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $budget   = new TimeBudget((int) ($params->time_budget ?? 0));
        $language = $this->getApplication()->getLanguage();
        $key      = 'PLG_TASK_TRANSLATIONSTRANSLATE_TITLES_LOG_';
        $prefix   = $dryRun ? $language->_($key . 'DRY_RUN') : '';
        $taken    = 0;
        $refused  = 0;

        try {
            $source = (string) ComponentHelper::getParams('com_translations')->get('source_language', 'en-GB');
            $titles = $this->translationModel()->articleTitles();
            $found  = $titles->find($source, $leaveOut);

            foreach ($found as $index => $article) {
                // Refused articles come up again in every run, so they never use up the run by themselves.
                if (!$dryRun && $taken > 0 && !$budget->allowsAnother()) {
                    break;
                }

                $done = true;

                if (!$dryRun) {
                    $budget->startRequest();
                    $done = $titles->take($article, $this->getApplication());
                    $budget->endRequest();

                    $taken   += $done ? 1 : 0;
                    $refused += $done ? 0 : 1;
                }

                if (!$dryRun || $index < self::LIST_MAX) {
                    $this->logTask(
                        $prefix . \sprintf(
                            $language->_($key . ($done ? 'ARTICLE' : 'REFUSED')),
                            $article['id'],
                            $article['title'],
                            $article['language'],
                            $article['newTitle']
                        ),
                        $done ? 'info' : 'warning'
                    );
                }
            }
        } catch (\Throwable $e) {
            return $this->knockout($e->getMessage());
        }

        $left = \count($found) - $taken - $refused;

        // Only a run that got somewhere asks for another, so refused articles cannot keep it going.
        if (!$dryRun && $left > 0 && $taken > 0) {
            $this->logTask(\sprintf($language->_($key . 'LEFT'), $taken, $left));

            return Status::WILL_RESUME;
        }

        $this->logTask(
            $dryRun
                ? $prefix . \sprintf($language->_($key . 'FOUND'), \count($found))
                : \sprintf($language->_($key . 'DONE'), $taken, $refused)
        );

        return Status::OK;
    }

    /**
     * Put an article in the trash through com_content, so its rules and events apply.
     *
     * @param   integer               $id        The article's id.
     * @param   OrphanedTranslations  $articles  Tells whether it worked: the model skips an article
     *                                           somebody has open, and still answers that all went well.
     *
     * @return  boolean
     *
     * @since   4.2.0
     */
    private function trashArticle(int $id, OrphanedTranslations $articles): bool
    {
        /** @var ComponentInterface&MVCFactoryServiceInterface $component */
        $component = $this->getApplication()->bootComponent('com_content');

        /** @var AdminModel $model */
        $model = $component->getMVCFactory()->createModel('Article', 'Administrator', ['ignore_request' => true]);
        $pks   = [$id];
        $model->publish($pks, -2);

        return $articles->isTrashed($id);
    }

    /**
     * Boot the Translations component and create its translation model.
     *
     * @return  TranslationModel
     *
     * @since   1.3.0
     */
    private function translationModel(): TranslationModel
    {
        /** @var ComponentInterface&MVCFactoryServiceInterface $component */
        $component = $this->getApplication()->bootComponent('com_translations');

        /** @var TranslationModel $model */
        $model = $component->getMVCFactory()->createModel('Translation', 'Administrator', ['ignore_request' => true]);

        return $model;
    }

    /**
     * Log an error as the outcome of the run.
     *
     * @param   string  $message  The error message.
     *
     * @return  integer  The KNOCKOUT exit status.
     *
     * @since   1.3.0
     */
    private function knockout(string $message): int
    {
        $this->logTask($message, 'error');
        $this->snapshot['output']      = $message;
        $this->snapshot['output_body'] = $message;

        return Status::KNOCKOUT;
    }
}
