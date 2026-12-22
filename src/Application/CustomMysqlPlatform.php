<?php

namespace MatchBot\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\MySQLSchemaManager;
use Doctrine\DBAL\Types\JsonType;

class CustomMysqlPlatform extends \Doctrine\DBAL\Platforms\MySQL84Platform
{
    #[\Override]
    public function getDefaultValueDeclarationSQL(array $column): string
    {
        $type = $this->getColumnTypeOrNull($column);

        if ($type instanceof JsonType && is_string($column['default'] ?? null)) {
            /** @psalm-suppress MixedArgument */
            return ' DEFAULT (' . $this->quoteStringLiteral($column['default']) . ')';
        }

        /**
         * @psalm-suppress DeprecatedClass
         * @psalm-suppress InternalMethod
         */
        return parent::getDefaultValueDeclarationSQL($column);  // @phpstan-ignore method.internal
    }

    #[\Override]
    public function createSchemaManager(Connection $connection): MySQLSchemaManager
    {
        return new CustomMySQLSchemaManager($connection, $this);
    }
}
