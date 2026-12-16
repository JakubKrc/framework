<?php

namespace Hubleto\Framework;

use Hubleto\Framework\Exceptions\NotEnoughPermissionsException;

/**
 * Record manager based on Laravel's Eloquent.
 */
class EloquentRecordManager extends \Illuminate\Database\Eloquent\Model implements Interfaces\RecordManagerInterface {
  protected $primaryKey = 'id';
  protected $guarded = [];
  public $timestamps = false;
  public static $snakeAttributes = false;

  public Model $model;

  public int $maxReadLevel = 2;

  /**
   * Set to true if prepareLookupQuery() reads the 'formRecord' URL param (the record of the form with the lookup).
   * Answers of the lookup are then cached separately for each form record. Otherwise they are shared by all forms.
   */
  public bool $lookupDependsOnFormRecord = false;

  /**
   * Returns the builder that refuses writes to models read-only while acting as another user
   * (see Model::$readonlyWhileUserActingIsActive).
   *
   * @param \Illuminate\Database\Query\Builder $query
   *
   * @return Db\EloquentBuilder
   */
  public function newEloquentBuilder($query)
  {
    return new Db\EloquentBuilder($query);
  }

  /**
   * Creates a new instance of the record manager, e.g. for records loaded from the database.
   * The Hubleto model is passed to the new instance, so Db\EloquentBuilder can check it.
   *
   * @param array $attributes
   * @param bool $exists
   *
   * @return static
   */
  public function newInstance($attributes = [], $exists = false)
  {
    $instance = parent::newInstance($attributes, $exists);
    if (isset($this->model)) $instance->model = $this->model;
    return $instance;
  }

  /**
   * Shortcut for the loader service.
   *
   * @return Loader
   * 
   */
  public function loader(): Interfaces\CoreInterface
  {
    return \Hubleto\Framework\Loader::getGlobalApp();
  }

  public function translate(string $string, array $vars = []): string
  {
    return $this->loader()->translate($string, $vars, 'RecordManager');
  }

  /**
   * [Description for prepareSelectsForReadQuery]
   *
   * @param mixed|null $query
   * @param int $level
   * @param array|null|null $includeRelations
   * 
   * @return array
   * 
   */
  public function prepareSelectsForReadQuery(mixed $query = null, int $level = 0, array|null $includeRelations = null): array
  {
    $selects = [];

    foreach ($this->model->getColumns() as $colName => $column) {
      $colDefinition = $column->toArray();
      if ((bool) ($colDefinition['hidden'] ?? false)) continue;

      if ($colDefinition['type'] == 'virtual') {
        $virtSql = $column->getProperty('sql');
        if (!empty($virtSql)) $selects[] = '(' . $virtSql . ') as `' . $colName . '`';
      } else {
        $selects[] = $this->model->table . '.' . $colName;

        if (isset($colDefinition['enumValues']) && is_array($colDefinition['enumValues'])) {
          $tmpSelect = "CASE";
          foreach ($colDefinition['enumValues'] as $eKey => $eVal) {
            $tmpSelect .= " WHEN `{$this->model->table}`.`{$colName}` = '{$eKey}' THEN '{$eVal}'";
          }
          $tmpSelect .= " ELSE '' END AS `_ENUM[{$colName}]`";

          $selects[] = $tmpSelect;
        }
      }
    }

    $selects[] = $level . ' as _LEVEL';
    $selects[] = $this->maxReadLevel . ' as _LEVEL_MAX';

    $lookupSqlValue = $this->model->getLookupSqlValue();
    $selects[] = '(' . str_replace('{%TABLE%}', $this->model->table, str_replace('[TABLE]', $this->model->table, $lookupSqlValue)) . ') as _LOOKUP';

    // LOOKUPS and RELATIONSHIPS
    foreach ($this->model->getColumns() as $columnName => $column) {
      $colDefinition = $column->toArray();
      if ($colDefinition['type'] == 'lookup') {
        $lookupModel = $this->model->getModel($colDefinition['model']);

        $selects[] =
          "(select _LOOKUP from ("
          . $lookupModel->record->prepareLookupQuery('')->toRawSql()
          . ") dummy where `id` = `{$this->table}`.`{$columnName}`) as `_LOOKUP[{$columnName}]`"
        ;
        $selects[] =
          "(select _LOOKUP_CLASS from ("
          . $lookupModel->record->prepareLookupQuery('')->toRawSql()
          . ") dummy where `id` = `{$this->table}`.`{$columnName}`) as `_LOOKUP_CLASS[{$columnName}]`"
        ;
        $selects[] =
          "(select _LOOKUP_COLOR from ("
          . $lookupModel->record->prepareLookupQuery('')->toRawSql()
          . ") dummy where `id` = `{$this->table}`.`{$columnName}`) as `_LOOKUP_COLOR[{$columnName}]`"
        ;
      }
    }

    return $selects;
  }

