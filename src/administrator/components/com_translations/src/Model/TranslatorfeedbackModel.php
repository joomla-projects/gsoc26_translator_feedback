<?php

/**
 * @package     Joomla.Administrator
 * @subpackage  com_translations
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Component\Translations\Administrator\Model;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Event\CustomFields\PrepareDomEvent;
use Joomla\CMS\Extension\ComponentInterface;
use Joomla\CMS\Factory;

use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Factory\MVCFactoryServiceInterface;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\MVC\Model\FormModel;
use Joomla\Component\Fields\Administrator\Helper\FieldsHelper;
use Joomla\Component\Translations\Administrator\Helper\ContentTypesHelper;
use Joomla\Component\Translations\Administrator\Helper\SourceState;
use Joomla\Component\Translations\Administrator\Helper\TranslatableValuesHelper;
use Joomla\Database\ParameterType;
use Joomla\Event\DispatcherInterface;
use Joomla\Registry\Registry;

/**
 * Side-by-side translation feedback model.
 *
 * Loads one source item and its translation in a single target language for
 * display, for any content type listed in the content type map. The queue tables
 * store no pointer to the draft, so the translation is resolved from the source
 * through Joomla associations.
 *
 * @since  0.2.0
 */
class TranslatorfeedbackModel extends FormModel
{
    /**
     * The state of a translation waiting for the translator.
     *
     * @var    string
     * @since  0.7.0
     */
    private const STATE_REVIEW = 'review';

    /**
     * The state of a translation the translator has finished.
     *
     * @var    string
     * @since  0.7.0
     */
    private const STATE_APPROVED = 'approved';

    /**
     * The state of a translation that is live.
     *
     * @var    string
     * @since  0.7.0
     */
    private const STATE_PUBLISHED = 'published';

    /**
     * Cached source + translation pair (see getItem()).
     *
     * @var    object|null
     * @since  0.2.0
     */
    private $item;

    /**
     * Read the request state: which source item, which content type, which target language.
     *
     * @return  void
     *
     * @since   0.2.0
     */
    protected function populateState()
    {
        $input = Factory::getApplication()->getInput(); // No DI: models are not application aware.

        $this->setState('content_id', $input->getInt('id'));
        $this->setState('content_type', $input->getCmd('contentType', 'com_content.article'));
        $this->setState('target_language', $input->getCmd('target'));
    }

    /**
     * Load the translation feedback form for the current content type.
     *
     * Each content type has its own form (translatorfeedback_<type>.xml) listing
     * the fields that type can translate, so the form name carries the type key.
     *
     * @param   array    $data      Data for the form.
     * @param   boolean  $loadData  True to load the form's own data.
     *
     * @return  Form  The form object.
     *
     * @since   0.2.0
     */
    public function getForm($data = [], $loadData = true)
    {
        $source = 'translatorfeedback_' . $this->contentTypeKey();

        // 'jform' namespaces the fields, load_data triggers loadFormData() below.
        $form = $this->loadForm('com_translations.' . $source, $source, ['control' => 'jform', 'load_data' => $loadData]);

        // Custom fields vary per item, so inject the draft's translatable ones into the form at prepare time.
        $item = $this->getItem();

        if ($item->translation_item !== null) {
            $this->injectCustomFields($form, $item->translation_item, ContentTypesHelper::getProperties($item->content_type));
        }

        return $form;
    }

