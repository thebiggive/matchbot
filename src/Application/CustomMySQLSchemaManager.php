<?php

namespace MatchBot\Application;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\MySQLSchemaManager;

/**
 * Based on https://www.liip.ch/en/blog/doctrine-and-generated-columns - makes Doctrine ignore a generated column
 * and associated index that was created manually in an SQL migration instead of via Entity metadata.
 */
class CustomMySQLSchemaManager extends MySQLSchemaManager
{
    private const array GENERATED_INDEXES = [
        ['Campaign', 'FULLTEXT_GLOBAL_SEARCH'],
        ['Campaign', 'FULLTEXT_NORMALISED_NAME'],
        ['Charity', 'FULLTEXT_GLOBAL_SEARCH'],
        ['Charity', 'FULLTEXT_NORMALISED_NAME'],
    ];

    private const array IGNORED_COLUMNS = [
        ['Campaign', 'normalisedName'],
        ['Campaign', 'searchable_text'],
        ['Campaign', 'ready'], // can be dropped from DB after next deploy
        ['Charity', 'normalisedName'],
        ['Charity', 'searchable_text'],
    ];

    #[\Override]
    protected function _getPortableTableColumnDefinition(array $tableColumn): Column // phpcs:ignore
    {
        $tableColumn = array_change_key_case($tableColumn, CASE_LOWER);

        if (
            ($tableColumn['field'] ?? null) === 'refundLog' &&
            ($tableColumn['type'] ?? null) === 'json' &&
            is_string($tableColumn['default'] ?? null)
        ) {
            /** @psalm-suppress MixedArgument */
            $default = str_replace(["\\'", '(', ')'], ["'", '', ''], $tableColumn['default']);

            if (in_array($default, ["_utf8mb4'[]'", "'[]'"], true)) {
                $tableColumn['default'] = '[]';
            }
        }

        return parent::_getPortableTableColumnDefinition($tableColumn);
    }

    /**
     * @psalm-suppress InternalMethod
     */
    #[\Override]
    protected function _getPortableTableIndexesList(array $tableIndexes, ?string $tableName = null): array // phpcs:ignore
    {
        $indexes = parent::_getPortableTableIndexesList($tableIndexes, $tableName);

        return \array_filter(
            $indexes,
            static fn($index) => !in_array(
                // @phpstan-ignore method.internalClass
                needle: [$tableName, $index->getObjectName()->toString()],
                haystack: self::GENERATED_INDEXES,
                strict: true,
            ),
        );
    }

    /**
     * @psalm-suppress InternalMethod
     */
    #[\Override]
    protected function _getPortableTableColumnList(string $table, string $database, array $tableColumns): array // phpcs:ignore
    {
        $columns = parent::_getPortableTableColumnList($table, $database, $tableColumns);

        return array_filter(
            $columns,
            static fn($column) => !in_array(
                // @phpstan-ignore method.internalClass
                needle: [$table, $column->getObjectName()->toString()],
                // releasedAt is new, want to wait until its in prod DB before we allow the ORM to rely on it.
                haystack: self::IGNORED_COLUMNS,
                strict: true,
            ),
        );
    }
}