  /**
   * [Description for prepareJoinsForReadQuery]
   *
   * @param mixed|null $query
   * @param int $level
   * @param array|null|null $includeRelations
   * 
   * @return array
   * 
   */
  public function prepareJoinsForReadQuery(mixed $query = null, int $level = 0, array|null $includeRelations = null): array
  {
    $joins = [];

    // LOOKUPS and RELATIONSHIPS
    foreach ($this->model->getColumns() as $columnName => $column) {
      $colDefinition = $column->toArray();
      if ($colDefinition['type'] == 'lookup') {
        $lookupModel = $this->model->getModel($colDefinition['model']);
        $lookupDatabase = $lookupModel->record->getConnection()->getDatabaseName();
        $lookupTableName = $lookupModel->getFullTableSqlName();
        $joinAlias = 'join_' . $columnName;

        $joins[] = [
          $lookupDatabase . '.' . $lookupTableName . ' as ' . $joinAlias,
          $joinAlias . '.id',
          '=',
          $this->table . '.' . $columnName
        ];
      }
    }

    return $joins;
  }

  /**
   * Adds relations of the model to the read query (eager loading), recursively up to maxReadLevel.
   *
   * $includeRelations can contain nested relations in dot notation, e.g. ['TAGS', 'TAGS.TAG']. Then the
   * relations of TAGS are limited to TAG. A relation without nested entries (e.g. TAG here) includes all
   * its relations, up to maxReadLevel. A nested entry includes its parent too ('TAGS.TAG' includes TAGS).
   *
   * @param mixed|null $query
   * @param int $level
   * @param array|null $includeRelations If not null, only these relations will be included.
   *
   * @return mixed
   *
   */
  public function prepareRelationsForReadQuery(mixed $query = null, int $level = 0, array|null $includeRelations = null): mixed
  {

    foreach ($this->model->relations as $relName => $relDefinition) {
      $nestedIncludeRelations = null;

      if (is_array($includeRelations)) {
        $nestedIncludeRelations = [];
        foreach ($includeRelations as $includeRelation) {
          if (is_string($includeRelation) && str_starts_with($includeRelation, $relName . '.')) {
            $nestedIncludeRelations[] = substr($includeRelation, strlen($relName) + 1);
          }
        }

        if (!in_array($relName, $includeRelations) && empty($nestedIncludeRelations)) continue;

        // no nested entries: all relations of the relation are included
        if (empty($nestedIncludeRelations)) $nestedIncludeRelations = null;
      }

      $relModel = new $relDefinition[1]();
      $relModel->record->maxReadLevel = $this->maxReadLevel;

      if ($level < $this->maxReadLevel) {
        $query->with([$relName => function($q) use($relModel, $level, $nestedIncludeRelations) {
          return $relModel->record->prepareReadQuery($q, $level + 1, $nestedIncludeRelations);
        }]);
      }
    }

    return $query;
  }

  /**
   * Prepares the read query for fetching records.
   *
   * @param mixed|null $query Leave empty for default behaviour.
   * @param int $level Level of recursion for including relations.
   * @param array|null $includeRelations If not null, only these relations will be included in the read query.
   *
   * @return mixed
   *
   */
  public function prepareReadQuery(mixed $query = null, int $level = 0, array|null $includeRelations = null): mixed
  {
    if ($query === null) $query = $this;

    $selects = $this->prepareSelectsForReadQuery($query, $level, $includeRelations);
    $joins = $this->prepareJoinsForReadQuery($query, $level, $includeRelations);

    // TODO: Toto je pravdepodobne potencialna SQL injection diera. Opravit.
    $query = $query->selectRaw(join(",\n", $selects));

    foreach ($joins as $join) {
      $query->leftJoin($join[0], $join[1], $join[2], $join[3]);
    }

    $query = $this->prepareRelationsForReadQuery($query, $level, $includeRelations);

    return $query;
  }

  /**
   * Calls recordRead() method filtered by provided record UID.
   * In most cases, record UID equals to record ID.
   *
   * @param mixed $uid
   * 
   * @return array
   * 
   */
  public function recordReadByUid(mixed $uid): array
  {
    $id = (int) $uid;
    $query = $this->prepareReadQuery()->where($this->table . '.id', $id);
    $item = $this->recordRead($query);
    return $item;
  }

  /**
   * Calls recordReadMany() to loads records to be displayed in table.
   *
   * @param string $fulltextSearch
   * @param array $columnSearch
   * @param array $orderBy
   * @param int $itemsPerPage
   * @param int $page
   * @param string $view
   * @param mixed 
   * 
   * @return array
   * 
   */
  public function loadTableData(
    string $fulltextSearch = '',
    array $columnSearch = [],
    array $orderBy = [],
    int $itemsPerPage = 15,
    int $page = 0,
    string $view = ''
  ): array
  {
    if ($view == 'tree') {
      return $this->loadTableDataAsTree($fulltextSearch, $columnSearch, $orderBy);
    }

    $this->maxReadLevel = $this->model->getMaxReadLevelForLoadTableData();
    $includeRelations = $this->model->getRelationsIncludedInLoadTableData();

    $query = $this->prepareReadQuery(null, 0, $includeRelations);
    $query = $this->addUrlFiltersToQuery($query);
    $query = $this->addFulltextSearchToQuery($query, $fulltextSearch);
    $query = $this->addColumnSearchToQuery($query, $columnSearch);
    $query = $this->addOrderByToQuery($query, $orderBy);
    $tableData = $this->recordReadMany($query, $itemsPerPage, $page);

    foreach ($tableData['records'] as $key => $record) {
      $tableData['records'][$key] = $this->model->onAfterLoadRecord($record);
    }

    $tableData['records'] = $this->model->onAfterLoadRecords($tableData['records']);

    if ($view == 'tree-list') {
      // title-only tree, built from the same filters as the table (without pagination)
      $query = $this->prepareReadQuery(null, 0, $includeRelations);
      $query = $this->addUrlFiltersToQuery($query);
      $allRecords = $query->get()->toArray();
      $tableData['tree'] = $this->model->convertRecordsToTree($allRecords);
    }

    return $tableData;
  }