    /**
     * Inject the draft's translatable custom fields into the feedback form.
     *
     * Custom fields are not declared in the static form because they vary per item, so they are
     * built at prepare time the way core's Fields tab does (FieldsHelper::prepareForm): each field
     * type plugin turns its field into a <field> node through onCustomFieldsPrepareDom, the nodes
     * are merged into the form, and each is set to the draft's stored value. Only the translatable
     * types are added, so a translator edits just the fields they can correct.
     *
     * @param   Form   $form        The feedback form.
     * @param   array  $draftItem   The translation draft's column values.
     * @param   array  $properties  The content type's properties from the map.
     *
     * @return  void
     *
     * @since   0.4.0
     */
    private function injectCustomFields(Form $form, array $draftItem, array $properties): void
    {
        $context = (string) ($properties['context_custom_fields'] ?? '');

        if ($context === '') {
            return;
        }

        // Keep only the fields a translator can correct.
        $fields = [];

        foreach (FieldsHelper::getFields($context, $draftItem) as $field) {
            if (\in_array($field->type, TranslatableValuesHelper::TRANSLATABLE_FIELD_TYPES, true)) {
                $fields[] = $field;
            }
        }

        if ($fields === []) {
            return;
        }

        // Build the custom field form the way FieldsHelper::prepareForm() does.
        $xml        = new \DOMDocument('1.0', 'UTF-8');
        $fieldsNode = $xml->appendChild(new \DOMElement('form'))->appendChild(new \DOMElement('fields'));
        $fieldsNode->setAttribute('name', 'com_fields');

        // The field type plugins are registered on the global dispatcher (the getFields read above imports them
        // there), so the nodes are built by dispatching on it; the model's own dispatcher would not reach them.
        /** @var DispatcherInterface $dispatcher */
        $dispatcher = Factory::getContainer()->get(DispatcherInterface::class);

        foreach ($fields as $field) {
            $dispatcher->dispatch('onCustomFieldsPrepareDom', new PrepareDomEvent('onCustomFieldsPrepareDom', [
                'subject'  => $field,
                'fieldset' => $fieldsNode,
                'form'     => $form,
            ]));
        }

        $form->load((string) $xml->saveXML());

        // Set each field to the draft's value and size it to match its read-only source pane.
        foreach ($fields as $field) {
            if ($field->rawvalue !== null) {
                $form->setValue($field->name, 'com_fields', $field->rawvalue);
            }

            // A custom textarea carries its own row count; match it to the declared textareas (the editor keeps its natural height).
            if ($field->type === 'textarea') {
                $form->setFieldAttribute($field->name, 'rows', '3', 'com_fields');
            }
        }
    }

    /**
     * Bind the translation item into the form fields.
     *
     * @return  array  The form data (empty when there is no translation yet).
     *
     * @since   0.2.0
     */
    protected function loadFormData()
    {
        $item = $this->getItem();

        if ($item->translation_item === null) {
            return [];
        }

        $values = TranslatableValuesHelper::flattenFields($item->translation_item, $item->translatable_fields);
        $data   = [];

        foreach ($values as $field => $value) {
            $data['translation_' . $field] = $value;
        }

        return $data;
    }

    /**
     * Save the edited translation into its draft item.
     *
     * The write is delegated to the type's managing component so the normal workflow
     * and versioning run; only the translatable fields are overwritten on the existing
     * draft. The translation is resolved (via associations) by getItem(). Saving is a
     * checkpoint the translator can return to, so it records no feedback; the corrections
     * are paired against the machine draft on approval.
     *
     * @param   array                    $data         Submitted form values, keyed translation_<field> plus a com_fields array.
     * @param   CMSApplicationInterface  $application  The application, used to boot the component.
     *
     * @return  boolean  True on success.
     *
     * @since   0.2.0
     */
    public function save(array $data, CMSApplicationInterface $application): bool
    {
        $item = $this->getItem();

        if ($item->translation_item === null) {
            throw new \RuntimeException(Text::_('COM_TRANSLATIONS_TRANSLATOR_FEEDBACK_NO_TRANSLATION'));
        }

        // Refuse to overwrite a draft another user has checked out; the editor is never opened for them, but a crafted post must not slip through.
        if (!$item->editable) {
            throw new \RuntimeException(Text::_('COM_TRANSLATIONS_TRANSLATOR_FEEDBACK_LOCKED'));
        }

        $properties         = ContentTypesHelper::getProperties($item->content_type);
        $translatableFields = (array) ($properties['translatableFields'] ?? []);
        $translationId      = (int) $item->translation_item['id'];

        // Reuse the type's admin model - its save() runs the workflow + versioning for us.
        $model = $this->draftModel($application, $properties);

        // Reload the raw row - plain column values, avoiding the computed objects getItem() adds (e.g. tags).
        $row = $this->loadItem($translationId, (string) ($properties['table'] ?? ''));

        if ($row === null) {
            throw new \RuntimeException(Text::_('COM_TRANSLATIONS_TRANSLATOR_FEEDBACK_NO_TRANSLATION'));
        }

        // Overwrite each translated field; anything not submitted keeps the row's current value.
        $row = $this->applyTranslation($row, $translatableFields, $data);

        // Custom fields are stored apart from the columns, so hand them to the managing model separately.
        $submittedCustomFields = (array) ($data['com_fields'] ?? []);

        if ($submittedCustomFields !== []) {
            $row['com_fields'] = $submittedCustomFields;
        }

        // com_content's edit form works on a single combined body; keep it consistent with the two columns.
        if (\array_key_exists('introtext', $row) || \array_key_exists('fulltext', $row)) {
            $introtext = (string) ($row['introtext'] ?? '');
            $fulltext  = (string) ($row['fulltext'] ?? '');

            $row['articletext'] = trim($fulltext) !== ''
                ? $introtext . '<hr id="system-readmore">' . $fulltext
                : $introtext;
        }

        // A model that writes associations rebuilds the group from the data it is given, and com_menus
        // deletes the group when the data carries none, so hand it the group the draft belongs to.
        if ((bool) ($properties['associationsByModel'] ?? true)) {
            $row['associations'] = $this->getAssociationGroup(
                (int) $item->content_id,
                (string) ($properties['context_associations'] ?? ''),
                (string) ($properties['table'] ?? '')
            );
        }

        // A tagged item has its tags replaced from the data the model is given, and removed altogether
        // when the data carries none, so hand it the tags the draft already holds.
        foreach (array_keys((array) ($properties['m2m_relation'] ?? [])) as $dataKey) {
            $row[$dataKey] = $this->getTagIds(
                (string) ($properties['context_tags'] ?? $item->content_type),
                $translationId
            );
        }

        return (bool) $model->save($row);
    }

