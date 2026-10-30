<?php

namespace Alnv\CatalogManagerBundle;

use Contao\ArrayUtil;
use Contao\Database;
use Contao\Input;
use Contao\Message;
use Contao\StringUtil;
use Contao\DataContainer;
use Contao\DC_Table;
use Contao\Date;

class DcBuilder extends CatalogController
{

    protected $strID;

    protected $strTable;

    protected array $arrFields = [];

    protected array $arrCatalog = [];

    protected bool $blnActive = true;

    protected array $arrErrorTables = [];

    protected array $arrOverwritten = [];

    protected string $strPermissionType = '';

    protected array $arrOperations = [
        'cut' => false,
        'copy' => false,
        'invisible' => false
    ];


    public function __construct($arrCatalog, $blnActive)
    {

        parent::__construct();

        $this->import(Database::class, 'Database');
        $this->import(IconGetter::class, 'IconGetter');
        $this->import(CatalogDcExtractor::class, 'CatalogDcExtractor');
        $this->import(CatalogFieldBuilder::class, 'CatalogFieldBuilder');
        $this->import(I18nCatalogTranslator::class, 'I18nCatalogTranslator');

        $this->blnActive = $blnActive;
        $this->arrCatalog = $arrCatalog;
        $this->strID = $arrCatalog['id'];
        $this->strTable = $arrCatalog['tablename'];
        $this->strPermissionType = $arrCatalog['permissionType'];

        if (!$this->strTable) return null;

        $this->CatalogDcExtractor->initialize($this->strTable);
        $this->CatalogFieldBuilder->initialize($this->strTable, $this->blnActive);

        if (Input::get('do') && Input::get('do') == $this->arrCatalog['tablename']) {
            $objReviseRelatedTables = new ReviseRelatedTables();

            if ($objReviseRelatedTables->reviseCatalogTables($this->arrCatalog['tablename'], $this->arrCatalog['pTable'], $this->arrCatalog['cTables'])) {
                foreach ($objReviseRelatedTables->getErrorTables() as $strTable) {

                    Message::addError(sprintf("Table '%s' can not be used as relation. Please delete all rows or create valid pid value.", $strTable));

                    $this->arrErrorTables[] = $strTable;
                    if ($strTable == $this->arrCatalog['pTable']) {
                        $this->arrCatalog['pTable'] = '';
                    }

                    if (in_array($strTable, $this->arrCatalog['cTables'])) {
                        $intPosition = array_search($strTable, $this->arrCatalog['cTables']);
                        unset($this->arrCatalog['cTables'][$intPosition]);
                    }
                }
            }
        }
    }

    public function initializeI18n(): void
    {
        $this->I18nCatalogTranslator->initialize();
    }

    protected function determineOperations(): void
    {

        $arrOperations = [];

        if ($this->arrCatalog['operations']) {
            $arrOperations = StringUtil::deserialize($this->arrCatalog['operations'], true);
        }

        if (!empty($arrOperations) && is_array($arrOperations)) {
            foreach ($arrOperations as $strOperation) {
                $this->arrOperations[$strOperation] = isset($this->arrOperations[$strOperation]);
            }
        }
    }

    public function createDataContainerArray(): void
    {
        $this->initializeI18n();
        $this->determineOperations();

        $this->arrFields = $this->CatalogFieldBuilder->getCatalogFields($this->strTable, true, null);

        $GLOBALS['TL_DCA'][$this->strTable] = [
            'config' => $this->getConfigDc(),
            'list' => [
                'label' => $this->getLabelDc(),
                'sorting' => $this->getSortingDc(),
                'operations' => $this->getOperationsDc(),
                'global_operations' => $this->getGlobalOperationsDc(),
            ],
            'palettes' => $this->getPalettesDc(),
            'fields' => $this->CatalogFieldBuilder->getDcFormatOnly()
        ];

        $GLOBALS['TL_LANG'][$this->strTable]['new'] = $this->I18nCatalogTranslator->getNewLabel();
        $GLOBALS['TL_LANG'][$this->strTable]['show'] = $this->I18nCatalogTranslator->getShowLabel();

        if (isset($GLOBALS['TL_HOOKS']['catalogManagerOnCreateDataContainerArray']) && is_array($GLOBALS['TL_HOOKS']['catalogManagerOnCreateDataContainerArray'])) {
            foreach ($GLOBALS['TL_HOOKS']['catalogManagerOnCreateDataContainerArray'] as $arrCallback) {
                if (is_array($arrCallback)) {
                    $this->import($arrCallback[0]);
                    $this->{$arrCallback[0]}->{$arrCallback[1]}($this->strTable, $this);
                }
            }
        }
    }