  /**
   * Loads records for the tree view of a table (Table with view='tree'), see Model::describeTree().
   *
   * Lazy trees (Description\Tree::$lazy) load only children of one node: the roots, or the children of the node
   * given in the URL param treeParentId. The whole tree is loaded when the tree is not lazy, when the URL param
   * treeExpandAll is set, or when searching: then the matching records and all their ancestors are returned.
   * Each record gets _TREE_ID_PARENT and _TREE_CHILDREN_COUNT. Filters of the table (URL params) are applied.
   *
   * @param string $fulltextSearch
   * @param array $columnSearch
   * @param array $orderBy
   *
   * @return array [ 'records' => [...], 'treeMode' => 'lazy'|'full', 'treeParentId' => int, 'treeParentColumn' => string, 'treeSearch' => bool ]
   */
  public function loadTableDataAsTree(string $fulltextSearch = '', array $columnSearch = [], array $orderBy = []): array
  {
    $router = \Hubleto\Framework\Loader::getGlobalApp()->router();

    $tree = $this->model->describeTree();
    $parentColumn = $tree->parentColumn;
    $pathColumn = $tree->pathColumn;
    $treeParentId = $router->urlParamAsInteger('treeParentId');
    $expandAll = $router->urlParamAsBool('treeExpandAll');
    $searching = trim($fulltextSearch) != '' || count(array_filter($columnSearch, fn($v) => $v !== '' && $v !== null && $v !== [])) > 0;

    if (!empty($tree->orderBy)) $orderBy = $tree->orderBy;

    $this->maxReadLevel = $this->model->getMaxReadLevelForLoadTableData();
    $includeRelations = $this->model->getRelationsIncludedInLoadTableData();

    $baseQuery = function () use ($includeRelations) {
      return $this->addUrlFiltersToQuery($this->prepareReadQuery(null, 0, $includeRelations));
    };

    $query = $baseQuery();
    $query = $this->addFulltextSearchToQuery($query, $fulltextSearch);
    $query = $this->addColumnSearchToQuery($query, $columnSearch);
    $query = $this->addOrderByToQuery($query, $orderBy);

    $loadFullTree = $searching || $expandAll || !$tree->lazy;

    if (!$loadFullTree) {
      if ($treeParentId > 0) {
        $query = $query->where($this->table . '.' . $parentColumn, $treeParentId);
      } else {
        $query = $query->where(function ($q) use ($parentColumn) {
          $q->whereNull($this->table . '.' . $parentColumn)->orWhere($this->table . '.' . $parentColumn, 0);
        });
      }
    }

    $records = $this->recordReadMany($query->limit($tree->maxNodes), 0, 0)['records'] ?? [];
    $records = array_values(array_filter($records, fn($r) => isset($r['id']))); // skip records without read permission

    if ($searching) {
      // add ancestors of the matching records, so that the matches can be shown in the tree
      $loadedIds = [];
      foreach ($records as $key => $record) {
        $loadedIds[(int) ($record['id'] ?? 0)] = true;
        $records[$key]['_TREE_MATCH'] = true;
      }

      $missingIds = [];
      foreach ($records as $record) {
        if ($pathColumn != '' && !empty($record[$pathColumn])) {
          foreach (explode('/', trim((string) $record[$pathColumn], '/')) as $idAncestor) {
            if ((int) $idAncestor > 0 && !isset($loadedIds[(int) $idAncestor])) $missingIds[(int) $idAncestor] = true;
          }
        }
        $idParent = (int) ($record[$parentColumn] ?? 0);
        if ($idParent > 0 && !isset($loadedIds[$idParent])) $missingIds[$idParent] = true;
      }

      while (count($missingIds) > 0 && count($records) < $tree->maxNodes) {
        $ancestors = $this->recordReadMany(
          $this->addOrderByToQuery($baseQuery()->whereIn($this->table . '.id', array_keys($missingIds)), $orderBy),
          0, 0
        )['records'] ?? [];

        $missingIds = [];
        if (count($ancestors) == 0) break;
        foreach ($ancestors as $ancestor) {
          $idAncestor = (int) ($ancestor['id'] ?? 0);
          if ($idAncestor <= 0 || isset($loadedIds[$idAncestor])) continue;
          $loadedIds[$idAncestor] = true;
          $records[] = $ancestor;
          $idParent = (int) ($ancestor[$parentColumn] ?? 0);
          if ($idParent > 0 && !isset($loadedIds[$idParent])) $missingIds[$idParent] = true;
        }
      }
    }

    // number of children of each node (only children matching the filters of the table)
    $ids = array_values(array_filter(array_map(fn($r) => (int) ($r['id'] ?? 0), $records)));
    $childrenCount = [];
    if (count($ids) > 0) {
      foreach ($baseQuery()->whereIn($this->table . '.' . $parentColumn, $ids)->pluck($this->table . '.' . $parentColumn) as $idParent) {
        $childrenCount[(int) $idParent] = ($childrenCount[(int) $idParent] ?? 0) + 1;
      }
    }

    foreach ($records as $key => $record) {
      $record = $this->model->onAfterLoadRecord($record);
      $record['_TREE_ID_PARENT'] = (int) ($record[$parentColumn] ?? 0);
      $record['_TREE_CHILDREN_COUNT'] = $childrenCount[(int) ($record['id'] ?? 0)] ?? 0;
      $records[$key] = $record;
    }

    $records = $this->model->onAfterLoadRecords($records);
    if (method_exists($this->model, 'onAfterLoadTreeRecords')) {
      $records = $this->model->onAfterLoadTreeRecords($records);
    }

    return [
      'records' => array_values($records),
      'treeMode' => $loadFullTree ? 'full' : 'lazy',
      'treeParentId' => $loadFullTree ? 0 : $treeParentId,
      'treeParentColumn' => $parentColumn,
      'treeSearch' => $searching,
      'treeDefaultExpandedLevels' => $tree->defaultExpandedLevels,
    ];
  }

