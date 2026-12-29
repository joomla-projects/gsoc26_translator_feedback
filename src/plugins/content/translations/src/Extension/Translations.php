<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  Content.translations
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Plugin\Content\Translations\Extension;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Event\Model\AfterCategoryChangeStateEvent;
use Joomla\CMS\Event\Model\AfterChangeStateEvent;
use Joomla\CMS\Event\Model\AfterDeleteEvent;
use Joomla\CMS\Event\Model\AfterSaveEvent;
use Joomla\CMS\Event\Model\BeforeDeleteEvent;
use Joomla\CMS\Event\Model\BeforeSaveEvent;
use Joomla\CMS\Event\Model\PrepareDataEvent;
use Joomla\CMS\Event\Model\PrepareFormEvent;
use Joomla\CMS\Event\Table\AfterStoreEvent;
use Joomla\CMS\Extension\ComponentInterface;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Factory\MVCFactoryServiceInterface;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Table\ContentHistory;
use Joomla\CMS\Table\Nested;
use Joomla\Component\Translations\Administrator\Helper\ContentTypesHelper;
use Joomla\Component\Translations\Administrator\Helper\SourceState;
use Joomla\Component\Translations\Administrator\Link\DatabaseLinkLookup;
use Joomla\Component\Translations\Administrator\Link\HtmlLinks;
use Joomla\Component\Translations\Administrator\Link\LinkTranslator;
use Joomla\Component\Translations\Administrator\Link\SourceChange;
use Joomla\Component\Translations\Administrator\Link\TranslatedTexts;
use Joomla\Component\Translations\Administrator\Model\TranslationModel;
use Joomla\Component\Translations\Administrator\Order\SiblingOrder;
use Joomla\Database\DatabaseAwareInterface;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\ParameterType;
use Joomla\Event\SubscriberInterface;

/**
 * Content plugin for the Translations component. Adds the "no need for translation"
 * toggle to a source item's form, cascades a source item's trash or delete to its translated
 * items and the queue rows that track them, for every managed content type, and sends a
 * source item's translations back to pending once the source has changed.
 *
 * @since  0.3.0
 */
final class Translations extends CMSPlugin implements SubscriberInterface, DatabaseAwareInterface
{
    use DatabaseAwareTrait;

    /**
     * Load the plugin language files automatically.
     *
     * @var    boolean
     * @since  0.3.0
     */
    protected $autoloadLanguage = true;

    /**
     * The form group the toggle is submitted under. The queue holds the flag, so the group is
     * named for this component and the item's own table never sees it.
     *
     * @var    string
     * @since  0.11.0
     */
    private const GROUP = 'com_translations';

    /**
     * The form field this plugin adds to a source item's form.
     *
     * @var    string
     * @since  0.3.0
     */
    private const FIELD = 'no_need_for_translation';

    /**
     * Translated item ids captured per source id during onContentBeforeDelete, before
     * core removes the association link, so onContentAfterDelete can delete them.
     *
     * @var    array<int, int[]>
     * @since  0.4.0
     */
    private array $capturedTranslations = [];

    /**
     * Per-language queue cells captured during onContentBeforeDelete when the deleted item is one of
     * our translations, so onContentAfterDelete can clear the stale state row once the item is gone.
     *
     * @var    array<int, array{queueId: int, language: string}>
     * @since  0.4.0
     */
    private array $capturedCells = [];

    /**
     * Queue row ids captured per menu item id during onContentBeforeSave, while the stored title is
     * still readable, so onContentAfterSave can invalidate once the save has succeeded.
     *
     * @var    array<int, int>
     * @since  0.9.0
     */
    private array $capturedTitleChanges = [];

    /**
     * Menu items whose children's translations are to be put in order once the save has succeeded:
     * per saved item, the source parent and the language, or null for every language.
     *
     * A source item whose order setting changed has its own children reordered; a translation whose
     * title changed is reordered among its siblings when its source's parent sorts by title.
     *
     * @var    array<int, array{parent: int, language: ?string}>
     * @since  2.0.0
     */
    private array $capturedReorders = [];

    /**
     * The toggle value captured during onContentBeforeSave, for the models that dispatch the after
     * save event without the submitted data. A new item has no id yet at that point, so this cannot
     * be keyed by id the way a title change is.
     *
     * @var    integer|null
     * @since  0.11.0
     */
    private ?int $capturedFlag = null;

    /**
     * Returns the events this subscriber listens to.
     *
     * @return  array
     *
     * @since   0.3.0
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'onContentPrepareData'  => 'onContentPrepareData',
            'onContentPrepareForm'  => 'onContentPrepareForm',
            'onContentBeforeSave'   => 'onContentBeforeSave',
            'onContentAfterSave'    => 'onContentAfterSave',
            'onContentChangeState'  => 'onContentChangeState',
            'onCategoryChangeState' => 'onCategoryChangeState',
            'onContentBeforeDelete' => 'onContentBeforeDelete',
            'onContentAfterDelete'  => 'onContentAfterDelete',
            'onTableAfterStore'     => 'onTableAfterStore',
        ];
    }

    /**
     * Add the "no need for translation" toggle to a source-language item's form, and for a type
     * whose items have children, how the children's translations are ordered.
     *
     * @param   PrepareFormEvent  $event  The event.
     *
     * @return  void
     *
     * @since   0.3.0
     */
    public function onContentPrepareForm(PrepareFormEvent $event): void
    {
        $form = $event->getForm();

        $contentType = ContentTypesHelper::getContentTypeForOptOutForm($form->getName());

        if ($contentType === null) {
            return;
        }

        // Load the toggle for source-language items and new ones (language not set yet).
        $data     = $event->getData();
        $language = (string) (\is_object($data) ? ($data->language ?? '') : ($data['language'] ?? ''));

        if ($language !== '' && $language !== $this->getSourceLanguage()) {
            return;
        }

        $form->loadFile(\dirname(__DIR__, 2) . '/forms/translationoptout.xml');

        if (isset(ContentTypesHelper::getProperties($contentType)['childrenOrder'])) {
            $form->loadFile(\dirname(__DIR__, 2) . '/forms/childrenorder.xml');
        }
    }