    protected function getConfigDc(): array
    {
        $arrReturn = [
            'dataContainer' => DC_Table::class,
            'label' => $this->I18nCatalogTranslator->get('module', $this->strTable, ['titleOnly' => true]),
            'enableVersioning' => (bool)$this->arrCatalog['useVC'],
            'oncut_callback' => [],
            'onload_callback' => [],
            'onsubmit_callback' => [],
            'ondelete_callback' => [],
            'sql' => [
                'keys' => [
                    'id' => 'primary'
                ]
            ]
        ];

        if ($this->arrCatalog['useGeoCoordinates']) {
            $arrReturn['onsubmit_callback'][] = [DcCallbacks::class, 'generateGeoCords'];
        }

        foreach ($this->arrFields as $arrField) {

            if ((!isset($arrField['useIndex']) || !$arrField['useIndex']) || !$arrField['fieldname']) continue;

            $arrReturn['sql']['keys'][$arrField['fieldname']] = 'index';
        }

        if ($this->CatalogFieldBuilder->shouldBeUsedParentTable()) {
            $arrReturn['ptable'] = $this->arrCatalog['pTable'];
        }

        if ($this->arrCatalog['addContentElements']) {

            if (!is_array($this->arrCatalog['cTables'])) {
                $this->arrCatalog['cTables'] = [];
            }

            $this->arrCatalog['cTables'][] = 'tl_content';
        }

        if (!empty($this->arrCatalog['cTables']) && is_array($this->arrCatalog['cTables'])) {
            $arrReturn['ctable'] = $this->arrCatalog['cTables'];
        }

        if ($this->arrCatalog['permissionType']) {
            $arrReturn['onload_callback'][] = function () {
                $objDcPermission = new DcPermission();
                $objDcPermission->checkPermission($this->strTable, $this->strTable, $this->strTable . 'p', $this->strPermissionType);
            };
        }

        if ($this->hasLanguageNavigationBar()) {
            if (Input::get('ctlg_language') && Input::get('act') !== 'create') {
                $arrReturn['closed'] = true;
            }
            $arrReturn['onsubmit_callback'][] = [DcCallbacks::class, 'setFallbackAndLanguage'];
            $arrReturn['onload_callback'][] = [DcCallbacks::class, 'setGlobalTranslateButton'];
            $arrReturn['ondelete_callback'][] = [DcCallbacks::class, 'deleteTranslations'];
            $arrReturn['oncopy_callback'][] = [DcCallbacks::class, 'copyTranslations'];
            $arrReturn['oncut_callback'][] = [DcCallbacks::class, 'cutTranslations'];
        }

        $arrReturn['oncut_callback'][] = [DcCallbacks::class, 'onCutCallback'];
        $arrReturn['onsubmit_callback'][] = [DcCallbacks::class, 'onSubmitCallback'];
        $arrReturn['ondelete_callback'][] = [DcCallbacks::class, 'onDeleteCallback'];

        return $arrReturn;
    }

