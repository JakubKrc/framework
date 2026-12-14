<?php

namespace Hubleto\Framework\Description;


/**
 * Description of the tree view of a model (Table with view='tree'), returned by Model::describeTree().
 */
class Tree implements \JsonSerializable
{

  /** @property array{ title: string, subTitle: string, addButtonText: string, showHeader: bool, showFooter: bool, showFilter: bool, showHeaderTitle: bool } */
  public array $ui = [
    'title' => '',
    'showFulltextSearch' => true,
  ];

  /** Column referencing the parent record. */
  public string $parentColumn = 'id_parent';

  /** Column with the title of a node (for the title-only view 'tree-list'), empty = the lookup value. */
  public string $titleColumn = '';

  /** Order of siblings, e.g. ['field' => 'number', 'direction' => 'asc']. Empty = order of the table. */
  public array $orderBy = [];

  /**
   * Optional column with the materialized path of the node (e.g. '/1/5/23/'). Speeds up loading of ancestors
   * and allows summing values of all descendants with one query.
   */
  public string $pathColumn = '';

  /** Load children only when a node is expanded (recommended for large trees). */
  public bool $lazy = true;

  /** Number of levels expanded when the tree is shown for the first time. */
  public int $defaultExpandedLevels = 0;

  /** Maximum number of nodes loaded at once (whole tree, search results). */
  public int $maxNodes = 5000;

  /**
   * [Description for jsonSerialize]
   *
   * @return array
   * 
   */
  public function jsonSerialize(): array
  {
    $json = [];
    $json['ui'] = $this->ui;
    $json['parentColumn'] = $this->parentColumn;
    $json['titleColumn'] = $this->titleColumn;
    $json['orderBy'] = $this->orderBy;
    $json['pathColumn'] = $this->pathColumn;
    $json['lazy'] = $this->lazy;
    $json['defaultExpandedLevels'] = $this->defaultExpandedLevels;
    return $json;
  }

  /**
   * [Description for toArray]
   *
   * @return array
   * 
   */
  public function toArray(): array
  {
    return $this->jsonSerialize();
  }

  /**
   * [Description for show]
   *
   * @param array $what
   * 
   * @return void
   * 
   */
  public function show(array $what): void
  {
    foreach ($what as $item) {
      $item = 'show' . strtoupper(substr($item, 0, 1)) . substr($item, 1);
      if (isset($this->ui[$item])) $this->ui[$item] = true;
    }
  }

  /**
   * [Description for hide]
   *
   * @param array $what
   * 
   * @return void
   * 
   */
  public function hide(array $what): void
  {
    foreach ($what as $item) {
      $item = 'show' . strtoupper(substr($item, 0, 1)) . substr($item, 1);
      if (isset($this->ui[$item])) $this->ui[$item] = false;
    }
  }

}