    /**
     * Save the translation and mark it as approved.
     *
     * Approval is the translator's signal that the translation is finished: the corrections
     * are paired against the machine draft as feedback, and the item keeps the published state
     * it has, for whoever publishes it.
     *
     * @param   array                    $data         Submitted form values, keyed translation_<field> plus a com_fields array.
     * @param   CMSApplicationInterface  $application  The application, used to boot the component.
     *
     * @return  boolean  True on success.
     *
     * @since   0.7.0
     */
    public function approve(array $data, CMSApplicationInterface $application): bool
    {
        if (!$this->save($data, $application)) {
            return false;
        }

        $this->captureFeedback();

        // Published from here is further than approved, and approving it again takes nothing off the site.
        if (!$this->isInState(self::STATE_PUBLISHED)) {
            $this->setTranslationState(self::STATE_APPROVED);
        }

        return true;
    }

    /**
     * Save the translation, mark it as approved and publish it.
     *
     * @param   array                    $data         Submitted form values, keyed translation_<field> plus a com_fields array.
     * @param   CMSApplicationInterface  $application  The application, used to boot the component.
     *
     * @return  boolean  True on success.
     *
     * @throws  \RuntimeException  If the managing component refuses to publish the draft.
     *
     * @since   0.7.0
     */
    public function approveAndPublish(array $data, CMSApplicationInterface $application): bool
    {
        if (!$this->save($data, $application)) {
            return false;
        }

        // Publish first, so a refusal leaves no feedback behind for a retry to record twice.
        if ($this->publishDraft($application)) {
            $application->enqueueMessage(Text::_('COM_TRANSLATIONS_TRANSLATOR_FEEDBACK_HELD_BY_SOURCE'), 'notice');
        }
        $this->captureFeedback();
        $this->setTranslationState(self::STATE_PUBLISHED);

        return true;
    }

    /**
     * Save the translation and take it off the site.
     *
     * A translation that was published from here goes back to approved: its review is still done, and
     * it can be published again. In any other state it stays where it is in its review, and no
     * feedback is recorded. It is not held by its source, so publishing the source does not bring it back.
     *
     * @param   array                    $data         Submitted form values, keyed translation_<field> plus a com_fields array.
     * @param   CMSApplicationInterface  $application  The application, used to boot the component.
     *
     * @return  boolean  True on success.
     *
     * @throws  \RuntimeException  If it is not published, is a home page, or the managing component refuses.
     *
     * @since   4.2.0
     */
    public function unpublish(array $data, CMSApplicationInterface $application): bool
    {
        if (!$this->canUnpublish()) {
            throw new \RuntimeException(Text::_('COM_TRANSLATIONS_TRANSLATOR_FEEDBACK_UNPUBLISH_ERROR'));
        }

        if (!$this->save($data, $application)) {
            return false;
        }

        $this->changeDraftState($application, SourceState::UNPUBLISHED, 'COM_TRANSLATIONS_TRANSLATOR_FEEDBACK_UNPUBLISH_ERROR');

        $item = $this->getItem();
        $this->setHeldBySource((int) $item->content_id, (string) $item->content_type, (string) $item->target_language, false);

        if ($this->isInState(self::STATE_PUBLISHED)) {
            $this->setTranslationState(self::STATE_APPROVED);
        }

        return true;
    }