    protected function getLabelDc()
    {
        $arrReturn = $this->CatalogDcExtractor->setDcLabelByMode($this->arrCatalog['mode'], $this->arrCatalog, [
            'fields' => ['title'],
        ]);

        if (Input::get('act') == 'delete' || Input::get('act') == 'deleteAll') {
            $arrReturn['format'] = '';
        }

        if ($this->arrCatalog['mode'] == '5') {
            $arrReturn['label_callback'] = function ($arrRow, $strLabel, DataContainer $dc = null, $strImageAttribute = '', $blnReturnImage = false, $blnProtected = false) use ($arrReturn) {
                $objDcCallbacks = new DcCallbacks();
                $strTemplate = $this->IconGetter->setTreeViewIcon($this->arrCatalog['tablename'], $arrRow, $strLabel, $dc, $strImageAttribute, $blnReturnImage, $blnProtected);

                if ($this->arrCatalog['useOwnLabelFormat'] ?? '') {
                    $strTemplate .= !Toolkit::isEmpty($this->arrCatalog['labelFormat']) ? $this->arrCatalog['labelFormat'] : $strTemplate;
                } else {
                    if (!$arrRow['pid']) $strTemplate .= ' <strong>' . $strLabel . '</strong>';
                    else $strTemplate .= ' <span>' . $strLabel . '</span>';
                }

                $this->arrCatalog['labelFormat'] = $strTemplate;

                return $objDcCallbacks->labelCallback($this->arrCatalog, $this->arrFields, $arrRow, $strLabel, $arrReturn);
            };
        }

        if ($this->arrCatalog['useOwnLabelFormat'] && !Toolkit::isEmpty($this->arrCatalog['labelFormat'])) {
            $arrReturn['label_callback'] = function ($arrRow, $strLabel) use ($arrReturn) {
                $objDcCallbacks = new DcCallbacks();
                return $objDcCallbacks->labelCallback($this->arrCatalog, $this->arrFields, $arrRow, $strLabel, $arrReturn);
            };
        }

        if ($this->arrCatalog['useOwnGroupFormat'] && !Toolkit::isEmpty($this->arrCatalog['groupFormat'])) {
            $arrReturn['group_callback'] = function ($strGroup, $strMode, $strField, $arrRow, $dc) {
                $objDcCallbacks = new DcCallbacks();
                return $objDcCallbacks->groupCallback($this->arrCatalog['groupFormat'], $this->arrFields, $strGroup, $strMode, $strField, $arrRow, $dc);
            };
        }

        if ($this->arrCatalog['showColumns']) {
            $arrReturn['label_callback'] = function ($arrRow) use ($arrReturn) {
                $arrView = [];
                foreach ($arrReturn['fields'] as $strField) {
                    if ($strField === 'tstamp') {
                        $arrRow['tstamp'] = (new Date($arrRow['tstamp']))->datim;
                    }
                    $arrView[$strField] = $arrRow[$strField];
                }

                return array_values(Toolkit::parseCatalogValues($arrView, $this->arrFields, true));
            };
        }

        if (in_array($this->arrCatalog['mode'], ['1', '2']) && in_array('cut', $this->arrCatalog['operations']) && in_array('sorting', $this->arrCatalog['sortingFields'])) {
            $arrReturn['format'] = '%s';
            $arrReturn['label_callback'] = function ($arrRow, $strLabel) use ($arrReturn) {
                $objDcCallbacks = new DcCallbacks();
                return $objDcCallbacks->labelCallback($this->arrCatalog, $this->arrFields, $arrRow, $strLabel, $arrReturn);
            };
            return $arrReturn;
        }

        return $arrReturn;
    }