    /**
     * Default a new item's language to the source language, and show the queue's flag on the toggle.
     *
     * A new item has no language yet, so it is set to the source language here. The queue holds the flag,
     * so an existing item's toggle is filled from it rather than from anything stored on the item, which
     * keeps the form right after the flag was cleared from the grid.
     *
     * @param   PrepareDataEvent  $event  The event.
     *
     * @return  void
     *
     * @since   0.3.0
     */
    public function onContentPrepareData(PrepareDataEvent $event): void
    {
        $contentType = $event->getContext();
        $properties  = $this->managedProperties($contentType);
        $data        = $event->getData();

        if ($properties === null || !\is_object($data)) {
            return;
        }

        // A new item has no language yet; default it to the source language.
        if (empty($data->id)) {
            if ((string) ($data->language ?? '') === '' && $this->isManagedItem($data, $properties)) {
                $data->language = $this->getSourceLanguage();
            }

            return;
        }

        if (!isset($properties['optOutForm'])) {
            return;
        }

        $data->{self::GROUP} = [self::FIELD => $this->isFlagged((int) $data->id, $contentType) ? 1 : 0];
    }

    /**
     * Capture the submitted toggle, and a source menu item whose title is about to change.
     *
     * The tag and menu item models dispatch the after save event without the submitted data, so the
     * toggle is read here, where every model still passes it.
     *
     * A menu item is not versionable, so the title is the change signal: it is the only field
     * translated for this type. The stored title is readable only until the row is written, and the
     * save can still fail after this event, so the comparison is made here and acted on afterwards.
     *
     * @param   BeforeSaveEvent  $event  The event.
     *
     * @return  void
     *
     * @since   0.9.0
     */
    public function onContentBeforeSave(BeforeSaveEvent $event): void
    {
        $this->capturedFlag = null;

        $contentType = $event->getContext();
        $properties  = $this->managedProperties($contentType);

        if ($properties === null) {
            return;
        }

        if (isset($properties['optOutForm'])) {
            $data = $event->getData();

            if (\is_array($data[self::GROUP] ?? null)) {
                $this->capturedFlag = (int) ($data[self::GROUP][self::FIELD] ?? 0);
            }
        }

        if ($contentType !== 'com_menus.item' || $event->getIsNew()) {
            return;
        }

        $item   = $event->getItem();
        $itemId = (int) $item->id;

        // The queue holds source items only, so saving one of our translations finds nothing.
        $queueId = $this->queueId($itemId, $contentType);

        if ($queueId === null) {
            $this->captureRetitledTranslation($item, $contentType, $properties);

            return;
        }

        $this->captureOrderChange($item, $properties);

        // The table is bound with the submitted data before this event, so its title is the new one.
        $storedTitle = $this->storedTitle($itemId, (string) ($properties['table'] ?? ''));

        if ($storedTitle === (string) $item->title) {
            return;
        }

        $this->capturedTitleChanges[$itemId] = $queueId;
    }

    /**
     * Persist the toggle to the item's queue row when a source-language item is saved, invalidate
     * a source menu item's translations when its title changed, and let the translations follow a
     * state the source was given in its edit form.
     *
     * @param   AfterSaveEvent  $event  The event.
     *
     * @return  void
     *
     * @since   0.3.0
     */
    public function onContentAfterSave(AfterSaveEvent $event): void
    {
        $contentType = $event->getContext();

        if ($contentType === 'com_menus.item') {
            $this->invalidateRenamedMenuItem((int) $event->getItem()->id);
            $this->arrangeCapturedChildren($event->getItem(), $contentType);
        }

        $properties = $this->managedProperties($contentType);

        if ($properties === null) {
            return;
        }

        $item       = $event->getItem();
        $stateField = (string) ($properties['stateField'] ?? '');

        // A new item has no translations yet, and only a source has a queue row to follow from.
        if (!$event->getIsNew() && $stateField !== '' && isset($item->$stateField)) {
            $this->followSourceState((int) $item->id, $contentType, $properties, (int) $item->$stateField);
        }

        if (!isset($properties['optOutForm'])) {
            return;
        }

        // Only source-language originals are tracked in the queue.
        if ((string) ($item->language ?? '') !== $this->getSourceLanguage()) {
            return;
        }

        $doNotTranslate = $this->submittedFlag($event);

        // Only a form the toggle was added to submits it, so its absence means the item was saved
        // from a form without the toggle and the stored flag stands.
        if ($doNotTranslate === null) {
            return;
        }

        $this->storeFlag((int) $item->id, $contentType, $doNotTranslate);
    }

    /**
     * The toggle value submitted with the save, or null when the save carried none.
     *
     * @param   AfterSaveEvent  $event  The event.
     *
     * @return  integer|null
     *
     * @since   0.11.0
     */
    private function submittedFlag(AfterSaveEvent $event): ?int
    {
        // Consume the capture, so a later save cannot write it against another item.
        $captured           = $this->capturedFlag;
        $this->capturedFlag = null;

        $data = $event->getData();

        if (\is_array($data[self::GROUP] ?? null)) {
            return (int) ($data[self::GROUP][self::FIELD] ?? 0);
        }

        // The tag and menu item models dispatch this event without the submitted data, so the value
        // is the one read before the save.
        return $captured;
    }