    /**
     * Whether the translation is in a state of the queue.
     *
     * @param   string  $translationState  The state.
     *
     * @return  boolean
     *
     * @since   4.2.0
     */
    private function isInState(string $translationState): bool
    {
        $item    = $this->getItem();
        $queueId = $this->getQueueId((int) $item->content_id, $item->content_type);

        if ($queueId === null) {
            return false;
        }

        return (string) ($this->translationState($queueId, (string) $item->target_language)['translation_state'] ?? '') === $translationState;
    }

    /**
     * Whether the translation can be taken off the site: it is published, and it is not the home
     * page of its language. Joomla unpublishes that one too, and the whole language goes with it.
     *
     * @return  boolean
     *
     * @since   4.2.0
     */
    public function canUnpublish(): bool
    {
        $item = $this->getItem();

        if ($item->translation_item === null) {
            return false;
        }

        $properties = ContentTypesHelper::getProperties($item->content_type);
        $row        = $this->loadItem((int) $item->translation_item['id'], (string) ($properties['table'] ?? ''));

        return (int) ($row[(string) ($properties['stateField'] ?? '')] ?? SourceState::UNPUBLISHED) === SourceState::PUBLISHED
            && (int) ($row['home'] ?? 0) === 0;
    }

    /**
     * Store the translator's corrections as feedback, one preference pair per changed field.
     *
     * The machine draft recorded when the translation was produced is paired against the draft
     * as it now stands. Only a translation still in review carries corrections, so approving and
     * then publishing does not pair them a second time; a translation the install backfill
     * restored has no recorded machine draft and is skipped.
     *
     * @return  void
     *
     * @since   0.7.0
     */
    private function captureFeedback(): void
    {
        $item    = $this->getItem();
        $queueId = $this->getQueueId((int) $item->content_id, $item->content_type);

        if ($queueId === null) {
            // The translation feedback view is only reachable from a queue row, so a missing one is unexpected.
            Log::add(
                sprintf('No queue row for content id %d; the corrections were not recorded.', (int) $item->content_id),
                Log::WARNING,
                'translations'
            );

            return;
        }

        $targetLanguage = (string) $item->target_language;
        $state          = $this->translationState($queueId, $targetLanguage);

        if ($state === null || (string) $state['translation_state'] !== self::STATE_REVIEW) {
            return;
        }

        $machineDraft = (array) json_decode((string) $state['machine_draft'], true);

        if ($machineDraft === []) {
            return;
        }

        $properties = ContentTypesHelper::getProperties($item->content_type);
        $row        = $this->loadItem((int) $item->translation_item['id'], (string) ($properties['table'] ?? ''));

        if ($row === null) {
            return;
        }

        $humanCorrection = TranslatableValuesHelper::flattenFields($row, (array) $item->translatable_fields);

        foreach (TranslatableValuesHelper::collectCustomFields($row, $properties) as $name => $customField) {
            $humanCorrection[TranslatableValuesHelper::CUSTOM_FIELD_PREFIX . $name] = $customField['value'];
        }

        $this->recordFeedback($queueId, $machineDraft, $humanCorrection);
    }

    /**
     * Publish the translation draft through its managing component.
     *
     * While the source is off the site the draft waits for it instead, held by the source, and goes
     * on the site when the source is published (see SourceState).
     *
     * @param   CMSApplicationInterface  $application  The application, used to boot the component.
     *
     * @return  boolean  True when the draft waits for its source instead of being published.
     *
     * @throws  \RuntimeException  If the managing component refuses to publish the draft.
     *
     * @since   0.7.0
     */
    private function publishDraft(CMSApplicationInterface $application): bool
    {
        $item       = $this->getItem();
        $properties = ContentTypesHelper::getProperties($item->content_type);
        $stateField = (string) ($properties['stateField'] ?? '');
        $source     = $this->loadItem((int) $item->content_id, (string) ($properties['table'] ?? ''));
        $target     = SourceState::forNewTranslation((int) ($source[$stateField] ?? SourceState::PUBLISHED), true);

        $this->changeDraftState($application, $target['state'], 'COM_TRANSLATIONS_TRANSLATOR_FEEDBACK_PUBLISH_ERROR');
        $this->setHeldBySource((int) $item->content_id, (string) $item->content_type, (string) $item->target_language, $target['held']);

        return $target['held'];
    }

