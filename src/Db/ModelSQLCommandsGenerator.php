<?php

namespace Hubleto\Framework\Db;

use Hubleto\Framework\Core;
use Hubleto\Framework\Interfaces\ModelInterface;
use Hubleto\Framework\Migration;

class ModelSQLCommandsGenerator extends Core
{
  /**
   * Returns the schema of a model in the format used by helpers of Hubleto\Framework\Migration
   * (createTable(), addForeignKey(), ...). Used to generate migrations.
   *
   * @param ModelInterface $model The model.
   *
   * @return array{
   *   table: string,
   *   engine: string,
   *   columns: array<string, string>,
   *   indexes: array<string, array<string>>,
   *   uniques: array<string, array<string>>,
   *   foreignKeys: array<int, array{column: string, refTable: string, refColumn: string, onDelete: string, onUpdate: string}>
   * } Name of the table, SQL engine, column definitions, indexes and unique keys (name => columns) and foreign keys.
   * @throws \Exception When an index definition of a column cannot be parsed.
   */
  public function getMigrationDefinition(ModelInterface $model): array
  {
    $table = $model->getFullTableSqlName();
    $definition = [
      'table' => $table,
      'engine' => $model->getSqlEngine(),
      'columns' => [],
      'indexes' => [],
      'uniques' => [],
      'foreignKeys' => [],
    ];

    foreach ($model->getColumns() as $columnName => $column) {
      $createString = trim($column->sqlCreateString($table, $columnName));
      if ($createString === '') continue;
      $definition['columns'][$columnName] = trim(substr($createString, strlen("`{$columnName}`")));

      $indexString = trim($column->sqlIndexString($table, $columnName));
      if ($indexString === '') continue;
      if (!preg_match_all('/(?:index|key)\s+`([^`]+)`\s*\(([^)]*)\)/i', $indexString, $matches, PREG_SET_ORDER)) {
        throw new \Exception("Cannot parse index definition '{$indexString}' of column '{$columnName}' in table '{$table}'.");
      }
      foreach ($matches as $match) {
        preg_match_all('/`([^`]+)`/', $match[2], $indexColumns);
        $definition['indexes'][$match[1]] = $indexColumns[1];
      }
    }

    foreach ($model->indexes() as $indexName => $indexDef) {
      $indexColumns = [];
      foreach ($indexDef['columns'] as $key => $value) {
        $indexColumns[] = is_numeric($key) ? (string) $value : (string) $key;
      }
      if (empty($indexName) || is_numeric($indexName)) $indexName = $indexColumns[0];
      if ($indexDef['type'] == 'unique') $definition['uniques'][$indexName] = $indexColumns;
      else if ($indexDef['type'] == 'index') $definition['indexes'][$indexName] = $indexColumns;
    }

    foreach ($model->getColumns() as $columnName => $column) {
      $columnDefinition = $column->toArray();
      if (
        !($columnDefinition['disableForeignKey'] ?? false)
        && 'lookup' == $columnDefinition['type']
      ) {
        $definition['foreignKeys'][] = [
          'column' => $columnName,
          'refTable' => $this->getModel($columnDefinition['model'])->getFullTableSqlName(),
          'refColumn' => $columnDefinition['foreignKeyColumn'] ?? 'id',
          'onDelete' => $columnDefinition['foreignKeyOnDelete'] ?? 'RESTRICT',
          'onUpdate' => $columnDefinition['foreignKeyOnUpdate'] ?? 'RESTRICT',
        ];
      }
    }

    return $definition;
  }

  /**
   * [Description for getSqlCreateTableCommands]
   *
   * @return array
   *
   */
  public function getSqlCreateTableCommands(ModelInterface $model): array
  {

    $columns = $model->getColumns();

    $createSql = "create table `{$model->getFullTableSqlName()}` (\n";

    foreach ($columns as $columnName => $column) {
      $tmp = $column->sqlCreateString($model->getFullTableSqlName(), $columnName);
      if (!empty($tmp)) $createSql .= " {$tmp},\n";

    }

    // indexy
    foreach ($columns as $columnName => $column) {
      $tmp = $column->sqlIndexString($model->getFullTableSqlName(), $columnName);
      if (!empty($tmp)) $createSql .= " {$tmp},\n";
    }

    $createSql = substr($createSql, 0, -2) . ") ENGINE = {$model->getSqlEngine()}";

    $commands = [];
    $commands[] = "SET foreign_key_checks = 0";
    // $commands[] = "drop table if exists `{$model->getFullTableSqlName()}`";
    $commands[] = $createSql;
    $commands[] = "SET foreign_key_checks = 1";

    return $commands;

  }