  /**
   * Calls recordReadMany() to loads records to be displayed in tree.
   * Used by Tree.tsx component
   *
   * @param string $fulltextSearch
   * @param array $orderBy
   * @param mixed 
   * 
   * @return array
   * 
   */
  public function loadTreeData(
    string $fulltextSearch = '',
    array $orderBy = []
  ): array
  {
    $this->maxReadLevel = $this->model->getMaxReadLevelForLoadTableData();
    $includeRelations = $this->model->getRelationsIncludedInLoadTableData();

    $query = $this->prepareReadQuery(null, 0, $includeRelations);
    $query = $this->addUrlFiltersToQuery($query);
    $query = $this->addFulltextSearchToQuery($query, $fulltextSearch);
    $query = $this->addOrderByToQuery($query, $orderBy);
    $data = $this->recordReadMany($query, 0, 0);

    foreach ($data['records'] as $key => $record) {
      $data['records'][$key] = $this->model->onAfterLoadRecord($record);
    }

    $data['records'] = $this->model->onAfterLoadRecords($data['records']);
    $data['nodes'] = $this->model->convertRecordsToTree($data['records']);

    return $data;
  }

  /**
   * Calls recordRead() to load data for the form
   *
   * @param mixed $uid
   *
   * @return array
   *
   */
  public function loadFormData(mixed $uid): array
  {
    $id = (int) $uid;
    $this->maxReadLevel = $this->model->getMaxReadLevelForLoadFormData();
    $includeRelations = $this->model->getRelationsIncludedInLoadFormData();

    $query = $this->prepareReadQuery(null, 0, $includeRelations);
    $query = $query->where($this->table . '.id', $id);

    $record = $this->recordRead($query);

    return $record;
  }

  /**
   * Prepares the lookup query for fetching records.
   *
   * @param string $search String to filter lookup values.
   *
   * @return mixed
   *
   */
  public function prepareLookupQuery(string $search): mixed
  {
    $query = $this;

    if (!empty($search)) {
      $query = $query->having('_LOOKUP', 'like', '%'.$search.'%');
    }

    $selectRaw = [];
    $selectRaw[] = $this->table . '.*';

    $lookupSqlValue = $this->model->getLookupSqlValue();
    $selectRaw[] = '(' . str_replace('{%TABLE%}', $this->table, str_replace('[TABLE]', $this->table, $lookupSqlValue)) . ') as _LOOKUP';

    $selectRaw[] = '"" as _LOOKUP_CLASS';

    if ($this->model->hasColumn('color')) {
      $selectRaw[] = 'color as _LOOKUP_COLOR';
    } else {
      $selectRaw[] = '"" as _LOOKUP_COLOR';
    }

    $query = $query->selectRaw(join(',', $selectRaw));

    // foreach ($this->model->relations as $relationName => $relation) $query = $query->with($relationName);

    return $query;
  }

  /**
   * [Description for prepareLookupData]
   *
   * @param array $dataRaw List of raw records loaded from the database.
   *
   * @return array
   *
   */
  public function prepareLookupData(array $dataRaw): array
  {
    $data = [];

    foreach ($dataRaw as $key => $value) {
      $data[$key]['_LOOKUP'] = $this->model->getLookupValue($value);
      $data[$key]['_LOOKUP_DETAILS'] = $this->model->getLookupDetails($value);
      if (!empty($value['_LOOKUP_CLASS'])) $data[$key]['_LOOKUP_CLASS'] = $value['_LOOKUP_CLASS'];
      if (!empty($value['_LOOKUP_COLOR'])) $data[$key]['_LOOKUP_COLOR'] = $value['_LOOKUP_COLOR'];
      if (isset($value['id'])) {
        $data[$key]['id'] = Helper::encrypt($value['id']);
      }

      $lookupUrlDetail = $this->model->getRecordDetailUrl($value);
      if (!empty($lookupUrlDetail)) {
        $id = $value['id'];
        $data[$key]['_URL_DETAIL'] = str_replace('{%ID%}', $id, str_replace('[ID]', $id, $lookupUrlDetail));
      }
    }

    return $data;
  }

