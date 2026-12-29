<?php

/**
 * @package     Joomla.Administrator
 * @subpackage  com_translations
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

defined('_JEXEC') or die;

/** @var \Joomla\Component\Translations\Administrator\View\Queue\HtmlView $this */

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

$listDirn  = $this->escape($this->state->get('list.direction'));
$listOrder = $this->escape($this->state->get('list.ordering'));

$contentType = (string) $this->state->get('filter.contenttype');

// Icon, colour and title per translation state; the cell shows the icon alone, so the title carries
// the state as a tooltip and to a screen reader. No state is told apart by its colour alone.
// Review and failed are the states waiting on a person, so they take the only warm colours in the grid.
// Atum's dark theme mutes info to a translucent white, so it is not used here.
// The two states the editor leads to name the action that reached them, and failed says it was set
// aside, which the short labels the status filter shares do not.
// The colour is carried on the icon rather than a filled badge, so a cell sits on the row's own
// background, as core's tbody-icon does.
$stateIcons = [
    ''            => ['icon' => 'icon-circle', 'class' => 'text-secondary', 'title' => 'COM_TRANSLATIONS_STATUS_NONE'],
    'pending'     => ['icon' => 'icon-clock', 'class' => 'text-primary', 'title' => 'COM_TRANSLATIONS_STATUS_PENDING'],
    'translating' => ['icon' => 'icon-cogs', 'class' => 'text-primary', 'title' => 'COM_TRANSLATIONS_STATUS_TRANSLATING'],
    'review'      => ['icon' => 'icon-pencil', 'class' => 'text-warning', 'title' => 'COM_TRANSLATIONS_STATUS_REVIEW'],
    'approved'    => ['icon' => 'icon-check', 'class' => 'text-primary', 'title' => 'COM_TRANSLATIONS_STATUS_APPROVED_DESC'],
    'published'   => ['icon' => 'icon-check-circle', 'class' => 'text-success', 'title' => 'COM_TRANSLATIONS_STATUS_PUBLISHED_DESC'],
    'failed'      => ['icon' => 'icon-exclamation-triangle', 'class' => 'text-danger', 'title' => 'COM_TRANSLATIONS_STATUS_FAILED_DESC'],
];
?>