  /**
   * Returns SQL commands for index creation
   *
   * @return array
   *
   */
  public function getSqlCreateIndexesCommands(ModelInterface $model): array
  {
    $commands = [];

    foreach ($model->indexes() as $indexOrConstraintName => $indexDef) {
      if (empty($indexOrConstraintName) || is_numeric($indexOrConstraintName)) {
        $indexOrConstraintName = md5(json_encode($indexDef) . uniqid());
      }

      $tmpColumns = "";

      foreach ($indexDef['columns'] as $tmpKey => $tmpValue) {
        if (!is_numeric($tmpKey)) {
          // v tomto pripade je nazov stlpca v kluci a vo value mozu byt dalsie nastavenia
          $tmpColumnName = $tmpKey;
          $tmpOrder = strtolower($tmpValue['order'] ?? 'asc');
          if (!in_array($tmpOrder, ['asc', 'desc'])) {
            $tmpOrder = 'asc';
          }
        } else {
          $tmpColumnName = $tmpValue;
          $tmpOrder = '';
        }

        $tmpColumns .=
          ($tmpColumns == '' ? '' : ', ')
          . '`' . $tmpColumnName . '`'
          . (empty($tmpOrder) ? '' : ' ' . $tmpOrder);
      }

      switch ($indexDef["type"]) {
        case "index":
          $commands[] ="
              alter table `" . $model->getFullTableSqlName() . "`
              add index `{$indexOrConstraintName}` ({$tmpColumns})
            ";
          break;
        case "unique":
          $commands[] = "
              alter table `" . $model->getFullTableSqlName() . "`
              add constraint `{$indexOrConstraintName}` unique ({$tmpColumns})
            ";
          break;
      }
    }

    return $commands;
  }

  /**
   * Get SQL commands for foreign key creation.
   *
   * @return array
   */
  public function getSqlCreateForeignKeysCommands(ModelInterface $model): array
  {
    $sql = '';
    foreach ($model->getColumns() as $colName => $column) {
      $columnDefinition = $column->toArray();

      if (
        !($columnDefinition['disableForeignKey'] ?? false)
        && 'lookup' == $columnDefinition['type']
      ) {
        $lookupModel = $this->getModel($columnDefinition['model']);
        $foreignKeyColumn = $columnDefinition['foreignKeyColumn'] ?? "id";
        $foreignKeyOnDelete = $columnDefinition['foreignKeyOnDelete'] ?? "RESTRICT";
        $foreignKeyOnUpdate = $columnDefinition['foreignKeyOnUpdate'] ?? "RESTRICT";

        $sql .= "
          ALTER TABLE `{$model->getFullTableSqlName()}`
          ADD CONSTRAINT `" . Migration::getForeignKeyName($model->getFullTableSqlName(), $colName) . "`
          FOREIGN KEY (`{$colName}`)
          REFERENCES `" . $lookupModel->getFullTableSqlName() . "` (`{$foreignKeyColumn}`)
          ON DELETE {$foreignKeyOnDelete}
          ON UPDATE {$foreignKeyOnUpdate};;
        ";
      }
    }

    $commands = [];
    if (!empty($sql)) {
      foreach (explode(';;', $sql) as $query) {
        $commands[] = trim($query);
      }
    }

    return $commands;
  }

  /**
   * Get SQL commands for foreign key removal.
   *
   * @return array
   */
  public function getSqlDropForeignKeysCommands(ModelInterface $model): array
  {
    $sql = '';
    foreach ($model->getColumns() as $colName => $column) {
      $columnDefinition = $column->toArray();

      if (
        !($columnDefinition['disableForeignKey'] ?? false)
        && 'lookup' == $columnDefinition['type']
      ) {
        $foreignKeyName = Migration::getForeignKeyName($model->getFullTableSqlName(), $colName);

        $sql .= "
          ALTER TABLE `{$model->getFullTableSqlName()}`
          DROP FOREIGN KEY `{$foreignKeyName}`;;
        ";
      }
    }

    $commands = [];
    if (!empty($sql)) {
      foreach (explode(';;', $sql) as $query) {
        $commands[] = trim($query);
      }
    }

    return $commands;
  }

  /**
   * Drop model's SQL table if it exists
   *
   * @return array
   *
   */
  public function getSqlDropTableIfExists(ModelInterface $model): array
  {
    $commands = [];
    $commands[] = "set foreign_key_checks = 0";
    $commands[] = "drop table if exists `" . $model->table . "`";
    $commands[] = "set foreign_key_checks = 1";
    return $commands;
  }


}