  /**
   * [Description for addUrlFiltersToQuery]
   *
   * @param mixed $query
   * 
   * @return mixed
   * 
   */
  public function addUrlFiltersToQuery(mixed $query): mixed
  {
    return $query;
  }

  /**
   * [Description for addFulltextSearchToQuery]
   *
   * @param mixed $query
   * @param string $fulltextSearch
   *
   * @return mixed
   *
   */
  public function addFulltextSearchToQuery(mixed $query, string $fulltextSearch): mixed
  {
    if (!empty($fulltextSearch)) {
      foreach ($this->model->getColumns() as $columnName => $column) {
        $enumValues = $column->getEnumValues();
        if (count($enumValues) > 0) {
          $query->orHaving('_ENUM[' . $columnName . ']', 'like', "%{$fulltextSearch}%");
        } else if ($column->getType() == 'lookup') {
          $query->orHaving('_LOOKUP[' . $columnName . ']', 'like', "%{$fulltextSearch}%");
        } else {
          $query->orHaving($columnName, 'like', "%{$fulltextSearch}%");
        }
      }
    }

    return $query;
  }

  /**
   * [Description for addColumnSearchToQuery]
   *
   * @param mixed $query
   * @param array $columnSearch
   *
   * @return mixed
   *
   */
  public function addColumnSearchToQuery(mixed $query, array $columnSearch): mixed
  {
    if (count($columnSearch) > 0) {
      foreach ($this->model->getColumns() as $columnName => $column) {
        if (!empty($columnSearch[$columnName])) {
          $searchValues = [];
          $searchGlue = 'OR';

          if (is_array($columnSearch[$columnName])) {
            $searchValues = $columnSearch[$columnName];
            $searchGlue = array_shift($searchValues);
          } else {
            $searchValues = [ $columnSearch[$columnName] ];
          }

          $query = $query->having(function($q) use ($column, $columnName, $searchValues, $searchGlue) {
            foreach ($searchValues as $searchValue) {
              $searchValue = trim($searchValue);
              $negate = false;
              if (substr($searchValue, 0, 1) === "!") {
                $negate = true;
                $searchValue = substr($searchValue, 1);
              }

              $enumValues = $column->getEnumValues();
              if (count($enumValues) > 0) {
                switch ($searchGlue) {
                  case 'OR':
                  default:
                    if ($negate) {
                      $q = $q->orhaving('_ENUM[' . $columnName . ']', 'not like', "%{$searchValue}%");
                    } else {
                      $q = $q->orHaving('_ENUM[' . $columnName . ']', 'like', "%{$searchValue}%");
                    }
                  break;
                  case 'AND':
                    if ($negate) {
                      $q = $q->having('_ENUM[' . $columnName . ']', 'not like', "%{$searchValue}%");
                    } else {
                      $q = $q->having('_ENUM[' . $columnName . ']', 'like', "%{$searchValue}%");
                    }
                  break;
                }
              } else if ($column->getSearchAlgorithm() == 'lookup') {
                switch ($searchGlue) {
                  case 'OR':
                  default:
                    if ($negate) {
                      $q = $q->orHaving('_LOOKUP[' . $columnName . ']', 'not like', "%{$searchValue}%");
                    } else {
                      $q = $q->orHaving('_LOOKUP[' . $columnName . ']', 'like', "%{$searchValue}%");
                    }
                  break;
                  case 'AND':
                    if ($negate) {
                      $q = $q->having('_LOOKUP[' . $columnName . ']', 'not like', "%{$searchValue}%");
                    } else {
                      $q = $q->having('_LOOKUP[' . $columnName . ']', 'like', "%{$searchValue}%");
                    }
                  break;
                }
              } else if ($column->getSearchAlgorithm() == 'number') {
                $tmpSearchValue = trim(str_replace(' ', '', str_replace(',', '.', $searchValue)));
                preg_match('/(.*?)([\\d\\.]+)/', $tmpSearchValue, $m);

                $operation = $m[1];
                $value = (float) $m[2];
                
                if (empty($operation)) $operation = '=';

                switch ($searchGlue) {
                  case 'OR':
                  default:
                    $q = $q->orHaving($columnName, $operation, $value);
                  break;
                  case 'AND':
                    $q = $q->having($columnName, $operation, $value);
                  break;
                }
              } else if (in_array($column->getSearchAlgorithm(), ['date', 'datetime', 'time'])) {
                // if (is_array($searchValue)) {
                //   if (count($searchValue) == 1) {
                //     $from = $to = $searchValue[0];
                //   } else if (count($searchValue) == 2) {
                //     list($from, $to) = $searchValue;
                //   }

                //   $q->having($columnName, '>=', date('Y-m-d 00:00:00', strtotime((string) $from)));
                //   $q->having($columnName, '<=', date('Y-m-d 23:59:59', strtotime((string) $to)));
                // }

                $tmpSearchValue = trim(str_replace(' ', '', str_replace(',', '.', $searchValue)));
                preg_match('/(.*?)([\\d\\.-]+)/', $tmpSearchValue, $m);

                $operation = $m[1];
                $value = $m[2];

                if (empty($operation)) $operation = '=';

                if ($column->getType() == 'datetime' && strpos($value, ' ') === false) {
                  if (in_array($operation, ['>', '>='])) $value = date('Y-m-d 00:00:00', strtotime($value));
                  if (in_array($operation, ['<', '<='])) $value = date('Y-m-d 23:59:59', strtotime($value));
                }

                if ($column->getType() == 'date') {
                  $value = date('Y-m-d', strtotime($value));
                }

                switch ($searchGlue) {
                  case 'OR':
                  default:
                    $q = $q->orHaving($columnName, $operation, $value);
                  break;
                  case 'AND':
                    $q = $q->having($columnName, $operation, $value);
                  break;
                }
              } else if ($column->getSearchAlgorithm() == 'boolean') {
                switch ($searchGlue) {
                  case 'OR':
                  default:
                    $q = $q->orHaving($columnName, $searchValue === "true");
                  break;
                  case 'AND':
                    $q = $q->having($columnName, $searchValue === "true");
                  break;
                }
              } else if ($column->getSearchAlgorithm() == 'text') {
                $searchValue = trim($searchValue);
                switch ($searchGlue) {
                  case 'OR':
                  default:
                    if ($negate) {
                      $q = $q->orHaving($columnName, 'not like', "%{$searchValue}%");
                    } else {
                      $q = $q->orHaving($columnName, 'like', "%{$searchValue}%");
                    }
                  break;
                  case 'AND':
                    if ($negate) {
                      $q = $q->having($columnName, 'not like', "%{$searchValue}%");
                    } else {
                      $q = $q->having($columnName, 'like', "%{$searchValue}%");
                    }
                  break;
                }
              }
            }
          });
        }
      }
    }

    return $query;
  }