    protected function getSortingDc()
    {
        $arrReturn = $this->CatalogDcExtractor->setDcSortingByMode((int)$this->arrCatalog['mode'], $this->arrCatalog, [
            'fields' => ['title'],
            'labelFields' => ['title'],
            'headerFields' => ['id', 'alias', 'title'],
        ]);

        $this->arrCatalog['labelFields'] = $this->arrCatalog['labelFields'] ?? ['title'];
        $arrReturn['fields'] = $arrReturn['fields'] ?? $this->arrCatalog['labelFields'];
        $arrReturn['panelLayout'] = Toolkit::createPanelLayout($this->arrCatalog['panelLayout']);

        if ($this->arrCatalog['mode'] == '4') {
            $arrLabelFields = ['title'];

            if (is_array($this->arrCatalog['labelFields']) && !empty($this->arrCatalog['labelFields'])) {
                $arrLabelFields = $this->arrCatalog['labelFields'] ?? [];
            }

            $arrReturn['child_record_callback'] = function ($arrRow) use ($arrLabelFields) {
                $strLabel = $arrLabelFields[0] ?? '';
                $strTemplate = '##' . $strLabel . '##';
                $objDcCallbacks = new DcCallbacks();

                if ($this->arrCatalog['useOwnLabelFormat']) {
                    $strTemplate = !Toolkit::isEmpty($this->arrCatalog['labelFormat']) ? $this->arrCatalog['labelFormat'] : $strTemplate;
                }

                return $objDcCallbacks->childRecordCallback($strTemplate, $this->arrFields, $arrRow, $strLabel);
            };
        }

        if ($this->arrCatalog['mode'] == '5') {
            $arrReturn['rootPaste'] = true;
            $arrReturn['showRootTrails'] = true;
        }

        if (in_array($this->arrCatalog['mode'], ['1', '2']) && in_array('cut', $this->arrCatalog['operations']) && in_array('sorting', $this->arrCatalog['sortingFields'])) {
            $arrReturn['mode'] = 5;
            $arrReturn['rootPaste'] = true;
            $arrReturn['showRootTrails'] = true;
            $arrReturn['paste_button_callback'] = [DcCallbacks::class, 'pasteItem'];
            unset($arrReturn['flag']);
        }

        if ($this->hasLanguageNavigationBar() && $this->arrCatalog['languageEntityColumn'] && $this->arrCatalog['linkEntityColumn']) {

            $strLanguage = Input::get('ctlg_language') ?: $this->arrCatalog['fallbackLanguage'];
            $arrReturn['filter'][] = [$this->arrCatalog['languageEntityColumn'] . '=?', $strLanguage];

            if (Input::get('ctlg_language')) {
                $arrReturn['filter'][] = [$this->arrCatalog['linkEntityColumn'] . '=?', Input::get('ctlg_fallback')];
            }
        }

        if (empty($arrReturn['fields'])) {
            unset($arrReturn['fields']);
        }

        return $arrReturn;
    }