<form action="<?php echo Route::_('index.php?option=com_translations&view=queue'); ?>" method="post" name="adminForm" id="adminForm">

    <ul class="nav nav-tabs mb-3">
        <?php foreach ($this->contentTypes as $tabContentType) : ?>
            <?php $isActive = $tabContentType === $contentType; ?>
            <li class="nav-item">
                <a class="nav-link<?php echo $isActive ? ' active' : ''; ?>"<?php echo $isActive ? ' aria-current="page"' : ''; ?>
                    href="<?php echo Route::_('index.php?option=com_translations&view=queue&filter_contenttype=' . urlencode($tabContentType)); ?>">
                    <?php echo $this->escape(Text::_('COM_TRANSLATIONS_CONTENTTYPE_' . strtoupper(str_replace('.', '_', $tabContentType)))); ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>

    <div class="row">
        <div class="col-md-12">
            <?php echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>
        </div>
    </div>

    <?php if (empty($this->items)) : ?>
        <div class="alert alert-info">
            <span class="icon-info-circle" aria-hidden="true"></span><span class="visually-hidden"><?php echo Text::_('INFO'); ?></span>
            <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?>
        </div>
    <?php else : ?>
        <div class="table-responsive">
        <table class="table table-striped" id="queueList">
            <caption class="visually-hidden">
                <?php echo Text::_('COM_TRANSLATIONS_QUEUE_TABLE_CAPTION'); ?>,
                <span id="orderedBy"><?php echo Text::_('JGLOBAL_SORTED_BY'); ?> </span>,
                <span id="filteredBy"><?php echo Text::_('JGLOBAL_FILTERED_BY'); ?></span>
            </caption>
            <thead>
                <tr>
                    <th scope="col">
                        <?php echo HTMLHelper::_('searchtools.sort', Text::sprintf('COM_TRANSLATIONS_HEADING_SOURCE', $this->escape($this->sourceLanguageTitle)), 'a.title', $listDirn, $listOrder); ?>
                    </th>
                    <?php foreach ($this->targetLanguages as $langCode => $language) : ?>
                        <?php // The code alone keeps the column as narrow as its cell, so more languages fit before the grid scrolls. ?>
                        <th scope="col" class="text-center" title="<?php echo $this->escape($language->title); ?>">
                            <?php echo $this->escape($langCode); ?>
                        </th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($this->items as $item) : ?>
                    <tr>
                        <th scope="row">
                            <?php echo $this->escape($item->title); ?>
                        </th>
                        <?php if (!empty($item->do_not_translate)) : ?>
                            <td class="text-center" colspan="<?php echo \count($this->targetLanguages); ?>">
                                <span class="badge bg-dark me-2"><?php echo Text::_('COM_TRANSLATIONS_STATUS_NO_NEED'); ?></span>
                                <a class="btn btn-sm btn-outline-secondary"
                                    href="<?php echo Route::_('index.php?option=com_translations&task=translation.allowTranslation&id=' . (int) $item->id . '&contentType=' . urlencode($contentType) . '&' . Session::getFormToken() . '=1'); ?>"
                                    title="<?php echo $this->escape(Text::_('COM_TRANSLATIONS_ALLOW_TRANSLATION_DESC')); ?>">
                                    <?php echo Text::_('COM_TRANSLATIONS_ALLOW_TRANSLATION'); ?>
                                </a>
                            </td>
                        <?php else : ?>
                        <?php foreach ($this->targetLanguages as $langCode => $language) : ?>
                            <?php $status = $item->states[$langCode] ?? ''; ?>
                            <?php // Only review/approved/published cells open the translation feedback view (shown as a link)?>
                            <?php $editable    = \in_array($status, ['review', 'approved', 'published'], true); ?>
                            <?php // An absent state means no translation yet, pending that one is waiting for a run, and failed that the runs gave up on it; the same trigger serves all three. ?>
                            <?php $translatable = \in_array($status, ['', 'pending', 'failed'], true); ?>
                            <?php // The state column is free text, so a value the map does not hold falls back rather than warning. ?>
                            <?php $stateIcon   = $stateIcons[$status] ?? $stateIcons['']; ?>
                            <?php $stateTitle = Text::_($stateIcon['title']); ?>
                            <?php // The cell shows no text, so its title states the status and, where the cell acts, what clicking does. ?>
                            <?php $cellTitle = $stateTitle; ?>
                            <?php if ($editable) : ?>
                                <?php $cellTitle = Text::sprintf('COM_TRANSLATIONS_QUEUE_CELL_TITLE', $stateTitle, Text::_('COM_TRANSLATIONS_OPEN_EDITOR')); ?>
                            <?php elseif ($translatable) : ?>
                                <?php $cellTitle = Text::sprintf('COM_TRANSLATIONS_QUEUE_CELL_TITLE', $stateTitle, Text::_('COM_TRANSLATIONS_TRANSLATE_NOW')); ?>
                            <?php endif; ?>
                            <?php // Visibility is the item's own publish state, marked only where it differs from the one
                                  // state that is reached by publishing from here. ?>
                            <?php $isLive          = !empty($item->publishedTranslations[$langCode]); ?>
                            <?php $marksVisibility = $isLive !== ($status === 'published'); ?>
                            <td class="text-center text-nowrap">
                                <?php if ($editable) : ?>
                                    <?php // The edit task checks the draft out before opening the editor, so the link carries the form token. ?>
                                    <a class="<?php echo $stateIcon['class']; ?> text-decoration-none"
                                        href="<?php echo Route::_('index.php?option=com_translations&task=translatorfeedback.edit&id=' . (int) $item->id . '&target=' . urlencode($langCode) . '&contentType=' . urlencode($contentType) . '&' . Session::getFormToken() . '=1'); ?>"
                                        title="<?php echo $this->escape($cellTitle); ?>"><span class="<?php echo $stateIcon['icon']; ?> icon-fw" aria-hidden="true"></span><span class="visually-hidden"><?php echo $this->escape($cellTitle); ?></span></a>
                                <?php elseif ($translatable) : ?>
                                    <?php // The script uses this class to show the cell working while the translation runs. ?>
                                    <a class="translate-trigger <?php echo $stateIcon['class']; ?> text-decoration-none"
                                        href="<?php echo Route::_('index.php?option=com_translations&task=translation.translate&id=' . (int) $item->id . '&target=' . urlencode($langCode) . '&contentType=' . urlencode($contentType) . '&' . Session::getFormToken() . '=1'); ?>"
                                        title="<?php echo $this->escape($cellTitle); ?>"><span class="<?php echo $stateIcon['icon']; ?> icon-fw" aria-hidden="true"></span><span class="visually-hidden"><?php echo $this->escape($cellTitle); ?></span></a>
                                <?php else : ?>
                                    <span class="<?php echo $stateIcon['class']; ?>" title="<?php echo $this->escape($cellTitle); ?>"><span class="<?php echo $stateIcon['icon']; ?> icon-fw" aria-hidden="true"></span><span class="visually-hidden"><?php echo $this->escape($cellTitle); ?></span></span>
                                <?php endif; ?>
                                <?php if ($marksVisibility) : ?>
                                    <?php $visibilityLabel = Text::_($isLive ? 'COM_TRANSLATIONS_TRANSLATION_LIVE' : 'COM_TRANSLATIONS_TRANSLATION_NOT_LIVE'); ?>
                                    <span class="<?php echo $isLive ? 'icon-eye text-success' : 'icon-eye-slash text-warning'; ?> ms-1"
                                        aria-hidden="true" title="<?php echo $this->escape($visibilityLabel); ?>"></span><span class="visually-hidden"><?php echo $this->escape($visibilityLabel); ?></span>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>

        <?php echo $this->pagination->getListFooter(); ?>
    <?php endif; ?>

    <input type="hidden" name="task" value="" />
    <?php echo HTMLHelper::_('form.token'); ?>
</form>