  /**
   * [Description for addOrderByToQuery]
   *
   * @param mixed $query
   * @param array $orderBy
   *
   * @return mixed
   *
   */
  public function addOrderByToQuery(mixed $query, array $orderBy): mixed
  {
    if (isset($orderBy['field']) && isset($orderBy['direction'])) {
      if (is_array($orderBy['field'])) {
        foreach ($orderBy['field'] as $key => $field) {
          $query->orderBy($field, $orderBy['direction'][$key] ?? 'asc');
        }
      } else {
        $query->orderBy($orderBy['field'], $orderBy['direction']);
      }
    }

    return $query;
  }

  /**
   * Loads many records from the database and applies pagination and permissions.
   *
   * @param mixed $query
   * @param int $itemsPerPage
   * @param int $page
   *
   * @return array
   *
   */
  public function recordReadMany(mixed $query, int $itemsPerPage, int $page): array
  {
    if ($itemsPerPage > 0) {
      $data = $query->paginate(
        $itemsPerPage,
        ['*'],
        'page',
        $page
      )->toArray();

      $data['records'] = $data['data'];
      unset($data['data']);
    } else {
      $data = [ 'records' => $query->get()?->toArray() ];
    }

    foreach ($data['records'] as $key => $record) {
      $permissions = $this->model->getPermissions($record);
      if (!$permissions[1]) {
        $data['records'][$key] = [ '_PERMISSIONS' => $permissions ];
      } else {
        $data['records'][$key]['_PERMISSIONS'] = $permissions;
      }
    }

    // Laravel pagination
    if (!is_array($data)) $data = [];
    if (!is_array($data['records'])) $data['records'] = [];

    return $data;
  }

  /**
   * Performs reading from the database and applise permissions.
   *
   * @param mixed $query
   *
   * @return array
   *
   */
  public function recordRead(mixed $query): array {
    $record = $query->first()?->toArray();
    if (!is_array($record)) $record = [];

    $permissions = $this->model->getPermissions($record);
    if (!$permissions[1]) {
      // cannot read
      throw new NotEnoughPermissionsException($this->translate("Cannot read record. Not enough permissions."));
    };

    if ($record != []) {
      $record = $this->recordEncryptIds($record);
      $record['_PERMISSIONS'] = $permissions;
      $record['_RELATIONS'] = array_keys($this->model->relations);
    }

    $record = $this->model->onAfterLoadRecord($record);

    return $record;
  }

  /**
   * [Description for recordEncryptIds]
   *
   * @param array $record
   *
   * @return array
   *
   */
  public function recordEncryptIds(array $record): array
  {

    foreach ($this->model->getColumns() as $colName => $column) {
      $colDefinition = $column->toArray();
      if (($colName == 'id' || $colDefinition['type'] == 'lookup') && isset($record[$colName]) && $record[$colName] !== null) {
        $record[$colName] = Helper::encrypt($record[$colName]);
      }
    }

    $record['_idHash_'] =  Helper::encrypt($record['id'] ?? '', '', true);

    return $record;
  }