    /**
     * Change the published state of the translation through its managing component.
     *
     * @param   CMSApplicationInterface  $application  The application, used to boot the component.
     * @param   integer                  $state        The state to give it.
     * @param   string                   $error        The language key of the message for a refusal.
     *
     * @return  void
     *
     * @throws  \RuntimeException  If the managing component refuses.
     *
     * @since   4.2.0
     */
    private function changeDraftState(CMSApplicationInterface $application, int $state, string $error): void
    {
        $item       = $this->getItem();
        $properties = ContentTypesHelper::getProperties($item->content_type);
        $model      = $this->draftModel($application, $properties);
        $ids        = [(int) $item->translation_item['id']];

        // com_categories builds its change of state event from the request rather than from the rows
        // it publishes, and the event rejects a null context, so publishing from here without the
        // extension leaves the item published and its state unrecorded. The request is put back after.
        $input             = $application->getInput();
        $isExtensionScoped = isset($properties['limitToExtension']);
        $originalExtension = $input->get('extension');

        if ($isExtensionScoped) {
            $input->set('extension', (string) ($item->translation_item['extension'] ?? ''));
        }

        try {
            // The managing component runs its own edit-state check, which can refuse a user this view allows.
            if (!$model->publish($ids, $state)) {
                throw new \RuntimeException(Text::_($error));
            }
        } finally {
            if ($isExtensionScoped) {
                $input->set('extension', $originalExtension);
            }
        }

        // com_menus passes over an item it does not unpublish, and still answers that all went well.
        if ($state === SourceState::UNPUBLISHED && $this->canUnpublish()) {
            throw new \RuntimeException(Text::_($error));
        }
    }