    /**
     * Invalidate a source item's translations once a new version of it is stored.
     *
     * A version is stored only when the content changed, so a stored row is the change signal. The
     * row is written after onContentAfterSave, so the new version is not readable from the save event.
     *
     * @param   AfterStoreEvent  $event  The event.
     *
     * @return  void
     *
     * @since   0.7.0
     */
    public function onTableAfterStore(AfterStoreEvent $event): void
    {
        $table = $event->getArgument('subject');

        if (!$table instanceof ContentHistory || !$event->getArgument('result')) {
            return;
        }

        // A version row is keyed as "<type alias>.<id>", under the alias the item's model is
        // versioned by, so the content type it belongs to is read back from the map.
        $parts            = explode('.', (string) $table->item_id);
        $sourceId         = (int) array_pop($parts);
        $versionTypeAlias = implode('.', $parts);
        $contentType      = ContentTypesHelper::getContentTypeForVersionTypeAlias($versionTypeAlias);

        if ($contentType === null || $sourceId === 0) {
            return;
        }

        // The queue only holds source items, so a stored version of a translation finds nothing.
        $queueId = $this->queueId($sourceId, $contentType);

        if ($queueId === null) {
            return;
        }

        // Never let a failure here break the save this is running inside.
        try {
            $this->keepTranslationsOfUnchangedText($queueId, $contentType, $sourceId, (int) $table->version_id);
            $this->invalidateTranslations($queueId, (int) $table->version_id);
        } catch (\Throwable $e) {
            Log::add(
                \sprintf('Could not invalidate translations of %s %d: %s', $contentType, $sourceId, $e->getMessage()),
                Log::WARNING,
                'translations'
            );
        }
    }

    /**
     * Trash a source item's translations when the source is trashed, and keep them off the site
     * while it is unpublished or archived.
     *
     * Fires for articles, tags and menu items; categories use onCategoryChangeState.
     *
     * @param   AfterChangeStateEvent  $event  The event.
     *
     * @return  void
     *
     * @since   0.4.0
     */
    public function onContentChangeState(AfterChangeStateEvent $event): void
    {
        $properties = $this->managedProperties($event->getContext());

        if ($properties === null) {
            return;
        }

        foreach ($event->getPks() as $pk) {
            $this->cascadeState((int) $pk, $event->getContext(), $properties, (int) $event->getValue());
        }
    }

    /**
     * Trash a category's translations when the source category is trashed, and keep them off the
     * site while it is unpublished or archived.
     *
     * Categories fire their own change-state event, carrying the extension as the context, so this
     * mirrors onContentChangeState for the category content type.
     *
     * @param   AfterCategoryChangeStateEvent  $event  The event.
     *
     * @return  void
     *
     * @since   0.4.0
     */
    public function onCategoryChangeState(AfterCategoryChangeStateEvent $event): void
    {
        // This event fires only for categories; its context is the extension, not the content type.
        $contentType = 'com_categories.category';
        $properties  = $this->managedProperties($contentType);

        if ($properties === null || $event->getContext() !== ($properties['limitToExtension'] ?? null)) {
            return;
        }

        foreach ($event->getPks() as $pk) {
            $this->cascadeState((int) $pk, $contentType, $properties, (int) $event->getValue());
        }
    }