  /**
   * [Description for recordDecryptIds]
   *
   * @param array $record
   *
   * @return array
   *
   */
  public function recordDecryptIds(array $record): array
  {
    foreach ($this->model->getColumns() as $colName => $column) {
      $colDefinition = $column->toArray();
      if ($colName == 'id' || $colDefinition['type'] == 'lookup') {
        if (isset($record[$colName]) && $record[$colName] !== null && is_string($record[$colName])) {
          $record[$colName] = Helper::decrypt($record[$colName]);
        }
      }
    }

    foreach ($this->model->relations as $relName => $relDefinition) {
      if (!isset($record[$relName]) || !is_array($record[$relName])) continue;

      list($relType, $relModelClass) = $relDefinition;
      $relModel = new $relModelClass();

      switch ($relType) {
        case Model::HAS_MANY:
          foreach ($record[$relName] as $subKey => $subRecord) {
            $record[$relName][$subKey] = $relModel->record->recordDecryptIds($record[$relName][$subKey]);
          }
        break;
        case Model::HAS_ONE:
          $record[$relName] = $relModel->record->recordDecryptIds($record[$relName]);
        break;
      }
    }

    return $record;
  }

  /**
   * [Description for recordCreate]
   *
   * @param array $record
   *
   * @return array
   *
   */
  public function recordCreate(array $record, $useProvidedRecordId = false): array
  {
    $record = $this->model->onBeforeCreate($record);
    if (!$useProvidedRecordId) unset($record['id']);
    $normalizedRecord = $this->recordNormalize($record);
    $record['id'] = $this->create($normalizedRecord)->id;
    $record = $this->model->onAfterCreate($record);
    return $record;
  }

  /**
   * [Description for recordUpdate]
   *
   * @param array $record
   * @param array $originalRecord
   *
   * @return array
   *
   */
  public function recordUpdate(array $record, array $originalRecord = []): array
  {
    $recordId = (int) ($record['id'] ?? 0);
    if ($recordId <= 0) return [];

    $record = $this->model->onBeforeUpdate($record);
    $normalizedRecord = $this->recordNormalize($record);
    $this->find($recordId)->update($normalizedRecord);
    $record = $this->model->onAfterUpdate($originalRecord, $record);
    return $record;
  }

  /**
   * [Description for recordDelete]
   *
   * @param int|string $id
   *
   * @return int
   *
   */
  public function recordDelete(int|string $id): int
  {
    $this->model->onBeforeDelete((int) $id);

    $record = $this->recordRead($this->where('id', $id));
    $permissions = $this->model->getPermissions($record);
    if (!$permissions[3]) { // cannot delete
      throw new Exceptions\NotEnoughPermissionsException($this->translate("Cannot delete. Not enough permissions."));
    }

    $rowsDeleted = $this->where('id', $id)->delete();

    $this->model->onAfterDelete((int) $id);

    return $rowsDeleted;
  }

  /**
   * [Description for recordSave]
   *
   * @param array $record
   * @param int $idMasterRecord
   * @param array $saveRelations
   * @param string $relation
   *
   * @return array
   *
   */
  public function recordSave(array $record, int $idMasterRecord = 0, array $saveRelations = [], string $relation = ''): array
  {

    $id = (int) ($record['id'] ?? 0);
    $isCreate = ($id <= 0);

    if ($id <= 0) {
      $permissions = $this->model->getPermissions($record);
    } else {
      $originalRecord = $this->where($this->table . '.id', $id)->first()?->toArray();
      $permissions = $this->model->getPermissions($originalRecord);
    }

    if (
      ($id <= 0 && !$permissions[0]) // cannot create
      || ($id > 0 && !$permissions[2]) // cannot update
    ) {
      throw new \Hubleto\Framework\Exceptions\NotEnoughPermissionsException($this->translate("Cannot save. Not enough permissions."));
    }

    $savedRecord = $record;
    if ($idMasterRecord == 0) $this->recordValidate($savedRecord, $saveRelations);

    try {

      $columns = $this->model->getColumns();

      foreach ($savedRecord as $key => $value) {
        $useMasterRecordId = false;
        if (isset($value['_useMasterRecordId_'])) $useMasterRecordId = $value['_useMasterRecordId_'];
        if (isset($columns[$key]) && is_array($value) && $useMasterRecordId) {
          $savedRecord[$key] = $idMasterRecord;
        }
      }

      if ((bool) ($record['_toBeDeleted_'] ?? false)) {
        if ((int) ($savedRecord['id'] ?? 0) > 0) {
          $this->recordDelete((int) $savedRecord['id']);
        }
        return [];
      } else if ($isCreate) {
        $savedRecord = $this->recordCreate($savedRecord);
      } else {
        $savedRecord = $this->recordUpdate($savedRecord, $originalRecord);
      }

      foreach ($this->model->relations as $relName => $relDefinition) {
        $tmpRelation = $relation . ($relation == '' ? '' : '.') . $relName;

        if (!in_array($tmpRelation, $saveRelations)) continue;

        if (isset($record[$relName]) && is_array($record[$relName])) {
          list($relType, $relModelClass) = $relDefinition;
          $relModel = new $relModelClass();
          switch ($relType) {
            case Model::HAS_MANY:
              foreach ($record[$relName] as $subKey => $subRecord) {
                if (is_array($subRecord)) {
                  $subRecord = $relModel->record->recordSave($subRecord, $savedRecord['id'], $saveRelations, $tmpRelation);
                  $savedRecord[$relName][$subKey] = $subRecord;
                }
              }
            break;
            case Model::HAS_ONE:
              if (is_array($record[$relName])) {
                $subRecord = $relModel->record->recordSave($record[$relName], $savedRecord['id'], $saveRelations, $tmpRelation);
                $savedRecord[$relName] = $subRecord;
              }
            break;
          }
        }
      }

    } catch (\Illuminate\Database\QueryException $e) {
      if ($e->getCode() == 23000) {
        $errorMessage = $this->translate("A field contains a value that already exists.");
        throw new Exceptions\DBDuplicateEntryException($errorMessage, (int) $e->getCode(), $e);
      } else {
        throw $e;
      }
    } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
      if ($e->errorInfo[1] == 1062) {
        $columns = $this->model->getColumns();

        preg_match("/Duplicate entry '(.*?)' for key '(.*?)'/", $e->errorInfo[2], $m);
        $invalidIndex = $m[2];
        $invalidValue = $m[1];
        $invalidIndexName = $columns[$invalidIndex]->getTitle();

        $errorMessage = $this->translate("Value '{{ value }}' for {{ field }} already exists.", ['value' => $invalidValue, 'field' => $invalidIndexName]);

        throw new Exceptions\DBException($errorMessage, (int) $e->getCode(), $e);
      } else {
        throw $e;
      }
    }