    protected function getOperationsDc(): array
    {
        $arrReturn = [
            'edit' => [
                'primary' => true,
                'label' => &$GLOBALS['TL_LANG']['catalog_manager']['operations']['edit'],
                'href' => sprintf('act=edit&ctlg_table=%s', $this->strTable),
                'icon' => 'edit.svg'
            ],
            'copy' => [
                'primary' => true,
                'label' => &$GLOBALS['TL_LANG']['catalog_manager']['operations']['copy'],
                'href' => sprintf('act=copy&ctlg_table=%s', $this->strTable),
                'icon' => 'copy.svg'
            ],
            'cut' => [
                'primary' => true,
                'label' => &$GLOBALS['TL_LANG']['catalog_manager']['operations']['cut'],
                'href' => sprintf('act=paste&amp;mode=cut&ctlg_table=%s', $this->strTable),
                'icon' => 'cut.svg',
                'attributes' => 'onclick="Backend.getScrollOffset()"'
            ],
            'delete' => [
                'primary' => true,
                'label' => &$GLOBALS['TL_LANG']['catalog_manager']['operations']['delete'],
                'href' => sprintf('act=delete&ctlg_table=%s', $this->strTable),
                'icon' => 'delete.svg',
                'attributes' => 'onclick="if(!confirm(\'' . $this->I18nCatalogTranslator->getDeleteConfirmLabel() . '\'))return false;Backend.getScrollOffset()"'
            ],
            'toggle' => [
                'primary' => true,
                'label' => &$GLOBALS['TL_LANG']['catalog_manager']['operations']['toggle'],
                'icon' => 'visible.svg',
                'href' => sprintf('catalogTable=%s', $this->strTable),
                'attributes' => 'onclick="Backend.getScrollOffset();return AjaxRequest.toggleVisibility( this,%s,' . sprintf("'%s'", $this->strTable) . ' )"',
                'button_callback' => [DcCallbacks::class, 'toggleIcon']
            ],
            'show' => [
                'primary' => true,
                'label' => &$GLOBALS['TL_LANG']['catalog_manager']['operations']['show'],
                'href' => 'act=show',
                'icon' => 'show.svg'
            ]
        ];

        if (in_array($this->arrCatalog['mode'], ['4', '5', '6'])) {
            $arrReturn['copy']['href'] = sprintf('act=paste&amp;mode=copy&ctlg_table=%s', $this->strTable);
        }

        if (!$this->arrCatalog['mode'] || !in_array('cut', $this->arrCatalog['operations'])) {
            unset($arrReturn['cut']);
        }

        foreach ($this->arrOperations as $strOperation => $blnActive) {
            if ($strOperation == 'invisible' && !$blnActive) {
                unset($arrReturn['toggle']);
                continue;
            }

            if (!$blnActive && isset($arrReturn[$strOperation])) {
                unset($arrReturn[$strOperation]);
            }
        }

        foreach ($this->arrCatalog['cTables'] as $strTable) {

            if (in_array($strTable, $this->arrErrorTables)) continue;

            $arrOperator = [];
            $strDescription = '';
            $strTitle = $strTable;
            $strOperationName = sprintf('go_to_%s', $strTable);

            if (isset($GLOBALS['TL_CATALOG_MANAGER']['CATALOG_EXTENSIONS'][$strTable]) && is_array($GLOBALS['TL_CATALOG_MANAGER']['CATALOG_EXTENSIONS'][$strTable])) {
                $strTitle = $GLOBALS['TL_CATALOG_MANAGER']['CATALOG_EXTENSIONS'][$strTable]['name'] ?: $strTable;
                $strDescription = $GLOBALS['TL_CATALOG_MANAGER']['CATALOG_EXTENSIONS'][$strTable]['description'] ?: sprintf($GLOBALS['TL_LANG']['catalog_manager']['operations']['goTo'][1], $strTitle);
            }

            if ($strTable == 'tl_content') {
                $strTitle = $GLOBALS['TL_LANG']['catalog_manager']['tl_content'][0];
                $strDescription = $GLOBALS['TL_LANG']['catalog_manager']['tl_content'][1];
            }

            $arrOperator[$strOperationName] = [
                'label' => [$strTitle, $strDescription],
                'href' => sprintf('table=%s&ctlg_table=%s', $strTable, $this->strTable),
                'icon' => $strTable !== 'tl_content' ? $this->IconGetter->setCatalogIcon($strTable) : 'children.svg'
            ];

            ArrayUtil::arrayInsert($arrReturn, 1, $arrOperator);
        }

        if (!empty($this->arrFields) && is_array($this->arrFields)) {
            foreach ($this->arrFields as $arrField) {
                if ($arrField['multiple'] ?? '' || !$arrField['fieldname'] ?? '') continue;
                if ($arrField['enableToggleIcon'] ?? '' && $arrField['type'] == 'checkbox') {

                    $arrToggleIcon = [];
                    $strVisibleIcon = $this->IconGetter->setToggleIcon($arrField['fieldname'], true);
                    $strInVisibleIcon = $this->IconGetter->setToggleIcon($arrField['fieldname'], false);
                    $strHref = sprintf('catalogTable=%s&fieldname=%s&iconVisible=%s', $this->strTable, $arrField['fieldname'], $strVisibleIcon);

                    $arrToggleIcon[$arrField['fieldname']] = [
                        'href' => $strHref,
                        'icon' => $strInVisibleIcon,
                        'button_callback' => [DcCallbacks::class, 'toggleIcon'],
                        'label' => $this->I18nCatalogTranslator->get('field', $arrField['fieldname'], ['title' => $arrField['title'], 'description' => $arrField['description']]),
                        'attributes' => 'onclick="Backend.getScrollOffset();return CatalogManager.CatalogToggleVisibility( this,%s,' . sprintf("'%s'", $strVisibleIcon) . ', ' . sprintf("'%s'", $strInVisibleIcon) . ', ' . sprintf("'%s'", $strHref) . ' )"'
                    ];

                    ArrayUtil::arrayInsert($arrReturn, count($arrReturn), $arrToggleIcon);
                }
            }
        }

        if ($this->hasLanguageNavigationBar() && is_array($this->arrCatalog['languages'])) {

            if (Input::get('ctlg_language')) {
                unset($arrReturn['cut']);
                unset($arrReturn['copy']);
            } else {

                $arrLanguages = Toolkit::getLanguages();
                foreach ($this->arrCatalog['languages'] as $strLanguage) {
                    $arrReturn[$strLanguage] = [
                        'href' => 'ctlg_language=' . $strLanguage,
                        'label' => ['', $arrLanguages[$strLanguage]],
                        'icon' => $this->IconGetter->setLanguageIcon($strLanguage),
                        'button_callback' => [DcCallbacks::class, 'generateLanguageButton']
                    ];
                }
            }
        }

        return $arrReturn;
    }

