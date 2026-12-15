<?php

namespace Hubleto\Framework;

use Hubleto\Framework\Exceptions\ModelInstallationException;
use Hubleto\Framework\Interfaces\DbInterface;
use Hubleto\Framework\Interfaces\ModelInterface;

/**
 * Default implementation of a migration for Hubleto project.
 *
 * Provides helper methods for the most common schema changes (tables, columns, indexes
 * and foreign keys), so that migrations do not need to contain raw SQL. Data changes
 * (insert, update, ...) still use `$this->db->execute()`.
 */
abstract class Migration implements Interfaces\MigrationInterface
{
  protected DbInterface $db;
  protected ModelInterface $model;

  /** Actions allowed in `ON DELETE` and `ON UPDATE` clauses of foreign keys. */
  public const FOREIGN_KEY_ACTIONS = ['RESTRICT', 'CASCADE', 'SET NULL', 'NO ACTION', 'SET DEFAULT'];

  public function __construct(DbInterface $db, ModelInterface $model)
  {
    $this->db = $db;
    $this->model = $model;
  }

  //////////////////////////////////////////////////////////////////
  // Tables

  /**
   * Creates a table.
   *
   * Example:
   *   $this->createTable('user_has_roles', [
   *     'id' => 'int(8) primary key auto_increment',
   *     'id_user' => 'int(8) NULL default NULL',
   *   ], ['id', 'id_user']);
   *
   * @param string $table Name of the table.
   * @param array<string, string> $columns Column definitions: column name => SQL definition (e.g. 'varchar(255)').
   * @param array<int|string, string|array<string>> $indexes Indexes. Item with numeric key: column name, index is named after it.
   *   Item with string key: index name => column name or list of column names.
   * @param array<int|string, string|array<string>> $uniques Unique keys. Same format as $indexes.
   * @param string $engine SQL engine of the table.
   * @param bool $ifNotExists True: do nothing if the table already exists.
   *
   * @return void
   * @throws ModelInstallationException When a name or a definition is not valid.
   */
  protected function createTable(
    string $table,
    array $columns,
    array $indexes = [],
    array $uniques = [],
    string $engine = 'InnoDB',
    bool $ifNotExists = false
  ): void
  {
    if (empty($columns)) {
      throw new ModelInstallationException("Table '{$table}' must have at least one column.");
    }
    if (!preg_match('/^[A-Za-z]+$/', $engine)) {
      throw new ModelInstallationException("Invalid SQL engine '{$engine}'.");
    }

    $items = [];

    foreach ($columns as $column => $definition) {
      $items[] = $this->quoteIdentifier((string) $column) . ' ' . $this->checkDefinition($definition);
    }

    foreach ($this->normalizeIndexes($indexes) as $name => $indexColumns) {
      $items[] = 'index ' . $this->quoteIdentifier($name) . ' (' . $this->quoteIdentifierList($indexColumns) . ')';
    }

    foreach ($this->normalizeIndexes($uniques) as $name => $indexColumns) {
      $items[] = 'unique key ' . $this->quoteIdentifier($name) . ' (' . $this->quoteIdentifierList($indexColumns) . ')';
    }

    $this->db->execute(
      'create table ' . ($ifNotExists ? 'if not exists ' : '') . $this->quoteIdentifier($table) . " (\n  "
      . join(",\n  ", $items)
      . "\n) ENGINE = {$engine}"
    );
  }

  /**
   * Drops a table if it exists. Foreign key checks are disabled during the drop.
   *
   * @param string $table Name of the table.
   *
   * @return void
   * @throws ModelInstallationException When the name is not valid.
   */
  protected function dropTable(string $table): void
  {
    $this->setForeignKeyChecks(false);
    $this->db->execute('drop table if exists ' . $this->quoteIdentifier($table));
    $this->setForeignKeyChecks(true);
  }

  /**
   * Enables or disables checking of foreign keys, e.g. to add a foreign key without validating existing rows.
   * Always enable the checks again at the end of the migration.
   *
   * @param bool $enabled True: enable the checks. False: disable the checks.
   *
   * @return void
   */
  protected function setForeignKeyChecks(bool $enabled): void
  {
    $this->db->execute('set foreign_key_checks = ' . ($enabled ? '1' : '0'));
  }

  //////////////////////////////////////////////////////////////////
  // Columns