    /**
     * Pass a source's new state on to its translations.
     *
     * @param   integer  $sourceId     The source item id.
     * @param   string   $contentType  The content type key.
     * @param   array    $properties   The content type's properties.
     * @param   integer  $state        The state the source was given.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function cascadeState(int $sourceId, string $contentType, array $properties, int $state): void
    {
        // -2 is the trashed state.
        if ($state === -2) {
            $this->cascadeTrash($sourceId, $contentType, $properties);

            return;
        }

        $this->followSourceState($sourceId, $contentType, $properties, $state);
    }

    /**
     * Keep a source's translations off the site while the source is, and bring back the ones that
     * went off with it once it is published again (see SourceState).
     *
     * Only translations with a state row of ours are followed: the row is where a translation is
     * marked as held, and an association made by hand is not this component's to change.
     *
     * @param   integer  $sourceId     The source item id.
     * @param   string   $contentType  The content type key.
     * @param   array    $properties   The content type's properties.
     * @param   integer  $state        The source's state.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function followSourceState(int $sourceId, string $contentType, array $properties, int $state): void
    {
        $queueId = $this->queueId($sourceId, $contentType);

        if ($queueId === null) {
            return;
        }

        $ids = $this->translationGroupIds($sourceId, (string) $properties['context_associations']);

        if ($ids === []) {
            return;
        }

        $stateField = (string) $properties['stateField'];
        $held       = $this->heldLanguages($queueId);
        $db         = $this->getDatabase();
        $query      = $db->getQuery(true)
            ->select($db->quoteName(['id', 'language', $stateField], ['id', 'language', 'state']))
            ->from($db->quoteName((string) $properties['table']))
            ->whereIn($db->quoteName('id'), $ids);
        $db->setQuery($query);

        foreach ($db->loadObjectList() as $translation) {
            $language = (string) $translation->language;

            if (!\array_key_exists($language, $held)) {
                continue;
            }

            $change = SourceState::follow($state, (int) $translation->state, $held[$language]);

            if ($change === null) {
                continue;
            }

            // Never let a failure here break the change of state this is running inside.
            try {
                if ($change['state'] !== (int) $translation->state) {
                    // publish() takes the ids by reference.
                    $pks = [(int) $translation->id];
                    $this->model($properties)->publish($pks, $change['state']);
                }

                $this->setHeld($queueId, $language, $change['held']);
            } catch (\Throwable $e) {
                Log::add(
                    \sprintf('Could not let the %s translation of %s %d follow its source: %s', $language, $contentType, $sourceId, $e->getMessage()),
                    Log::WARNING,
                    'translations'
                );
            }
        }
    }

    /**
     * Per language a source has a state row in, whether that translation is held by the source.
     *
     * @param   integer  $queueId  The source's queue row id.
     *
     * @return  array<string, bool>
     *
     * @since   2.0.0
     */
    private function heldLanguages(int $queueId): array
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['target_language', 'held_by_source']))
            ->from($db->quoteName('#__translations_queue_states'))
            ->where($db->quoteName('queue_id') . ' = :queueId')
            ->bind(':queueId', $queueId, ParameterType::INTEGER);
        $db->setQuery($query);

        return array_map(static fn($held): bool => (bool) $held, $db->loadAssocList('target_language', 'held_by_source') ?: []);
    }

    /**
     * Mark a translation as held by its source, or no longer.
     *
     * @param   integer  $queueId   The source's queue row id.
     * @param   string   $language  The translation's language code.
     * @param   boolean  $held      Whether it is held.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function setHeld(int $queueId, string $language, bool $held): void
    {
        $value = $held ? 1 : 0;
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__translations_queue_states'))
            ->set($db->quoteName('held_by_source') . ' = :held')
            ->where($db->quoteName('queue_id') . ' = :queueId')
            ->where($db->quoteName('target_language') . ' = :language')
            ->bind(':held', $value, ParameterType::INTEGER)
            ->bind(':queueId', $queueId, ParameterType::INTEGER)
            ->bind(':language', $language, ParameterType::STRING);
        $db->setQuery($query)->execute();
    }

    /**
     * Before a delete removes the association link, capture what onContentAfterDelete needs: a
     * managed source's translation group, or a translation draft's stale queue cell.
     *
     * @param   BeforeDeleteEvent  $event  The event.
     *
     * @return  void
     *
     * @since   0.4.0
     */
    public function onContentBeforeDelete(BeforeDeleteEvent $event): void
    {
        $properties = $this->managedProperties($event->getContext());

        if ($properties === null) {
            return;
        }

        $contentType = $event->getContext();
        $context     = (string) $properties['context_associations'];
        $item        = $event->getItem();
        $itemId      = (int) $item->id;

        // The association link is gone once the delete finishes, so anything that needs it is read now.
        // A managed source captures its translation group (an empty array still marks the source whose
        // queue row to clean); otherwise the item may be one of our translation drafts.
        if ($this->queueId($itemId, $contentType) !== null) {
            $this->capturedTranslations[$itemId] = $this->translationGroupIds($itemId, $context);

            return;
        }

        $queueId = $this->sourceQueueIdForTranslation($itemId, $context, $contentType);

        if ($queueId !== null) {
            $this->capturedCells[$itemId] = [
                'queueId'  => $queueId,
                'language' => (string) ($item->language ?? ''),
            ];
        }
    }

    /**
     * Clean up after a delete: a source's translations and queue rows, or a translation draft's stale cell.
     *
     * @param   AfterDeleteEvent  $event  The event.
     *
     * @return  void
     *
     * @since   0.4.0
     */
    public function onContentAfterDelete(AfterDeleteEvent $event): void
    {
        $properties = $this->managedProperties($event->getContext());

        if ($properties === null) {
            return;
        }

        $contentType = $event->getContext();
        $itemId      = (int) $event->getItem()->id;

        // Core removes the row only for a model declaring an associationsContext, so a type this
        // component associates itself is cleaned here.
        if (!($properties['associationsByModel'] ?? true)) {
            $this->removeAssociation($itemId, (string) $properties['context_associations']);
        }

        // A managed source: delete its translations and clean its queue rows.
        if (isset($this->capturedTranslations[$itemId])) {
            $translations = $this->capturedTranslations[$itemId];
            unset($this->capturedTranslations[$itemId]);

            // The translations were trashed with the source, so they can now be deleted.
            if ($translations !== []) {
                $this->deleteTranslations($translations, $properties);
            }

            $this->removeFromQueue($itemId, $contentType);

            return;
        }

        // One of our translation drafts: clear its now-stale per-language queue cell.
        if (isset($this->capturedCells[$itemId])) {
            $cell = $this->capturedCells[$itemId];
            unset($this->capturedCells[$itemId]);

            $this->clearQueueCell($cell['queueId'], $cell['language']);
        }
    }

    /**
     * Remove a deleted item's association row, for a content type whose associations this component
     * writes rather than the item's own model.
     *
     * An association needs two members to mean anything, so when removing this row would leave fewer
     * the rest of the group goes with it, as core does for the types its models associate.
     *
     * @param   integer  $itemId   The deleted item id.
     * @param   string   $context  The #__associations context for the content type.
     *
     * @return  void
     *
     * @since   1.0.0
     */
    private function removeAssociation(int $itemId, string $context): void
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('key'))
            ->from($db->quoteName('#__associations'))
            ->where($db->quoteName('context') . ' = :context')
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':context', $context, ParameterType::STRING)
            ->bind(':id', $itemId, ParameterType::INTEGER);
        $db->setQuery($query);

        $key = $db->loadResult();

        if ($key === null) {
            return;
        }

        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__associations'))
            ->where($db->quoteName('context') . ' = :context')
            ->where($db->quoteName('key') . ' = :key')
            ->bind(':context', $context, ParameterType::STRING)
            ->bind(':key', $key, ParameterType::STRING);
        $db->setQuery($query);

        $members = (int) $db->loadResult();

        $query = $db->getQuery(true)
            ->delete($db->quoteName('#__associations'))
            ->where($db->quoteName('context') . ' = :context')
            ->where($db->quoteName('key') . ' = :key')
            ->bind(':context', $context, ParameterType::STRING)
            ->bind(':key', $key, ParameterType::STRING);

        if ($members > 2) {
            $query->where($db->quoteName('id') . ' = :id')
                ->bind(':id', $itemId, ParameterType::INTEGER);
        }

        $db->setQuery($query);
        $db->execute();
    }

    /**
     * The component's configured source language.
     *
     * @return  string
     *
     * @since   0.3.0
     */
    private function getSourceLanguage(): string
    {
        return (string) ComponentHelper::getParams('com_translations')->get('source_language', 'en-GB');
    }

    /**
     * The content type's translation properties from the map, or null when the type is not managed.
     *
     * @param   string  $contentType  The content type key from the event.
     *
     * @return  array|null
     *
     * @since   0.4.0
     */
    private function managedProperties(string $contentType): ?array
    {
        return \in_array($contentType, ContentTypesHelper::getContentTypes(), true)
            ? ContentTypesHelper::getProperties($contentType)
            : null;
    }

    /**
     * Whether an item falls in the part of its content type this component translates.
     *
     * A category is shared by every extension that uses categories, so only the extension the map
     * names is ours. A menu item is associable on the site client alone, so an administrator one is
     * never translated.
     *
     * @param   object  $data        The form data.
     * @param   array   $properties  The content type's properties.
     *
     * @return  boolean
     *
     * @since   0.9.0
     */
    private function isManagedItem(object $data, array $properties): bool
    {
        if (
            isset($properties['limitToExtension'])
            && (string) ($data->extension ?? '') !== $properties['limitToExtension']
        ) {
            return false;
        }

        if (
            isset($properties['limitToClient'])
            && (int) ($data->client_id ?? 0) !== (int) $properties['limitToClient']
        ) {
            return false;
        }

        return true;
    }

    /**
     * Trash a managed source's translations.
     *
     * @param   integer  $sourceId     The source item id.
     * @param   string   $contentType  The content type key.
     * @param   array    $properties   The content type's properties.
     *
     * @return  void
     *
     * @since   0.4.0
     */
    private function cascadeTrash(int $sourceId, string $contentType, array $properties): void
    {
        // Only sources this component manages cascade.
        if ($this->queueId($sourceId, $contentType) === null) {
            return;
        }

        $translations = $this->translationGroupIds($sourceId, (string) $properties['context_associations']);

        if ($translations !== []) {
            $this->trashTranslations($translations, $properties);
        }
    }

    /**
     * Whether the item is currently flagged "no need for translation".
     *
     * @param   integer  $itemId       The source item id.
     * @param   string   $contentType  The content type key.
     *
     * @return  boolean
     *
     * @since   0.3.0
     */
    private function isFlagged(int $itemId, string $contentType): bool
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('do_not_translate'))
            ->from($db->quoteName('#__translations_queue'))
            ->where($db->quoteName('content_type') . ' = :contentType')
            ->where($db->quoteName('content_id') . ' = :contentId')
            ->bind(':contentType', $contentType, ParameterType::STRING)
            ->bind(':contentId', $itemId, ParameterType::INTEGER);
        $db->setQuery($query);

        return (bool) $db->loadResult();
    }

    /**
     * Store the flag on the item's queue row, creating the row only to record an opt-out.
     *
     * @param   integer  $itemId          The source item id.
     * @param   string   $contentType     The content type key.
     * @param   integer  $doNotTranslate  1 to opt out of translation, 0 to allow it.
     *
     * @return  void
     *
     * @since   0.3.0
     */
    private function storeFlag(int $itemId, string $contentType, int $doNotTranslate): void
    {
        $db      = $this->getDatabase();
        $queueId = $this->queueId($itemId, $contentType);

        if ($queueId !== null) {
            $row = (object) [
                'id'               => $queueId,
                'do_not_translate' => $doNotTranslate,
            ];
            $db->updateObject('#__translations_queue', $row, 'id');

            return;
        }

        // No row yet: create one only to record an opt-out, never just to store the default.
        if ($doNotTranslate === 0) {
            return;
        }

        $row = (object) [
            'content_type'     => $contentType,
            'content_id'       => $itemId,
            'do_not_translate' => 1,
        ];
        $db->insertObject('#__translations_queue', $row);
    }

    /**
     * A source item's queue row id, or null when the item is not in the queue.
     *
     * @param   integer  $sourceId     The source item id.
     * @param   string   $contentType  The content type key.
     *
     * @return  integer|null
     *
     * @since   0.4.0
     */
    private function queueId(int $sourceId, string $contentType): ?int
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__translations_queue'))
            ->where($db->quoteName('content_type') . ' = :contentType')
            ->where($db->quoteName('content_id') . ' = :contentId')
            ->bind(':contentType', $contentType, ParameterType::STRING)
            ->bind(':contentId', $sourceId, ParameterType::INTEGER);
        $db->setQuery($query);

        $queueId = $db->loadResult();

        return $queueId === null ? null : (int) $queueId;
    }

    /**
     * The ids of a source item's translations: its association group, minus itself.
     *
     * @param   integer  $sourceId  The source item id.
     * @param   string   $context   The #__associations context for the content type.
     *
     * @return  int[]
     *
     * @since   0.4.0
     */
    private function translationGroupIds(int $sourceId, string $context): array
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('groupAssociation.id'))
            ->from($db->quoteName('#__associations', 'sourceAssociation'))
            ->join(
                'INNER',
                $db->quoteName('#__associations', 'groupAssociation'),
                $db->quoteName('groupAssociation.key') . ' = ' . $db->quoteName('sourceAssociation.key')
            )
            ->where($db->quoteName('sourceAssociation.context') . ' = :context')
            ->where($db->quoteName('groupAssociation.context') . ' = :groupContext')
            ->where($db->quoteName('sourceAssociation.id') . ' = :sourceId')
            ->bind(':context', $context, ParameterType::STRING)
            ->bind(':groupContext', $context, ParameterType::STRING)
            ->bind(':sourceId', $sourceId, ParameterType::INTEGER);
        $db->setQuery($query);

        $ids = [];

        foreach ($db->loadColumn() as $id) {
            if ((int) $id !== $sourceId) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * The queue id of a translation draft's source, found through its association group.
     *
     * A translation has no queue row of its own; its source does. The draft and its source share an
     * #__associations key, and the group member that has a #__translations_queue row is the source.
     * Returns null when the item is not one of our translations (a plain multilingual item).
     *
     * @param   integer  $translationId  The translation draft's item id.
     * @param   string   $context        The #__associations context for the content type.
     * @param   string   $contentType    The content type key.
     *
     * @return  integer|null
     *
     * @since   0.4.0
     */
    private function sourceQueueIdForTranslation(int $translationId, string $context, string $contentType): ?int
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('queue.id'))
            ->from($db->quoteName('#__associations', 'translationAssociation'))
            ->join(
                'INNER',
                $db->quoteName('#__associations', 'sourceAssociation'),
                $db->quoteName('sourceAssociation.key') . ' = ' . $db->quoteName('translationAssociation.key')
            )
            ->join(
                'INNER',
                $db->quoteName('#__translations_queue', 'queue'),
                $db->quoteName('queue.content_id') . ' = ' . $db->quoteName('sourceAssociation.id')
                . ' AND ' . $db->quoteName('queue.content_type') . ' = :contentType'
            )
            ->where($db->quoteName('translationAssociation.id') . ' = :translationId')
            ->where($db->quoteName('translationAssociation.context') . ' = :context')
            ->where($db->quoteName('sourceAssociation.context') . ' = :groupContext')
            ->bind(':translationId', $translationId, ParameterType::INTEGER)
            ->bind(':context', $context, ParameterType::STRING)
            ->bind(':groupContext', $context, ParameterType::STRING)
            ->bind(':contentType', $contentType, ParameterType::STRING);
        $db->setQuery($query);

        $queueId = $db->loadResult();

        return $queueId === null ? null : (int) $queueId;
    }

    /**
     * Remove a single per-language state row so its queue cell reverts to "no translation yet".
     *
     * @param   integer  $queueId   The source's queue row id.
     * @param   string   $language  The translation's language code.
     *
     * @return  void
     *
     * @since   0.4.0
     */
    private function clearQueueCell(int $queueId, string $language): void
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->delete($db->quoteName('#__translations_queue_states'))
            ->where($db->quoteName('queue_id') . ' = :queueId')
            ->where($db->quoteName('target_language') . ' = :language')
            ->bind(':queueId', $queueId, ParameterType::INTEGER)
            ->bind(':language', $language, ParameterType::STRING);
        $db->setQuery($query);
        $db->execute();
    }

    /**
     * Keep the translations whose text the version just stored does not change.
     *
     * Joomla stores a version whenever a source is saved with any change, such as its state or the
     * target of a link. Only a change in the text to translate, or in what a translation copies from
     * its source, makes a translation out of date.
     * Each translation is compared against the version it was made from. Where nothing to translate
     * changed, it records the new version, so invalidateTranslations() passes it by. Where only the
     * targets of links changed, its own links to those targets are pointed at the new ones first,
     * in the translation's language. A translation whose version is no longer stored cannot be
     * compared, so it is left to go back to pending.
     *
     * @param   integer  $queueId      The source item's queue row id.
     * @param   string   $contentType  The content type key.
     * @param   integer  $sourceId     The source item id.
     * @param   integer  $versionId    The version just stored for the source.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function keepTranslationsOfUnchangedText(int $queueId, string $contentType, int $sourceId, int $versionId): void
    {
        $translatedStates = ['review', 'approved', 'published'];
        $noVersion        = 0;

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['id', 'target_language', 'source_version_id']))
            ->from($db->quoteName('#__translations_queue_states'))
            ->where($db->quoteName('queue_id') . ' = :queueId')
            ->whereIn($db->quoteName('translation_state'), $translatedStates, ParameterType::STRING)
            ->where($db->quoteName('source_version_id') . ' > :noVersion')
            ->where($db->quoteName('source_version_id') . ' < :versionId')
            ->bind(':queueId', $queueId, ParameterType::INTEGER)
            ->bind(':noVersion', $noVersion, ParameterType::INTEGER)
            ->bind(':versionId', $versionId, ParameterType::INTEGER);
        $cells = $db->setQuery($query)->loadObjectList();
        $new   = $cells === [] ? null : $this->versionData($versionId);

        if ($new === null) {
            return;
        }

        $properties         = ContentTypesHelper::getProperties($contentType);
        $translatableFields = (array) ($properties['translatableFields'] ?? []);
        $copiedFields       = array_values(array_unique(array_merge(
            (array) ($properties['draftCopyFields'] ?? []),
            array_keys((array) ($properties['associatedFields'] ?? [])),
            array_keys((array) ($properties['m2m_relation'] ?? []))
        )));
        $lookup             = new DatabaseLinkLookup($db);
        $translator         = new LinkTranslator($lookup);
        $texts              = new TranslatedTexts($db);
        $changes            = [];

        foreach ($cells as $cell) {
            $oldVersionId = (int) $cell->source_version_id;

            if (!isset($changes[$oldVersionId])) {
                $old                    = $this->versionData($oldVersionId);
                $changes[$oldVersionId] = $old === null
                    ? ['change' => SourceChange::TEXT, 'links' => []]
                    : SourceChange::between($old, $new, $translatableFields, $copiedFields);
            }

            $change   = $changes[$oldVersionId];
            $language = (string) $cell->target_language;

            if ($change['change'] === SourceChange::TEXT) {
                continue;
            }

            if ($change['change'] === SourceChange::LINKS) {
                $translationId = $lookup->translation($contentType, $sourceId, $language);

                if ($translationId === null) {
                    continue;
                }

                $texts->rewrite(
                    $contentType,
                    $translationId,
                    $language,
                    static fn (string $html): string => HtmlLinks::rewrite(
                        $html,
                        static fn (string $href): ?string => self::followLink($href, $change['links'], $translator, $language)
                    )
                );
            }

            $cellId = (int) $cell->id;
            $update = $db->getQuery(true)
                ->update($db->quoteName('#__translations_queue_states'))
                ->set($db->quoteName('source_version_id') . ' = :versionId')
                ->where($db->quoteName('id') . ' = :cellId')
                ->bind(':versionId', $versionId, ParameterType::INTEGER)
                ->bind(':cellId', $cellId, ParameterType::INTEGER);
            $db->setQuery($update)->execute();
        }
    }

    /**
     * The new target of a translation's link whose target changed in the source, or null.
     *
     * The translation holds the source's old link, or that link pointed at its own language. Either
     * becomes the source's new link, pointed at the translation's language where it can be.
     *
     * @param   string                 $href        A link in the translation.
     * @param   array<string, string>  $links       Each old link of the source with its new link.
     * @param   LinkTranslator         $translator  Points a link at a language's pages.
     * @param   string                 $language    The translation's language.
     *
     * @return  string|null
     *
     * @since   2.0.0
     */
    private static function followLink(string $href, array $links, LinkTranslator $translator, string $language): ?string
    {
        foreach ($links as $old => $new) {
            $old = (string) $old;

            if ($href === $old || $href === ($translator->translate($old, $language) ?? $old)) {
                return $translator->translate($new, $language) ?? $new;
            }
        }

        return null;
    }

    /**
     * The data of a stored version, or null when it is not stored (any more).
     *
     * @param   integer  $versionId  The version id.
     *
     * @return  array|null
     *
     * @since   2.0.0
     */
    private function versionData(int $versionId): ?array
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('version_data'))
            ->from($db->quoteName('#__history'))
            ->where($db->quoteName('version_id') . ' = :versionId')
            ->bind(':versionId', $versionId, ParameterType::INTEGER);
        $data = json_decode((string) $db->setQuery($query)->loadResult(), true);

        return \is_array($data) ? $data : null;
    }

    /**
     * Mark a source item's translations as needing re-translation.
     *
     * Each one starts again with a fresh set of attempts, because the item an earlier attempt failed
     * on has changed. For a versioned type only translations made from an older version go back to
     * pending. The version is compared as newer rather than different, because a version row is
     * also stored without a new version being added: for a version note, and for the keep forever
     * toggle, which carries the toggled row's id.
     *
     * @param   integer       $queueId    The source item's queue row id.
     * @param   integer|null  $versionId  The version just stored for the source, or null when the
     *                                    content type has no version history.
     *
     * @return  void
     *
     * @since   0.7.0
     */
    private function invalidateTranslations(int $queueId, ?int $versionId = null): void
    {
        $pendingState = 'pending';
        $lastError    = '';

        // A published translation is updated in place, so it stays on the site. Pending and failed
        // ones get a fresh set of attempts.
        $staleStates = ['pending', 'review', 'approved', 'published', 'failed'];

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__translations_queue_states'))
            ->set($db->quoteName('translation_state') . ' = :pending')
            ->set($db->quoteName('attempts') . ' = 0')
            ->set($db->quoteName('last_error') . ' = :lastError')
            ->where($db->quoteName('queue_id') . ' = :queueId')
            ->whereIn($db->quoteName('translation_state'), $staleStates, ParameterType::STRING)
            ->bind(':pending', $pendingState, ParameterType::STRING)
            ->bind(':lastError', $lastError, ParameterType::STRING)
            ->bind(':queueId', $queueId, ParameterType::INTEGER);

        // A type with no version history has nothing to compare, so every stale cell goes back.
        if ($versionId !== null) {
            $query->where($db->quoteName('source_version_id') . ' < :versionId')
                ->bind(':versionId', $versionId, ParameterType::INTEGER);
        }

        $db->setQuery($query);
        $db->execute();
    }

    /**
     * Send a source menu item's translations back to pending when its title changed during the save.
     *
     * @param   integer  $itemId  The menu item id.
     *
     * @return  void
     *
     * @since   0.9.0
     */
    private function invalidateRenamedMenuItem(int $itemId): void
    {
        if (!isset($this->capturedTitleChanges[$itemId])) {
            return;
        }

        $queueId = $this->capturedTitleChanges[$itemId];
        unset($this->capturedTitleChanges[$itemId]);

        // Never let a failure here break the save this is running inside.
        try {
            $this->invalidateTranslations($queueId);
        } catch (\Throwable $e) {
            Log::add(
                \sprintf('Could not invalidate translations of menu item %d: %s', $itemId, $e->getMessage()),
                Log::WARNING,
                'translations'
            );
        }
    }

    /**
     * Note a source item whose children's order setting is about to change.
     *
     * @param   object                $item        The item, bound with the submitted data.
     * @param   array<string, mixed>  $properties  The content type's properties from the map.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function captureOrderChange(object $item, array $properties): void
    {
        $column = (string) ($properties['childrenOrder'] ?? '');

        if ($column === '') {
            return;
        }

        $itemId = (int) $item->id;
        $stored = $this->storedColumn($itemId, (string) ($properties['table'] ?? ''), $column);

        if (SiblingOrder::fromParams($stored) !== SiblingOrder::fromParams((string) ($item->$column ?? ''))) {
            $this->capturedReorders[$itemId] = ['parent' => $itemId, 'language' => null];
        }
    }

    /**
     * Note a translation whose title is about to change, when its source's parent sorts by title.
     *
     * A translator's corrected title, or one changed by hand, puts the translation in another place
     * in the alphabet. Under a parent that keeps the source's order its place does not depend on its
     * title, and one moved by hand stays where it was put.
     *
     * @param   object                $item         The item, bound with the submitted data.
     * @param   string                $contentType  The content type key.
     * @param   array<string, mixed>  $properties   The content type's properties from the map.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function captureRetitledTranslation(object $item, string $contentType, array $properties): void
    {
        $column = (string) ($properties['childrenOrder'] ?? '');
        $table  = (string) ($properties['table'] ?? '');
        $itemId = (int) $item->id;

        if ($column === '' || $this->storedTitle($itemId, $table) === (string) $item->title) {
            return;
        }

        $queueId = $this->sourceQueueIdForTranslation($itemId, (string) ($properties['context_associations'] ?? ''), $contentType);

        if ($queueId === null) {
            return;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('source.parent_id'))
            ->from($db->quoteName('#__translations_queue', 'queue'))
            ->join('INNER', $db->quoteName($table, 'source'), $db->quoteName('source.id') . ' = ' . $db->quoteName('queue.content_id'))
            ->where($db->quoteName('queue.id') . ' = :queueId')
            ->bind(':queueId', $queueId, ParameterType::INTEGER);
        $sourceParent = (int) $db->setQuery($query)->loadResult();

        if ($sourceParent > 0 && SiblingOrder::fromParams($this->storedColumn($sourceParent, $table, $column)) !== null) {
            $this->capturedReorders[$itemId] = ['parent' => $sourceParent, 'language' => (string) $item->language];
        }
    }

    /**
     * Put the translations of a parent's children in order, as noted before the save.
     *
     * The menu item model rebuilds the tree from the saved item once this event is done, from the
     * place in the tree its table object still holds. Moving items here changes that place, so the
     * table object is brought up to date afterwards; otherwise the rebuild puts the saved item back
     * where it was and leaves two items in one place.
     *
     * @param   object  $item         The saved item: the managing model's table object.
     * @param   string  $contentType  The content type key.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function arrangeCapturedChildren(object $item, string $contentType): void
    {
        $itemId = (int) $item->id;

        if (!isset($this->capturedReorders[$itemId])) {
            return;
        }

        ['parent' => $parent, 'language' => $language] = $this->capturedReorders[$itemId];
        unset($this->capturedReorders[$itemId]);

        // Never let a failure here break the save this is running inside.
        try {
            $application = $this->getApplication();
            $component   = $application?->bootComponent('com_translations');

            if (!$component instanceof MVCFactoryServiceInterface) {
                return;
            }

            $model = $component->getMVCFactory()->createModel('Translation', 'Administrator', ['ignore_request' => true]);

            if (!$model instanceof TranslationModel) {
                return;
            }

            $properties = (array) ContentTypesHelper::getProperties($contentType);
            $languages  = $language !== null ? [$language] : $this->languagesOf(
                $this->translationGroupIds($parent, (string) ($properties['context_associations'] ?? '')),
                (string) ($properties['table'] ?? '')
            );

            foreach ($languages as $targetLanguage) {
                $model->arrangeTranslatedChildren($parent, $contentType, $targetLanguage, $application);
            }

            if ($item instanceof Nested) {
                $item->load($itemId);
            }
        } catch (\Throwable $e) {
            Log::add(
                \sprintf('Could not order the translated children of menu item %d: %s', $parent, $e->getMessage()),
                Log::WARNING,
                'translations'
            );
        }
    }

    /**
     * The languages of some items.
     *
     * @param   int[]   $ids    The items.
     * @param   string  $table  Their table.
     *
     * @return  string[]
     *
     * @since   2.0.0
     */
    private function languagesOf(array $ids, string $table): array
    {
        if ($ids === []) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('DISTINCT ' . $db->quoteName('language'))
            ->from($db->quoteName($table))
            ->whereIn($db->quoteName('id'), $ids);

        return $db->setQuery($query)->loadColumn();
    }

    /**
     * A column's value as an item has it in the database.
     *
     * @param   integer  $itemId  The item.
     * @param   string   $table   Its table.
     * @param   string   $column  The column.
     *
     * @return  string
     *
     * @since   2.0.0
     */
    private function storedColumn(int $itemId, string $table, string $column): string
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName($column))
            ->from($db->quoteName($table))
            ->where($db->quoteName('id') . ' = :itemId')
            ->bind(':itemId', $itemId, ParameterType::INTEGER);

        return (string) $db->setQuery($query)->loadResult();
    }

    /**
     * The title a source item currently has in the database.
     *
     * @param   integer  $itemId  The source item id.
     * @param   string   $table   The content type's table.
     *
     * @return  string
     *
     * @since   0.9.0
     */
    private function storedTitle(int $itemId, string $table): string
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('title'))
            ->from($db->quoteName($table))
            ->where($db->quoteName('id') . ' = :itemId')
            ->bind(':itemId', $itemId, ParameterType::INTEGER);
        $db->setQuery($query);

        return (string) $db->loadResult();
    }

    /**
     * Trash the given items through the managing component's model.
     *
     * @param   int[]  $ids         The item ids.
     * @param   array  $properties  The content type's properties.
     *
     * @return  void
     *
     * @since   0.4.0
     */
    private function trashTranslations(array $ids, array $properties): void
    {
        // publish() takes the ids by reference; -2 is the trashed state.
        $pks = $ids;
        $this->model($properties)->publish($pks, -2);
    }

    /**
     * Delete the given items through the managing component's model.
     *
     * @param   int[]  $ids         The item ids.
     * @param   array  $properties  The content type's properties.
     *
     * @return  void
     *
     * @since   0.4.0
     */
    private function deleteTranslations(array $ids, array $properties): void
    {
        $model = $this->model($properties);

        // One at a time: delete() stops at the first item it refuses, such as one that was taken out
        // of the trash, and would leave the others behind without their source. The refused one
        // goes to the trash, so it does not stay on the site without its source.
        foreach ($ids as $id) {
            $pks = [$id];

            if (!$model->delete($pks)) {
                $this->trashTranslations([$id], $properties);
            }
        }
    }

    /**
     * Boot the managing component and create its admin model.
     *
     * @param   array  $properties  The content type's properties.
     *
     * @return  AdminModel
     *
     * @since   0.4.0
     */
    private function model(array $properties): AdminModel
    {
        /** @var CMSApplicationInterface $application */
        $application = $this->getApplication();

        /** @var ComponentInterface&MVCFactoryServiceInterface $component */
        $component = $application->bootComponent((string) $properties['component']);

        /** @var AdminModel $model */
        $model = $component->getMVCFactory()->createModel((string) $properties['model'], 'Administrator', ['ignore_request' => true]);

        return $model;
    }

    /**
     * Remove a source's queue row and its per-language state rows.
     *
     * @param   integer  $sourceId     The source item id.
     * @param   string   $contentType  The content type key.
     *
     * @return  void
     *
     * @since   0.4.0
     */
    private function removeFromQueue(int $sourceId, string $contentType): void
    {
        $queueId = $this->queueId($sourceId, $contentType);

        if ($queueId === null) {
            return;
        }

        $db = $this->getDatabase();

        // The state rows have no delete cascade, so remove them before the queue row.
        $query = $db->getQuery(true)
            ->delete($db->quoteName('#__translations_queue_states'))
            ->where($db->quoteName('queue_id') . ' = :queueId')
            ->bind(':queueId', $queueId, ParameterType::INTEGER);
        $db->setQuery($query);
        $db->execute();

        $query = $db->getQuery(true)
            ->delete($db->quoteName('#__translations_queue'))
            ->where($db->quoteName('id') . ' = :queueId')
            ->bind(':queueId', $queueId, ParameterType::INTEGER);
        $db->setQuery($query);
        $db->execute();
    }
}
