<?php

namespace Alnv\CatalogManagerBundle\EventListener;

use Alnv\CatalogManagerBundle\DcBuilder;
use Alnv\CatalogManagerBundle\Toolkit;
use Contao\Database;
use Contao\DC_Table;

class LoadDataContainer
{

    public function loadDataContainer($table): void
    {

        if (!Database::getInstance()->tableExists('tl_catalog')) return;

        $catalog = Database::getInstance()
            ->prepare('SELECT * FROM tl_catalog WHERE tablename=?')
            ->execute($table);

        if (!$catalog->numRows) {
            return;
        }

        if (Toolkit::isCoreTable($catalog->tablename)) {
            return;
        }

        if (!isset($GLOBALS['TL_DCA'][$table]['config']['dataContainer'])) {
            $arrCatalog = Toolkit::parseCatalog($catalog->row());
            $objDcBuilder = new DcBuilder($arrCatalog, true);
            $objDcBuilder->createDataContainerArray();
        }
    }
}