  /**
   * Adds a column to a table, optionally with an index.
   *
   * @param string $table Name of the table.
   * @param string $column Name of the new column.
   * @param string $definition SQL definition of the column, e.g. 'varchar(255)' or 'int(8) NULL default NULL'.
   * @param bool|string $index False: no index. True: index named after the column. String: name of the index.
   * @param string|null $after Name of the column after which the new column is placed. Null: at the end.
   *
   * @return void
   * @throws ModelInstallationException When a name or the definition is not valid.
   */
  protected function addColumn(string $table, string $column, string $definition, bool|string $index = false, ?string $after = null): void
  {
    $this->db->execute(
      'alter table ' . $this->quoteIdentifier($table)
      . ' add column ' . $this->quoteIdentifier($column) . ' ' . $this->checkDefinition($definition)
      . ($after === null ? '' : ' after ' . $this->quoteIdentifier($after))
    );

    if ($index !== false) {
      $this->addIndex($table, $column, $index === true ? null : $index);
    }
  }

  /**
   * Renames a column and/or changes its definition.
   *
   * @param string $table Name of the table.
   * @param string $column Current name of the column.
   * @param string $newName New name of the column. Use the current name to change only the definition.
   * @param string $definition New SQL definition of the column.
   *
   * @return void
   * @throws ModelInstallationException When a name or the definition is not valid.
   */
  protected function changeColumn(string $table, string $column, string $newName, string $definition): void
  {
    $this->db->execute(
      'alter table ' . $this->quoteIdentifier($table)
      . ' change column ' . $this->quoteIdentifier($column) . ' ' . $this->quoteIdentifier($newName)
      . ' ' . $this->checkDefinition($definition)
    );
  }

  /**
   * Drops a column from a table. Indexes containing only this column are dropped by the database.
   *
   * @param string $table Name of the table.
   * @param string $column Name of the column.
   *
   * @return void
   * @throws ModelInstallationException When a name is not valid.
   */
  protected function dropColumn(string $table, string $column): void
  {
    $this->db->execute('alter table ' . $this->quoteIdentifier($table) . ' drop column ' . $this->quoteIdentifier($column));
  }

  //////////////////////////////////////////////////////////////////
  // Indexes

  /**
   * Adds an index to a table.
   *
   * @param string $table Name of the table.
   * @param string|array<string> $columns Column name or list of column names.
   * @param string|null $name Name of the index. Null: named after the first column.
   *
   * @return void
   * @throws ModelInstallationException When a name is not valid.
   */
  protected function addIndex(string $table, string|array $columns, ?string $name = null): void
  {
    $columns = (array) $columns;
    $this->db->execute(
      'alter table ' . $this->quoteIdentifier($table)
      . ' add index ' . $this->quoteIdentifier($name ?? (string) reset($columns))
      . ' (' . $this->quoteIdentifierList($columns) . ')'
    );
  }

  /**
   * Adds a unique key to a table.
   *
   * @param string $table Name of the table.
   * @param string|array<string> $columns Column name or list of column names.
   * @param string|null $name Name of the unique key. Null: named after the first column.
   *
   * @return void
   * @throws ModelInstallationException When a name is not valid.
   */
  protected function addUnique(string $table, string|array $columns, ?string $name = null): void
  {
    $columns = (array) $columns;
    $this->db->execute(
      'alter table ' . $this->quoteIdentifier($table)
      . ' add constraint ' . $this->quoteIdentifier($name ?? (string) reset($columns))
      . ' unique (' . $this->quoteIdentifierList($columns) . ')'
    );
  }

  /**
   * Drops an index or a unique key from a table.
   *
   * @param string $table Name of the table.
   * @param string $name Name of the index or unique key.
   *
   * @return void
   * @throws ModelInstallationException When a name is not valid.
   */
  protected function dropIndex(string $table, string $name): void
  {
    $this->db->execute('alter table ' . $this->quoteIdentifier($table) . ' drop index ' . $this->quoteIdentifier($name));
  }

  //////////////////////////////////////////////////////////////////
  // Foreign keys