    return $savedRecord;
  }

  /**
   * [Description for recordValidate]
   *
   * @param array $record
   * @param array $validateRelations
   * @param string $relation
   *
   * @return array
   *
   */
  public function recordValidate(array $record, array $validateRelations = [], string $relation = ''): array
  {
    $record = $this->model->onBeforeValidate($record);

    $readableInvalidInputs = [];
    $invalidInputs = [];

    foreach ($this->model->getColumns() as $colName => $column) {
      if (
        $column->getRequired()
        && (!isset($record[$colName]) || $column->isEmpty($record[$colName]))
      ) {
        $readableInvalidInputs[] = $this->translate("{{ field }} is required.", ['field' => $this->model->shortName . '.' . $column->getTitle()]);

        $invalidInputs[] = ['name' => $this->model->shortName . "." . $colName, 'id' => $record['id'] ?? -1];
      } else if (isset($record[$colName]) && !$column->validate($record[$colName])) {
        $readableInvalidInputs[] = $this->translate("{{ field }} contains invalid value.", ['field' => $this->model->shortName . '.' . $column->getTitle()]);

        // todo
        $invalidInputs[] = ['name' => $this->model->shortName . "." . $colName, 'id' => $record['id'] ?? -1];
      }
    }

    if (!empty($readableInvalidInputs)) {
      throw new Exceptions\RecordSaveException(join("\n", $readableInvalidInputs), $invalidInputs);
    }

    foreach ($this->model->relations as $relName => $relDefinition) {
      $tmpRelation = $relation . ($relation == '' ? '' : '.') . $relName;

      if (!in_array($tmpRelation, $validateRelations)) continue;

      if (isset($record[$relName]) && is_array($record[$relName])) {
        list($relType, $relModelClass) = $relDefinition;
        $relModel = new $relModelClass();
        switch ($relType) {
          case Model::HAS_MANY:
            foreach ($record[$relName] as $subKey => $subRecord) {
              if (is_array($subRecord) && empty($subRecord['_toBeDeleted_'])) {
                $subRecord = $relModel->record->recordValidate($subRecord, $validateRelations, $tmpRelation);
              }
            }
          break;
          case Model::HAS_ONE:
            if (is_array($record[$relName]) && empty($record[$relName]['_toBeDeleted_'])) {
              $subRecord = $relModel->record->recordValidate($record[$relName], $validateRelations, $tmpRelation);
            }
          break;
        }
      }
    }

    $record = $this->model->onAfterValidate($record);

    return $record;
  }

  /**
   * [Description for recordNormalize]
   *
   * @param array $record
   *
   * @return array
   *
   */
  public function recordNormalize(array $record): array {
    $columns = $this->model->getColumns();

    foreach ($record as $colName => $colValue) {
      if (!isset($columns[$colName])) {
        unset($record[$colName]);
      } else {
        $colDefinition = $columns[$colName]->toArray();
        if ($colDefinition['type'] == 'virtual') {
          unset($record[$colName]);
        } else {
          $record[$colName] = $columns[$colName]->normalize($record[$colName]);
          // if ($record[$colName] === null) unset($record[$colName]);
        }
      }
    }

    foreach ($columns as $colName => $column) {
      if (!isset($record[$colName])) {
        $nullValue = $column->getNullValue();
        if ($nullValue !== null) $record[$colName] = $nullValue;
      }
    }

    return $record;
  }

}
