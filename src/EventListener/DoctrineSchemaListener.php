<?php

namespace Alnv\CatalogManagerBundle\EventListener;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Monolog\ContaoContext;
use Contao\Database;
use Contao\System;
use Doctrine\Bundle\DoctrineBundle\Registry;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Psr\Log\LogLevel;

class DoctrineSchemaListener
{
    public function __construct(private readonly ContaoFramework $framework, private readonly Registry $doctrine,)
    {
    }

    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        if (!Database::getInstance()->tableExists('tl_catalog')) {
            return;
        }

        $schema = $event->getSchema();
        $connection = $this->doctrine->getConnection();
        $platform = $connection->getDatabasePlatform();

        // Fetch all table names at once: "contao:migrate" disables query buffering for the backup, so no further
        // query may run while a result set is still open (SQLSTATE 2014)
        $tableNames = $connection->fetchFirstColumn("SELECT DISTINCT tablename FROM tl_catalog WHERE tablename != '' ORDER BY tablename");

        foreach ($tableNames as $tableName) {
            $table = $schema->hasTable($tableName) ? $schema->getTable($tableName) : $schema->createTable($tableName);
            $fields = Database::getInstance()->listFields($tableName);
            foreach ($fields as $strName => $fieldData) {
                $field = $fieldData['name'] ?? '';

                // listFields() also returns the indexes (type "index", without a column type): they are not columns
                if ('' === $field || 'index' === ($fieldData['type'] ?? '') || \in_array($strName, ['PRIMARY', 'alias'], true)) {
                    continue;
                }

                // Columns already defined by a DCA (e.g. core tables like tl_member extended by a "modifier" catalog)
                // are part of the schema: only add the columns that exist in the database but nowhere else
                if ($table->hasColumn($field)) {
                    continue;
                }

                $unsigned = ($fieldData['attributes'] ?? '') === 'unsigned';
                $notnull = ($fieldData['null'] ?? '') === 'NOT NULL';
                $autoincrement = ($fieldData['extra'] ?? '') === 'auto_increment';

                $origType = \strtolower($fieldData['origtype'] ?? '');

                $origin_type = $origType;
                $precision = null;
                $scale = null;

                if (\preg_match('/^([a-z]+)(?:\((\d+)(?:,\s*(\d+))?\))?/i', $origType, $matches)) {
                    $origin_type = $matches[1];
                    $precision = isset($matches[2]) ? (int)$matches[2] : null;
                    $scale = isset($matches[3]) ? (int)$matches[3] : null;
                }

                try {
                    $type = $platform->getDoctrineTypeMapping($origin_type);

                    $options = [
                        'unsigned' => $unsigned,
                        'fixed' => $origin_type === 'char',
                        'notnull' => $notnull,
                        'autoincrement' => $autoincrement,
                    ];

                    if ($type === 'decimal') {
                        $options['precision'] = $precision ?? 10;
                        $options['scale'] = $scale ?? 0;
                    } elseif ($precision !== null && $precision > 0) {
                        $options['length'] = $precision;
                    }

                    if (isset($fieldData['default'])) {
                        if ($origin_type === 'char' && $precision === 1) {
                            $options['default'] = \substr((string)$fieldData['default'], 0, 1);
                        } else {
                            $options['default'] = $fieldData['default'];
                        }
                    }

                    $table->addColumn($field, $type, $options);
                    if ($field == 'id') {
                        $table->setPrimaryKey([$field]);
                    }
                } catch (\Exception $error) {
                    System::getContainer()
                        ->get('monolog.logger.contao')
                        ->log(LogLevel::ERROR, \sprintf('Column "%s.%s": %s', $tableName, $field, $error->getMessage()), ['contao' => new ContaoContext(__CLASS__ . '::' . __FUNCTION__)]);
                }
            }
        }
    }
}