  /**
   * Adds a foreign key to a table.
   *
   * @param string $table Name of the table.
   * @param string $column Name of the column referencing the other table.
   * @param string $refTable Name of the referenced table.
   * @param string $refColumn Name of the referenced column.
   * @param string $onDelete Action on delete, one of FOREIGN_KEY_ACTIONS.
   * @param string $onUpdate Action on update, one of FOREIGN_KEY_ACTIONS.
   * @param string|null $name Name of the foreign key. Null: default name, see getForeignKeyName().
   *
   * @return void
   * @throws ModelInstallationException When a name or an action is not valid.
   */
  protected function addForeignKey(
    string $table,
    string $column,
    string $refTable,
    string $refColumn = 'id',
    string $onDelete = 'RESTRICT',
    string $onUpdate = 'RESTRICT',
    ?string $name = null
  ): void
  {
    $this->db->execute(
      'alter table ' . $this->quoteIdentifier($table)
      . ' add constraint ' . $this->quoteIdentifier($name ?? static::getForeignKeyName($table, $column))
      . ' foreign key (' . $this->quoteIdentifier($column) . ')'
      . ' references ' . $this->quoteIdentifier($refTable) . ' (' . $this->quoteIdentifier($refColumn) . ')'
      . ' on delete ' . $this->checkForeignKeyAction($onDelete)
      . ' on update ' . $this->checkForeignKeyAction($onUpdate)
    );
  }

  /**
   * Drops a foreign key from a table.
   *
   * @param string $table Name of the table.
   * @param string $column Name of the column referencing the other table.
   * @param string|null $name Name of the foreign key. Null: default name, see getForeignKeyName().
   *
   * @return void
   * @throws ModelInstallationException When a name is not valid.
   */
  protected function dropForeignKey(string $table, string $column, ?string $name = null): void
  {
    $this->db->execute(
      'alter table ' . $this->quoteIdentifier($table)
      . ' drop foreign key ' . $this->quoteIdentifier($name ?? static::getForeignKeyName($table, $column))
    );
  }

  /**
   * Returns the default name of a foreign key. Same as the one used by ModelSQLCommandsGenerator.
   *
   * @param string $table Name of the table.
   * @param string $column Name of the column referencing the other table.
   *
   * @return string Name of the foreign key.
   */
  public static function getForeignKeyName(string $table, string $column): string
  {
    return 'fk_' . md5($table . '_' . $column);
  }

  //////////////////////////////////////////////////////////////////
  // Internal helpers

  /**
   * Validates and quotes an SQL identifier (name of a table, column, index or foreign key).
   *
   * @param string $identifier The identifier.
   *
   * @return string Identifier quoted with backticks.
   * @throws ModelInstallationException When the identifier is not valid.
   */
  protected function quoteIdentifier(string $identifier): string
  {
    if (!preg_match('/^[A-Za-z0-9_$]{1,64}$/', $identifier)) {
      throw new ModelInstallationException("Invalid SQL identifier '{$identifier}'.");
    }
    return '`' . $identifier . '`';
  }

  /**
   * Validates and quotes a list of SQL identifiers.
   *
   * @param array<string> $identifiers The identifiers.
   *
   * @return string Comma-separated list of quoted identifiers.
   * @throws ModelInstallationException When the list is empty or an identifier is not valid.
   */
  protected function quoteIdentifierList(array $identifiers): string
  {
    if (empty($identifiers)) {
      throw new ModelInstallationException("List of columns must not be empty.");
    }
    return join(', ', array_map(fn($identifier) => $this->quoteIdentifier((string) $identifier), $identifiers));
  }

  /**
   * Checks an SQL column definition. Only one statement is allowed.
   *
   * @param string $definition The definition, e.g. 'varchar(255)'.
   *
   * @return string The trimmed definition.
   * @throws ModelInstallationException When the definition is empty or contains a semicolon.
   */
  protected function checkDefinition(string $definition): string
  {
    $definition = trim($definition);
    if ($definition === '' || str_contains($definition, ';')) {
      throw new ModelInstallationException("Invalid SQL column definition '{$definition}'.");
    }
    return $definition;
  }

  /**
   * Checks an action of a foreign key.
   *
   * @param string $action The action, e.g. 'CASCADE'.
   *
   * @return string The action in upper case.
   * @throws ModelInstallationException When the action is not one of FOREIGN_KEY_ACTIONS.
   */
  protected function checkForeignKeyAction(string $action): string
  {
    $action = strtoupper(trim($action));
    if (!in_array($action, self::FOREIGN_KEY_ACTIONS, true)) {
      throw new ModelInstallationException("Invalid foreign key action '{$action}'.");
    }
    return $action;
  }

  /**
   * Normalizes a list of indexes to the format: index name => list of column names.
   *
   * @param array<int|string, string|array<string>> $indexes See createTable().
   *
   * @return array<string, array<string>> Normalized list of indexes.
   */
  protected function normalizeIndexes(array $indexes): array
  {
    $normalized = [];
    foreach ($indexes as $name => $columns) {
      if (is_int($name)) {
        $columns = (array) $columns;
        $name = (string) reset($columns);
      }
      $normalized[(string) $name] = (array) $columns;
    }
    return $normalized;
  }
}