    protected function getGlobalOperationsDc(): array
    {
        $arrReturn = [
            'all' => [
                'class' => 'header_edit_all',
                'label' => &$GLOBALS['TL_LANG']['MSC']['all'],
                'href' => sprintf('act=select&ctlg_table=%s', $this->strTable),
                'attributes' => 'onclick="Backend.getScrollOffset()" accesskey="e"'
            ]
        ];

        if ($this->hasLanguageNavigationBar() && Input::get('ctlg_language')) {
            $arrReturn['new'] = [
                'label' => &$GLOBALS['TL_LANG']['MSC']['translate'],
                'class' => 'header_new',
                'button_callback' => [DcCallbacks::class, 'generateNewTranslationButton'],
                'attributes' => 'onclick="Backend.getScrollOffset()" accesskey="n"'
            ];

            unset($arrReturn['all']);
        }

        return $arrReturn;
    }

    protected function getPalettesDc(): array
    {
        $strReturn = '';
        $arrTranslations = [];
        $strPalette = 'general_legend';
        $arrPalette = ['general_legend' => []];

        foreach ($this->arrFields as $arrField) {
            if (Toolkit::isEmpty($arrField['type'])) continue;

            if (!Toolkit::isEmpty($arrField['title']) && $arrField['type'] == 'fieldsetStart') {

                $strPalette = $arrField['title'] . ($arrField['isHidden'] ? ':hide' : '');
                $arrTranslations[$strPalette] = $arrField['label'];
            }

            if (Toolkit::isEmpty($arrField['fieldname'])) continue;
            if (in_array($arrField['fieldname'], Toolkit::invisiblePaletteFields())) continue;
            if (in_array($arrField['type'], Toolkit::columnOnlyFields())) continue;
            if (in_array($arrField['type'], Toolkit::excludeFromDc())) continue;

            $arrPalette[$strPalette][] = $arrField['fieldname'];
        }

        if ($this->arrOperations['invisible']) {

            $arrPalette['invisible_legend'] = Toolkit::invisiblePaletteFields();
        }

        foreach ($arrPalette as $strLegend => $arrFields) {
            $strHide = '';
            $strLegendName = $strLegend;
            $arrLegend = explode(':', $strLegend);

            if (is_array($arrLegend)) {

                $strLegendName = $arrLegend[0] ?? '';
                $strHide = Toolkit::isEmpty($arrLegend[1] ?? '') ? '' : ':hide';
            }

            $GLOBALS['TL_LANG'][$this->strTable][$strLegendName] = $this->I18nCatalogTranslator->get('legend', $strLegendName, ['title' => $arrTranslations[$strLegend] ?? '']);
            $strReturn .= sprintf('{%s%s},%s;', $strLegendName, $strHide, implode(',', $arrFields));
        }

        return ['default' => $strReturn];
    }

    public function getCatalog(): array
    {
        return !empty($this->arrCatalog) ? $this->arrCatalog : [];
    }

    protected function hasLanguageNavigationBar(): bool
    {
        return $this->arrCatalog['enableLanguageBar'] && !in_array($this->arrCatalog['mode'], ['5', '6']) && $this->arrCatalog['languageEntitySource'] == 'currentTable';
    }
}