    /**
     * Record whether a translation waits for its source to be published.
     *
     * @param   integer  $contentId       The source item id.
     * @param   string   $contentType     The content type key.
     * @param   string   $targetLanguage  The translation's language code.
     * @param   boolean  $held            Whether the translation is held by its source.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function setHeldBySource(int $contentId, string $contentType, string $targetLanguage, bool $held): void
    {
        $queueId = $this->getQueueId($contentId, $contentType);

        if ($queueId === null) {
            return;
        }

        $value = $held ? 1 : 0;
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__translations_queue_states'))
            ->set($db->quoteName('held_by_source') . ' = :held')
            ->where($db->quoteName('queue_id') . ' = :queueId')
            ->where($db->quoteName('target_language') . ' = :targetLanguage')
            ->bind(':held', $value, ParameterType::INTEGER)
            ->bind(':queueId', $queueId, ParameterType::INTEGER)
            ->bind(':targetLanguage', $targetLanguage, ParameterType::STRING);
        $db->setQuery($query)->execute();
    }

    /**
     * Read a translation's queue state row.
     *
     * @param   integer  $queueId         The source item's queue row id.
     * @param   string   $targetLanguage  The target language code.
     *
     * @return  array|null  The translation_state and machine_draft, or null when no row exists.
     *
     * @since   0.7.0
     */
    private function translationState(int $queueId, string $targetLanguage): ?array
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['translation_state', 'machine_draft']))
            ->from($db->quoteName('#__translations_queue_states'))
            ->where($db->quoteName('queue_id') . ' = :queueId')
            ->where($db->quoteName('target_language') . ' = :targetLanguage')
            ->bind(':queueId', $queueId, ParameterType::INTEGER)
            ->bind(':targetLanguage', $targetLanguage, ParameterType::STRING);
        $db->setQuery($query);

        return $db->loadAssoc();
    }

    /**
     * Set a translation's state for the target language.
     *
     * @param   string  $translationState  The state to store.
     *
     * @return  void
     *
     * @since   0.7.0
     */
    private function setTranslationState(string $translationState): void
    {
        $item    = $this->getItem();
        $queueId = $this->getQueueId((int) $item->content_id, $item->content_type);

        if ($queueId === null) {
            return;
        }

        $targetLanguage = (string) $item->target_language;
        $db             = $this->getDatabase();
        $query          = $db->getQuery(true)
            ->update($db->quoteName('#__translations_queue_states'))
            ->set($db->quoteName('translation_state') . ' = :state')
            ->where($db->quoteName('queue_id') . ' = :queueId')
            ->where($db->quoteName('target_language') . ' = :targetLanguage')
            ->bind(':state', $translationState, ParameterType::STRING)
            ->bind(':queueId', $queueId, ParameterType::INTEGER)
            ->bind(':targetLanguage', $targetLanguage, ParameterType::STRING);
        $db->setQuery($query)->execute();
    }

    /**
     * Boot the managing component's admin model for the draft's content type.
     *
     * The type's own model is reused so its save/checkout/checkin run the normal
     * workflow and versioning. 'ignore_request' => true: we drive it with our own
     * data, so it must not read state from the current request.
     *
     * @param   CMSApplicationInterface  $application  The application, used to boot the component.
     * @param   array                    $properties   The content type's properties from the map.
     *
     * @return  AdminModel  The managing component's admin model.
     *
     * @since   0.4.0
     */
    private function draftModel(CMSApplicationInterface $application, array $properties): AdminModel
    {
        /** @var ComponentInterface&MVCFactoryServiceInterface $component */
        $component = $application->bootComponent((string) ($properties['component'] ?? ''));

        /** @var AdminModel $model */
        $model = $component->getMVCFactory()->createModel((string) ($properties['model'] ?? ''), 'Administrator', ['ignore_request' => true]);

        return $model;
    }

    /**
     * Check the translation draft out for the current user.
     *
     * Delegated to the managing model so the lock lands on the draft's own row. Returns
     * false when another user already holds it (the caller then blocks and returns to the
     * queue); a type whose table has no checkout columns simply reports success.
     *
     * @param   CMSApplicationInterface  $application  The application, used to boot the component.
     *
     * @return  boolean  True when the draft is held by (or free for) the current user.
     *
     * @since   0.4.0
     */
    public function checkoutDraft(CMSApplicationInterface $application): bool
    {
        $item = $this->getItem();

        if ($item->translation_item === null) {
            return true;
        }

        $model = $this->draftModel($application, ContentTypesHelper::getProperties($item->content_type));

        return (bool) $model->checkout((int) $item->translation_item['id']);
    }

    /**
     * Check the translation draft back in.
     *
     * Releases the lock when the editor is closed. The check-in is delegated to the managing
     * model, which permits it for the user holding the draft or a user with global check-in
     * rights and refuses it otherwise - the same permission model as core's edit forms.
     *
     * @param   CMSApplicationInterface  $application  The application, used to boot the component.
     *
     * @return  void
     *
     * @since   0.4.0
     */
    public function checkinDraft(CMSApplicationInterface $application): void
    {
        $item = $this->getItem();

        if ($item->translation_item === null) {
            return;
        }

        $model = $this->draftModel($application, ContentTypesHelper::getProperties($item->content_type));
        $model->checkin((int) $item->translation_item['id']);
    }

    /**
     * Find the queue row a piece of feedback belongs to.
     *
     * Feedback is anchored to the queue row for the source item (one row per
     * source item, keyed by content type + id). Returns null when there is no
     * queue row, since feedback cannot be anchored without one.
     *
     * @param   integer  $contentId    The source item id.
     * @param   string   $contentType  The content type key, e.g. 'com_content.article'.
     *
     * @return  integer|null  The queue row id, or null when none exists.
     *
     * @since   0.2.0
     */
    private function getQueueId(int $contentId, string $contentType): ?int
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__translations_queue'))
            ->where($db->quoteName('content_type') . ' = :contentType')
            ->where($db->quoteName('content_id') . ' = :contentId')
            ->bind(':contentType', $contentType, ParameterType::STRING)
            ->bind(':contentId', $contentId, ParameterType::INTEGER);
        $db->setQuery($query);

        $queueId = $db->loadResult();

        return $queueId !== null ? (int) $queueId : null;
    }

    /**
     * Store the translator's correction as feedback: one preference pair per changed field.
     *
     * Each row pairs like with like - the source text, the machine draft and the human
     * correction for the same field - so the distiller later has clean, coherent pairs.
     * A field whose correction matches the machine draft, apart from the whitespace around it,
     * is skipped (no change, nothing to learn), the same principle Joomla versioning uses.
     * status/created/context_tags/diff_data fall back to their table defaults; diff_data is
     * filled later by the diff feature.
     *
     * @param   integer  $queueId          The queue row this feedback belongs to.
     * @param   array    $machineDraft     Pre-edit field values keyed by field.
     * @param   array    $humanCorrection  Post-edit field values keyed by field.
     *
     * @return  void
     *
     * @since   0.2.0
     */
    private function recordFeedback(int $queueId, array $machineDraft, array $humanCorrection): void
    {
        $item           = $this->getItem();
        $sourceValues   = $item->source_values;
        $targetLanguage = (string) $item->target_language;
        $translatorId   = (int) $this->getCurrentUser()->id;
        $db             = $this->getDatabase();

        // The custom-field source values feed the same pairs, under the namespaced key save() used.
        foreach ((array) $item->source_custom_fields as $name => $customField) {
            $sourceValues[TranslatableValuesHelper::CUSTOM_FIELD_PREFIX . $name] = $customField['value'];
        }

        foreach ($machineDraft as $field => $machineValue) {
            // Only changed fields are worth learning from - an untouched field is not a correction.
            // An editor field returns its content without the whitespace around it, which is not a correction either.
            if (trim((string) ($humanCorrection[$field] ?? '')) === trim((string) $machineValue)) {
                continue;
            }

            $row = (object) [
                'queue_id'         => $queueId,
                'source_text'      => $sourceValues[$field] ?? '',
                'machine_draft'    => $machineValue,
                'human_correction' => $humanCorrection[$field] ?? '',
                'target_language'  => $targetLanguage,
                'translator_id'    => $translatorId,
            ];

            $db->insertObject('#__translations_feedback', $row);
        }
    }

    /**
     * Overwrite an item's translatable fields with the submitted translation.
     *
     * Mirrors flattenFields: a plain field takes its submitted value (falling back to the
     * row's current value), a JSON column's sub-fields are set in place so the other keys
     * (such as an image path) survive. Fields not present in the submission are left untouched.
     *
     * @param   array  $row                 The item's column values.
     * @param   array  $translatableFields  The content type's translatable field list.
     * @param   array  $data                Submitted form values, keyed translation_<field>.
     *
     * @return  array  The row with the translated fields applied.
     *
     * @since   0.4.0
     */
    private function applyTranslation(array $row, array $translatableFields, array $data): array
    {
        foreach ($translatableFields as $field) {
            if (\is_string($field)) {
                $row[$field] = $data['translation_' . $field] ?? ($row[$field] ?? '');

                continue;
            }

            if (!\is_array($field)) {
                continue;
            }

            foreach ($field as $jsonColumn => $subKeys) {
                $registry = new Registry($row[$jsonColumn] ?? '');

                foreach ((array) $subKeys as $subKey) {
                    $subKey = (string) $subKey;
                    $registry->set($subKey, $data['translation_' . $subKey] ?? $registry->get($subKey, ''));
                }

                $row[$jsonColumn] = $registry->toString();
            }
        }

        return $row;
    }

    /**
     * Get the source item and its target-language translation.
     *
     * @return  object  { content_id, content_type, target_language, source_language, source_item,
     *                    translation_item, source_values, source_custom_fields, translation_custom_fields,
     *                    translatable_fields, editable } - the items may be null; editable is false when
     *                    the draft is checked out by another user.
     *
     * @since   0.2.0
     */
    public function getItem()
    {
        if ($this->item !== null) {
            return $this->item;
        }

        $contentId      = (int) $this->getState('content_id');
        $contentType    = (string) $this->getState('content_type');
        $targetLanguage = (string) $this->getState('target_language');

        $properties         = ContentTypesHelper::getProperties($contentType);
        $table              = (string) ($properties['table'] ?? '');
        $context            = (string) ($properties['context_associations'] ?? '');
        $translatableFields = (array) ($properties['translatableFields'] ?? []);

        $sourceItem      = $this->loadItem($contentId, $table);
        $translationItem = null;

        // The queue tables hold no draft pointer, so resolve the translation from the
        // source item through its association group (keyed by language).
        if ($sourceItem !== null && $targetLanguage !== '' && $context !== '') {
            $group = $this->getAssociationGroup($contentId, $context, $table);

            if (isset($group[$targetLanguage])) {
                $translationItem = $this->loadItem((int) $group[$targetLanguage], $table);
            }
        }

        // A draft another user has checked out is blocked from opening; the row loaded above (SELECT *) carries the lock column.
        $currentUserId = (int) $this->getCurrentUser()->id;
        $checkedOut    = $translationItem !== null ? (int) ($translationItem['checked_out'] ?? 0) : 0;
        $editable      = $checkedOut === 0 || $checkedOut === $currentUserId;

        $this->item = (object) [
            'content_id'                => $contentId,
            'content_type'              => $contentType,
            'target_language'           => $targetLanguage,
            'source_language'           => $sourceItem !== null ? (string) ($sourceItem['language'] ?? '') : '',
            'source_item'               => $sourceItem,
            'translation_item'          => $translationItem,
            'source_values'             => $sourceItem !== null ? TranslatableValuesHelper::flattenFields($sourceItem, $translatableFields) : [],
            'source_custom_fields'      => $sourceItem !== null ? TranslatableValuesHelper::collectCustomFields($sourceItem, $properties) : [],
            'translation_custom_fields' => $translationItem !== null ? TranslatableValuesHelper::collectCustomFields($translationItem, $properties) : [],
            'translatable_fields'       => $translatableFields,
            'editable'                  => $editable,
        ];

        return $this->item;
    }

    /**
     * Load a single item's raw column values from its table.
     *
     * @param   integer  $id     The item id.
     * @param   string   $table  The content type's database table.
     *
     * @return  array|null  The item row, or null when not found.
     *
     * @since   0.2.0
     */
    private function loadItem(int $id, string $table): ?array
    {
        if ($id <= 0 || $table === '') {
            return null;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName($table))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $db->setQuery($query);

        return $db->loadAssoc() ?: null;
    }

    /**
     * Load the item ids of the source item's association group, keyed by language.
     *
     * Joomla keeps all language versions of an item in one association group under a
     * shared key. Returns an empty array when the item has no associations yet.
     *
     * @param   integer  $sourceItemId  The source item id.
     * @param   string   $context       The associations context, e.g. 'com_content.item'.
     * @param   string   $table         The content type's database table.
     *
     * @return  array  Item ids keyed by language code.
     *
     * @since   0.4.0
     */
    private function getAssociationGroup(int $sourceItemId, string $context, string $table): array
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['item.language', 'item.id']))
            ->from($db->quoteName('#__associations', 'sourceAssociation'))
            ->join(
                'INNER',
                $db->quoteName('#__associations', 'groupAssociation'),
                $db->quoteName('groupAssociation.key') . ' = ' . $db->quoteName('sourceAssociation.key')
            )
            ->join(
                'INNER',
                $db->quoteName($table, 'item'),
                $db->quoteName('item.id') . ' = ' . $db->quoteName('groupAssociation.id')
            )
            ->where($db->quoteName('sourceAssociation.context') . ' = :context')
            ->where($db->quoteName('groupAssociation.context') . ' = :groupContext')
            ->where($db->quoteName('sourceAssociation.id') . ' = :sourceId')
            ->bind(':context', $context, ParameterType::STRING)
            ->bind(':groupContext', $context, ParameterType::STRING)
            ->bind(':sourceId', $sourceItemId, ParameterType::INTEGER);
        $db->setQuery($query);

        return $db->loadAssocList('language', 'id');
    }

    /**
     * Load the tag ids attached to an item.
     *
     * Tags live in the content item tag map rather than on the item's own table, so they are
     * read separately.
     *
     * @param   string   $tagTypeAlias  The type alias the item's tags are stored under.
     * @param   integer  $itemId        The item id.
     *
     * @return  integer[]  The attached tag ids.
     *
     * @since   0.11.0
     */
    private function getTagIds(string $tagTypeAlias, int $itemId): array
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('tag_id'))
            ->from($db->quoteName('#__contentitem_tag_map'))
            ->where($db->quoteName('type_alias') . ' = :tagTypeAlias')
            ->where($db->quoteName('content_item_id') . ' = :itemId')
            ->bind(':tagTypeAlias', $tagTypeAlias, ParameterType::STRING)
            ->bind(':itemId', $itemId, ParameterType::INTEGER);
        $db->setQuery($query);

        return array_map('intval', $db->loadColumn());
    }

    /**
     * The content type's short key, used to name its feedback form.
     *
     * The map keys items by their full key (com_content.article); the form file is
     * named by the item part (translatorfeedback_article).
     *
     * @return  string  The key after the last dot, e.g. 'article'.
     *
     * @since   0.4.0
     */
    private function contentTypeKey(): string
    {
        $contentType = (string) $this->getState('content_type');
        $dot         = strrpos($contentType, '.');

        return $dot === false ? $contentType : substr($contentType, $dot + 1);
    }
}
